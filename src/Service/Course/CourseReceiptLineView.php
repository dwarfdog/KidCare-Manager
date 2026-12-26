<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Model\CourseLineProposal;
use App\Service\BankEncryptionService;
use App\Service\Course\Recognition\CourseLabelLineRecognizer;
use App\Service\Course\Recognition\CourseLineRecognition;

/**
 * Ce que l'ecran de relecture et la page d'un ticket confirme montrent pour l'article de chaque ligne:
 *  - « article »: a quoi la ligne est rattachee et le suivi de prix qu'elle nourrit (App\Service\Course\CourseLineInsight);
 *  - « trust »: pourquoi l'article est preselectionne, et s'il est a verifier;
 *  - « candidates »: les meilleurs articles pour cette ligne, avec leur raison, listes en premier dans le choix;
 *  - « hints »: de quoi decrire un nouvel article (type, marque, precision, contenu), montre a cote des champs.
 *
 * Une ligne dont l'article est reconnu a coup sur (meme code-barres, meme libelle deja associe dans ce magasin, nom
 * identique) n'a pas besoin de candidats pour s'afficher: ils ne sont cherches qu'a l'ouverture de son choix
 * (CourseReceiptController::receiptLineCandidates). Sur un ticket habituel, c'est presque toutes les lignes.
 */
final class CourseReceiptLineView
{
    public function __construct(
        private readonly CourseProductMatcher $matcher,
        private readonly CourseLineRecognition $recognition,
        private readonly CourseLineInsight $insight,
        private readonly CourseArticles $articles,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $lines     par rang: label, kind, product (?CourseProduct), barcode, quantity, unit, unitPrice, lineTotal, discount, contentQuantity, contentUnit, unitCount, keptQuantity, keptUnit
     * @param bool                             $withTrust      dire pourquoi l'article est preselectionne (a la premiere relecture seulement)
     * @param bool                             $withCandidates chercher les candidats de chaque ligne (inutile sur un
     *     ticket qui ne peut pas etre corrige)
     *
     * @return array<int, array{article: ?array<string, mixed>, trust: ?array{level: string, reason: string}, candidates: list<array<string, mixed>>, hints: list<array<string, mixed>>}>
     */
    public function describe(User $user, ?CourseStore $store, ?string $chain, array $lines, bool $withTrust, bool $withCandidates = true): array
    {
        $wanted = [];
        $sure = [];
        $catalog = null;
        $proposals = [];
        // Les alias du magasin sont lus en une fois, quel que soit le nombre de lignes.
        $this->matcher->prime($user, $withCandidates ? $store : null);
        try {
            foreach ($withCandidates ? $lines : [] as $index => $line) {
                if (($line['kind'] ?? CourseReceiptLine::KIND_PRODUCT) !== CourseReceiptLine::KIND_PRODUCT || trim((string) ($line['label'] ?? '')) === '') {
                    continue;
                }
                $barcode = ($line['barcode'] ?? '') !== '' ? (string) $line['barcode'] : null;
                if (($line['product'] ?? null) instanceof CourseProduct) {
                    // Avec les libelles deja vus: un libelle que plusieurs articles se partagent n'est sur pour aucun.
                    // Le catalogue n'est construit qu'une fois: les candidats des autres lignes le reprennent.
                    $catalog ??= $this->matcher->buildCatalog($user);
                    $found = $this->matcher->sure($user, (string) $line['label'], $catalog, $store, $barcode, $chain);
                    if ($found !== null && $found->article === $line['product']) {
                        $sure[$index] = $found;
                        continue;
                    }
                }
                $wanted[$index] = [
                    'label' => (string) $line['label'],
                    'barcode' => $barcode,
                    'quantity' => self::number($line['quantity'] ?? null),
                    'unit' => isset($line['unit']) ? (string) $line['unit'] : null,
                    'unitPrice' => self::price($line),
                ];
            }
            $proposals = $wanted !== [] ? $this->recognition->proposals($user, $store, $chain, $wanted) : [];
        } finally {
            $this->matcher->forget();
        }

        $view = [];
        foreach ($lines as $index => $line) {
            $product = $line['product'] ?? null;
            $product = $product instanceof CourseProduct ? $product : null;
            $candidates = [];
            $hints = [];
            $trust = isset($sure[$index]) ? ['level' => 'sure', 'reason' => $sure[$index]->reason] : null;
            foreach ($proposals[$index] ?? [] as $proposal) {
                if ($proposal->article !== null) {
                    if ($proposal->article->isArchived()) {
                        continue;
                    }
                    $candidates[] = [
                        'id' => $proposal->article->getPublicId(),
                        'type' => $this->articles->typeName($proposal->article),
                        'name' => $this->articles->label($proposal->article),
                        'reason' => $proposal->reason,
                        'trust' => $proposal->trust,
                        'strength' => $proposal->strength,
                    ];
                    if ($proposal->article === $product && $trust === null) {
                        $trust = ['level' => $proposal->trust === CourseLineProposal::TRUST_SURE ? 'sure' : 'check', 'reason' => $proposal->reason];
                    }
                    continue;
                }
                $hints[] = array_filter([
                    'source' => $proposal->source,
                    'reason' => $proposal->reason,
                    'type' => $proposal->type !== null ? ['id' => $proposal->type->getPublicId(), 'name' => (string) $this->encryption->decrypt($proposal->type->getEncryptedName())] : null,
                    'typeName' => $proposal->typeName,
                    'family' => $proposal->family !== null ? ['id' => $proposal->family->getPublicId(), 'name' => $proposal->family->getName()] : null,
                    'brand' => $proposal->brand,
                    'precision' => $proposal->precision,
                    'content' => $proposal->content !== null ? $proposal->content + ['text' => CourseLabelLineRecognizer::contentText($proposal->content, $proposal->type?->getCompareLabel())] : null,
                ], static fn (mixed $value): bool => $value !== null && $value !== '');
            }
            if ($product !== null && $trust === null) {
                $trust = ['level' => 'check', 'reason' => 'ce libellé n\'a encore jamais été associé à cet article dans ce magasin'];
            }
            $view[$index] = [
                'article' => $product !== null
                    ? ['id' => $product->getPublicId(), 'archived' => $product->isArchived()] + $this->insight->describe($user, $product, (string) ($line['label'] ?? ''), (string) ($line['unit'] ?? CourseProduct::UNIT_PIECE), self::price($line), self::number($line['contentQuantity'] ?? null), isset($line['contentUnit']) ? (string) $line['contentUnit'] : null, self::number($line['unitCount'] ?? null), self::number($line['keptQuantity'] ?? null), isset($line['keptUnit']) ? (string) $line['keptUnit'] : null)
                    : null,
                'trust' => $withTrust && $product !== null ? $trust : null,
                'candidates' => $candidates,
                'hints' => $hints,
            ];
        }

        return $view;
    }

    /**
     * Un article propose a cote d'une ligne, avec sa raison, hors des moyens de reconnaissance habituels.
     *
     * @return array{id: string, type: ?string, name: string, reason: string, trust: string, strength: float}
     */
    public function candidate(CourseProduct $article, string $reason): array
    {
        return ['id' => $article->getPublicId(), 'type' => $this->articles->typeName($article), 'name' => $this->articles->label($article), 'reason' => $reason, 'trust' => CourseLineProposal::TRUST_CHECK, 'strength' => 1.0];
    }

    /**
     * Les candidats et les propositions d'une ligne tels que le choix de l'article les lit
     * (course_article_picker_controller.js): « c » les articles candidats, « h » de quoi decrire un nouvel article.
     *
     * @param array{candidates: list<array<string, mixed>>, hints: list<array<string, mixed>>} $view
     *
     * @return array{c: list<array<string, mixed>>, h: list<array<string, mixed>>}
     */
    public static function pickerData(array $view): array
    {
        return [
            'c' => array_map(static fn (array $candidate): array => ['id' => $candidate['id'], 'type' => $candidate['type'], 'name' => $candidate['name'], 'reason' => $candidate['reason'], 'trust' => $candidate['trust']], $view['candidates']),
            'h' => $view['hints'],
        ];
    }

    /** Ce qui empeche d'envoyer la ligne telle quelle: elle reste ouverte tant que ce n'est pas saisi. */
    public const BLOCKING = ['label', 'family', 'amount'];

    /**
     * Les raisons d'une ligne « à traiter », dans l'ordre ou l'ecran les dit.
     *
     * L'ecran les reevalue a chaque correction (course_receipt_review_controller.js): une ligne sans raison quitte le
     * compte d'elle-meme.
     *  - levees seulement par la saisie: label, family, amount, field (un champ que le navigateur refuserait);
     *  - levees par la saisie (un article du catalogue choisi, une autre nature, un prix corrige) ou par « Ligne
     *    vérifiée »: article, trust, pack, barcode, price;
     *  - levee seulement par « Ligne vérifiée »: reading.
     */
    public const REASONS = [
        'label' => 'libellé à saisir',
        'article' => 'pas d\'article du catalogue',
        'trust' => 'article à vérifier',
        'pack' => 'le prix correspond plutôt à un autre article',
        'barcode' => 'code-barres déjà sur un autre article',
        'reading' => 'lecture incertaine',
        'price' => 'prix inhabituel',
        'family' => 'famille à choisir',
        'amount' => 'montant à saisir',
        'field' => 'saisie à corriger',
    ];

    /**
     * Pourquoi une ligne de la relecture est « à traiter » (elle reste ouverte; les autres sont repliees sur une
     * rangee): pas d'article du catalogue, article ou lecture a verifier, prix qui interroge, saisie manquante.
     *
     * Une ligne sans aucune de ces raisons est reconnue.
     *
     * @param array<string, mixed> $row une ligne telle que la relecture l'affiche (CourseReceiptController::receiptReview)
     *
     * @return array<string, string> raison => ce que l'ecran en dit
     */
    public static function toHandle(array $row): array
    {
        $kind = (string) ($row['kind'] ?? CourseReceiptLine::KIND_PRODUCT);
        $product = ($row['product'] ?? null) instanceof CourseProduct && (!$row['product']->isArchived() || ($row['articleKept'] ?? false)) ? $row['product'] : null;
        $amount = self::number($row['lineTotal'] ?? null);
        $found = [
            'label' => trim((string) ($row['rawLabel'] ?? '')) === '',
            'article' => $kind === CourseReceiptLine::KIND_PRODUCT && $product === null,
            'trust' => $product !== null && (($row['trust'] ?? null)['level'] ?? '') === 'check',
            'pack' => $product !== null && (($row['article'] ?? null)['pack'] ?? null) !== null,
            // Le code-barres de la ligne est deja sur un autre article: son rattachement se decide a la relecture.
            'barcode' => $kind === CourseReceiptLine::KIND_PRODUCT && ($row['barcodeHolder'] ?? null) !== null && ($row['barcodeAsk'] ?? false) && ($row['barcodeChoice'] ?? '') === '',
            'reading' => in_array($row['confidence'] ?? null, CourseReceiptLine::UNCERTAIN, true),
            'price' => ($row['priceAlert'] ?? null) !== null,
            'family' => $kind !== CourseReceiptLine::KIND_ADJUSTMENT && ($row['category'] ?? null) === null,
            'amount' => $amount === null || ($kind === CourseReceiptLine::KIND_PRODUCT && $amount <= 0),
        ];
        $reasons = array_intersect_key(self::REASONS, array_filter($found));

        return $reasons;
    }

    /**
     * Ce que la ligne a coute: son montant, remise deduite pour un article; null tant que le montant n'est pas saisi.
     *
     * @param array<string, mixed> $row
     */
    public static function paid(array $row): ?float
    {
        $amount = self::number($row['lineTotal'] ?? null);
        if ($amount === null) {
            return null;
        }
        $discount = ($row['kind'] ?? CourseReceiptLine::KIND_PRODUCT) === CourseReceiptLine::KIND_PRODUCT ? (self::number($row['discount'] ?? null) ?? 0.0) : 0.0;

        return round($amount - $discount, 2);
    }

    /**
     * Prix normal a l'unite d'une ligne, tel que le releve des prix le retiendrait; null sans prix.
     *
     * @param array<string, mixed> $line
     */
    public static function price(array $line): ?float
    {
        $unitPrice = self::number($line['unitPrice'] ?? null);
        $price = CoursePriceObservationWriter::ticketPrice(self::number($line['quantity'] ?? null) ?? 1.0, $unitPrice !== null && $unitPrice > 0 ? $unitPrice : null, self::number($line['lineTotal'] ?? null) ?? 0.0, self::number($line['discount'] ?? null) ?? 0.0);

        return $price !== null ? (float) $price['unitPrice'] : null;
    }

    private static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        return is_string($value) && trim($value) !== '' ? CourseNumbers::tryParse($value) : null;
    }
}
