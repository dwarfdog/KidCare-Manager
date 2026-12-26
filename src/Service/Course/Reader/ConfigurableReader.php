<?php

namespace App\Service\Course\Reader;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;

/**
 * Lecteur d'une forme de ticket decrite dans les reglages du compte (App\Entity\CourseReceiptFormat).
 *
 * La description dit:
 *  - a quel texte reconnaitre le ticket, ou commencent et ou finissent les articles;
 *  - les colonnes d'une ligne d'article, avant et apres le libelle: code-barres, prix a l'unite,
 *    quantite, montant, valeur a ignorer (obligatoire ou seulement si elle est presente);
 *  - ou se trouve le libelle: sur la ligne des montants, sur les lignes au-dessus, ou sur les lignes
 *    en dessous; et s'il peut s'etaler sur plusieurs lignes avant les montants;
 *  - si une ligne de detail "quantite x prix" precede ou suit l'article.
 * Une ligne "libelle -montant" est toujours lue comme la remise de l'article du dessus.
 */
final class ConfigurableReader extends AbstractReceiptReader
{
    public const COLUMN_BARCODE = 'barcode';
    public const COLUMN_UNIT = 'unit';
    public const COLUMN_QUANTITY = 'qty';
    public const COLUMN_TOTAL = 'total';
    public const COLUMN_SKIP = 'skip';
    public const COLUMN_SKIP_OPTIONAL = 'skip?';

    public const COLUMNS = [
        self::COLUMN_BARCODE => 'Code-barres',
        self::COLUMN_UNIT => "Prix à l'unité",
        self::COLUMN_QUANTITY => 'Quantité',
        self::COLUMN_TOTAL => 'Montant de la ligne',
        self::COLUMN_SKIP => 'Valeur à ignorer',
        self::COLUMN_SKIP_OPTIONAL => 'Valeur à ignorer, si elle est présente',
    ];

    /** Ligne d'un moyen de paiement, apres les articles. */
    private const PAYMENT = '/^[^\p{L}]{0,3}(?<label>CB|Carte bancaire|Carte bleue|Carte|Esp[eè]ces|Ch[eè]que|Titres?[ -]restaurant|Bon d\'achat|Bon de r[ée]duction|Avoir|Visa|Mastercard|EC[- ]?Karte|Kartenzahlung|Girocard|Bar|Gutschein)\b[^\d-]*-?\s?(?<amount>' . self::M . ')\s*(?:€|EUR|E)?\s*$/iu';

    public const LABEL_SAME = 'same';
    public const LABEL_BEFORE = 'before';
    public const LABEL_AFTER = 'after';

    public const LABELS = [
        self::LABEL_SAME => 'Sur la ligne des montants',
        self::LABEL_BEFORE => 'Sur la ou les lignes au-dessus des montants',
        self::LABEL_AFTER => 'Sur la ou les lignes en dessous des montants',
    ];

    public const DETAIL_NONE = 'none';
    public const DETAIL_BEFORE = 'before';
    public const DETAIL_AFTER = 'after';

    public const DETAILS = [
        self::DETAIL_NONE => 'Aucune',
        self::DETAIL_BEFORE => "Au-dessus de l'article",
        self::DETAIL_AFTER => "En dessous de l'article",
    ];

    public const DEFAULTS = [
        'start' => '',
        'end' => 'TOTAL',
        'totalWord' => 'TOTAL',
        'label' => self::LABEL_SAME,
        'wrap' => false,
        'before' => [],
        'after' => [self::COLUMN_TOTAL, self::COLUMN_SKIP_OPTIONAL],
        'detail' => self::DETAIL_NONE,
    ];

    /** @var array{start:string, end:string, totalWord:string, label:string, wrap:bool, before:list<string>, after:list<string>, detail:string} */
    private readonly array $config;

    /** @var list<int> numeros (a partir de 1) des lignes de la zone des articles restees sans emploi */
    private array $unread = [];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly string $identifier,
        private readonly string $formatName,
        private readonly string $detectText,
        private readonly string $country,
        array $config,
    ) {
        $this->config = self::normalize($config);
    }

    /**
     * Ramene une description saisie a sa forme sure: valeurs connues seulement.
     *
     * @param array<string, mixed> $config
     * @return array{start:string, end:string, totalWord:string, label:string, wrap:bool, before:list<string>, after:list<string>, detail:string}
     */
    public static function normalize(array $config): array
    {
        // Une meme valeur (montant, quantite...) ne se lit qu'une fois par ligne: un doublon est ignore.
        $seen = [];
        $columns = static function (mixed $value) use (&$seen): array {
            $list = [];
            foreach (is_array($value) ? $value : [] as $column) {
                if (!is_string($column) || !isset(self::COLUMNS[$column])) {
                    continue;
                }
                $named = !in_array($column, [self::COLUMN_SKIP, self::COLUMN_SKIP_OPTIONAL], true);
                if ($named && isset($seen[$column])) {
                    $column = self::COLUMN_SKIP;
                } elseif ($named) {
                    $seen[$column] = true;
                }
                $list[] = $column;
            }

            return array_slice($list, 0, 8);
        };
        $text = static fn (mixed $value, string $default): string => is_string($value) ? mb_substr(trim($value), 0, 80) : $default;
        $label = is_string($config['label'] ?? null) && isset(self::LABELS[$config['label']]) ? $config['label'] : self::LABEL_SAME;
        $detail = is_string($config['detail'] ?? null) && isset(self::DETAILS[$config['detail']]) ? $config['detail'] : self::DETAIL_NONE;

        return [
            'start' => $text($config['start'] ?? null, ''),
            'end' => $text($config['end'] ?? null, self::DEFAULTS['end']),
            'totalWord' => $text($config['totalWord'] ?? null, self::DEFAULTS['totalWord']),
            'label' => $label,
            'wrap' => (bool) ($config['wrap'] ?? false),
            'before' => $columns($config['before'] ?? []),
            'after' => $columns($config['after'] ?? self::DEFAULTS['after']),
            'detail' => $detail,
        ];
    }

    public function name(): string
    {
        return 'custom:' . $this->identifier;
    }

    /** @return list<int> */
    public function unreadLines(): array
    {
        return $this->unread;
    }

    public function supports(array $lines, string $text): bool
    {
        return $this->detectText !== '' && str_contains($this->fold($text), $this->fold($this->detectText));
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $this->unread = [];
        $count = count($lines);
        $start = 0;
        if ($this->config['start'] !== '') {
            $start = ($this->indexOfText($lines, $this->config['start'], 0) ?? -1) + 1;
        }
        $end = $this->config['end'] !== '' ? ($this->indexOfText($lines, $this->config['end'], $start) ?? $count) : $count;

        $columns = [...$this->config['before'], ...$this->config['after']];
        $hasTotal = in_array(self::COLUMN_TOTAL, $columns, true);
        $pattern = $this->pattern($this->config['label'] === self::LABEL_SAME);

        $items = [];
        /** @var list<string> $texts lignes de texte en attente (libelle au-dessus, ou libelle qui s'etale) */
        $texts = [];
        /** @var list<int> $textNumbers */
        $textNumbers = [];
        $pendingDetail = null;
        $openLabel = null;

        for ($index = $start; $index < $end && $hasTotal; ++$index) {
            $line = $lines[$index];

            if (preg_match('/^(?<label>.+?)\s+-\s?(?<amount>' . self::M . ')\s*(?:\S{0,3}|(?:€|EUR|E)?' . self::VAT_CODE . ')$/u', $line, $m) === 1 && $items !== []) {
                $this->discount($items, $this->money($m['amount']), $this->label($m['label']));
                $openLabel = null;
                continue;
            }
            if ($this->config['detail'] !== self::DETAIL_NONE && ($detail = $this->detail($line)) !== null) {
                if ($this->config['detail'] === self::DETAIL_BEFORE) {
                    $pendingDetail = $detail;
                } elseif ($items !== []) {
                    $items[array_key_last($items)] = $this->withDetail($items[array_key_last($items)], $detail);
                }
                continue;
            }

            $sameLine = $this->config['label'] === self::LABEL_SAME;
            $candidate = $this->config['wrap'] && $sameLine && $texts !== [] ? implode(' ', $texts) . ' ' . $line : $line;
            if (@preg_match($pattern, $sameLine ? $candidate : ' ' . $candidate, $m) === 1) {
                $label = match ($this->config['label']) {
                    self::LABEL_SAME => $this->label($m['label'] ?? ''),
                    self::LABEL_BEFORE => $this->label(implode(' ', $texts)),
                    default => '',
                };
                if ($this->config['label'] === self::LABEL_SAME && !$this->config['wrap']) {
                    $this->unread = [...$this->unread, ...$textNumbers];
                }
                $texts = [];
                $textNumbers = [];
                $item = $this->item($label, $m);
                if ($item !== null) {
                    if ($pendingDetail !== null) {
                        $item = $this->withDetail($item, $pendingDetail);
                    }
                    $items[] = $item;
                    $openLabel = $this->config['label'] === self::LABEL_AFTER ? array_key_last($items) : null;
                }
                $pendingDetail = null;
                continue;
            }

            if (preg_match('/\p{L}{2}/u', $line) !== 1) {
                // Ligne sans mot (numero d'article, trait de separation): ni libelle ni article.
                continue;
            }
            if ($openLabel !== null) {
                $item = $items[$openLabel];
                $items[$openLabel] = new CourseParsedLine($this->label(trim($item->rawLabel . ' ' . $line)), $item->quantity, $item->unit, $item->unitPrice, $item->lineTotal, $item->confidence, $item->discount, $item->kind, $item->barcode);
                continue;
            }
            $texts[] = $line;
            $textNumbers[] = $index + 1;
            if (count($texts) > 4) {
                // Trop de lignes sans montant: ce n'etait pas un libelle.
                $this->unread[] = array_shift($textNumbers);
                array_shift($texts);
            }
        }
        if ($this->config['label'] !== self::LABEL_AFTER) {
            $this->unread = [...$this->unread, ...$textNumbers];
        }

        // Un article sans libelle (libelle en dessous jamais trouve) garde un nom lisible.
        foreach ($items as $index => $item) {
            if ($item->rawLabel === '') {
                $items[$index] = new CourseParsedLine('Article ' . ($index + 1), $item->quantity, $item->unit, $item->unitPrice, $item->lineTotal, CourseReceiptLine::CONFIDENCE_LOW, $item->discount, $item->kind, $item->barcode);
            }
        }

        $total = null;
        $totalLine = null;
        if ($this->config['totalWord'] !== '') {
            $word = $this->fold($this->config['totalWord']);
            // Un sous-total n'est pas le total: les remises imprimees apres lui sont deja deduites du vrai
            // total. Il ne sert que si aucune autre ligne ne porte le mot (ou si c'est le mot choisi).
            $subtotal = '/sous[\s-]?total|s\s?\/\s?total|zwischensumme/u';
            $wantsSubtotal = preg_match($subtotal, $word) === 1;
            $fallback = null;
            foreach ($lines as $number => $line) {
                $folded = $this->fold($line);
                if (!str_contains($folded, $word) || preg_match('/(' . self::THOUSANDS . '|' . self::M . ')\s*(?:€|EUR|E)?\s*$/iu', $line, $m) !== 1) {
                    continue;
                }
                if (!$wantsSubtotal && preg_match($subtotal, $folded) === 1) {
                    $fallback ??= $this->money($m[1]);
                    continue;
                }
                $total = $this->money($m[1]);
                $totalLine = $number;
                break;
            }
            $total ??= $fallback;
        }
        // Remises imprimees entre la fin des articles (un sous-total, souvent) et le total: elles font
        // partie de la somme payee, et sont gardees comme lignes d'ajustement.
        for ($index = $end + 1; $totalLine !== null && $index < $totalLine; ++$index) {
            if (preg_match('/^(?<label>\p{L}.*?)\s+-\s?(?<amount>' . self::M . ')\s*(?:\S{0,3}|(?:€|EUR|E)?' . self::VAT_CODE . ')$/u', $lines[$index], $m) === 1 && preg_match(self::PAYMENT, $lines[$index]) !== 1) {
                $items[] = $this->adjustment($this->label($m['label']), -$this->money($m['amount']));
            }
        }

        $payments = [];
        $change = 0.0;
        for ($index = $end; $index < $count; ++$index) {
            $line = $lines[$index];
            if (preg_match('/^(?:Rendu|Monnaie|R[uü]ckgeld)\b[^\d]*?(' . self::M . ')/iu', $line, $m) === 1) {
                $change += $this->money($m[1]);
            } elseif (preg_match(self::PAYMENT, $line, $m) === 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
            }
        }

        $city = $this->cityFromPostalLine($lines, 8);

        return new CourseParsedReceipt(
            $city !== null ? $this->formatName . ' ' . $city : $this->formatName,
            $this->writtenDate($lines) ?? $this->date($lines),
            $total,
            $items,
            $this->withChange($payments, $change),
            $this->formatName,
            $this->country,
            $this->name(),
        );
    }

    /**
     * Expression qui lit une ligne d'article d'apres les colonnes decrites.
     *
     * Sans libelle sur la ligne (libelle au-dessus ou en dessous), la ligne est lue precedee d'un espace: chaque valeur
     * est alors attendue apres un espace, la premiere comprise. Un code de TVA en fin de ligne est admis sans etre decrit.
     */
    private function pattern(bool $withLabel): string
    {
        $token = static fn (string $column): string => match ($column) {
            self::COLUMN_BARCODE => '(?<barcode>\d{8,14})',
            self::COLUMN_UNIT => '(?<unit>' . self::M . ')(?:\s?(?:€|EUR))?',
            self::COLUMN_QUANTITY => '(?<qty>\d{1,3}(?:[.,]\d{1,3})?)(?:\s?(?:[xX*]|kg|KG|Kg))?',
            self::COLUMN_TOTAL => '(?<total>' . self::M . ')(?:\s?(?:€|EUR|E))?',
            default => '\S+',
        };
        $trailing = static function (array $columns) use ($token): string {
            $pattern = '';
            foreach ($columns as $column) {
                $pattern .= $column === self::COLUMN_SKIP_OPTIONAL ? '(?:\s*\S{1,6})?' : '\s+' . $token($column);
            }

            return $pattern;
        };

        if (!$withLabel) {
            return '/^' . $trailing([...$this->config['before'], ...$this->config['after']]) . self::VAT_CODE . '\s*$/u';
        }
        $before = '';
        foreach ($this->config['before'] as $column) {
            $before .= $column === self::COLUMN_SKIP_OPTIONAL ? '(?:\S+\s+)?' : $token($column) . '\s+';
        }

        return '/^\s*' . $before . '(?<label>.+?)' . $trailing($this->config['after']) . self::VAT_CODE . '\s*$/u';
    }

    /**
     * @param array<int|string, string> $m
     */
    private function item(string $label, array $m): ?CourseParsedLine
    {
        if (($m['total'] ?? '') === '') {
            return null;
        }
        $total = $this->money($m['total']);
        if ($total < 0.005) {
            return null;
        }
        $quantity = 1.0;
        $unit = CourseProduct::UNIT_PIECE;
        $unsure = false;
        if (($m['qty'] ?? '') !== '') {
            $quantity = $this->money($m['qty']);
            if ($quantity <= 0) {
                $quantity = 1.0;
                $unsure = true;
            } elseif (preg_match('/[.,]/', $m['qty']) === 1) {
                $unit = CourseProduct::UNIT_KG;
            }
        }
        $unitPrice = ($m['unit'] ?? '') !== '' ? $this->money($m['unit']) : round($total / $quantity, 4);
        // Un prix a l'unite calcule d'apres la quantite est a verifier; a l'unite, c'est le montant lui-meme.
        $unsure = $unsure || (($m['unit'] ?? '') === '' && abs($quantity - 1.0) >= 0.0005);
        $barcode = ($m['barcode'] ?? '') !== '' ? $m['barcode'] : null;

        return $this->product($label, $quantity, $unit, $unitPrice, $total, $unsure ? CourseReceiptLine::CONFIDENCE_MEDIUM : null, 0.0, $barcode);
    }

    /**
     * Ligne de detail "2 x 1,25", "0,596 kg x 12,95 €/kg", "2 a 32,99".
     *
     * @return array{quantity:float, unit:string, price:float}|null
     */
    private function detail(string $line): ?array
    {
        if (preg_match('/^[^\p{L}\d]{0,3}(?<qty>\d{1,3}(?:[.,]\d{1,3})?)\s*(?<unit>kg|g|l|ml|qte|pce|st)?\s*[xX*àa@]\s*(?<price>\d{1,4}\s?[.,]\s?\d{1,4})\s*(?:€|EUR)?(?:\s*\/\s*\p{L}+)?\s*(?:=?\s*' . self::M . ')?\s*(?:€|EUR)?$/iu', $line, $m) !== 1) {
            return null;
        }
        $unit = match (strtolower($m['unit'] ?? '')) {
            'kg' => CourseProduct::UNIT_KG,
            'g' => CourseProduct::UNIT_G,
            'l' => CourseProduct::UNIT_L,
            'ml' => CourseProduct::UNIT_ML,
            default => CourseProduct::UNIT_PIECE,
        };

        return ['quantity' => $this->money($m['qty']), 'unit' => $unit, 'price' => $this->money($m['price'])];
    }

    /**
     * @param array{quantity:float, unit:string, price:float} $detail
     */
    private function withDetail(CourseParsedLine $item, array $detail): CourseParsedLine
    {
        if ($detail['quantity'] <= 0) {
            return $item;
        }

        return $this->product($item->rawLabel, $detail['quantity'], $detail['unit'], $detail['price'], $item->lineTotal, null, $item->discount, $item->barcode);
    }

    /**
     * @param string[] $lines
     */
    private function indexOfText(array $lines, string $needle, int $from): ?int
    {
        $needle = $this->fold($needle);
        for ($index = $from, $count = count($lines); $index < $count; ++$index) {
            if (str_contains($this->fold($lines[$index]), $needle)) {
                return $index;
            }
        }

        return null;
    }
}
