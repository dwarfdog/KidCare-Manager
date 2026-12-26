<?php

namespace App\Command;

use App\Model\CourseParsedLine;
use App\Model\CourseParsedPayment;
use App\Model\CourseParsedReceipt;
use App\Service\Course\CourseReceiptLocalReader;
use App\Service\Course\ImageTextExtractor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\MimeTypes;

/**
 * Jeu de tickets de reference: relit tous les fichiers d'un dossier de vrais tickets (docs/tickets) par
 * l'application seule, et compare chaque lecture a la lecture attendue, gardee dans « reference.json »
 * a cote des tickets. Toute retouche d'un lecteur qui change la lecture d'un ticket se voit aussitot.
 *
 * Rien n'est ecrit dans la base et Claude n'est jamais appele. Le dossier et sa reference restent hors
 * de Git (ce sont de vrais tickets: voir .gitignore).
 *
 *   php bin/console app:courses:corpus                      compare, code de retour 1 s'il y a un ecart
 *   php bin/console app:courses:corpus --update             enregistre la lecture actuelle comme attendue
 *   php bin/console app:courses:corpus --languages=deu+fra  essaie d'autres langues de lecture optique
 */
#[AsCommand(name: 'app:courses:corpus', description: 'Relit les tickets de référence et compare à la lecture attendue.')]
final class CourseCorpusCommand extends Command
{
    private const EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'txt', 'docx'];
    private const REFERENCE = 'reference.json';

    public function __construct(
        private readonly CourseReceiptLocalReader $reader,
        private readonly ImageTextExtractor $imageExtractor,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('folder', InputArgument::OPTIONAL, 'Dossier des tickets de référence.', 'docs/tickets')
            ->addOption('update', null, InputOption::VALUE_NONE, 'Enregistrer la lecture actuelle comme lecture attendue (après l\'avoir vérifiée).')
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Ne relire que les fichiers dont le chemin contient ce texte.')
            ->addOption('languages', null, InputOption::VALUE_REQUIRED, 'Langues de lecture optique à essayer à la place de TESSERACT_LANGUAGES (ex. « deu+fra »).')
            ->addOption('reference', null, InputOption::VALUE_REQUIRED, 'Fichier de la lecture attendue (par défaut : reference.json dans le dossier).')
            ->addOption('report', null, InputOption::VALUE_REQUIRED, 'Écrire la lecture actuelle complète dans ce fichier (JSON), sans toucher à la référence.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $folder = (string) $input->getArgument('folder');
        if (!is_dir($folder) && is_dir($this->projectDir . '/' . $folder)) {
            $folder = $this->projectDir . '/' . $folder;
        }
        if (!is_dir($folder)) {
            $io->error('Dossier introuvable : ' . $folder);

            return Command::FAILURE;
        }
        $folder = rtrim(str_replace('\\', '/', (string) realpath($folder)), '/');
        $referencePath = (string) ($input->getOption('reference') ?? $folder . '/' . self::REFERENCE);
        $only = (string) $input->getOption('only');
        $update = (bool) $input->getOption('update');
        if ($update && $only !== '') {
            $io->error('--update enregistre tout le dossier : il ne se combine pas avec --only.');

            return Command::FAILURE;
        }

        $languages = $input->getOption('languages');
        if (is_string($languages) && trim($languages) !== '') {
            $this->imageExtractor->useLanguages($languages);
        }
        $used = implode('+', $this->imageExtractor->languages());
        $io->writeln(sprintf('Langues de lecture optique : %s%s', $used !== '' ? $used : '(celles de Tesseract par défaut)', is_string($languages) && trim($languages) !== '' ? ' (essai ; la configuration n\'est pas changée)' : ' (TESSERACT_LANGUAGES, langues installées seulement)'));

        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($folder)), '/');
            if ($file->isFile() && in_array(strtolower($file->getExtension()), self::EXTENSIONS, true) && ($only === '' || str_contains($relative, $only))) {
                $files[$relative] = $file->getPathname();
            }
        }
        ksort($files);
        if ($files === []) {
            $io->warning('Aucun ticket à relire dans ' . $folder);

            return Command::SUCCESS;
        }

        $expected = [];
        if (is_file($referencePath)) {
            $decoded = json_decode((string) file_get_contents($referencePath), true);
            $expected = is_array($decoded) && is_array($decoded['files'] ?? null) ? $decoded['files'] : [];
        }

        $current = [];
        $stats = ['files' => 0, 'receipts' => 0, 'balanced' => 0, 'dated' => 0, 'named' => 0, 'lines' => 0, 'failed' => 0];
        $counts = ['same' => 0, 'different' => 0, 'new' => 0];
        $mimeTypes = new MimeTypes();
        $started = microtime(true);
        foreach ($files as $relative => $path) {
            ++$stats['files'];
            try {
                $read = $this->reader->read($path, (string) $mimeTypes->guessMimeType($path), strtolower(pathinfo($path, PATHINFO_EXTENSION)));
                $parts = array_map(self::summary(...), $read['parts']);
            } catch (\Throwable $exception) {
                $parts = [['error' => $exception->getMessage()]];
            }
            $current[$relative] = $parts;
            foreach ($parts as $part) {
                if (isset($part['error'])) {
                    ++$stats['failed'];
                    continue;
                }
                ++$stats['receipts'];
                $stats['balanced'] += $part['balanced'] ? 1 : 0;
                $stats['dated'] += $part['date'] !== null ? 1 : 0;
                $stats['named'] += $part['store'] !== null ? 1 : 0;
                $stats['lines'] += count($part['lines']);
            }

            $first = $parts[0];
            $line = isset($first['error'])
                ? 'ÉCHEC  ' . $first['error']
                : sprintf('%s %9s € %3d ligne(s) %-6s [%s]%s', $first['date'] ?? 'sans date ', $first['total'] !== null ? number_format($first['total'], 2, ',', ' ') : 'sans total', count($first['lines']), $first['balanced'] ? 'juste' : 'ÉCART', $first['format'], count($parts) > 1 ? sprintf(' + %d autre(s) ticket(s)', count($parts) - 1) : '');
            if (!isset($expected[$relative])) {
                ++$counts['new'];
                $io->writeln(sprintf('%-46s %s%s', mb_substr($relative, 0, 46), $line, $update ? '' : '  (pas encore dans la référence)'));
                continue;
            }
            $differences = self::differences($expected[$relative], $parts);
            if ($differences === []) {
                ++$counts['same'];
                $io->writeln(sprintf('%-46s %s', mb_substr($relative, 0, 46), $line), OutputInterface::VERBOSITY_VERBOSE);
                continue;
            }
            ++$counts['different'];
            $io->writeln(sprintf('<comment>%-46s %s</comment>', mb_substr($relative, 0, 46), $line));
            foreach (array_slice($differences, 0, 8) as $difference) {
                $io->writeln('      ' . $difference);
            }
            if (count($differences) > 8) {
                $io->writeln(sprintf('      … et %d autre(s) écart(s)', count($differences) - 8));
            }
        }
        $missing = $only === '' ? array_values(array_diff(array_keys($expected), array_keys($files))) : [];
        foreach ($missing as $relative) {
            $io->writeln(sprintf('<comment>%-46s dans la référence, mais le fichier n\'est plus là</comment>', mb_substr($relative, 0, 46)));
        }

        $io->newLine();
        $io->writeln(sprintf(
            '%d fichier(s), %d ticket(s) lu(s) en %d s : %d tombent juste (lignes = total), %d avec une date, %d avec une enseigne, %d ligne(s) en tout%s.',
            $stats['files'], $stats['receipts'], (int) round(microtime(true) - $started), $stats['balanced'], $stats['dated'], $stats['named'], $stats['lines'],
            $stats['failed'] > 0 ? sprintf(', %d fichier(s) en échec', $stats['failed']) : ''
        ));

        $payload = ['generated' => (new \DateTimeImmutable())->format(\DATE_ATOM), 'languages' => $used, 'stats' => $stats, 'files' => $current];
        $report = $input->getOption('report');
        if (is_string($report) && $report !== '') {
            file_put_contents($report, json_encode($payload, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT));
            $io->writeln('Lecture actuelle écrite dans ' . $report);
        }
        if ($update) {
            if ($stats['failed'] > 0) {
                // Un outil absent (Tesseract, Ghostscript) ou un fichier illisible n'est pas une lecture: l'ecrire
                // dans la reference effacerait la lecture verifiee de ces tickets, sans retour (hors de Git).
                $io->error(sprintf('%d fichier(s) en échec : la référence n\'est pas modifiée. Corrigez la cause (outil de lecture absent, fichier illisible), puis relancez.', $stats['failed']));

                return Command::FAILURE;
            }
            if (is_file($referencePath)) {
                copy($referencePath, $referencePath . '.bak');
            }
            file_put_contents($referencePath, json_encode($payload, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT));
            $io->success(sprintf('Référence enregistrée : %d fichier(s) dans %s (hors de Git).', count($current), $referencePath));

            return Command::SUCCESS;
        }
        if ($expected === []) {
            // Sans reference, rien n'est compare: le dire en echec, pour qu'un controle ne passe pas pour reussi.
            $io->error('Aucune référence : la lecture n\'a été comparée à rien. Relancez avec --update une fois la lecture vérifiée, pour l\'enregistrer comme lecture attendue.');

            return Command::FAILURE;
        }
        if ($counts['different'] > 0 || $missing !== []) {
            $io->error(sprintf('%d fichier(s) lu(s) autrement que la référence%s ; %d identique(s), %d nouveau(x). Si le changement est voulu et vérifié : --update.', $counts['different'], $missing !== [] ? sprintf(', %d fichier(s) manquant(s)', count($missing)) : '', $counts['same'], $counts['new']));

            return Command::FAILURE;
        }
        $io->success(sprintf('%d fichier(s) lu(s) comme la référence%s.', $counts['same'], $counts['new'] > 0 ? sprintf(' ; %d nouveau(x) fichier(s) à ajouter par --update', $counts['new']) : ''));

        return Command::SUCCESS;
    }

    /**
     * Ce qui est garde d'une lecture: assez pour voir toute regression, rien de plus.
     *
     * @return array{format: string, store: ?string, chain: ?string, date: ?string, total: ?float, sum: float, balanced: bool, payments: list<array{0: string, 1: float}>, lines: list<array{0: string, 1: float, 2: string, 3: ?float, 4: float, 5: float, 6: string}>}
     */
    private static function summary(CourseParsedReceipt $receipt): array
    {
        return [
            'format' => $receipt->format,
            'store' => $receipt->storeNameGuess,
            'chain' => $receipt->chain,
            'date' => $receipt->date?->format('Y-m-d'),
            'total' => $receipt->total !== null ? round($receipt->total, 2) : null,
            'sum' => $receipt->paidSum(),
            'balanced' => $receipt->balanced(),
            'payments' => array_map(static fn (CourseParsedPayment $payment): array => [$payment->kind, round($payment->amount, 2)], array_values($receipt->payments)),
            'lines' => array_map(static fn (CourseParsedLine $line): array => [$line->rawLabel, round($line->quantity, 3), $line->unit, $line->unitPrice !== null ? round($line->unitPrice, 4) : null, round($line->lineTotal, 2), round($line->discount, 2), $line->kind], array_values($receipt->lines)),
        ];
    }

    /**
     * Ecarts entre la lecture attendue et la lecture actuelle d'un fichier, en clair.
     *
     * @param array<int, array<string, mixed>> $expected
     * @param array<int, array<string, mixed>> $current
     *
     * @return list<string>
     */
    public static function differences(array $expected, array $current): array
    {
        $differences = [];
        if (count($expected) !== count($current)) {
            $differences[] = sprintf('tickets dans le fichier : %d attendu(s), %d lu(s)', count($expected), count($current));
        }
        $show = static fn (mixed $value): string => $value === null ? 'rien' : (is_bool($value) ? ($value ? 'oui' : 'non') : (is_array($value) ? (string) json_encode($value, \JSON_UNESCAPED_UNICODE) : (string) $value));
        foreach ($expected as $index => $before) {
            $after = $current[$index] ?? null;
            if ($after === null) {
                continue;
            }
            $prefix = count($expected) > 1 ? sprintf('ticket n° %d, ', $index + 1) : '';
            if (isset($before['error']) || isset($after['error'])) {
                if (($before['error'] ?? null) !== ($after['error'] ?? null)) {
                    $differences[] = sprintf('%slecture : %s → %s', $prefix, isset($before['error']) ? 'échec (' . $before['error'] . ')' : 'réussie', isset($after['error']) ? 'échec (' . $after['error'] . ')' : 'réussie');
                }
                continue;
            }
            foreach (['format' => 'lecteur', 'store' => 'enseigne lue', 'chain' => 'chaîne', 'date' => 'date', 'total' => 'total', 'sum' => 'somme des lignes', 'balanced' => 'tombe juste', 'payments' => 'paiements'] as $key => $label) {
                if (($before[$key] ?? null) !== ($after[$key] ?? null) && json_encode($before[$key] ?? null) !== json_encode($after[$key] ?? null)) {
                    $differences[] = sprintf('%s%s : %s → %s', $prefix, $label, $show($before[$key] ?? null), $show($after[$key] ?? null));
                }
            }
            $beforeLines = $before['lines'] ?? [];
            $afterLines = $after['lines'] ?? [];
            if (count($beforeLines) !== count($afterLines)) {
                $differences[] = sprintf('%snombre de lignes : %d → %d', $prefix, count($beforeLines), count($afterLines));
            }
            // Ligne a ligne quand le compte est le meme; sinon, les lignes disparues et les lignes apparues.
            if (count($beforeLines) === count($afterLines)) {
                foreach ($beforeLines as $rank => $line) {
                    if (json_encode($line) !== json_encode($afterLines[$rank])) {
                        $differences[] = sprintf('%sligne %d : %s → %s', $prefix, $rank + 1, $show($line), $show($afterLines[$rank]));
                    }
                }
            } else {
                $key = static fn (array $line): string => (string) json_encode($line, \JSON_UNESCAPED_UNICODE);
                $gone = array_diff(array_map($key, $beforeLines), array_map($key, $afterLines));
                $come = array_diff(array_map($key, $afterLines), array_map($key, $beforeLines));
                foreach ($gone as $line) {
                    $differences[] = $prefix . 'ligne disparue : ' . $line;
                }
                foreach ($come as $line) {
                    $differences[] = $prefix . 'ligne apparue : ' . $line;
                }
            }
        }

        return $differences;
    }
}
