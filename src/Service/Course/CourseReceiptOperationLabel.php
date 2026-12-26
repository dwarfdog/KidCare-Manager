<?php

namespace App\Service\Course;

use App\Entity\BankTransaction;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseStore;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Libelle qu'un ticket ecrit sur l'operation qu'il cree dans la Banque.
 *
 * Il depend du nom du magasin. L'operation garde a part le libelle ecrit (BankTransaction::getEncryptedReceiptLabel()):
 * un libelle saisi dans la Banque s'en distingue encore quand le magasin a change de nom.
 */
final class CourseReceiptOperationLabel
{
    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function of(?CourseStore $store, ?\DateTimeInterface $date): string
    {
        return self::named($store !== null ? $this->encryption->decrypt($store->getEncryptedName()) : '', $date);
    }

    public static function named(string $storeName, ?\DateTimeInterface $date): string
    {
        return sprintf('Courses - %s', $storeName !== '' ? $storeName : $date?->format('d/m/Y'));
    }

    public function write(BankTransaction $transaction, string $label): void
    {
        $transaction->setEncryptedLabel($this->encryption->encrypt($label) ?? '');
        $transaction->setEncryptedReceiptLabel($this->encryption->encrypt($label));
    }

    /** Libelle ecrit par le ticket; $default quand l'operation ne le garde pas (creee avant l'ajout de cette colonne). */
    public function written(BankTransaction $transaction, string $default): string
    {
        $label = $transaction->getEncryptedReceiptLabel();

        return $label !== null ? $this->encryption->decrypt($label) : $default;
    }

    /**
     * A appeler avant de changer le nom du magasin ou de donner ses tickets a un autre: note le libelle ecrit sur les
     * operations creees par ses tickets qui ne le gardent pas encore. Un libelle different de celui du ticket a ete
     * saisi dans la Banque: rien n'est note.
     */
    public function remember(CourseStore $store): void
    {
        if ($store->getId() === null) {
            return;
        }
        $payments = $this->entityManager->createQuery(sprintf('SELECT p, t, r FROM %s p JOIN p.bankTransaction t JOIN p.receipt r WHERE r.store = :store AND p.attachedExisting = false AND t.encryptedReceiptLabel IS NULL', CourseReceiptPayment::class))
            ->setParameter('store', $store)
            ->getResult();
        foreach ($payments as $payment) {
            $transaction = $payment->getBankTransaction();
            $label = $this->of($store, $payment->getReceipt()?->getPurchaseDate());
            if ($transaction !== null && $this->encryption->decrypt($transaction->getEncryptedLabel()) === $label) {
                $transaction->setEncryptedReceiptLabel($this->encryption->encrypt($label));
            }
        }
    }
}
