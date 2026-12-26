<?php

namespace App\Service\Course;

use App\Entity\CourseAiChange;
use App\Entity\CourseLabelReading;
use App\Entity\CourseOffer;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductAlias;
use App\Entity\CourseProductGroup;
use App\Entity\CourseProductMergeSuggestion;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiJournal;
use App\Service\Course\Label\CourseLabelPhotoStore;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;

final class CourseProductManager
{
    /**
     * Ce que remove() a fait d'un produit: archive (il figure sur un ticket) ou supprime definitivement (jamais
     * achete).
     */
    public const REMOVED_ARCHIVED = 'archived';
    public const REMOVED_DELETED = 'deleted';
    /** Trace d'un champ vide a la main (« fields »), relue par CourseAiJournal::mayFill(). */
    public const ACTION_CLEAR = 'courses.product.clear';

    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseAuditLogger $auditLogger,
        private readonly CoursePriceObservationWriter $priceWriter,
        private readonly CoursePictureService $pictures,
        private readonly CourseArticles $articles,
        private readonly CourseTypeSuccession $succession,
        private readonly CourseListLineMerger $lines,
        private readonly CourseLabelPhotoStore $labelPhotos,
        private readonly CourseShelfPrices $shelfPrices,
        private readonly CourseQueue $queue,
    ) {
    }

    public function save(User $user, CourseProduct $product, array $data): CourseProduct
    {
        $isNew = $product->getId() === null;
        $barcodeBefore = $product->getBarcode();
        $product
            ->setUser($user)
            ->setEncryptedName($this->encryption->encrypt((string) ($data['name'] ?? '')) ?? '')
            ->setDefaultUnit((string) ($data['defaultUnit'] ?? CourseProduct::UNIT_PIECE))
            ->setBarcode(isset($data['barcode']) ? (string) $data['barcode'] : null)
            ->setEncryptedGermanName(trim((string) ($data['germanName'] ?? '')) !== '' ? $this->encryption->encrypt(trim((string) $data['germanName'])) : null);
        // Famille et sous-categorie ne viennent du formulaire que pour un article sans type de produit:
        // avec un type, ce sont celles du type (reglees sur sa fiche).
        if (array_key_exists('category', $data)) {
            $product->setCategory($data['category']);
            // La sous-categorie doit etre de la famille choisie; sans champ, celle de l'article est gardee si elle
            // l'est encore.
            $sub = array_key_exists('subcategory', $data) ? $data['subcategory'] : $product->getSubcategory();
            $product->setSubcategory($sub !== null && $sub->getCategory() === $product->getCategory() ? $sub : null);
        }
        if (array_key_exists('precision', $data)) {
            $this->articles->setPrecision($product, (string) ($data['precision'] ?? ''));
        }
        if ($product->getBarcode() !== $barcodeBefore) {
            // Un code tape ou corrige sur la fiche est marque comme saisie manuelle.
            $product->setBarcodeSource($product->getBarcode() !== null ? CourseProduct::BARCODE_SOURCE_USER : null);
            if ($product->getBarcode() === null) {
                $this->noteCleared($product, 'barcode');
            }
        }
        if (array_key_exists('unitCount', $data) || array_key_exists('unitQuantity', $data)) {
            // Nombre d'unites × contenu d'une unite: saisi ici comme sur la fiche et sur « Articles à compléter ».
            $this->applyContent($product, $data['unitCount'] ?? null, $data['unitQuantity'] ?? null, $data['contentUnit'] ?? null);
        }

        if (array_key_exists('deposit', $data)) {
            $this->applyDeposit($product, $data['deposit']);
        }

        $this->entityManager->persist($product);
        $this->auditLogger->record($user, $isNew ? 'courses.product.create' : 'courses.product.update', 'course_product', $product->getPublicId());

        return $product;
    }

    /**
     * Ce que montrent les champs « Nombre d'unités dans le paquet » × « Contenu d'une unité »: le nombre garde,
     * et le contenu total garde divise par ce nombre.
     *
     * @return array{count: ?float, each: ?float, unit: ?string}
     */
    public static function contentFields(CourseProduct $product): array
    {
        $count = $product->getUnitCount();
        $content = CoursePriceBook::productContent($product);

        return [
            'count' => $count,
            'each' => $content !== null ? round($content['quantity'] / ($count !== null && $count > 0 ? $count : 1.0), 3) : null,
            'unit' => $content['unit'] ?? null,
        ];
    }

    /**
     * Pose le contenu d'un article tel qu'il se saisit partout (formulaire du produit, fiche, « Articles à compléter »,
     * nouveau produit): nombre d'unites du paquet × contenu d'une unite (g, kg, ml ou l). Sont gardes le nombre et le
     * contenu total du paquet. Ce contenu est marque comme saisie manuelle (exclue des traitements automatiques de
     * Claude) et clot la proposition de Claude en attente.
     *
     * Enregistrer sans rien changer a ce que les champs montraient ne touche a rien (ni arrondi, ni origine).
     *
     * @param bool $fill vrai: un champ laisse vide garde ce que l'article savait deja (page « Articles à compléter »);
     *                   faux: un champ vide retire l'information
     *
     * @return bool vrai si le contenu de l'article a change
     */
    public function applyContent(CourseProduct $product, float|string|null $count, float|string|null $each, ?string $unit, bool $fill = false): bool
    {
        $number = static fn (float|string|null $value): ?float => ($read = FrenchNumber::parse($value)) !== null && $read > 0 ? $read : null;
        [$count, $each] = [$number($count), $number($each)];
        $unit = in_array($unit, CourseProduct::CONTENT_UNITS, true) ? $unit : null;
        $shown = self::contentFields($product);
        if ($fill) {
            $count ??= $shown['count'];
            if ($each === null || $unit === null) {
                [$each, $unit] = [$shown['each'], $shown['unit']];
            }
        } elseif ($each === null || $unit === null) {
            [$each, $unit] = [null, null];
        }
        $same = static fn (?float $a, ?float $b): bool => $a === null || $b === null ? $a === $b : abs($a - $b) < 0.0005;
        if ($same($count, $shown['count']) && $same($each, $shown['each']) && $unit === $shown['unit']) {
            $product->dropKnownProposals();

            return false;
        }
        $product->setUnitCount($count);
        if ($each !== null && $unit !== null) {
            $product->setPackageQuantity(round($each * ($count ?? 1.0), 3))->setContentUnit($unit);
        } else {
            $product->setPackageQuantity(null)->setContentUnit(null);
        }
        $product->setContentSource($count !== null || $each !== null ? 'user' : null);
        $product->proposeContent(null, null)->proposeCount(null);
        $this->noteCleared($product, ...array_filter([$each === null && $shown['each'] !== null ? 'quantity' : '', $count === null && $shown['count'] !== null ? 'unitCount' : '']));

        return true;
    }

    /** Pose la marque saisie; une chaine vide la retire, et Claude ne la remet pas. */
    public function applyBrand(CourseProduct $product, string $brand): void
    {
        $brand = trim($brand);
        if ($brand === '' && $this->articles->brand($product) !== null) {
            $this->noteCleared($product, 'brand');
        }
        $product->setEncryptedBrand($brand !== '' ? $this->encryption->encrypt($brand) : null);
    }

    /**
     * Note que ces champs (noms de CourseAiJournal::mayFill()) ont ete vides a la main: Claude ne les remplit pas. La
     * trace est ecrite dans le journal d'audit, que CourseAiJournal relit; la precision, elle, a son propre indicateur
     * sur l'article.
     */
    private function noteCleared(CourseProduct $product, string ...$fields): void
    {
        if ($fields !== []) {
            $this->auditLogger->record($product->getUser(), self::ACTION_CLEAR, 'course_product', $product->getPublicId(), ['fields' => array_values($fields)]);
        }
    }

    /**
     * Pose la consigne d'un article: 0 = pas de consigne, champ vide = pas encore dit.
     *
     * @return bool vrai si elle a change
     */
    public function applyDeposit(CourseProduct $product, float|string|null $amount): bool
    {
        $amount = $amount !== null && trim((string) $amount) !== '' ? CourseNumbers::tryParse((string) $amount) : null;
        $amount = $amount !== null && $amount >= 0 ? round($amount, 2) : null;
        $before = $product->getDepositAmount();
        if ($amount === null ? $before === null : ($before !== null && abs($before - $amount) < 0.005)) {
            return false;
        }
        $product->setDeposit($amount);

        return true;
    }

    public function archive(User $user, CourseProduct $product): void
    {
        $this->releaseLines($user, $product, false);
        $product->archive();
        $this->retireEmptyType($product->getGroup(), $product);
        $this->auditLogger->record($user, 'courses.product.archive', 'course_product', $product->getPublicId());
    }

    /** Nombre de lignes de ticket (tous tickets confondus, archives compris) qui portent ce produit. */
    public function lineCount(CourseProduct $product): int
    {
        return $product->getId() === null ? 0 : (int) $this->entityManager->createQuery(sprintf('SELECT COUNT(l.id) FROM %s l WHERE l.product = :product', CourseReceiptLine::class))
            ->setParameter('product', $product)->getSingleScalarResult();
    }

    /**
     * « Supprimer » un produit. S'il figure sur au moins une ligne de ticket, il est archive: il disparait du
     * catalogue, ses tickets et son historique de prix restent, et il se retablit depuis les Archives. S'il
     * n'a jamais ete achete, il est supprime definitivement avec tout ce qui tient a lui: libelles appris, prix
     * releves (rayon, web, publics), offres, rapprochements proposes, lignes du journal de Claude, photo.
     * Une ligne de liste de courses qui le designait retombe sur son type de produit, ou devient une ligne de
     * texte libre quand il n'en avait pas (ou que ce type ne regroupe plus rien). Une ligne qui ne designait que ce
     * type devient alors du texte libre elle aussi.
     * C'est vrai aussi d'un article archive, sauf dans une liste archivee, dont les lignes continuent de designer
     * l'article. Un type laisse sans article est archive.
     *
     * @return string REMOVED_ARCHIVED ou REMOVED_DELETED
     */
    public function remove(User $user, CourseProduct $product): string
    {
        if ($product->getUser() !== $user) {
            throw new \InvalidArgumentException('Cet article ne peut pas être supprimé.');
        }
        if ($this->lineCount($product) > 0) {
            $this->archive($user, $product);

            return self::REMOVED_ARCHIVED;
        }
        $group = $this->releaseLines($user, $product, true);
        foreach ($this->entityManager->getRepository(CourseLabelReading::class)->findBy(['product' => $product]) as $reading) {
            $this->labelPhotos->forget($reading->getPublicId());
        }
        foreach ([CourseProductAlias::class, CoursePriceObservation::class, CourseOffer::class, CourseLabelReading::class, CourseAiChange::class] as $class) {
            $this->entityManager->createQuery(sprintf('DELETE FROM %s e WHERE e.product = :product', $class))->setParameter('product', $product)->execute();
        }
        $this->entityManager->createQuery(sprintf('DELETE FROM %s e WHERE e.product = :product OR e.target = :product', CourseProductMergeSuggestion::class))->setParameter('product', $product)->execute();
        $this->priceWriter->touch();
        $this->pictures->remove($user, $product->getPictureRef());
        $publicId = $product->getPublicId();
        $this->retireEmptyType($group, $product);
        $this->entityManager->remove($product);
        $this->auditLogger->record($user, 'courses.product.delete', 'course_product', $publicId);

        return self::REMOVED_DELETED;
    }

    /**
     * Les lignes de liste qui designent un article qui part: elles retombent sur son type s'il garde un autre article,
     * sinon elles deviennent du texte libre. Deux lignes du type devenues pareilles n'en font plus qu'une.
     *
     * @param bool $everywhere vrai: aussi dans les listes archivees (l'article va etre efface)
     *
     * @return ?CourseProductGroup le type en service de l'article
     */
    private function releaseLines(User $user, CourseProduct $product, bool $everywhere): ?CourseProductGroup
    {
        $this->entityManager->flush();
        $group = $product->getGroup();
        $group = $group !== null && !$group->isArchived() ? $group : null;
        if ($product->getId() === null) {
            return $group;
        }
        $typeStays = $group !== null && $this->hasOtherProducts($group, $product);
        foreach ($this->entityManager->getRepository(CourseShoppingListItem::class)->findBy(['product' => $product]) as $item) {
            if (!$everywhere && $item->getShoppingList()?->isArchived()) {
                continue;
            }
            if ($typeStays) {
                // « Ce type, cet article »: la ligne retombe sur le type.
                $item->setGroup($group);
            } else {
                $item->setGroup(null)->setEncryptedLabel($this->encryption->encrypt($group !== null ? (string) $this->encryption->decrypt($group->getEncryptedName()) : $this->articles->label($product)));
            }
            $item->setProduct(null);
        }
        if ($group !== null && !$typeStays) {
            // Le type part avec son dernier article: les lignes qui ne designaient que lui gardent son nom, en texte
            // libre.
            foreach ($this->entityManager->getRepository(CourseShoppingListItem::class)->findBy(['group' => $group]) as $item) {
                if ($item->getProduct() === null && !$item->getShoppingList()?->isArchived()) {
                    $item->setGroup(null)->setEncryptedLabel($this->encryption->encrypt((string) $this->encryption->decrypt($group->getEncryptedName())));
                }
            }
        }
        $this->entityManager->flush();
        if ($typeStays) {
            $this->lines->merge($user, $group);
        }

        return $group;
    }

    /** Un type de produit qui ne regroupe plus aucun article en service (hors celui qui part) est archive. */
    private function retireEmptyType(?CourseProductGroup $group, CourseProduct $leaving): void
    {
        if ($group !== null && $group->getId() !== null && !$group->isArchived() && !$this->hasOtherProducts($group, $leaving)) {
            $group->archive();
        }
    }

    /**
     * Fusionne un produit dans un autre: le meme article, cree deux fois sous deux libelles (un par
     * enseigne). Les achats, les libelles appris, les offres, les prix du jour et les lignes de liste du
     * premier passent au second, qui recoit aussi le code-barres, le nom allemand, la contenance, le
     * nombre d'unites, la marque, la precision et la photo s'il n'en a pas.
     * Le premier est archive. Rien ne change dans la Banque.
     *
     * Quand les contenus ou les nombres d'unites different, les achats, les offres et les prix releves repris gardent
     * ceux de leur fiche d'origine: leur prix au kilo, au litre ou a l'unite ne change pas. Les lignes des tickets a
     * relire les gardent comme les achats confirmes.
     *
     * Sous le verrou des ecritures de tickets du compte: un ticket confirme au meme moment a deja son achat, repris
     * ici, ou trouve l'article archive. Un verrou reste pris n'annule pas la reunion: elle est faite apres l'attente.
     *
     * @return int nombre d'achats repris
     */
    public function merge(User $user, CourseProduct $source, CourseProduct $target): int
    {
        if ($source === $target || $source->getUser() !== $user || $target->getUser() !== $user) {
            throw new \InvalidArgumentException('Ces deux articles ne peuvent pas être fusionnés.');
        }
        $lock = $this->queue->receiptsWriteLock($user);
        CourseQueue::waitFor($lock, 10.0);
        try {
            return $this->mergeInto($user, $source, $target);
        } finally {
            $lock->release();
        }
    }

    /** @return int nombre d'achats repris */
    private function mergeInto(User $user, CourseProduct $source, CourseProduct $target): int
    {
        // La fiche gardee n'a pas de type: elle prend celui de l'autre, avec sa marque de saisie manuelle, et la
        // famille de ce type quand il a d'autres articles. Un type retire a la main de cette fiche ne lui est pas
        // redonne.
        $type = $source->getGroup();
        if ($target->getGroup() === null && !$target->isGroupByUser() && $type !== null && !$type->isArchived()) {
            $target->setGroup($type)->setGroupByUser($source->isGroupByUser());
            if ($source->getCategory() !== null && $type->getId() !== null && $this->hasOtherProducts($type, $source)) {
                $target->setCategory($source->getCategory())->setSubcategory($source->getSubcategory())->setCategoryByUser($target->isCategoryByUser() || $source->isCategoryByUser());
            }
        }
        $content = CoursePriceBook::productContent($source);
        $measured = $content !== null ? $this->measuredByCard($source, false) : [];
        $byPiece = self::countsByPiece($source, $target);
        $takesCount = self::takesCount($source, $target);
        $keepsOne = self::keepsOneUnit($source, $target);
        $counted = $source->getUnitCount() !== null || $byPiece || $keepsOne ? $this->measuredByCard($source, true) : [];
        $filled = $this->filledByClaude($target);
        $labels = $this->entityManager->getRepository(CourseLabelReading::class)->findBy(['product' => $source]);
        // Les achats deja faits de la fiche gardee, quand elle recoit un nombre d'unites qu'elle n'avait pas.
        $ownCounted = $byPiece && $takesCount ? $this->measuredByCard($target, true) : [];
        $move = fn (string $entity): int => (int) $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.product = :target WHERE e.product = :source', $entity))
            ->setParameter('target', $target)->setParameter('source', $source)->execute();

        $moved = $move(CourseReceiptLine::class);
        $move(CourseProductAlias::class);
        $move(CourseOffer::class);
        $move(CourseLabelReading::class);
        $move(CourseShoppingListItem::class);
        // Une ligne de liste peut designer « ce type de produit, cet article ». L'article repris change: le nom
        // usuel de la ligne doit etre celui de la fiche gardee, sinon le couple ne correspond plus a rien et
        // la ligne perd ses prix.
        if ($target->getGroup() !== null) {
            $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.group = :group WHERE e.product = :target AND e.group IS NOT NULL AND e.group <> :group', CourseShoppingListItem::class))
                ->setParameter('group', $target->getGroup())->setParameter('target', $target)->execute();
        } else {
            $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.group = NULL WHERE e.product = :target AND e.group IS NOT NULL', CourseShoppingListItem::class))
                ->setParameter('target', $target)->execute();
        }
        // Les prix publics sont une copie locale: ceux du produit garde suffisent, ils se relisent d'un clic.
        $this->entityManager->createQuery(sprintf('DELETE FROM %s e WHERE e.product = :source AND e.source = :public', CoursePriceObservation::class))->setParameter('source', $source)->setParameter('public', CoursePriceObservation::SOURCE_PUBLIC)->execute();
        // Le releve des prix suit: les achats, les offres et les prix du web de cet article passent a la fiche
        // gardee (sans cela ils resteraient sur la fiche archivee, donc ignores).
        $move(CoursePriceObservation::class);
        $this->priceWriter->touch();

        if ($target->getBarcode() === null && $source->getBarcode() !== null) {
            $target->setBarcode($source->getBarcode())->setBarcodeSource($source->getBarcodeSource());
            $source->setBarcode(null)->setBarcodeSource(null);
        }
        if ($target->getEncryptedGermanName() === null) {
            $target->setEncryptedGermanName($source->getEncryptedGermanName());
        }
        // Le contenu et le nombre d'unites se decrivent l'un l'autre: « 6 unites » d'un pack de 6,9 l pose sur une
        // bouteille de 1,15 l donnerait 6 bouteilles dans 1,15 l, et 1,15 l pose sur un pack de 6 aussi. L'un ne se
        // reprend sans l'autre que si la fiche gardee n'a ni l'un ni l'autre, ou le meme.
        $sameContent = self::sameContent($source, $target);
        [$count, $otherCount] = [$target->getUnitCount(), $source->getUnitCount()];
        $contentBefore = $target->getPackageQuantity();
        if ($contentBefore === null && $source->getPackageQuantity() !== null && ($count === null || ($otherCount !== null && abs($count - $otherCount) < 0.0005))) {
            $target->setPackageQuantity($source->getPackageQuantity())->setContentUnit($source->getContentUnit())->setContentSource($source->getContentSource());
        }
        // Meme principe pour le nombre d'unites, la marque et la photo: la fiche gardee ne perd rien de ce que l'autre
        // savait.
        if ($takesCount) {
            $target->setUnitCount($otherCount);
            if ($target->getContentSource() === null) {
                $target->setContentSource($source->getContentSource());
            }
        }
        // Un contenu saisi a la main reste marque comme tel, quelle que soit la fiche d'ou il vient, quand la fiche
        // gardee porte ce contenu.
        if ($source->getContentSource() === 'user' && ($takesCount || ($content !== null && CourseUnits::sameContent(CoursePriceBook::productContent($target), $content)))) {
            $target->setContentSource('user');
        }
        // La proposition de Claude portait sur ce que la fiche ne savait pas: complete par l'autre fiche, elle n'a plus
        // cours.
        if ($contentBefore === null && $target->getPackageQuantity() !== null) {
            $target->proposeContent(null, null, $target->getProposedSource());
        }
        if ($count === null && $target->getUnitCount() !== null) {
            $target->proposeCount(null, $target->getProposedSource());
        }
        // Un article sans type de produit garde son unite de comparaison quand il en reprend un autre.
        if ($target->getGroup() === null && $target->getCompareUnit() === null && $source->getCompareUnit() !== null) {
            $target->setCompareUnit($source->getCompareUnit(), $source->getCompareLabel(), $source->isCompareByUser());
        }
        // La consigne renseignee pour l'autre article vaut pour l'article garde, si leur contenu est le meme.
        if ($target->getDepositAmount() === null && $source->getDepositAmount() !== null && $sameContent) {
            $target->setDeposit($source->getDepositAmount());
        }
        if ($target->getEncryptedBrand() === null) {
            $target->setEncryptedBrand($source->getEncryptedBrand());
        }
        // Une precision videe a la main reste vide; une precision saisie manuellement garde sa marque sur la fiche
        // gardee.
        if ($target->getEncryptedPrecision() === null && !$target->isPrecisionByUser() && $source->getEncryptedPrecision() !== null) {
            $target->setEncryptedPrecision($source->getEncryptedPrecision())->setPrecisionByUser($source->isPrecisionByUser());
        }
        if ($target->getPictureRef() === null && $source->getPictureRef() !== null) {
            $target->setPictureRef($source->getPictureRef());
            $source->setPictureRef(null);
        }
        if ($target->getImageUrl() === null) {
            $target->setImageUrl($source->getImageUrl());
        }
        $source->archive();
        // Un contenu pose par Claude sur la fiche gardee peut etre annule plus tard: les achats repris portent alors
        // eux-memes le contenu et le nombre d'unites, meme egaux. Un contenu saisi a la main ne s'annule pas.
        $undoable = $filled['content'] && $target->getContentSource() !== 'user';
        if ($content !== null && ($undoable || !CourseUnits::sameContent(CoursePriceBook::productContent($target), $content))) {
            $this->keepOnPurchases($measured, ['contentQuantity' => number_format($content['quantity'], 3, '.', ''), 'contentUnit' => $content['unit']]);
        }
        if ($otherCount !== null && ($filled['count'] || !CourseUnits::sameCount($target->getUnitCount(), $otherCount))) {
            $this->keepOnPurchases($counted, ['unitCount' => number_format($otherCount, 3, '.', '')]);
        } elseif ($keepsOne) {
            $this->keepOnPurchases($counted, ['unitCount' => '1.000']);
        }
        if ($ownCounted !== [] && !CourseUnits::sameCount($target->getUnitCount(), 1.0)) {
            $this->keepOnPurchases($ownCounted, ['unitCount' => '1.000']);
        }
        // Le prix d'une etiquette a valider garde, lui aussi, ce que decrivait la fiche reprise.
        foreach ($labels as $label) {
            $label->keepOwn($this->ownContent($source, $target));
        }
        $this->keepAnswers($user, $source, $target);
        $this->entityManager->flush();
        $this->shelfPrices->dropRepeats($user, $target, null);

        // Le type de produit de la fiche reprise ne regroupe peut-etre plus rien: ce qui le designait (lignes de
        // liste de courses, prix du jour) suit la fiche gardee au lieu de rester sur un type de produit vide.
        $this->handOver($source->getGroup(), $source, $target);
        // Les lignes de liste des deux fiches designent maintenant le meme article.
        $this->lines->merge($user, $target);
        if ($target->getGroup() !== null) {
            $this->lines->merge($user, $target->getGroup());
        }
        $this->auditLogger->record($user, CourseTypeSuccession::ACTION_MERGE, 'course_product', $target->getPublicId(), ['merged' => $source->getPublicId(), 'lines' => $moved]);

        return $moved;
    }

    /**
     * Ce que garde de la fiche reprise un prix note pour elle et recu apres la reunion: les memes regles que pour ses
     * achats (merge()). Le contenu et le nombre d'unites sont nuls quand ceux de la fiche gardee conviennent.
     *
     * @return array{quantity: ?float, unit: ?string, count: ?float, sold: string} sold: unite de vente quand le prix n'en
     *     donne pas
     */
    public function ownContent(CourseProduct $source, CourseProduct $target): array
    {
        $content = CoursePriceBook::productContent($source);
        $count = $source->getUnitCount();
        $filled = $this->filledByClaude($target);
        $keeps = $content !== null && (($filled['content'] && $target->getContentSource() !== 'user') || !CourseUnits::sameContent(CoursePriceBook::productContent($target), $content));
        $keepsCount = $count !== null && ($filled['count'] || !CourseUnits::sameCount($target->getUnitCount(), $count));

        return [
            'quantity' => $keeps ? $content['quantity'] : null,
            'unit' => $keeps ? $content['unit'] : null,
            'count' => $keepsCount ? $count : (self::keepsOneUnit($source, $target) ? 1.0 : null),
            'sold' => CourseShelfPrices::usualUnit($source),
        ];
    }

    /** Vrai quand rien n'oppose les contenus des deux fiches: le meme, ou un des deux inconnu. */
    private static function sameContent(CourseProduct $source, CourseProduct $target): bool
    {
        return $target->getPackageQuantity() === null || $source->getPackageQuantity() === null
            || CourseUnits::sameContent(CoursePriceBook::productContent($target), CoursePriceBook::productContent($source));
    }

    /** Vrai quand la fiche gardee prendra le nombre d'unites de la fiche reprise. */
    public static function takesCount(CourseProduct $source, CourseProduct $target): bool
    {
        return $target->getUnitCount() === null && $source->getUnitCount() !== null && self::sameContent($source, $target)
            && ($target->getPackageQuantity() === null || $source->getPackageQuantity() !== null);
    }

    /**
     * Vrai quand l'article garde se compare « à l'unité » sans nom d'unite: un paquet au nombre d'unites inconnu y vaut
     * 1 unite (CourseUnits::compare()), et un achat deja fait garde ce 1 quand la fiche recoit un nombre.
     */
    public static function countsByPiece(CourseProduct $source, CourseProduct $target): bool
    {
        $by = self::comparedBy($source, $target);

        return $by->getCompareUnit() === CourseProduct::UNIT_PIECE
            || ($by->getCompareUnit() === CourseProductGroup::COMPARE_UNIT && !CourseUnits::isNamedUnit($by->getCompareLabel()));
    }

    /**
     * Vrai quand les achats de la fiche reprise, dont le nombre d'unites est inconnu, gardent « 1 unité » au lieu de
     * prendre le nombre de la fiche gardee: compares au kilo, au litre ou « à l'unité » sans nom d'unite; avec un nom
     * d'unite, quand les deux contenus sont connus et different.
     */
    public static function keepsOneUnit(CourseProduct $source, CourseProduct $target): bool
    {
        if ($source->getUnitCount() !== null || CourseUnits::sameCount($target->getUnitCount(), 1.0)) {
            return false;
        }

        return !self::sameContent($source, $target)
            || ($target->getUnitCount() !== null && (!self::comparesByUnit($source, $target) || self::countsByPiece($source, $target)));
    }

    /** Vrai quand l'article garde se compare a l'unite, nommee ou non. */
    public static function comparesByUnit(CourseProduct $source, CourseProduct $target): bool
    {
        return in_array(self::comparedBy($source, $target)->getCompareUnit(), [CourseProductGroup::COMPARE_UNIT, CourseProduct::UNIT_PIECE], true);
    }

    /** Ce qui porte l'unite de comparaison de l'article garde: son type de produit, sinon l'article lui-meme. */
    private static function comparedBy(CourseProduct $source, CourseProduct $target): CourseProduct|CourseProductGroup
    {
        $type = $target->getGroup() ?? ($target->isGroupByUser() || $source->getGroup()?->isArchived() ? null : $source->getGroup());

        return $type ?? ($target->getCompareUnit() !== null ? $target : $source);
    }

    /**
     * Ce que l'annulation d'un remplissage de Claude retirerait de cette fiche: son contenu, son nombre d'unites.
     *
     * @return array{content: bool, count: bool}
     */
    private function filledByClaude(CourseProduct $product): array
    {
        $filled = ['content' => false, 'count' => false];
        foreach ($this->entityManager->getRepository(CourseAiChange::class)->findBy(['product' => $product, 'kind' => CourseAiJournal::KIND_FILL, 'status' => CourseAiChange::STATUS_APPLIED]) as $change) {
            $after = json_decode((string) $this->encryption->decrypt($change->getEncryptedAfter()), true);
            $after = is_array($after) ? $after : [];
            $filled['content'] = $filled['content'] || array_key_exists('quantity', $after) || array_key_exists('contentUnit', $after);
            $filled['count'] = $filled['count'] || array_key_exists('unitCount', $after);
        }

        return $filled;
    }

    /**
     * Ce dont le prix se calcule avec le contenu, ou avec le nombre d'unites, de la fiche de cet article: les lignes de
     * tickets confirmes ou a relire vendues a la piece, les offres et les prix releves qui n'en portent pas eux-memes.
     *
     * @param bool $count vrai: le nombre d'unites; faux: le poids ou le volume
     *
     * @return array<class-string, list<int>> identifiants
     */
    private function measuredByCard(CourseProduct $product, bool $count): array
    {
        $found = [];
        $empty = $count ? "l.unitCount IS NULL AND (l.contentQuantity IS NULL OR l.contentUnit <> 'piece')" : "l.keptQuantity IS NULL AND (l.contentQuantity IS NULL OR l.contentUnit = 'piece')";
        $lines = $this->entityManager->createQuery(sprintf('SELECT l.id, l.encryptedRawLabel AS label FROM %s l JOIN l.receipt r WHERE l.product = :product AND l.unit = :piece AND %s AND r.status IN (:statuses)', CourseReceiptLine::class, $empty))
            ->setParameter('product', $product)->setParameter('piece', CourseProduct::UNIT_PIECE)->setParameter('statuses', [CourseReceipt::STATUS_CONFIRMED, CourseReceipt::STATUS_PENDING_REVIEW])->getArrayResult();
        foreach ($lines as $line) {
            $label = (string) $this->encryption->decrypt($line['label']);
            // Un libelle donne un nombre d'unites (« X6 »), un poids ou un volume (« 500G »), ou les deux (« 6X33CL »).
            if ($count ? CourseContentParser::units($label) === null : in_array(CourseContentParser::parse($label)['unit'] ?? null, [null, CourseProduct::UNIT_PIECE], true)) {
                $found[CourseReceiptLine::class][] = (int) $line['id'];
            }
        }
        foreach ([CourseOffer::class => '', CoursePriceObservation::class => ' AND e.receiptLine IS NULL AND e.offer IS NULL'] as $class => $only) {
            $ids = $this->entityManager->createQuery(sprintf('SELECT e.id FROM %s e WHERE e.product = :product AND e.unit = :piece AND e.%s IS NULL%s', $class, $count ? 'unitCount' : 'contentQuantity', $only))
                ->setParameter('product', $product)->setParameter('piece', CourseProduct::UNIT_PIECE)->getSingleColumnResult();
            if ($ids !== []) {
                $found[$class] = array_map('intval', $ids);
            }
        }

        return $found;
    }

    /**
     * Note ces valeurs sur ces lignes de ticket, offres et prix releves, et sur leur copie dans le releve des prix.
     *
     * @param array<class-string, list<int>> $ids    voir measuredByCard()
     * @param array<string, string>          $values par champ: contentQuantity et contentUnit, ou unitCount
     */
    private function keepOnPurchases(array $ids, array $values): void
    {
        // Sur une ligne de ticket, le contenu garde a ses propres champs: contentQuantity n'y porte que ce qui est
        // saisi.
        $set = static fn (string $entity): string => implode(', ', array_map(static fn (string $field): string => 'e.' . ($entity === CourseReceiptLine::class ? ['contentQuantity' => 'keptQuantity', 'contentUnit' => 'keptUnit'][$field] ?? $field : $field) . ' = :' . $field, array_keys($values)));
        foreach ($ids as $class => $all) {
            $targets = match ($class) {
                CourseReceiptLine::class => [[$class, 'id'], [CoursePriceObservation::class, 'receiptLine']],
                CourseOffer::class => [[$class, 'id'], [CoursePriceObservation::class, 'offer']],
                default => [[$class, 'id']],
            };
            foreach (array_chunk($all, 400) as $chunk) {
                foreach ($targets as [$entity, $field]) {
                    $this->entityManager->createQuery(sprintf('UPDATE %s e SET %s WHERE e.%s IN (:ids)', $entity, $set($entity), $field))
                        ->setParameters($values + ['ids' => $chunk])->execute();
                }
            }
        }
        $this->priceWriter->touch();
    }

    /** Les reponses « ce sont deux articles » donnees pour la fiche reprise valent pour la fiche gardee. */
    private function keepAnswers(User $user, CourseProduct $source, CourseProduct $target): void
    {
        $suggestions = $this->entityManager->getRepository(CourseProductMergeSuggestion::class);
        foreach (['product', 'target'] as $side) {
            foreach ($suggestions->findBy(['user' => $user, $side => $source, 'status' => CourseProductMergeSuggestion::APART]) as $answer) {
                $other = $side === 'product' ? $answer->getTarget() : $answer->getProduct();
                if ($other !== null && $other !== $target) {
                    $side === 'product' ? $answer->setProduct($target) : $answer->setTarget($target);
                }
            }
        }
    }

    /**
     * Un article quitte un type de produit (il en recoit un autre, n'en a plus, ou sa fiche est reprise par une
     * autre). Si ce type de produit ne regroupe alors plus aucun article, ce qui le designait (lignes de liste de
     * courses, prix du jour) passe a l'heritier: son type de produit, ou l'article lui-meme s'il n'en a pas.
     * Sans cela ces lignes restent accrochees a un type de produit vide, bientot archive, et s'affichent
     * « hors catalogue », sans prix.
     *
     * Ses articles sont partis vers plusieurs types: aucun n'est choisi d'office. Lignes et prix restent
     * sur ce type, qui reste en service, et la liste propose les types possibles (CourseTypeSuccession::choices()).
     */
    public function handOver(?CourseProductGroup $left, CourseProduct $leaving, CourseProduct $heir): void
    {
        $kept = $heir->getGroup();
        if ($left === null || $left === $kept || $left->getId() === null || $left->isArchived()) {
            return;
        }
        // hasOtherProducts() lit la base: les articles deja partis dans la meme passe (plusieurs articles deplaces
        // avant un seul enregistrement, comme le fait le rangement) y seraient encore comptes, et rien ne suivrait le
        // dernier.
        $this->succession->noteDeparture($left, $heir);
        $this->entityManager->flush();
        $user = $left->getUser();
        if ($user === null || $this->hasOtherProducts($left, $leaving) || count($this->succession->destinations($user, $left)) > 1) {
            return;
        }
        if ($kept !== null && !$kept->isArchived()) {
            $this->replaceGroup($left, $kept);

            return;
        }
        foreach ([CourseShoppingListItem::class, CoursePriceObservation::class] as $class) {
            $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.group = NULL, e.product = :target WHERE e.group = :from', $class))->setParameter('target', $heir)->setParameter('from', $left)->execute();
        }
        $this->priceWriter->touch();
        $this->lines->merge($user, $heir);
    }

    /**
     * Un type de produit remplace par un autre (renommage d'une fiche, reunion de deux fiches): les lignes de
     * liste de courses et les prix du jour qui le designaient suivent le nouveau, sa photo aussi si
     * l'autre n'en a pas, puis il est archive. Sans cela, une ligne de liste resterait accrochee a un nom
     * usuel archive et s'afficherait « hors catalogue », sans prix.
     */
    public function replaceGroup(CourseProductGroup $from, CourseProductGroup $to): void
    {
        if ($from === $to) {
            return;
        }
        // Le type de produit d'arrivee peut venir d'etre cree: il doit exister en base avant les mises a jour.
        $this->entityManager->flush();
        foreach ([CourseShoppingListItem::class, CoursePriceObservation::class] as $class) {
            $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.group = :to WHERE e.group = :from', $class))->setParameter('to', $to)->setParameter('from', $from)->execute();
        }
        $this->priceWriter->touch();
        // L'unite de comparaison choisie pour l'ancien nom vaut pour le nouveau s'il n'en a pas encore.
        if ($to->getCompareUnit() === null && $from->getCompareUnit() !== null) {
            $to->setCompare($from->getCompareUnit(), $from->getCompareLabel())->setCompareByUser($from->isCompareByUser());
        }
        if ($to->getPictureRef() === null && $from->getPictureRef() !== null) {
            $to->setPictureRef($from->getPictureRef());
            $from->setPictureRef(null);
        }
        $from->archive();
        if ($to->getUser() !== null) {
            $this->lines->merge($to->getUser(), $to);
        }
    }

    /** Vrai si ce type de produit regroupe encore un article actif autre que celui-ci. */
    private function hasOtherProducts(CourseProductGroup $group, CourseProduct $except): bool
    {
        return (int) $this->entityManager->createQuery(sprintf('SELECT COUNT(p.id) FROM %s p WHERE p.group = :group AND p.archivedAt IS NULL AND p <> :except', CourseProduct::class))
            ->setParameter('group', $group)->setParameter('except', $except)->getSingleScalarResult() > 0;
    }

    public function germanName(CourseProduct $product): ?string
    {
        return $product->getEncryptedGermanName() !== null ? $this->encryption->decrypt($product->getEncryptedGermanName()) : null;
    }

    public function name(CourseProduct $product): string
    {
        return $this->encryption->decrypt($product->getEncryptedName());
    }
}
