<?php

namespace App\Twig;

use App\Entity\BankTransaction;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Repository\CourseReceiptPaymentRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseUnits;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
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
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /** Lien Google Maps vers la position exacte d'un magasin rattache a un magasin du secteur; null sinon. */
    public static function storeMapUrl(\App\Entity\CourseStore $store): ?string
    {
        if ($store->getOsmRef() === null || $store->getLatitude() === null || $store->getLongitude() === null) {
            return null;
        }

        return 'https://www.google.com/maps/search/?api=1&query=' . number_format($store->getLatitude(), 6, '.', '') . ',' . number_format($store->getLongitude(), 6, '.', '');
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
            new TwigFunction('course_receipts_of', $this->receiptsOf(...)),
            new TwigFunction('course_store_map_url', self::storeMapUrl(...)),
            new TwigFunction('course_content', CourseUnits::content(...)),
            new TwigFunction('course_receipt_store', $this->storeOf(...)),
            new TwigFunction('course_card_url', $this->cardUrl(...)),
            new TwigFunction('course_proposed_price', $this->proposedPrice(...)),
        ];
    }

    /**
     * Ce que devient un prix avec la contenance proposee ("soit 9,16 € / kg"): un chiffre aberrant
     * signale tout de suite une proposition fausse.
     *
     * @param array{quantity: float, unit: string} $content
     */
    public function proposedPrice(float $unitPrice, array $content, string $compareUnit): string
    {
        $compare = CourseUnits::compare($unitPrice, 'piece', $content, null, $compareUnit);

        return $compare !== null ? 'soit ' . CourseUnits::price($compare['price'], $compare['label']) : 'unité différente de celle du produit';
    }

    /** Adresse de la fiche d'un produit: celle de son nom usuel quand il en a un. Un lien qui la porte en data-card-url l'ouvre dans la fenetre. */
    public function cardUrl(CourseProduct $product): string
    {
        $group = $product->getGroup();

        return $this->urls->generate('app_courses_card', ['key' => $group !== null && !$group->isArchived() ? 'g' . $group->getPublicId() : 'p' . $product->getPublicId()]);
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
}
