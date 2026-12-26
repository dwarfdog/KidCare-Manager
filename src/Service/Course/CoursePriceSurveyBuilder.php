<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseShoppingList;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CoursePriceSurveyFormat as Format;
use App\Service\FrenchNumber;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Fabrique le fichier « Relevé de prix »: une ligne par article precis, trois colonnes par magasin (ancien prix,
 * date et source, nouveau prix a remplir). Il se remplit au stylo une fois imprime, ou dans un tableur, puis
 * revient par CoursePriceSurveyReader et CoursePriceSurveyImporter.
 */
final class CoursePriceSurveyBuilder
{
    public const SCOPE_LIST = 'list';
    public const SCOPE_USUAL = 'usual';
    public const SCOPE_CHOICE = 'choice';
    public const SCOPE_ALL = 'all';
    public const SCOPES = [self::SCOPE_LIST, self::SCOPE_USUAL, self::SCOPE_CHOICE, self::SCOPE_ALL];

    /** Au-dela, le fichier serait trop lourd a fabriquer et a relire. */
    public const MAX_PRICES = 15000;
    public const PRODUCT_COLUMNS = 2;
    public const STORE_COLUMNS = 3;

    /** Magasins par page imprimee: au-dela, les suivants passent sur d'autres pages, colonnes des articles repetees. */
    private const STORES_PER_PAGE = 4;
    private const FIRST_STORE = 4;
    private const ROW_IDS = 1;
    private const ROW_STORE = 4;
    private const ROW_DATE = 5;
    private const ROW_HEADINGS = 6;
    private const SOURCES = ['ticket' => 'ticket', 'shelf' => 'vu en rayon', 'web' => 'web', 'public' => 'relevé public', 'offer' => 'offre saisie'];

    public function __construct(
        private readonly CourseCatalog $catalog,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /**
     * Les articles choisis, dans l'ordre du fichier: famille, sous-categorie, type, article.
     *
     * @param list<string> $picks cles des types choisis un a un (« g… » ou « p… », voir CourseCatalog::entry())
     *
     * @return list<array{entry: array<string, mixed>, article: array<string, mixed>}>
     */
    public function select(User $user, string $scope, ?CourseShoppingList $list = null, array $picks = []): array
    {
        $entries = $this->catalog->build($user)['entries'];
        $listed = $scope === self::SCOPE_LIST && $list !== null ? $this->listed($entries, $list)['articles'] : [];
        $picked = array_fill_keys($picks, true);
        $rows = [];
        foreach ($entries as $key => $entry) {
            foreach ($entry['articles'] as $article) {
                $kept = match ($scope) {
                    self::SCOPE_LIST => isset($listed[$article['id']]),
                    // « Mes habituels », comme le filtre du catalogue (CourseHabit).
                    self::SCOPE_USUAL => $entry['usual'],
                    self::SCOPE_CHOICE => isset($picked[$key]),
                    self::SCOPE_ALL => true,
                    default => false,
                };
                if ($kept) {
                    $rows[] = ['entry' => $entry, 'article' => $article];
                }
            }
        }
        usort($rows, static fn (array $a, array $b): int => ($a['entry']['family'] === null) <=> ($b['entry']['family'] === null)
            ?: CourseOrder::compare($a['entry']['familyName'], $b['entry']['familyName'])
            ?: ($a['entry']['sub'] === null) <=> ($b['entry']['sub'] === null)
            ?: CourseOrder::compare((string) $a['entry']['subName'], (string) $b['entry']['subName'])
            ?: CourseOrder::compare($a['entry']['name'], $b['entry']['name'])
            ?: strcmp($a['entry']['key'], $b['entry']['key'])
            ?: CourseOrder::compare($a['article']['label'], $b['article']['label']));

        return $rows;
    }

    /**
     * Combien d'articles donne une liste, et combien de ses lignes n'en ont aucun (texte libre).
     *
     * @return array{articles: int, without: int}
     */
    public function listSize(User $user, CourseShoppingList $list): array
    {
        $listed = $this->listed($this->catalog->build($user)['entries'], $list);

        return ['articles' => count($listed['articles']), 'without' => $listed['without']];
    }

    /**
     * Une ligne « article précis » donne cet article; une ligne « type de produit » donne tous ses articles (ou
     * ceux de la marque demandee).
     *
     * @param array<string, array<string, mixed>> $entries
     *
     * @return array{articles: array<string, true>, without: int}
     */
    private function listed(array $entries, CourseShoppingList $list): array
    {
        $known = [];
        foreach ($entries as $entry) {
            foreach ($entry['articles'] as $article) {
                $known[$article['id']] = true;
            }
        }
        $articles = [];
        $without = 0;
        foreach ($list->getItems() as $item) {
            $found = [];
            if ($item->getProduct() !== null) {
                $id = $item->getProduct()->getPublicId();
                $found = isset($known[$id]) ? [$id] : [];
            } elseif ($item->getGroup() !== null) {
                $brand = $item->getEncryptedBrand() !== null ? CourseChains::fold((string) $this->encryption->decrypt($item->getEncryptedBrand())) : '';
                foreach ($entries['g' . $item->getGroup()->getPublicId()]['articles'] ?? [] as $article) {
                    if ($brand === '' || CourseChains::fold((string) $article['brand']) === $brand) {
                        $found[] = $article['id'];
                    }
                }
            }
            $without += $found === [] ? 1 : 0;
            foreach ($found as $id) {
                $articles[$id] = true;
            }
        }

        return ['articles' => $articles, 'without' => $without];
    }

    /**
     * @param list<array{entry: array<string, mixed>, article: array<string, mixed>}> $rows     voir select()
     * @param list<string>                                                            $storeIds identifiants publics des magasins, dans l'ordre voulu
     */
    public function build(User $user, array $rows, array $storeIds): Spreadsheet
    {
        $byId = [];
        foreach ($this->catalog->build($user)['stores'] as $internal => $store) {
            $byId[$store['id']] = ['internal' => $internal] + $store;
        }
        $stores = [];
        foreach ($storeIds as $id) {
            if (isset($byId[$id])) {
                $stores[] = $byId[$id];
            }
        }
        if ($rows === [] || $stores === []) {
            throw new \DomainException('Choisissez au moins un article et un magasin.');
        }
        if (count($rows) * count($stores) > self::MAX_PRICES) {
            throw new \DomainException(sprintf('Ce fichier compterait %s prix : c\'est trop (limite : %s). Choisissez moins d\'articles ou de magasins.', FrenchNumber::decimal(count($rows) * count($stores), 0), FrenchNumber::decimal(self::MAX_PRICES, 0)));
        }

        $book = new Spreadsheet();
        $book->getProperties()->setCreator('Maisonnée')->setTitle('Relevé de prix');
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Relevé de prix');
        $lastColumn = self::FIRST_STORE + count($stores) * self::STORE_COLUMNS - 1;
        $this->header($sheet, $user, count($rows), $stores);

        $line = self::ROW_HEADINGS + 1;
        $band = null;
        $type = null;
        $shaded = true;
        $rank = 0;
        foreach ($rows as ['entry' => $entry, 'article' => $article]) {
            $family = $entry['familyName'] . ($entry['family'] !== null ? ' › ' . ($entry['subName'] ?? 'Sans sous-catégorie') : '');
            if ($family !== $band) {
                $band = $family;
                self::text($sheet, 2, $line, $family);
                $sheet->getStyle(self::range(2, $line, $lastColumn, $line))->applyFromArray(['font' => ['bold' => true, 'size' => 11], 'fill' => self::fill('CBD5E1'), 'alignment' => ['vertical' => Alignment::VERTICAL_CENTER]]);
                $sheet->getRowDimension($line)->setRowHeight(20);
                ++$line;
            }
            if ($entry['key'] !== $type) {
                $type = $entry['key'];
                $shaded = !$shaded;
            }
            $this->article($sheet, $line, ++$rank, $entry, $article, $stores, $shaded, $lastColumn);
            ++$line;
        }
        $this->layout($sheet, count($stores), $lastColumn, $line - 1);

        return $book;
    }

    /** Le fichier .xlsx, pret a envoyer. */
    public function contents(Spreadsheet $book): string
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('Impossible de fabriquer le fichier.');
        }
        (new Xlsx($book))->setPreCalculateFormulas(false)->save($stream);
        rewind($stream);
        $contents = (string) stream_get_contents($stream);
        fclose($stream);
        $book->disconnectWorksheets();

        return $contents;
    }

    /** @param list<array<string, mixed>> $stores */
    private function header(Worksheet $sheet, User $user, int $articles, array $stores): void
    {
        self::text($sheet, 1, self::ROW_IDS, implode('|', [Format::MARKER, Format::VERSION, Format::account($user), $articles, count($stores), date('Y-m-d')]));
        self::text($sheet, 1, self::ROW_STORE, Format::ROW_STORE);
        self::text($sheet, 1, self::ROW_DATE, Format::ROW_DATE);
        self::text($sheet, 1, self::ROW_HEADINGS, Format::ROW_HEADINGS);
        self::text($sheet, 2, 2, 'Relevé de prix · préparé le ' . date('d/m/Y'));
        self::text($sheet, 2, 3, 'Remplissez les cases jaunes : le prix affiché en rayon, hors promotion, pour l\'unité indiquée. Une case laissée vide n\'est pas enregistrée. Date vide : elle vous sera demandée à l\'import.');
        self::text($sheet, 2, self::ROW_HEADINGS, 'Type de produit et article');
        self::text($sheet, 3, self::ROW_HEADINGS, 'Prix pour');
        foreach ($stores as $index => $store) {
            $column = self::FIRST_STORE + $index * self::STORE_COLUMNS;
            self::text($sheet, $column, self::ROW_IDS, 'old|' . $store['id']);
            self::text($sheet, $column + 1, self::ROW_IDS, 'info|' . $store['id']);
            self::text($sheet, $column + 2, self::ROW_IDS, implode('|', ['new', $store['id'], $index + 1, Format::check($store['id'], (string) ($index + 1), $store['name'])]));
            self::text($sheet, $column, self::ROW_STORE, $store['name']);
            $sheet->mergeCells(self::range($column, self::ROW_STORE, $column + 2, self::ROW_STORE));
            self::text($sheet, $column, self::ROW_DATE, 'Date du relevé');
            $sheet->mergeCells(self::range($column, self::ROW_DATE, $column + 1, self::ROW_DATE));
            self::text($sheet, $column, self::ROW_HEADINGS, 'Ancien prix');
            self::text($sheet, $column + 1, self::ROW_HEADINGS, 'Date, source, prix à la mesure');
            self::text($sheet, $column + 2, self::ROW_HEADINGS, 'Nouveau prix');
        }
    }

    /**
     * @param array<string, mixed>       $entry
     * @param array<string, mixed>       $article
     * @param list<array<string, mixed>> $stores
     */
    private function article(Worksheet $sheet, int $line, int $rank, array $entry, array $article, array $stores, bool $shaded, int $lastColumn): void
    {
        $unit = Format::unit($article['addUnit']);
        $visible = $entry['name'] . "\n" . $article['label'] . "\n" . Format::unitText($unit);
        self::text($sheet, 1, $line, implode('|', [$article['id'], $unit, $rank, Format::check($article['id'], $unit . '|' . $rank, $visible)]));
        $name = new RichText();
        $name->createTextRun($entry['name'])->getFont()?->setBold(true)->setName('Calibri')->setSize(10);
        $name->createTextRun("\n" . $article['label'])->getFont()?->setName('Calibri')->setSize(10);
        $sheet->setCellValue([2, $line], $name);
        self::text($sheet, 3, $line, Format::unitText($unit));
        if ($shaded) {
            $sheet->getStyle(self::range(2, $line, $lastColumn, $line))->applyFromArray(['fill' => self::fill('F1F5F9')]);
        }
        $lines = 1 + (int) ceil(mb_strlen($article['label']) / 34);
        foreach ($stores as $index => $store) {
            $price = $article['prices'][$store['internal']] ?? null;
            if ($price === null) {
                continue;
            }
            $column = self::FIRST_STORE + $index * self::STORE_COLUMNS;
            $old = self::old($price, $entry);
            $sheet->setCellValueExplicit([$column, $line], round($old['price'], 2), DataType::TYPE_NUMERIC);
            if ($old['unit'] !== CourseProduct::UNIT_PIECE) {
                $sheet->getStyle([$column, $line])->getNumberFormat()->setFormatCode('#,##0.00" € / ' . CourseUnits::label($old['unit']) . '"');
            }
            self::text($sheet, $column + 1, $line, implode("\n", $old['lines']));
            $lines = max($lines, count($old['lines']));
        }
        $sheet->getRowDimension($line)->setRowHeight(max(28, 4 + 13 * $lines));
    }

    /**
     * L'ancien prix tel que paye en caisse, dans l'unite ou il se note, et ce qu'il faut en savoir.
     *
     * @param array<string, mixed> $price prix du catalogue (CoursePriceBook::latest())
     * @param array<string, mixed> $entry
     *
     * @return array{price: float, normal: float, unit: string, lines: list<string>, promo: ?string}
     */
    public static function old(array $price, array $entry): array
    {
        $paid = (float) ($price['promo'] ?? $price['unitPrice']);
        $unit = Format::unit((string) $price['unit']);
        $normal = Format::price((float) $price['unitPrice'], (string) $price['unit']);
        $promo = match (true) {
            $price['promo'] !== null => 'PROMO (normal ' . FrenchNumber::plain(CourseUnits::amount($normal, $unit)) . ')',
            $price['until'] !== null => 'PROMO jusqu\'au ' . $price['until']->format('d/m/y'),
            default => null,
        };
        $lines = [$price['date']->format('d/m/y') . ' · ' . (self::SOURCES[$price['source']] ?? $price['source'])];
        $measure = CourseUnits::compare($paid, (string) $price['unit'], $price['content'], $price['count'], $entry['compareUnit'], $entry['compareLabel'], $entry['byCount'] ?? false);
        // Un prix deja au kilo ou au litre, ou d'une seule piece, ne se redit pas.
        if ($measure !== null && !($measure['unit'] === $unit || ($measure['unit'] === 'unit' && abs($measure['price'] - $paid) < 0.00005 && !CourseUnits::isNamedUnit($measure['label'])))) {
            $lines[] = CourseUnits::price($measure['price'], $measure['label']);
        }
        if ($promo !== null) {
            $lines[] = $promo;
        }

        return ['price' => Format::price($paid, (string) $price['unit']), 'normal' => $normal, 'unit' => $unit, 'lines' => $lines, 'promo' => $promo];
    }

    private function layout(Worksheet $sheet, int $stores, int $lastColumn, int $lastLine): void
    {
        $first = self::ROW_HEADINGS + 1;
        $sheet->getColumnDimension('A')->setVisible(false)->setWidth(4);
        $sheet->getRowDimension(self::ROW_IDS)->setVisible(false);
        $sheet->getColumnDimension('B')->setWidth(34);
        $sheet->getColumnDimension('C')->setWidth(9);
        $sheet->getRowDimension(2)->setRowHeight(22);
        $sheet->getRowDimension(self::ROW_STORE)->setRowHeight(22);
        $sheet->getRowDimension(self::ROW_DATE)->setRowHeight(24);
        $sheet->getRowDimension(self::ROW_HEADINGS)->setRowHeight(28);
        $sheet->getStyle('B2')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('B3')->getFont()->setSize(9);

        $thin = ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '94A3B8']];
        $sheet->getStyle(self::range(2, self::ROW_STORE, $lastColumn, $lastLine))->applyFromArray(['borders' => ['allBorders' => $thin]]);
        $sheet->getStyle(self::range(2, $first, $lastColumn, $lastLine))->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(false);
        $sheet->getStyle(self::range(2, self::ROW_STORE, $lastColumn, self::ROW_HEADINGS))->applyFromArray(['font' => ['bold' => true], 'fill' => self::fill('E2E8F0'), 'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true]]);
        for ($index = 0; $index < $stores; ++$index) {
            $column = self::FIRST_STORE + $index * self::STORE_COLUMNS;
            $sheet->getColumnDimensionByColumn($column)->setWidth(10);
            $sheet->getColumnDimensionByColumn($column + 1)->setWidth(20);
            $sheet->getColumnDimensionByColumn($column + 2)->setWidth(12);
            $sheet->getStyle(self::range($column, self::ROW_STORE, $column + 2, self::ROW_STORE))->getFont()->setSize(12);
            $sheet->getStyle(self::range($column + 1, $first, $column + 1, $lastLine))->applyFromArray(['font' => ['size' => 8], 'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'indent' => 1, 'wrapText' => true]]);
            $sheet->getStyle(self::range($column, self::ROW_STORE, $column, $lastLine))->getBorders()->getLeft()->setBorderStyle(Border::BORDER_MEDIUM);
            $sheet->getStyle([$column + 2, self::ROW_DATE])->applyFromArray(['numberFormat' => ['formatCode' => 'dd/mm/yyyy'], 'fill' => self::fill('FEF9C3'), 'protection' => ['locked' => Protection::PROTECTION_UNPROTECTED]]);
        }
        $sheet->getStyle(self::range(2, $first, 3, $lastLine))->getAlignment()->setWrapText(true);
        for ($line = $first; $line <= $lastLine; ++$line) {
            if ($sheet->getCell([1, $line])->getValue() === null) {
                // Bandeau de famille: son nom deborde sur les cases vides voisines, sans trait entre elles.
                $sheet->getStyle(self::range(2, $line, $lastColumn, $line))->applyFromArray(['alignment' => ['wrapText' => false], 'borders' => ['vertical' => ['borderStyle' => Border::BORDER_NONE]]]);
                continue;
            }
            for ($index = 0; $index < $stores; ++$index) {
                $column = self::FIRST_STORE + $index * self::STORE_COLUMNS;
                $old = $sheet->getStyle([$column, $line]);
                if ($old->getNumberFormat()->getFormatCode() === 'General') {
                    $old->getNumberFormat()->setFormatCode('#,##0.00" €"');
                }
                $sheet->getStyle([$column + 2, $line])->applyFromArray(['numberFormat' => ['formatCode' => '#,##0.00" €"'], 'font' => ['bold' => true, 'size' => 12], 'fill' => self::fill('FEF9C3'), 'protection' => ['locked' => Protection::PROTECTION_UNPROTECTED]]);
            }
        }

        // Seules les cases a remplir se modifient; sans mot de passe: la protection evite seulement une modification
        // accidentelle.
        $sheet->getProtection()->setSheet(true)->setFormatColumns(false)->setFormatRows(false);
        $sheet->freezePane([self::FIRST_STORE, $first]);
        $sheet->setSelectedCell(Coordinate::stringFromColumnIndex(self::FIRST_STORE + 2) . $first);

        $setup = $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setRowsToRepeatAtTopByStartAndEnd(self::ROW_STORE, self::ROW_HEADINGS)
            ->setColumnsToRepeatAtLeftByStartAndEnd('A', 'C')
            ->setPrintArea(self::range(1, 2, $lastColumn, $lastLine));
        if ($stores <= self::STORES_PER_PAGE) {
            $setup->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0);
        } else {
            $setup->setScale(72)->setPageOrder(PageSetup::PAGEORDER_OVER_THEN_DOWN);
            for ($index = self::STORES_PER_PAGE; $index < $stores; $index += self::STORES_PER_PAGE) {
                $sheet->setBreak([self::FIRST_STORE + $index * self::STORE_COLUMNS, 1], Worksheet::BREAK_COLUMN);
            }
        }
        $sheet->getPageMargins()->setTop(0.35)->setBottom(0.45)->setLeft(0.3)->setRight(0.3)->setHeader(0.2)->setFooter(0.2);
        $sheet->getHeaderFooter()->setOddFooter('&LRelevé de prix&RPage &P / &N');
    }

    /** Toujours du texte: un nom qui commence par « = » ne devient pas une formule. */
    private static function text(Worksheet $sheet, int $column, int $line, string $text): void
    {
        $sheet->setCellValueExplicit([$column, $line], FrenchNumber::plain($text), DataType::TYPE_STRING);
    }

    private static function range(int $fromColumn, int $fromLine, int $toColumn, int $toLine): string
    {
        return Coordinate::stringFromColumnIndex($fromColumn) . $fromLine . ':' . Coordinate::stringFromColumnIndex($toColumn) . $toLine;
    }

    /** @return array<string, mixed> */
    private static function fill(string $color): array
    {
        return ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $color]];
    }
}
