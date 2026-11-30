<?php

namespace App\Service\Course;

use App\Entity\CourseExternalPrice;
use App\Entity\CourseOffer;
use App\Entity\CourseProduct;
use App\Entity\CourseProductAlias;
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
    ) {
    }

    public function save(User $user, CourseProduct $product, array $data): CourseProduct
    {
        $isNew = $product->getId() === null;
        $product
            ->setUser($user)
            ->setEncryptedName($this->encryption->encrypt((string) ($data['name'] ?? '')) ?? '')
            ->setCategory($data['category'] ?? null)
            ->setDefaultUnit((string) ($data['defaultUnit'] ?? CourseProduct::UNIT_PIECE))
            ->setPackageQuantity($data['packageQuantity'] ?? null)
            ->setContentUnit($data['contentUnit'] ?? null)
            ->setBarcode(isset($data['barcode']) ? (string) $data['barcode'] : null)
            ->setEncryptedGermanName(trim((string) ($data['germanName'] ?? '')) !== '' ? $this->encryption->encrypt(trim((string) $data['germanName'])) : null);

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
     * enseigne). Les achats, les libelles appris, les offres et les lignes de liste du premier passent
     * au second, qui recoit aussi le code-barres, le nom allemand et la contenance s'il n'en a pas.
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
        $this->entityManager->createQuery(sprintf('DELETE FROM %s e WHERE e.product = :source', CourseExternalPrice::class))->setParameter('source', $source)->execute();

        if ($target->getBarcode() === null && $source->getBarcode() !== null) {
            $target->setBarcode($source->getBarcode());
            $source->setBarcode(null);
        }
        if ($target->getEncryptedGermanName() === null) {
            $target->setEncryptedGermanName($source->getEncryptedGermanName());
        }
        if ($target->getPackageQuantity() === null && $source->getPackageQuantity() !== null) {
            $target->setPackageQuantity($source->getPackageQuantity())->setContentUnit($source->getContentUnit());
        }
        $source->archive();
        $this->auditLogger->record($user, 'courses.product.merge', 'course_product', $target->getPublicId(), ['merged' => $source->getPublicId(), 'lines' => $moved]);

        return $moved;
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
