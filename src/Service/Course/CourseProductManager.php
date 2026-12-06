<?php

namespace App\Service\Course;

use App\Entity\CourseOffer;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductAlias;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

final class CourseProductManager
{
    /** Valeur du champ « Unite de comparaison » quand le reglage de la fiche (automatique, unite comptee) n'est pas touche. */
    public const COMPARE_KEEP = 'keep';

    /** Ce que le formulaire propose en unite de comparaison, et ce que cela devient (le gramme et le millilitre ne sont qu'une facilite de saisie). */
    public const COMPARE_CHOICES = [
        CourseProduct::UNIT_PIECE => CourseProduct::UNIT_PIECE,
        CourseProduct::UNIT_KG => CourseProduct::UNIT_KG,
        CourseProduct::UNIT_G => CourseProduct::UNIT_KG,
        CourseProduct::UNIT_L => CourseProduct::UNIT_L,
        CourseProduct::UNIT_ML => CourseProduct::UNIT_L,
    ];

    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseAuditLogger $auditLogger,
        private readonly CoursePriceObservationWriter $priceWriter,
    ) {
    }

    public function save(User $user, CourseProduct $product, array $data): CourseProduct
    {
        $isNew = $product->getId() === null;
        $barcodeBefore = $product->getBarcode();
        $contentBefore = [$product->getPackageQuantity(), $product->getContentUnit()];
        $product
            ->setUser($user)
            ->setEncryptedName($this->encryption->encrypt((string) ($data['name'] ?? '')) ?? '')
            ->setCategory($data['category'] ?? null)
            ->setDefaultUnit((string) ($data['defaultUnit'] ?? CourseProduct::UNIT_PIECE))
            ->setPackageQuantity($data['packageQuantity'] ?? null)
            ->setContentUnit($data['contentUnit'] ?? null)
            ->setBarcode(isset($data['barcode']) ? (string) $data['barcode'] : null)
            ->setEncryptedGermanName(trim((string) ($data['germanName'] ?? '')) !== '' ? $this->encryption->encrypt(trim((string) $data['germanName'])) : null);
        if ($product->getBarcode() !== $barcodeBefore) {
            // Un code tape ou corrige sur la fiche vient de l'utilisateur.
            $product->setBarcodeSource($product->getBarcode() !== null ? CourseProduct::BARCODE_SOURCE_USER : null);
        }
        if ([$product->getPackageQuantity(), $product->getContentUnit()] !== $contentBefore) {
            // Une contenance tapee ou corrigee sur le formulaire vient de l'utilisateur, comme sur la fiche et
            // sur la page « Articles a completer »: Claude ne la remplace pas.
            $product->setContentSource($product->getPackageQuantity() !== null ? 'user' : null);
        }

        $this->entityManager->persist($product);
        $this->auditLogger->record($user, $isNew ? 'courses.product.create' : 'courses.product.update', 'course_product', $product->getPublicId());

        return $product;
    }

    /**
     * Ce que montre le champ « Unite de comparaison » d'un article: la valeur affichee, le reglage de la fiche
     * quand il n'est ni kg, ni litre, ni piece, et la phrase d'aide.
     *
     * @return array{shown: string, group: bool, unit: ?string, label: ?string, help: string}
     */
    public function comparisonState(?CourseProduct $product): array
    {
        $group = $product?->getGroup();
        $group = $group !== null && !$group->isArchived() ? $group : null;
        $unit = $group !== null ? $group->getCompareUnit() : $product?->getCompareUnit();
        $shown = in_array($unit, [CourseProduct::UNIT_PIECE, CourseProduct::UNIT_KG, CourseProduct::UNIT_L], true) ? (string) $unit : self::COMPARE_KEEP;
        if ($group === null) {
            $help = 'Gardée sur cet article ; elle passera à son nom usuel quand il en aura un.';
        } else {
            $name = $this->encryption->decrypt($group->getEncryptedName());
            $count = (int) $this->entityManager->createQuery(sprintf('SELECT COUNT(p.id) FROM %s p WHERE p.group = :group AND p.archivedAt IS NULL', CourseProduct::class))
                ->setParameter('group', $group)->getSingleScalarResult();
            $help = $count <= 1
                ? sprintf('S\'applique au seul article de « %s » pour l\'instant.', $name)
                : sprintf('S\'applique aux %d articles de « %s ».', $count, $name);
        }

        return ['shown' => $shown, 'group' => $group !== null, 'unit' => $unit, 'label' => $group?->getCompareLabel(), 'help' => $help];
    }

    /**
     * Applique le choix fait dans le champ « Unite de comparaison », seulement s'il differe de ce que le champ
     * montrait au depart: enregistrer le formulaire sans y toucher ne change rien et ne verrouille rien.
     * Avec un nom usuel, c'est lui qui change (et devient le choix de l'utilisateur: Claude n'y touche plus);
     * sans nom usuel, l'unite reste sur l'article.
     *
     * @return bool vrai si une unite a ete posee
     */
    public function applyComparison(CourseProduct $product, ?string $submitted, string $initial): bool
    {
        if ($submitted === null || $submitted === '' || $submitted === self::COMPARE_KEEP || $submitted === $initial || !isset(self::COMPARE_CHOICES[$submitted])) {
            return false;
        }
        $unit = self::COMPARE_CHOICES[$submitted];
        $group = $product->getGroup();
        if ($group !== null && !$group->isArchived()) {
            $group->setCompare($unit, '')->setCompareByUser(true);
        } else {
            $product->setCompareUnit($unit);
        }

        return true;
    }

    public function archive(User $user, CourseProduct $product): void
    {
        $product->archive();
        $this->auditLogger->record($user, 'courses.product.archive', 'course_product', $product->getPublicId());
    }

    /**
     * Fusionne un produit dans un autre: le meme article, cree deux fois sous deux libelles (un par
     * enseigne). Les achats, les libelles appris, les offres, les prix du jour et les lignes de liste du
     * premier passent au second, qui recoit aussi le code-barres, le nom allemand, la contenance, le
     * nombre d'unites, la marque et la photo s'il n'en a pas.
     * Le premier est archive. Rien ne change dans la Banque.
     *
     * @return int nombre d'achats repris
     */
    public function merge(User $user, CourseProduct $source, CourseProduct $target): int
    {
        if ($source === $target || $source->getUser() !== $user || $target->getUser() !== $user) {
            throw new \InvalidArgumentException('Ces deux produits ne peuvent pas être fusionnés.');
        }
        $move = fn (string $entity): int => (int) $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.product = :target WHERE e.product = :source', $entity))
            ->setParameter('target', $target)->setParameter('source', $source)->execute();

        $moved = $move(CourseReceiptLine::class);
        $move(CourseProductAlias::class);
        $move(CourseOffer::class);
        $move(CourseShoppingListItem::class);
        // Une ligne de liste peut designer « ce nom usuel, cet article ». L'article repris change: le nom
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
        if ($target->getPackageQuantity() === null && $source->getPackageQuantity() !== null) {
            $target->setPackageQuantity($source->getPackageQuantity())->setContentUnit($source->getContentUnit())->setContentSource($source->getContentSource());
        }
        // Meme principe pour le nombre d'unites, la marque et la photo: la fiche gardee ne perd rien de ce que l'autre savait.
        if ($target->getUnitCount() === null && $source->getUnitCount() !== null) {
            $target->setUnitCount($source->getUnitCount());
        }
        // Un article sans nom usuel garde son unite de comparaison quand il en reprend un autre.
        if ($target->getGroup() === null && $target->getCompareUnit() === null && $source->getCompareUnit() !== null) {
            $target->setCompareUnit($source->getCompareUnit());
        }
        if ($target->getEncryptedBrand() === null) {
            $target->setEncryptedBrand($source->getEncryptedBrand());
        }
        if ($target->getPictureRef() === null && $source->getPictureRef() !== null) {
            $target->setPictureRef($source->getPictureRef());
            $source->setPictureRef(null);
        }
        if ($target->getImageUrl() === null) {
            $target->setImageUrl($source->getImageUrl());
        }
        $source->archive();

        // Le nom usuel de la fiche reprise ne regroupe peut-etre plus rien: ce qui le designait (lignes de
        // liste de courses, prix du jour) suit la fiche gardee au lieu de rester sur un nom usuel vide.
        $this->handOver($source->getGroup(), $source, $target);
        $this->auditLogger->record($user, 'courses.product.merge', 'course_product', $target->getPublicId(), ['merged' => $source->getPublicId(), 'lines' => $moved]);

        return $moved;
    }

    /**
     * Un article quitte un nom usuel (il en recoit un autre, n'en a plus, ou sa fiche est reprise par une
     * autre). Si ce nom usuel ne regroupe alors plus aucun article, ce qui le designait (lignes de liste de
     * courses, prix du jour) passe a l'heritier: son nom usuel, ou l'article lui-meme s'il n'en a pas.
     * Sans cela ces lignes restent accrochees a un nom usuel vide, bientot archive, et s'affichent
     * « hors catalogue », sans prix.
     */
    public function handOver(?CourseProductGroup $left, CourseProduct $leaving, CourseProduct $heir): void
    {
        $kept = $heir->getGroup();
        if ($left === null || $left === $kept || $left->getId() === null || $left->isArchived() || $this->hasOtherProducts($left, $leaving)) {
            return;
        }
        if ($kept !== null && !$kept->isArchived()) {
            $this->replaceGroup($left, $kept);

            return;
        }
        $this->entityManager->flush();
        foreach ([CourseShoppingListItem::class, CoursePriceObservation::class] as $class) {
            $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.group = NULL, e.product = :target WHERE e.group = :from', $class))->setParameter('target', $heir)->setParameter('from', $left)->execute();
        }
        $this->priceWriter->touch();
    }

    /**
     * Un nom usuel remplace par un autre (renommage d'une fiche, reunion de deux fiches): les lignes de
     * liste de courses et les prix du jour qui le designaient suivent le nouveau, sa photo aussi si
     * l'autre n'en a pas, puis il est archive. Sans cela, une ligne de liste resterait accrochee a un nom
     * usuel archive et s'afficherait « hors catalogue », sans prix.
     */
    public function replaceGroup(CourseProductGroup $from, CourseProductGroup $to): void
    {
        if ($from === $to) {
            return;
        }
        // Le nom usuel d'arrivee peut venir d'etre cree: il doit exister en base avant les mises a jour.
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
    }

    /** Vrai si ce nom usuel regroupe encore un article actif autre que celui-ci. */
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
