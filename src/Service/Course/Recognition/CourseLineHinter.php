<?php

namespace App\Service\Course\Recognition;

use App\Service\Course\CourseDates;
use App\Entity\CourseAiUsage;
use App\Entity\CourseLineHint;
use App\Entity\CourseReceipt;
use App\Entity\CourseSettings;
use App\Entity\CourseStore;
use App\Entity\CourseStoreAlias;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseLineHintRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiBudget;
use App\Service\Course\Ai\CourseAiBudgetException;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseAiPricing;
use App\Service\Course\Ai\CourseWithheldLines;
use App\Service\Course\Ai\CourseProductAiClientInterface;
use App\Service\Course\Ai\CourseReceiptRedactor;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseChains;
use App\Service\Course\CoursePriceObservationWriter;
use App\Service\Course\CourseProductMatcher;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseTextKey;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Demande a Claude ce que sont les lignes d'un ticket qu'aucun article du catalogue ne reconnait (un ticket allemand
 * dont les lignes restent sous leur libelle): type de produit, marque, precision, contenu, famille. une demande par
 * ticket, sans recherche sur le web, pour les seules lignes sans rapprochement sur ou « à vérifier » et sans indice
 * deja garde.
 *
 * La reponse est gardee par enseigne et libelle (App\Entity\CourseLineHint): le meme libelle n'est jamais redemande
 * d'office, y compris celui que Claude n'a pas su identifier (celui-la peut etre redemande a la main, un libelle a la
 * fois: askAgain()).
 *
 * Un indice n'est qu'une proposition: il est montre a la relecture a cote des champs du nouvel article
 * (App\Service\Course\Recognition\CourseHintLineRecognizer) et n'est applique que s'il est repris a la main. Rien n'est
 * applique a la confirmation sans relecture.
 *
 * Tickets concernes: ceux qui attendent leur relecture. Un ticket confirme (non archive) dont des lignes sont restees
 * sans article n'est demande que si l'appelant le dit ($confirmed): le bouton de la page qui corrige ce ticket et
 * l'option --confirmed de la commande. La demande automatique (automatic()) ne le fait jamais. Demander ne change ni
 * les lignes, ni les montants du ticket, ni la Banque: seuls des indices sont gardes.
 *
 * Budget: le cout maximal de la demande est reserve sur le budget Claude du compte (CourseAiBudget); sans
 * budget, rien ne part. Les erreurs sont gardees (errors()), jamais levees.
 * Ce qui part chez Anthropic: le libelle et le prix a l'unite de chaque ligne, l'enseigne et le pays du ticket,
 * la liste des types de produit en service avec leur famille, et la liste des familles. Rien d'autre. Un libelle que le
 * masquage des lignes personnelles (CourseReceiptRedactor) retire ou cache en partie n'est pas envoye (heldBack()), ni
 * aucune ligne d'un document juge, en tout ou en partie, ne pas etre un ticket (CourseWithheldLines).
 */
final class CourseLineHinter
{
    public const SOURCE = 'claude';
    public const REASON = 'proposé par Claude d\'après le libellé';
    /** Lignes envoyees dans la demande d'un ticket, au plus. */
    private const MAX_LINES = 80;

    private const SYSTEM = <<<'TEXT'
        You help a French family's self-hosted grocery budgeting application to file the lines of ONE shop receipt, from France or Germany, that match no article of its catalogue yet. Each line carries the short, abbreviated label a till printed ("KLC.Mandeln gemahl", "ST YORRE EAU GAZEU..", "Bio Dinkel Vollkornbrot", "AUC LAIT 1/2E BK 8X1L") and its unit price. Say what each product is, so that the family can create the article in one click. Your answer is only shown as a suggestion beside empty fields: nothing is saved unless the family takes it over.

        The catalogue has four levels: family > sub-category > product type > article. A PRODUCT TYPE is the broad, everyday kind of product: the word a shopper writes on a shopping list. Examples: "Œufs", "Mimolette", "Emmental", "Yaourts nature", "Yaourts aux fruits", "Crème fraîche", "Lait", "Beurre", "Eau gazeuse", "Pâtes", "Jambon blanc", "Lessive", "Piles", "Chaussettes". An ARTICLE is one precise product: a brand, a variant, a pack size, as bought in a shop.

        Return one entry per line of the request, with the id of the line.

        type: the product type the line belongs to.
        - The request lists the product types in service, by family. When one fits, use that exact name, letter for letter: that is how the application groups articles. Only when none fits, write a new type name that follows the rules below.
        - Broad on purpose. One type for a cheese whatever its form or age ("Emmental" for râpé, en bloc, en tranches). One type "Œufs" whatever the farming method or the box size. One type "Crème fraîche" for épaisse, liquide, allégée. One type "Lait" for entier, demi-écrémé, écrémé. Brand, size, pack count, flavour, form, age, fat level and organic never make a new type: they go into "precision".
        - But a type is a kind of product, not an aisle: never as wide as "Fromages", "Boissons" or "Biscuits". Split when a shopper would not swap one for the other and their prices do not compare: "Yaourts nature" / "Yaourts aux fruits" / "Crèmes dessert"; "Beurre" / "Margarine"; "Jambon blanc" / "Jambon cru"; "Eau plate" / "Eau gazeuse".
        - In French, even for German labels ("Kinder-Hose" belongs to "Pantalons enfant", "Vollkornbrot" to "Pain complet"). Sentence case, correct accents. Plural when that is how it is said ("Œufs", "Pâtes"), singular otherwise ("Mimolette", "Lait").
        - No brand and no shop-brand name, unless the product has no generic name at all. No size, weight, volume or count.
        - When the label is too cryptic to tell what the product is, or when the line is not a product (deposit, bag, discount, loyalty line), return null, and null for every other value: a wrong guess is worse than none.

        family: exactly one of the listed families. For a type in service, the family it is listed under. null when type is null.

        precision: what tells this article apart from the other articles of its type, in a few French words, lower case: variety, flavour, form, age, fat level, organic, who it is for ("extra-vieille, en bloc", "râpé", "demi-écrémé", "fraise", "plein air, calibre M", "bio", "épeautre"). Translate German. Never the brand, never the size or the count, and never what the type name already says. null when nothing distinguishes it or when you cannot tell.

        brand: the commercial brand, store brands included, when the label or what you reliably know of the chain's own brands makes it certain ("KLC" is K-Classic at Kaufland, "Milbona" is Lidl's dairy brand). null when unknown or unbranded.

        The content of ONE sold pack, needed to convert its price:
        - content_quantity and content_unit (g, kg, ml or l): the TOTAL net content of everything the price pays for, never the content of one unit inside a pack. A label "6X1,5L" is 9 l with unit_count 6; "6X50CL" is 3 l with unit_count 6; "4x125g" is 500 g with unit_count 4.
        - unit_count: the number of units in the pack: 6 for a pack of 6 bottles, 12 for a box of 12 eggs, 1 for a thing sold alone. null when you cannot tell.
        - Rely on what the label states and on what you reliably know of this exact product and brand, and use the price as a plausibility check. A line with "sold_by": "kg" or "l" is weighed at the till and needs no content. null values when you have no real basis.

        confidence, for the whole entry: "high" when the label makes the product plain; "medium" when it is the likely reading but another exists; "low" when you have no real basis: then return null values.
        TEXT;

    /** @var list<string> */
    private array $errors = [];

    public function __construct(
        private readonly CourseProductAiClientInterface $client,
        private readonly CourseAiBudget $budget,
        private readonly CourseSettingsRepository $settings,
        private readonly CourseLineHintRepository $hints,
        private readonly CourseProductMatcher $matcher,
        private readonly CourseCatalog $catalog,
        private readonly CourseCategoryRepository $categories,
        private readonly BankEncryptionService $encryption,
        private readonly Connection $connection,
        private readonly CourseTextKey $textKey,
        private readonly CourseReceiptRedactor $redactor,
        private readonly CourseWithheldLines $withheld,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    /** @return list<string> ce qui a empeche la derniere demande, en clair */
    public function errors(): array
    {
        return $this->errors;
    }

    /** Lignes du ticket qui ne partent pas parce qu'elles portent quelque chose de personnel. */
    public function heldBack(CourseReceipt $receipt): int
    {
        return count($this->lines($receipt, true)) - count($this->lines($receipt));
    }

    /** Vrai quand la lecture a juge que ce document, ou une partie, n'est pas un ticket: aucune de ses lignes ne part. */
    public function isWithheld(CourseReceipt $receipt): bool
    {
        return $this->withheld->isWithheld($receipt);
    }

    /**
     * Lignes du texte lu que le masquage retire ou cache en partie, reduites a leurs lettres et chiffres.
     *
     * @return list<string>
     */
    private function hiddenLines(CourseReceipt $receipt): array
    {
        $text = $receipt->getEncryptedOcrRawText() !== null ? (string) $this->encryption->decrypt($receipt->getEncryptedOcrRawText()) : '';

        return $text !== '' ? array_map(CourseChains::fold(...), $this->redactor->hiddenLines($text)) : [];
    }

    /**
     * Vrai quand un libelle ne doit pas partir: il porte quelque chose de personnel, ou il est le debut d'une ligne que
     * le masquage du ticket entier a touchee (un nom seul, sous « Client : »).
     *
     * @param list<string> $hiddenLines
     */
    private function hides(string $label, ?float $amount, array $hiddenLines): bool
    {
        $key = CourseChains::fold($label);
        foreach ($key !== '' ? $hiddenLines : [] as $line) {
            if (str_starts_with($line, $key)) {
                return true;
            }
        }

        return $this->redactor->hidesLabel($label, $amount);
    }

    /**
     * Cle de l'enseigne sous laquelle les indices d'un ticket sont gardes: celle du magasin quand il est connu, sinon
     * celle de l'enseigne lue sur le ticket.
     *
     * La meme regle que les rapprochements (CourseProductMatcher).
     */
    public function chainKey(?CourseStore $store, ?string $chainGuess): string
    {
        return $store !== null
            ? CourseChains::key(CourseChains::of($store, (string) $this->encryption->decrypt($store->getEncryptedName())))
            : CourseChains::key($chainGuess);
    }

    /** Un ticket archive n'est jamais demande; un ticket confirme seulement quand l'appelant le dit. */
    private static function askable(CourseReceipt $receipt, bool $confirmed): bool
    {
        return !$receipt->isArchived() && ($receipt->isPendingReview() || ($confirmed && $receipt->isConfirmed()));
    }

    /**
     * Les lignes d'un ticket a relire qui seraient envoyees: lignes de produit sans article, sans indice garde et sans
     * rapprochement local sur ou « à vérifier ».
     *
     * Un meme libelle n'y figure qu'une fois.
     *
     * @param bool $confirmed accepter aussi un ticket confirme (jamais par la demande automatique)
     *
     * @return array<string, array{label: string, barcode: ?string, unitPrice: ?float, unit: string}> par empreinte du libelle
     */
    public function pending(User $user, CourseReceipt $receipt, bool $confirmed = false): array
    {
        if (!self::askable($receipt, $confirmed)) {
            return [];
        }
        $lines = $this->lines($receipt);
        if ($lines === []) {
            return [];
        }
        $store = $receipt->getStore();
        $lines = array_diff_key($lines, $this->hints->findForLabels($user, $this->chainKey($store, $receipt->getStoreChainGuess()), array_map('strval', array_keys($lines))));
        if ($lines === []) {
            return [];
        }
        // Un article a pu etre appris depuis la lecture du ticket: une ligne qu'il reconnait n'est pas envoyee.
        $this->matcher->prime($user, $store);
        try {
            $catalog = $this->matcher->buildCatalog($user);
            $index = count($lines) > 1 ? CourseProductMatcher::index($catalog) : null;
            foreach ($lines as $hash => $line) {
                $first = $this->matcher->candidates($user, $line['label'], $catalog, $store, $line['barcode'], $receipt->getStoreChainGuess(), $index, $line['unitPrice'], $line['unit'])[0] ?? null;
                if ($first !== null && $first->preselects()) {
                    unset($lines[$hash]);
                }
            }
        } finally {
            $this->matcher->forget();
        }

        return $lines;
    }

    /**
     * Les lignes de produit sans article d'un ticket, une par libelle, sans celles qui portent quelque chose de personnel.
     *
     * @param bool $all compter aussi celles qui ne partent pas
     *
     * @return array<string, array{label: string, barcode: ?string, unitPrice: ?float, unit: string}> par empreinte du libelle
     */
    private function lines(CourseReceipt $receipt, bool $all = false): array
    {
        if (!$all && $this->isWithheld($receipt)) {
            return [];
        }
        $hiddenLines = $all ? [] : $this->hiddenLines($receipt);
        $lines = [];
        foreach ($receipt->getLines() as $line) {
            if (!$line->isProduct() || $line->getProduct() !== null) {
                continue;
            }
            $label = trim((string) $this->encryption->decrypt($line->getEncryptedRawLabel()));
            if (CourseStoreAlias::normalize($label) === '') {
                continue;
            }
            if (!$all && $this->hides($label, $line->getLineTotal(), $hiddenLines)) {
                continue;
            }
            $price = CoursePriceObservationWriter::ticketPrice($line->getQuantity(), $line->getUnitPrice(), $line->getLineTotal(), $line->getDiscountAmount());
            $lines[CourseLineHint::hash($label)] ??= ['label' => $label, 'barcode' => $line->getBarcode(), 'unitPrice' => $price !== null ? (float) $price['unitPrice'] : null, 'unit' => $line->getUnit()];
        }

        return $lines;
    }

    /**
     * Parmi ces libelles, ceux que Claude n'a pas su identifier, avec le jour de sa reponse: la ligne le dit, et
     * propose de redemander ce libelle (askAgain()).
     *
     * @param list<string> $labels
     *
     * @return array<string, \DateTimeImmutable> par empreinte du libelle
     */
    public function unknown(User $user, CourseReceipt $receipt, array $labels): array
    {
        $hashes = array_values(array_unique(array_map(CourseLineHint::hash(...), array_filter($labels, static fn (string $label): bool => CourseStoreAlias::normalize($label) !== ''))));
        $found = [];
        foreach ($hashes !== [] ? $this->hints->findForLabels($user, $this->chainKey($receipt->getStore(), $receipt->getStoreChainGuess()), $hashes) : [] as $hash => $stored) {
            $hint = json_decode((string) $this->encryption->decrypt($stored->getEncryptedHint()), true);
            if (is_array($hint) && ($hint['unknown'] ?? false) === true) {
                $day = CourseDates::day($hint['date'] ?? null);
                $found[(string) $hash] = $day !== null ? $day : \DateTimeImmutable::createFromInterface($stored->getCreatedAt());
            }
        }

        return $found;
    }

    /**
     * Parmi ces libelles (les lignes que la relecture montre sans article ni candidat preselectionne), combien n'ont
     * encore aucune reponse gardee: le nombre du bouton « Demander à Claude ». Un libelle qui ne partirait pas n'y compte
     * pas.
     *
     * Une seule lecture en base, sans refaire le rapprochement que l'ecran vient de faire.
     *
     * @param list<string> $labels
     * @param bool         $confirmed accepter aussi un ticket confirme (la page qui le corrige)
     */
    public function unanswered(User $user, CourseReceipt $receipt, array $labels, bool $confirmed = false): int
    {
        if ($this->isWithheld($receipt)) {
            return 0;
        }
        $hiddenLines = $this->hiddenLines($receipt);
        $hashes = [];
        foreach ($labels as $label) {
            if (CourseStoreAlias::normalize($label) !== '' && !$this->hides($label, null, $hiddenLines)) {
                $hashes[CourseLineHint::hash($label)] = true;
            }
        }
        if ($hashes === [] || !self::askable($receipt, $confirmed)) {
            return 0;
        }

        return count(array_diff_key($hashes, $this->hints->findForLabels($user, $this->chainKey($receipt->getStore(), $receipt->getStoreChainGuess()), array_map('strval', array_keys($hashes)))));
    }

    /**
     * Apres la lecture d'un ticket: la demande part seule quand la recherche automatique des produits est active (meme
     * reglage), que Claude est configure et que le budget du compte est ouvert.
     *
     * Ne leve jamais rien: un echec ne doit pas faire perdre la lecture du ticket. Seulement pour un ticket a relire:
     * un ticket confirme (sans relecture, par exemple) n'est jamais demande d'office.
     */
    public function automatic(User $user, CourseReceipt $receipt): void
    {
        try {
            if (!$this->isConfigured() || !$this->settings->forUser($user)->isProductResearchAuto() || !$this->budget->isOpen($user)) {
                return;
            }
            $this->ask($user, $receipt, CourseAiUsage::TRIGGER_AUTO);
        } catch (\Throwable) {
            // Les lignes restent sans proposition: l'ecran de relecture permet de redemander.
        }
    }

    /**
     * Demande a Claude les lignes non reconnues du ticket et garde ses reponses.
     *
     * @param bool $confirmed accepter aussi un ticket confirme: sur demande explicite seulement
     *
     * @return array{lines: int, identified: int, unknown: int, calls: int, cost: float} lignes envoyees, identifiees, non identifiees; demandes faites; cout en dollars
     */
    public function ask(User $user, CourseReceipt $receipt, string $trigger = CourseAiUsage::TRIGGER_MANUAL, ?string $model = null, bool $confirmed = false): array
    {
        $this->errors = [];
        $summary = ['lines' => 0, 'identified' => 0, 'unknown' => 0, 'calls' => 0, 'cost' => 0.0];
        if (!$this->isConfigured()) {
            $this->errors[] = 'Claude n\'est pas configuré sur ce serveur.';

            return $summary;
        }
        $pending = array_slice($this->pending($user, $receipt, $confirmed), 0, self::MAX_LINES, true);

        return $pending !== [] ? $this->request($user, $receipt, $pending, $trigger, $model, false) : $summary;
    }

    /**
     * Redemande a Claude un libelle qu'il n'avait pas su identifier (bouton « Redemander à Claude » d'une ligne, a la
     * relecture ou a la correction d'un ticket confirme): une demande pour ce seul libelle, comptee comme les autres;
     * sa reponse remplace l'indice « inconnu » garde, qu'elle identifie le produit ou non.
     *
     * Uniquement sur demande explicite: ni la demande automatique ni la commande ne redemandent un libelle inconnu.
     *
     * @return array{lines: int, identified: int, unknown: int, calls: int, cost: float}
     */
    public function askAgain(User $user, CourseReceipt $receipt, string $label, ?string $model = null): array
    {
        $this->errors = [];
        $summary = ['lines' => 0, 'identified' => 0, 'unknown' => 0, 'calls' => 0, 'cost' => 0.0];
        if (!$this->isConfigured()) {
            $this->errors[] = 'Claude n\'est pas configuré sur ce serveur.';

            return $summary;
        }
        $hash = CourseLineHint::hash($label);
        $line = self::askable($receipt, true) ? ($this->lines($receipt)[$hash] ?? null) : null;
        if ($line === null || !isset($this->unknown($user, $receipt, [$line['label']])[$hash])) {
            $this->errors[] = 'Ce libellé n\'est pas à redemander : aucune ligne sans article de ce ticket ne le porte, ou Claude y a déjà répondu.';

            return $summary;
        }

        return $this->request($user, $receipt, [$hash => $line], CourseAiUsage::TRIGGER_MANUAL, $model, true);
    }

    /**
     * La demande elle-meme, pour ces lignes: budget reserve, une requete, reponses gardees.
     *
     * @param array<string, array{label: string, barcode: ?string, unitPrice: ?float, unit: string}> $pending par empreinte du libelle
     * @param bool                                                                               $replace la reponse remplace l'indice deja garde (libelle redemande)
     *
     * @return array{lines: int, identified: int, unknown: int, calls: int, cost: float}
     */
    private function request(User $user, CourseReceipt $receipt, array $pending, string $trigger, ?string $model, bool $replace): array
    {
        $summary = ['lines' => 0, 'identified' => 0, 'unknown' => 0, 'calls' => 0, 'cost' => 0.0];
        $model = isset(CourseSettings::AI_MODELS[(string) $model]) ? (string) $model : $this->settings->forUser($user)->getProductAiModel();
        $store = $receipt->getStore();
        // L'enseigne, jamais le nom du magasin: un magasin sans enseigne renseignee est dit « unknown ».
        $chain = CourseChains::canonical(trim((string) $store?->getChain()) !== '' ? $store->getChain() : $receipt->getStoreChainGuess());
        if ($this->redactor->hidesLabel($chain)) {
            $chain = '';
        }
        $country = $store !== null ? $store->getCountry() : (string) $receipt->getStoreCountryGuess();

        $families = array_values(array_map(static fn ($category): string => $category->getName(), $this->categories->findActiveForUser($user)));
        $types = [];
        $this->catalog->reset();
        foreach ($this->catalog->build($user)['entries'] as $entry) {
            if ($entry['named'] && !$this->redactor->hidesLabel($entry['name'])) {
                $types[$entry['familyName']][] = $entry['name'];
            }
        }
        $ids = [];
        $payload = [];
        foreach ($pending as $hash => $line) {
            $id = (string) (count($ids) + 1);
            $ids[$id] = (string) $hash;
            $payload[] = array_filter(['id' => $id, 'label' => $line['label'], 'unit_price' => $line['unitPrice'], 'sold_by' => in_array($line['unit'], ['kg', 'l'], true) ? $line['unit'] : null], static fn (mixed $value): bool => $value !== null);
        }
        $json = static fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // D'abord ce qui est commun aux tickets qui se suivent, relu dans le cache; puis ce ticket.
        $stable = "Families:\n" . $json($families)
            . "\n\nProduct types in service, by family:\n" . $json($types);
        $instruction = sprintf("\n\nShop chain: %s. Country: %s.", $chain !== '' ? $chain : 'unknown', $country !== '' ? $country : 'unknown')
            . "\n\nLines of the receipt to identify:\n" . $json($payload);
        $schema = self::schema($families);
        $maxTokens = min(16000, 1500 + 200 * count($payload));

        $estimate = CourseAiPricing::ceiling($model, CourseAiPricing::tokens(self::SYSTEM . $json($schema) . $stable . $instruction), $maxTokens);
        try {
            $usage = $this->budget->reserve($user, $model, CourseAiUsage::PURPOSE_LINES, $trigger, $estimate, count($payload), $receipt->getId() !== null ? $receipt : null);
        } catch (CourseAiBudgetException $exception) {
            $this->errors[] = $exception->getMessage();

            return $summary;
        }
        $summary['calls'] = 1;
        $summary['lines'] = count($payload);
        try {
            $response = $this->client->ask($model, self::SYSTEM, $instruction, 'record_lines', 'Record what each line of the receipt is: one entry per line of the request. Call it exactly once; nothing is saved otherwise.', $schema, 0, $maxTokens, 0, $estimate, $stable);
        } catch (CourseAiException $exception) {
            $this->errors[] = $exception->getMessage();
            $this->budget->settleFailure($usage, $exception);
            $summary['cost'] = round($usage->getEstimatedCost(), 4);

            return $summary;
        }
        $rows = is_array($response['result'] ?? null) && is_array($response['result']['lines'] ?? null) ? $response['result']['lines'] : null;
        $summary['cost'] = round($this->budget->settleResponse($usage, $response, $rows !== null), 4);
        if ($rows === null) {
            $this->errors[] = match ($response['stopReason'] ?? null) {
                'refusal' => 'Claude a décliné la demande.',
                'max_tokens' => 'La réponse de Claude a été coupée : rien n\'a été gardé.',
                'budget' => 'Demande arrêtée : elle allait dépasser la somme réservée sur votre budget.',
                default => 'Claude n\'a pas rendu de résultat.',
            };

            return $summary;
        }

        // Une reponse par ligne; une ligne que Claude n'a pas rendue ou pas identifiee est gardee « inconnue »: elle ne
        // sera pas redemandee d'office (seulement a la main, libelle par libelle: askAgain()).
        $answers = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? (string) ($row['id'] ?? '') : '';
            if (isset($ids[$id]) && !isset($answers[$ids[$id]])) {
                $answers[$ids[$id]] = self::hint($row, $families);
            }
        }
        $chainKey = $this->chainKey($store, $receipt->getStoreChainGuess());
        $kept = $this->hints->findForLabels($user, $chainKey, array_values($ids));
        foreach ($ids as $hash) {
            $hint = ($answers[$hash] ?? ['unknown' => true]) + ['model' => (string) $response['model'] !== '' ? (string) $response['model'] : $model, 'date' => (new \DateTimeImmutable())->format('Y-m-d')];
            ++$summary[($hint['unknown'] ?? false) ? 'unknown' : 'identified'];
            if (isset($kept[$hash])) {
                if ($replace) {
                    // Libelle redemande: la nouvelle reponse remplace l'ancienne, avec son jour.
                    $encrypted = (string) $this->encryption->encrypt($json($hint));
                    $this->connection->update('course_line_hint', ['encrypted_hint' => $encrypted, 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')], ['id' => (int) $kept[$hash]->getId()]);
                    $kept[$hash]->setEncryptedHint($encrypted);
                }
                continue;
            }
            try {
                $this->connection->insert('course_line_hint', [
                    'user_id' => (int) $user->getId(),
                    'public_id' => UlidGenerator::generate(),
                    'hint_key' => $this->textKey->ofHint((int) $user->getId(), $chainKey, (string) $hash),
                    'encrypted_hint' => (string) $this->encryption->encrypt($json($hint)),
                    'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                ]);
            } catch (UniqueConstraintViolationException) {
                // Une autre demande a garde ce libelle entre-temps: le sien reste.
            }
        }

        return $summary;
    }

    /**
     * Les indices gardes pour des libelles, dechiffres.
     *
     * Un libelle « inconnu » de Claude n'y figure pas.
     *
     * @param list<string> $labels
     *
     * @return array<string, array{type: string, brand: ?string, precision: ?string, quantity: ?float, unit: ?string, count: ?float, family: ?string, confidence: string}> par empreinte du libelle
     */
    public function read(User $user, string $chainKey, array $labels): array
    {
        $found = [];
        foreach ($this->hints->findForLabels($user, $chainKey, array_map(CourseLineHint::hash(...), $labels)) as $hash => $stored) {
            $hint = json_decode((string) $this->encryption->decrypt($stored->getEncryptedHint()), true);
            if (is_array($hint) && !($hint['unknown'] ?? false) && is_string($hint['type'] ?? null) && $hint['type'] !== '') {
                $found[(string) $hash] = [
                    'type' => $hint['type'],
                    'brand' => is_string($hint['brand'] ?? null) ? $hint['brand'] : null,
                    'precision' => is_string($hint['precision'] ?? null) ? $hint['precision'] : null,
                    'quantity' => is_numeric($hint['quantity'] ?? null) ? (float) $hint['quantity'] : null,
                    'unit' => is_string($hint['unit'] ?? null) ? $hint['unit'] : null,
                    'count' => is_numeric($hint['count'] ?? null) ? (float) $hint['count'] : null,
                    'family' => is_string($hint['family'] ?? null) ? $hint['family'] : null,
                    'confidence' => (string) ($hint['confidence'] ?? 'medium'),
                ];
            }
        }

        return $found;
    }

    /**
     * Une reponse de Claude, nettoyee, telle qu'elle est gardee.
     *
     * @param array<string, mixed> $row
     * @param list<string>         $families
     *
     * @return array<string, mixed>
     */
    private static function hint(array $row, array $families): array
    {
        $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, 120) : null;
        $type = $text($row['type'] ?? null);
        $type = $type !== null ? CourseProductOrganizer::cleanName($type) : '';
        $confidence = in_array($row['confidence'] ?? null, ['high', 'medium', 'low'], true) ? (string) $row['confidence'] : 'low';
        if ($type === '' || $confidence === 'low') {
            return ['unknown' => true];
        }
        $unit = in_array($row['content_unit'] ?? null, ['g', 'kg', 'ml', 'l'], true) ? (string) $row['content_unit'] : null;
        $quantity = is_numeric($row['content_quantity'] ?? null) && (float) $row['content_quantity'] > 0 && $unit !== null ? round((float) $row['content_quantity'], 3) : null;
        $count = is_numeric($row['unit_count'] ?? null) && (float) $row['unit_count'] >= 1 ? round((float) $row['unit_count'], 3) : null;

        return [
            'type' => $type,
            'brand' => $text($row['brand'] ?? null),
            'precision' => $text($row['precision'] ?? null),
            'quantity' => $quantity,
            'unit' => $quantity !== null ? $unit : null,
            'count' => $count,
            'family' => in_array($row['family'] ?? null, $families, true) ? (string) $row['family'] : null,
            'confidence' => $confidence,
        ];
    }

    /**
     * @param list<string> $families
     *
     * @return array<string, mixed>
     */
    private static function schema(array $families): array
    {
        $nullable = static fn (array $type): array => ['anyOf' => [$type, ['type' => 'null']]];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['lines'],
            'properties' => [
                'lines' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id', 'type', 'family', 'precision', 'brand', 'content_quantity', 'content_unit', 'unit_count', 'confidence'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'type' => $nullable(['type' => 'string']),
                            'family' => $families !== [] ? $nullable(['type' => 'string', 'enum' => array_values($families)]) : ['type' => 'null'],
                            'precision' => $nullable(['type' => 'string']),
                            'brand' => $nullable(['type' => 'string']),
                            'content_quantity' => $nullable(['type' => 'number']),
                            'content_unit' => $nullable(['type' => 'string', 'enum' => ['g', 'kg', 'ml', 'l']]),
                            'unit_count' => $nullable(['type' => 'number']),
                            'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                        ],
                    ],
                ],
            ],
        ];
    }
}
