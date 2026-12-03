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

        $this->entityManager->persist($product);
        $this->auditLogger->record($user, $isNew ? 'courses.product.create' : 'courses.product.update', 'course_product', $product->getPublicId());

        return $product;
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
        // Les prix publics sont une copie locale: ceux du produit garde suffisent, ils se relisent d'un clic.
        $this->entityManager->createQuery(sprintf('DELETE FROM %s e WHERE e.product = :source AND e.source = :public', CoursePriceObservation::class))->setParameter('source', $source)->setParameter('public', CoursePriceObservation::SOURCE_PUBLIC)->execute();
        // Le releve des prix suit: les achats, les offres et les prix du web de cet article passent a la fiche
        // gardee (sans cela ils restaient sur la fiche archivee, donc ignores).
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
        $left = $source->getGroup();
        $kept = $target->getGroup();
        if ($left !== null && $left !== $kept && !$left->isArchived() && !$this->hasOtherProducts($left, $source)) {
            if ($kept !== null && !$kept->isArchived()) {
                $this->replaceGroup($left, $kept);
            } else {
                $this->entityManager->flush();
                foreach ([CourseShoppingListItem::class, CoursePriceObservation::class] as $class) {
                    $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.group = NULL, e.product = :target WHERE e.group = :from', $class))->setParameter('target', $target)->setParameter('from', $left)->execute();
                }
                $this->priceWriter->touch();
            }
        }
        $this->auditLogger->record($user, 'courses.product.merge', 'course_product', $target->getPublicId(), ['merged' => $source->getPublicId(), 'lines' => $moved]);

        return $moved;
    }

    /**
     * Un nom usuel remplace par un autre (renommage d'une fiche, reunion de deux fiches): les lignes de
     * liste de courses et les prix du jour qui le designaient suivent le nouveau, sa photo aussi si
     * l'autre n'en a pas, puis il est archive. Sans cela, une ligne de liste restait accrochee a un nom
     * usuel archive et s'affichait « hors catalogue », sans prix.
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
