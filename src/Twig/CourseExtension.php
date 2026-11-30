<?php

namespace App\Twig;

use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Repository\CourseReceiptPaymentRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseUnits;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Aides d'affichage de la partie Courses: quantites et prix a l'unite, ticket porte par une operation.
 */
final class CourseExtension extends AbstractExtension
{
    public function __construct(
        private readonly CourseReceiptPaymentRepository $payments,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('course_unit', CourseUnits::label(...)),
            new TwigFilter('course_quantity', CourseUnits::quantity(...)),
            new TwigFilter('course_unit_price', CourseUnits::unitPrice(...)),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('course_receipt_of', $this->receiptOf(...)),
            new TwigFunction('course_receipts_of', $this->receiptsOf(...)),
            new TwigFunction('course_content', CourseUnits::content(...)),
            new TwigFunction('course_receipt_store', $this->storeOf(...)),
        ];
    }

    /** Nom du magasin d'un ticket: le magasin choisi, sinon l'en-tete lu sur le ticket; null sans l'un ni l'autre. */
    public function storeOf(CourseReceipt $receipt): ?string
    {
        $name = $receipt->getStore() !== null
            ? $this->encryption->decrypt($receipt->getStore()->getEncryptedName())
            : $this->encryption->decrypt($receipt->getEncryptedStoreNameGuess());

        return trim($name) !== '' ? trim($name) : null;
    }

    /**
     * Tickets de courses (non archives) que porte cette operation de la Banque: plusieurs quand deux
     * commandes ont ete reglees en une fois.
     *
     * @return list<CourseReceipt>
     */
    public function receiptsOf(BankTransaction $transaction): array
    {
        $user = $transaction->getUser();
        if ($user === null || $transaction->getId() === null) {
            return [];
        }
        $receipts = [];
        foreach ($this->payments->findForTransaction($user, $transaction) as $payment) {
            if ($payment->getReceipt() !== null) {
                $receipts[$payment->getReceipt()->getPublicId()] = $payment->getReceipt();
            }
        }

        return array_values($receipts);
    }

    /** Ticket de courses (non archive) que porte cette operation de la Banque, s'il y en a un. */
    public function receiptOf(BankTransaction $transaction): ?CourseReceipt
    {
        $user = $transaction->getUser();
        if ($user === null || $transaction->getId() === null) {
            return null;
        }

        return $this->payments->findOneForTransaction($user, $transaction)?->getReceipt();
    }
}
