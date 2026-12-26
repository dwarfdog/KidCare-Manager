<?php

namespace App\Service\Course;

use App\Entity\CourseLabelReading;
use App\Entity\CourseOffer;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProductAlias;
use App\Entity\CourseReceipt;
use App\Entity\CourseStore;
use App\Entity\CourseStoreAisle;
use App\Entity\CourseStoreAlias;
use App\Entity\User;
use App\Repository\CourseStoreAliasRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

final class CourseStoreManager
{
    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseAuditLogger $auditLogger,
        private readonly CoursePriceObservationWriter $priceWriter,
        private readonly CourseStoreAliasRepository $aliases,
        private readonly CourseShelfPrices $shelfPrices,
        private readonly CourseReceiptOperationLabel $operationLabels,
    ) {
    }

    public function save(User $user, CourseStore $store, array $data): CourseStore
    {
        $isNew = $store->getId() === null;
        $this->operationLabels->remember($store);
        $store
            ->setUser($user)
            ->setEncryptedName($this->encryption->encrypt((string) ($data['name'] ?? '')) ?? '')
            ->setChain($data['chain'] ?? null)
            ->setEncryptedAddress($this->encryption->encrypt($this->nullableString($data['address'] ?? null)))
            ->setCountry((string) ($data['country'] ?? $store->getCountry()))
            ->setUsual((bool) ($data['usual'] ?? $store->isUsual()));

        $this->entityManager->persist($store);
        $this->auditLogger->record($user, $isNew ? 'courses.store.create' : 'courses.store.update', 'course_store', $store->getPublicId());

        return $store;
    }

    public function archive(User $user, CourseStore $store): void
    {
        $store->archive();
        $this->auditLogger->record($user, 'courses.store.archive', 'course_store', $store->getPublicId());
    }

    /**
     * Fusionne un magasin dans un autre: le meme magasin cree deux fois sous deux noms (l'en-tete du ticket lu de deux
     * facons).
     *
     * Ses tickets, ses offres, ses prix publics, ses prix du jour, ses libelles appris et l'ordre de ses rayons passent
     * a l'autre; son nom devient un en-tete reconnu de l'autre; il est archive. Rien ne change dans la Banque.
     *
     * @return int nombre de tickets repris
     */
    public function merge(User $user, CourseStore $source, CourseStore $target): int
    {
        if ($source === $target || $source->getUser() !== $user || $target->getUser() !== $user) {
            throw new \InvalidArgumentException('Ces deux magasins ne peuvent pas être fusionnés.');
        }
        $this->operationLabels->remember($source);
        $move = fn (string $entity): int => (int) $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.store = :target WHERE e.store = :source', $entity))
            ->setParameter('target', $target)->setParameter('source', $source)->execute();

        $moved = $move(CourseReceipt::class);
        $move(CourseOffer::class);
        $move(CourseLabelReading::class);
        // Le releve des prix suit (achats, offres, prix publics, prix du web): sans cela ses prix resteraient
        // sur le magasin archive, donc ignores.
        $move(CoursePriceObservation::class);
        $this->priceWriter->touch();
        $move(CourseStoreAlias::class);
        // Un libelle deja appris dans le magasin garde y reste; les autres le rejoignent.
        $known = array_column($this->entityManager->createQuery(sprintf('SELECT a.textKey AS label FROM %s a WHERE a.store = :target', CourseProductAlias::class))->setParameter('target', $target)->getArrayResult(), 'label');
        if ($known !== []) {
            $this->entityManager->createQuery(sprintf('DELETE FROM %s a WHERE a.store = :source AND a.textKey IN (:known)', CourseProductAlias::class))->setParameter('source', $source)->setParameter('known', $known)->execute();
        }
        $move(CourseProductAlias::class);
        // L'ordre des rayons appris suit de la meme facon: une famille deja classee dans le magasin garde y
        // garde son rang, les autres le rejoignent (sans cela l'ordre appris sous l'autre nom serait perdu).
        $ranked = array_column($this->entityManager->createQuery(sprintf('SELECT IDENTITY(a.category) AS category FROM %s a WHERE a.store = :target', CourseStoreAisle::class))->setParameter('target', $target)->getArrayResult(), 'category');
        if ($ranked !== []) {
            $this->entityManager->createQuery(sprintf('DELETE FROM %s a WHERE a.store = :source AND IDENTITY(a.category) IN (:ranked)', CourseStoreAisle::class))->setParameter('source', $source)->setParameter('ranked', $ranked)->execute();
        }
        $move(CourseStoreAisle::class);

        // Le nom du magasin fusionne devient un en-tete reconnu du magasin garde.
        $label = CourseStoreAlias::normalize($this->name($source));
        $exists = $label === '' || $this->aliases->findOneForUserByLabel($user, $label) !== null;
        if (!$exists) {
            $this->entityManager->persist((new CourseStoreAlias())->setUser($user)->setStore($target)->setNormalizedLabel($label));
        }
        if ($target->getOsmRef() === null && $source->getOsmRef() !== null) {
            $target->setOsmRef($source->getOsmRef())->setPosition($source->getLatitude(), $source->getLongitude());
        }
        // C'est le meme magasin: s'il etait un magasin d'habitude sous l'un de ses deux noms, il le reste.
        if ($source->isUsual()) {
            $target->setUsual(true);
        }
        $source->archive();
        $this->shelfPrices->dropRepeats($user, null, $target);
        $this->auditLogger->record($user, 'courses.store.merge', 'course_store', $target->getPublicId(), ['merged' => $source->getPublicId(), 'receipts' => $moved]);

        return $moved;
    }

    public function name(CourseStore $store): string
    {
        return $this->encryption->decrypt($store->getEncryptedName());
    }

    public function address(CourseStore $store): ?string
    {
        $address = $store->getEncryptedAddress();

        return $address !== null ? $this->encryption->decrypt($address) : null;
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
