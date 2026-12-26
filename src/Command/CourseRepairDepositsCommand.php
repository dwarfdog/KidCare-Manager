<?php

namespace App\Command;

use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseAuditLogger;
use App\Service\Course\CourseBankDistribution;
use App\Service\Course\CourseCategorySuggester;
use App\Service\Course\CourseDepositRule;
use App\Service\Course\CourseQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Consignes des anciens tickets enregistrees comme article ou comme remise/ajustement: elles deviennent des consignes.
 * Seulement quand le libelle ne dit rien d'autre (App\Service\Course\CourseDepositRule::matches); un libelle ambigu est
 * montre, jamais change. Aucun montant, aucun total ne change. Un ticket dont la repartition dans la Banque changerait,
 * ou rapproche d'une operation verifiee, n'est pas touche: il est liste.
 *
 *   php bin/console app:courses:repair-deposits --dry-run   montre ce qui serait fait, n'ecrit rien
 *   php bin/console app:courses:repair-deposits             le fait
 */
#[AsCommand(name: 'app:courses:repair-deposits', description: 'Range en « consigne » les lignes de consigne des anciens tickets enregistrées comme article ou ajustement (sans IA ; aucun montant ne change).')]
final class CourseRepairDepositsCommand extends Command
{
    private const KIND_NAMES = [
        CourseReceiptLine::KIND_PRODUCT => 'article',
        CourseReceiptLine::KIND_DEPOSIT => 'consigne',
        CourseReceiptLine::KIND_ADJUSTMENT => 'remise ou ajustement',
    ];

    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankEncryptionService $encryption,
        private readonly CourseBankDistribution $distribution,
        private readonly CourseCategorySuggester $suggester,
        private readonly CourseAuditLogger $auditLogger,
        private readonly CourseQueue $queue,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Montrer ce qui serait fait, sans rien écrire.')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Seulement ce compte (numéro du compte ou identifiant de connexion).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $users = $this->users->findAll();
        $wanted = $input->getOption('user');
        if (is_string($wanted) && $wanted !== '') {
            $user = ctype_digit($wanted) ? $this->users->find((int) $wanted) : null;
            $user ??= $this->users->findOneBy(['username' => $wanted]);
            if ($user === null) {
                $io->error('Compte introuvable : ' . $wanted);

                return Command::FAILURE;
            }
            $users = [$user];
        }

        $changed = $changedReceipts = $read = $readLines = $already = 0;
        $kept = [];
        $ambiguous = [];
        $unread = [];
        $products = [];
        foreach ($users as $user) {
            // Aucun ticket de ce compte n'est confirme, corrige ni relu ailleurs entre sa lecture et l'enregistrement.
            $writes = $dryRun ? null : $this->queue->receiptsWriteLock($user);
            if ($writes !== null && !CourseQueue::waitFor($writes, 10.0)) {
                $io->error(sprintf('Un ticket du compte n° %d est en cours d\'enregistrement : relancez la commande dans un instant.', (int) $user->getId()));

                return Command::FAILURE;
            }
            $locks = [];
            foreach ($this->entityManager->getRepository(CourseReceipt::class)->findBy(['user' => $user], ['id' => 'ASC']) as $receipt) {
                [$repairs, $doubts, $deposits] = $this->linesOf($receipt);
                ++$read;
                $readLines += $receipt->getLines()->count();
                $already += $deposits;
                array_push($ambiguous, ...$doubts);
                if ($repairs === []) {
                    // La consigne est dans le texte du ticket, mais aucune ligne ne la porte: elle a pu etre perdue ou
                    // comptee dans un article.
                    if ($deposits === 0 && $doubts === [] && ($text = $this->mentionInText($receipt)) !== null) {
                        $unread[] = sprintf('%s : « %s »', $this->receiptName($receipt), $text);
                    }
                    continue;
                }
                $categories = $this->categoriesOf($user, $repairs);
                $why = $this->bankGuard($receipt, $categories);
                $rows = array_map(fn (CourseReceiptLine $line): string => $this->describe($line), $repairs);
                if ($why !== null) {
                    $kept[] = $this->receiptName($receipt) . ' : ' . $why . "\n" . implode("\n", $rows);
                    continue;
                }
                if (!$dryRun) {
                    $lock = $this->queue->receiptLock($receipt->getPublicId());
                    if (!$lock->acquire()) {
                        $io->warning($this->receiptName($receipt) . ' : en cours de lecture ailleurs, laissé. Relancez la commande ensuite.');
                        continue;
                    }
                    $locks[] = $lock;
                }
                $io->writeln($this->receiptName($receipt));
                $io->writeln($rows);
                $changed += count($repairs);
                ++$changedReceipts;
                foreach ($repairs as $line) {
                    if ($line->getProduct() !== null) {
                        $products[(int) $line->getProduct()->getId()] = $line->getProduct();
                    }
                }
                if (!$dryRun) {
                    $this->apply($user, $receipt, $repairs, $categories);
                }
            }
            if (!$dryRun) {
                // Le releve des prix de ces tickets se refait a l'enregistrement (CoursePriceObservationListener).
                $this->entityManager->flush();
            }
            foreach ($locks as $lock) {
                $lock->release();
            }
            $writes?->release();
        }

        $this->section($io, 'Tickets NON touchés, à cause de la Banque', $kept);
        $this->section($io, 'Libellés ambigus, NON changés', $ambiguous);
        $this->section($io, 'Tickets dont le texte parle d\'une consigne sans qu\'aucune ligne en soit une, NON changés', $unread);
        $this->section($io, 'Articles qui n\'ont plus aucun achat ensuite : à archiver vous-même si vous n\'en avez plus besoin', $this->orphans($products, $dryRun));
        $io->writeln(sprintf('Tickets lus : %d, soit %d ligne(s), dont %d déjà enregistrée(s) comme consigne.', $read, $readLines, $already));
        $io->success(sprintf(
            '%s : %d ligne(s) sur %d ticket(s). Aucun montant ni total de ticket ne change. Tickets non touchés à cause de la Banque : %d. Libellés ambigus : %d.%s',
            $dryRun ? 'Deviendraient des consignes' : 'Devenues des consignes',
            $changed,
            $changedReceipts,
            count($kept),
            count($ambiguous),
            $dryRun ? ' Rien n\'a été écrit.' : ''
        ));

        return Command::SUCCESS;
    }

    /** @return array{list<CourseReceiptLine>, list<string>, int} lignes a corriger, lignes ambigues (en clair), et nombre de lignes deja en consigne */
    private function linesOf(CourseReceipt $receipt): array
    {
        $repairs = $doubts = [];
        $deposits = 0;
        foreach ($receipt->getLines() as $line) {
            if ($line->getKind() === CourseReceiptLine::KIND_DEPOSIT) {
                ++$deposits;
                continue;
            }
            $label = $this->labelOf($line);
            // Une remise posee sur la ligne: le montant paye n'est plus celui de la consigne, la ligne est classee
            // comme ambigue.
            if (CourseDepositRule::matches($label) && $line->getDiscountAmount() < 0.005) {
                $repairs[] = $line;
            } elseif (CourseDepositRule::matches($label) || CourseDepositRule::mentions($label)) {
                $doubts[] = $this->receiptName($receipt) . "\n" . $this->describe($line);
            }
        }

        return [$repairs, $doubts, $deposits];
    }

    /**
     * La famille que chaque ligne aura: la sienne, ou celle que l'application propose quand elle n'en a pas (un
     * ajustement).
     *
     * @param list<CourseReceiptLine> $repairs
     *
     * @return array<int, ?\App\Entity\CourseCategory>
     */
    private function categoriesOf(User $user, array $repairs): array
    {
        $categories = [];
        foreach ($repairs as $line) {
            $categories[(int) $line->getId()] = $line->getCategory() ?? $this->suggester->suggest($user, $this->labelOf($line), CourseReceiptLine::KIND_DEPOSIT);
        }

        return $categories;
    }

    /**
     * Pourquoi la Banque interdit de toucher ce ticket, ou null.
     *
     * @param array<int, ?\App\Entity\CourseCategory> $categories
     */
    private function bankGuard(CourseReceipt $receipt, array $categories): ?string
    {
        $inBank = false;
        foreach ($receipt->getPayments() as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction?->isVerified()) {
                return 'rapproché d\'une opération vérifiée de la Banque';
            }
            $inBank = $inBank || $transaction !== null;
        }
        if (!$inBank) {
            return null;
        }
        $split = function (bool $after) use ($receipt, $categories): array {
            $lines = [];
            foreach ($receipt->getLines() as $line) {
                $repaired = $after && array_key_exists((int) $line->getId(), $categories);
                $lines[] = ['kind' => $repaired ? CourseReceiptLine::KIND_DEPOSIT : $line->getKind(), 'category' => $repaired ? $categories[(int) $line->getId()] : $line->getCategory(), 'paid' => $line->getPaidAmount()];
            }
            $cents = [];
            foreach ($this->distribution->categoryTotals($lines, $receipt->getTotalAmount()) as $total) {
                $cents[$total['category']->getPublicId()] = $total['cents'];
            }
            ksort($cents);

            return $cents;
        };

        return $split(false) !== $split(true) ? 'sa répartition entre les catégories de la Banque changerait' : null;
    }

    /**
     * @param list<CourseReceiptLine>                 $repairs
     * @param array<int, ?\App\Entity\CourseCategory> $categories
     */
    private function apply(User $user, CourseReceipt $receipt, array $repairs, array $categories): void
    {
        $journal = [];
        foreach ($repairs as $line) {
            $journal[] = ['line' => $line->getPublicId(), 'from' => $line->getKind(), 'product' => $line->getProduct()?->getPublicId(), 'category' => $line->getCategory()?->getPublicId()];
            $line->setKind(CourseReceiptLine::KIND_DEPOSIT)->setProduct(null)->setCategory($categories[(int) $line->getId()] ?? null);
        }
        $this->auditLogger->record($user, 'courses.receipt.repair_deposits', 'course_receipt', $receipt->getPublicId(), ['lines' => $journal]);
    }

    /**
     * Les articles qui n'etaient achetes que par ces lignes.
     *
     * @param array<int, CourseProduct> $products
     *
     * @return list<string>
     */
    private function orphans(array $products, bool $dryRun): array
    {
        $names = [];
        foreach ($products as $product) {
            $others = 0;
            foreach ($this->entityManager->getRepository(CourseReceiptLine::class)->findBy(['product' => $product]) as $line) {
                // En essai, les lignes a corriger portent encore l'article.
                $others += $dryRun && CourseDepositRule::matches($this->labelOf($line)) && $line->getDiscountAmount() < 0.005 ? 0 : 1;
            }
            if ($others === 0 && !$product->isArchived()) {
                $names[] = sprintf('« %s » (article n° %d)', $this->clear($product->getEncryptedName()), $product->getId());
            }
        }

        return $names;
    }

    private function mentionInText(CourseReceipt $receipt): ?string
    {
        foreach (preg_split('/\R/', $this->clear($receipt->getEncryptedOcrRawText())) ?: [] as $row) {
            $row = trim($row);
            if ($row !== '' && (CourseDepositRule::matches($row) || CourseDepositRule::mentions($row))) {
                return mb_substr(preg_replace('/\s+/u', ' ', $row) ?? $row, 0, 80);
            }
        }

        return null;
    }

    private function describe(CourseReceiptLine $line): string
    {
        $product = $line->getProduct();

        return sprintf(
            '     ligne n° %d : « %s », %s €, enregistrée comme %s%s%s',
            $line->getId(),
            $this->labelOf($line),
            number_format($line->getPaidAmount(), 2, ',', ' '),
            self::KIND_NAMES[$line->getKind()] ?? $line->getKind(),
            $product !== null ? sprintf(' « %s » (article n° %d)', $this->clear($product->getEncryptedName()), $product->getId()) : '',
            $line->getDiscountAmount() >= 0.005 ? sprintf(', avec une remise de %s €', number_format($line->getDiscountAmount(), 2, ',', ' ')) : ''
        );
    }

    private function receiptName(CourseReceipt $receipt): string
    {
        $state = match (true) {
            $receipt->isArchived() => ', archivé',
            $receipt->isConfirmed() => '',
            default => ', à relire',
        };

        return sprintf('Ticket n° %d du %s, %s, %s €%s', $receipt->getId(), $receipt->getPurchaseDate()?->format('d/m/Y') ?? 'date inconnue', $this->clear($receipt->getStore()?->getEncryptedName()) ?: 'magasin inconnu', number_format($receipt->getTotalAmount(), 2, ',', ' '), $state);
    }

    private function labelOf(CourseReceiptLine $line): string
    {
        return $this->clear($line->getEncryptedRawLabel());
    }

    private function clear(?string $secret): string
    {
        return $secret === null || $secret === '' ? '' : (string) $this->encryption->decrypt($secret);
    }

    /** @param list<string> $rows */
    private function section(SymfonyStyle $io, string $title, array $rows): void
    {
        if ($rows !== []) {
            $io->section($title . ' (' . count($rows) . ')');
            $io->writeln($rows);
        }
    }
}
