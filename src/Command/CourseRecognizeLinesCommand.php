<?php

namespace App\Command;

use App\Entity\CourseSettings;
use App\Repository\CourseReceiptRepository;
use App\Repository\UserRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseQueue;
use App\Service\Course\Recognition\CourseLineHinter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Demande a Claude ce que sont les lignes des tickets a relire qu'aucun article du catalogue ne reconnait (un ticket
 * allemand dont les lignes restent sous leur libelle): type de produit, marque, precision, contenu, famille. Avec
 * --confirmed, aussi les lignes restees sans article des tickets confirmes (non archives): leurs propositions sont
 * montrees sur la page qui corrige le ticket; ni ses lignes, ni ses montants, ni la Banque ne changent. Une demande par
 * ticket (App\Service\Course\Recognition\CourseLineHinter), comptee sur le budget Claude du compte. Les reponses sont
 * gardees et montrees a la relecture a cote de chaque ligne: rien n'est applique sans validation. Un libelle deja
 * demande, identifie ou non, n'est jamais redemande. Ce qui part chez Anthropic: libelles et prix des lignes, enseigne
 * et pays, types de produit et familles.
 *
 *   php bin/console app:courses:recognize-lines --dry-run            dit combien de lignes de quels tickets partiraient, n'envoie rien
 *   php bin/console app:courses:recognize-lines                      tous les tickets a relire
 *   php bin/console app:courses:recognize-lines --receipt=IDENTIFIANT un seul ticket
 *   php bin/console app:courses:recognize-lines --confirmed --dry-run avec les tickets confirmes, sans rien envoyer
 */
#[AsCommand(name: 'app:courses:recognize-lines', description: 'Demande à Claude ce que sont les lignes non reconnues des tickets à relire (propositions montrées à la relecture, jamais appliquées d\'office).')]
final class CourseRecognizeLinesCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseReceiptRepository $receipts,
        private readonly CourseLineHinter $hinter,
        private readonly BankEncryptionService $encryption,
        private readonly CourseQueue $queue,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Seulement ce compte (son numéro, ou son identifiant de connexion).')
            ->addOption('receipt', null, InputOption::VALUE_REQUIRED, 'Seulement ce ticket (identifiant public).')
            ->addOption('confirmed', null, InputOption::VALUE_NONE, 'Aussi les lignes sans article des tickets confirmés (non archivés).')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Dire combien de lignes de quels tickets seraient envoyées, sans rien envoyer.')
            ->addOption('model', null, InputOption::VALUE_REQUIRED, 'Modèle de Claude (par défaut: celui des réglages du compte).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $confirmed = (bool) $input->getOption('confirmed');
        $model = is_string($input->getOption('model')) && $input->getOption('model') !== '' ? $input->getOption('model') : null;
        if ($model !== null && !isset(CourseSettings::AI_MODELS[$model])) {
            $io->error('Modèle inconnu : ' . $model . '. Modèles : ' . implode(', ', array_keys(CourseSettings::AI_MODELS)) . '.');

            return Command::FAILURE;
        }
        if (!$dryRun && !$this->hinter->isConfigured()) {
            $io->error('Claude n\'est pas configuré sur ce serveur : rien n\'a été envoyé.');

            return Command::FAILURE;
        }
        $users = $this->users->findAll();
        if (is_string($input->getOption('user')) && $input->getOption('user') !== '') {
            // Le numero du compte (comme les autres commandes des Courses) ou son identifiant de connexion.
            $user = ctype_digit($input->getOption('user')) ? $this->users->find((int) $input->getOption('user')) : $this->users->findOneBy(['username' => $input->getOption('user')]);
            if ($user === null) {
                $io->error('Compte introuvable : ' . $input->getOption('user'));

                return Command::FAILURE;
            }
            $users = [$user];
        }
        $only = is_string($input->getOption('receipt')) && $input->getOption('receipt') !== '' ? $input->getOption('receipt') : null;

        $receipts = 0;
        $lines = 0;
        $identified = 0;
        $cost = 0.0;
        $failed = false;
        foreach ($users as $user) {
            // Les tickets a relire, puis (--confirmed) les tickets confirmes: jamais un ticket archive.
            foreach ([...$this->receipts->findPendingReviewForUser($user), ...($confirmed ? $this->receipts->findConfirmedForUser($user, 1000000) : [])] as $receipt) {
                if ($only !== null && $receipt->getPublicId() !== $only) {
                    continue;
                }
                $name = sprintf('Ticket %s%s (%s, %s)', $receipt->isConfirmed() ? 'confirmé ' : '', $receipt->getPublicId(), $receipt->getPurchaseDate()?->format('d/m/Y') ?? 'date non lue', $this->storeName($receipt));
                if ($dryRun) {
                    $pending = count($this->hinter->pending($user, $receipt, $confirmed));
                    if ($pending > 0) {
                        ++$receipts;
                        $lines += $pending;
                        $io->writeln(sprintf('%s : %d ligne(s) seraient envoyées.', $name, $pending));
                    }
                    continue;
                }
                // Le verrou du ticket, comme les boutons de la relecture: ses lignes ne partent pas deux fois.
                $lock = $this->queue->receiptLock($receipt->getPublicId());
                if (!$lock->acquire()) {
                    $failed = true;
                    $io->warning($name . ' : une demande à Claude ou une lecture est déjà en cours, ce ticket est laissé de côté.');
                    continue;
                }
                try {
                    // Le ticket a pu etre confirme ou archive depuis le debut de la commande.
                    $this->entityManager->refresh($receipt);
                    if ($receipt->isArchived() || !($receipt->isPendingReview() || ($confirmed && $receipt->isConfirmed()))) {
                        $io->writeln($name . ' : confirmé ou archivé entre-temps, laissé.');
                        continue;
                    }
                    $summary = $this->hinter->ask($user, $receipt, model: $model, confirmed: $confirmed);
                } finally {
                    $lock->release();
                }
                foreach ($this->hinter->errors() as $error) {
                    $failed = true;
                    $io->warning($name . ' : ' . $error);
                }
                if ($summary['lines'] > 0) {
                    ++$receipts;
                    $lines += $summary['lines'];
                    $identified += $summary['identified'];
                    $cost += $summary['cost'];
                    $io->writeln(sprintf('%s : %d ligne(s) envoyées, %d identifiée(s), %.4f $.', $name, $summary['lines'], $summary['identified'], $summary['cost']));
                }
            }
        }
        if ($only !== null && $receipts === 0 && !$failed) {
            $io->note($confirmed ? 'Ce ticket n\'est ni à relire ni confirmé (ou il est archivé), ou aucune de ses lignes n\'est à demander.' : 'Ce ticket n\'est pas à relire (pour un ticket confirmé : --confirmed), ou aucune de ses lignes n\'est à demander.');
        }
        $io->success($dryRun
            ? sprintf('%d ligne(s) de %d ticket(s) seraient envoyées. Rien n\'a été envoyé.', $lines, $receipts)
            : sprintf('%d ligne(s) de %d ticket(s) envoyées, %d identifiée(s), %.4f $. Les propositions sont montrées à la relecture%s : rien n\'est appliqué d\'office.', $lines, $receipts, $identified, $cost, $confirmed ? ' et sur la page qui corrige un ticket confirmé' : ''));

        return Command::SUCCESS;
    }

    private function storeName(\App\Entity\CourseReceipt $receipt): string
    {
        $name = $receipt->getStore() !== null ? (string) $this->encryption->decrypt($receipt->getStore()->getEncryptedName()) : trim((string) $this->encryption->decrypt($receipt->getEncryptedStoreNameGuess()));

        return $name !== '' ? $name : 'magasin non reconnu';
    }
}
