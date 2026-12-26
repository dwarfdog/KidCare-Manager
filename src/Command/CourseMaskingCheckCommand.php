<?php

namespace App\Command;

use App\Entity\CourseAiUsage;
use App\Entity\CourseReceipt;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseReceiptImageMasker;
use App\Service\Course\Ai\CourseReceiptParts;
use App\Service\Course\Ai\CourseReceiptRedactor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Compte les tickets enregistres dont le texte porte une ligne que les regles de masquage retirent, par nature de ligne,
 * ceux dont la lecture gardee vient de Claude, et ceux dont une demande de lecture a ete enregistree, reponse gardee ou non.
 * Compte aussi les tickets par nombre de mots propres aux tickets dans leur texte: en dessous du minimum, ce texte n'est
 * pas pris pour celui d'un ticket.
 *
 * N'ecrit rien et n'appelle aucun service exterieur. Ne montre que des nombres: aucune ligne, aucun nom, aucun numero de
 * ticket, quel que soit le niveau de detail demande.
 */
#[AsCommand(name: 'app:courses:masking-check', description: 'Compte les tickets enregistrés dont le texte porte une ligne personnelle (nombres seulement, n\'écrit rien, n\'envoie rien).')]
final class CourseMaskingCheckCommand extends Command
{
    private const KINDS = [
        CourseReceiptRedactor::KIND_ADDRESS => 'Adresse d\'un client',
        CourseReceiptRedactor::KIND_CASHIER => 'Caissier ou vendeur',
        CourseReceiptRedactor::KIND_NAME => 'Nom d\'un client',
        CourseReceiptRedactor::KIND_OTHER => 'Autre (carte, compte, téléphone…)',
    ];
    private const WORDS_SHOWN = 4;
    private const SHORT_RECEIPT = 5;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BankEncryptionService $encryption,
        private readonly CourseReceiptRedactor $redactor,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $found = array_fill_keys(array_keys(self::KINDS), ['receipts' => 0, 'claude' => 0, 'sent' => 0, 'lines' => 0]);
        $total = ['receipts' => 0, 'claude' => 0, 'sent' => 0, 'any' => 0, 'anyClaude' => 0, 'anySent' => 0, 'unreadable' => 0];
        $words = array_fill(0, self::WORDS_SHOWN + 1, ['receipts' => 0, 'claude' => 0, 'confirmed' => 0, 'short' => 0]);
        $asked = array_flip($this->entityManager->createQuery('SELECT DISTINCT IDENTITY(u.receipt) FROM ' . CourseAiUsage::class . ' u WHERE u.receipt IS NOT NULL AND u.purpose = :reading')->setParameter('reading', CourseAiUsage::PURPOSE_READING)->getSingleColumnResult());
        $rows = $this->entityManager->createQuery('SELECT r.id, r.encryptedOcrRawText AS text, r.readingFormat AS format, r.status AS status, SIZE(r.lines) AS size FROM ' . CourseReceipt::class . ' r WHERE r.encryptedOcrRawText IS NOT NULL')->toIterable();
        foreach ($rows as $row) {
            $byClaude = str_starts_with((string) $row['format'], 'claude:') ? 1 : 0;
            $sent = $byClaude === 1 || isset($asked[$row['id']]) ? 1 : 0;
            ++$total['receipts'];
            $total['claude'] += $byClaude;
            $total['sent'] += $sent;
            try {
                $text = $this->encryption->decrypt($row['text']);
            } catch (\RuntimeException) {
                ++$total['unreadable'];
                continue;
            }
            $own = min(self::WORDS_SHOWN, count(CourseReceiptImageMasker::receiptWords($text)));
            ++$words[$own]['receipts'];
            $words[$own]['claude'] += $byClaude;
            $words[$own]['confirmed'] += $row['status'] === CourseReceipt::STATUS_CONFIRMED ? 1 : 0;
            $words[$own]['short'] += $row['size'] <= self::SHORT_RECEIPT ? 1 : 0;
            $kinds = array_count_values(array_filter($this->redactor->maskedKinds(CourseReceiptParts::lines($text))));
            foreach ($kinds as $kind => $lines) {
                ++$found[$kind]['receipts'];
                $found[$kind]['claude'] += $byClaude;
                $found[$kind]['sent'] += $sent;
                $found[$kind]['lines'] += $lines;
            }
            if ($kinds !== []) {
                ++$total['any'];
                $total['anyClaude'] += $byClaude;
                $total['anySent'] += $sent;
            }
        }
        $io->writeln(sprintf('Tickets avec un texte lu : %d, dont lus par Claude : %d, dont envoyés à Claude pour lecture : %d', $total['receipts'], $total['claude'], $total['sent']));
        $io->writeln(sprintf('Tickets avec au moins une ligne masquée : %d, dont lus par Claude : %d, dont envoyés à Claude pour lecture : %d', $total['any'], $total['anyClaude'], $total['anySent']));
        $io->table(
            ['Nature de la ligne masquée', 'Tickets', 'dont lus par Claude', 'dont envoyés à Claude pour lecture', 'Lignes'],
            array_map(static fn (string $kind, string $label): array => [$label, ...array_values($found[$kind])], array_keys(self::KINDS), self::KINDS),
        );
        $io->writeln('Ces nombres suivent les règles de masquage actuelles. Ils ne disent pas ce qui a été envoyé : un ticket envoyé à Claude a été masqué avec les règles du jour de sa lecture.');
        $io->table(
            ['Mots propres aux tickets, différents, dans le texte lu', 'Tickets', 'dont lus par Claude', 'dont confirmés', 'dont ' . self::SHORT_RECEIPT . ' lignes enregistrées ou moins'],
            array_map(static fn (int $count, array $row): array => [$count . ($count === self::WORDS_SHOWN ? ' ou plus' : ''), ...array_values($row)], array_keys($words), $words),
        );
        if ($total['unreadable'] > 0) {
            $io->warning(sprintf('Textes impossibles à déchiffrer, non comptés : %d', $total['unreadable']));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
