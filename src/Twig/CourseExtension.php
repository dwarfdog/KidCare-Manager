<?php

namespace App\Twig;

use App\Entity\BankTransaction;
use App\Entity\CoursePicture;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Repository\CourseReceiptPaymentRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseDeposits;
use App\Service\Course\CourseUnits;
use App\Service\FrenchNumber;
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
        private readonly CourseArticles $articles,
        private readonly CourseDeposits $deposits,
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
            new TwigFilter('course_unit_word', CourseUnits::word(...)),
            new TwigFilter('course_unit_per', CourseUnits::per(...)),
            new TwigFilter('course_quantity', CourseUnits::quantity(...)),
            new TwigFilter('course_unit_price', CourseUnits::unitPrice(...)),
            // Un prix sans son unite, avec les memes decimales.
            new TwigFilter('course_amount', CourseUnits::amount(...)),
            // Un nombre tel qu'il s'ecrit dans un champ de saisie: « 1,15 », « 250 », chaine vide sans valeur.
            new TwigFilter('course_input_number', static function (float|int|string|null $number): string {
                if ($number === null || $number === '') {
                    return '';
                }
                // Un texte est une saisie: il est rendu tel quel, meme refuse.
                if (is_string($number)) {
                    return FrenchNumber::field($number);
                }
                $text = number_format((float) $number, 3, ',', '');

                return rtrim(rtrim($text, '0'), ',');
            }),
        ];
    }

    /** « de lait », « d'huile », « de haricots »: meme regle que de() dans assets/alpine/shop/shared.js. */
    public static function of(string $name): string
    {
        return (preg_match('/^(?:[aeiouàâäéèêëîïôöùûüœæ]|h(?!a[clmrs]|o[tu]|oma|éris|uit(?!r)))/iu', $name) === 1 ? 'd\'' : 'de ') . $name;
    }

    public function getFunctions(): array
    {
        return [
            // Adresse d'une image gardee; null sans image, ou quand la reference n'est pas un identifiant.
            new TwigFunction('course_picture', fn (?string $ref): ?string => CoursePicture::isReference($ref) ? $this->urls->generate('app_courses_picture', ['publicId' => $ref]) : null),
            new TwigFunction('course_of', self::of(...)),
            new TwigFunction('course_receipts_of', $this->receiptsOf(...)),
            // Total des paiements de tickets rattaches a une operation de la Banque.
            new TwigFunction('course_paid_by', fn (BankTransaction $transaction): float => $transaction->getUser() !== null ? $this->payments->carriedBy($transaction->getUser(), $transaction) : 0.0),
            new TwigFunction('course_store_map_url', self::storeMapUrl(...)),
            new TwigFunction('course_content', CourseUnits::content(...)),
            // Un article nomme partout de la meme facon: « Marque · précision · contenu »; son contenu seul:
            // « 6 × 1,15 l ».
            new TwigFunction('course_article', $this->articles->label(...)),
            // Le libelle de sa fiche, quand ce nom ne le dit pas.
            new TwigFunction('course_card_name', $this->articles->cardName(...)),
            new TwigFunction('course_pack', $this->articles->pack(...)),
            new TwigFunction('course_precision', $this->articles->precision(...)),
            new TwigFunction('course_plural', CourseUnits::plural(...)),
            // Les champs du contenu d'un article (nombre d'unites x contenu d'une unite) et la proposition de Claude a
            // montrer a cote.
            new TwigFunction('course_content_fields', $this->articles->fields(...)),
            new TwigFunction('course_content_proposal', $this->articles->proposal(...)),
            // La consigne que les tickets laissent penser (a cote du champ, jamais dedans), et le prix consigne
            // comprise.
            new TwigFunction('course_deposit_proposal', $this->deposits->proposal(...)),
            new TwigFunction('course_price', CourseUnits::price(...)),
            new TwigFunction('course_price_with_deposit', CourseDeposits::withDeposit(...)),
            new TwigFunction('course_receipt_store', $this->storeOf(...)),
            new TwigFunction('course_card_url', $this->cardUrl(...)),
            new TwigFunction('course_proposed_price', $this->proposedPrice(...)),
        ];
    }

    /**
     * Ce que devient un prix avec la contenance proposee ("soit 9,16 € / kg"): un chiffre aberrant
     * signale tout de suite une proposition fausse.
     *
     * @param array{quantity?: float, unit?: string, count?: float, label?: ?string} $content contenu propose (poids ou volume total), et nombre d'unites pour une comparaison a l'unite
     */
    public function proposedPrice(float $unitPrice, array $content, string $compareUnit): string
    {
        $total = isset($content['quantity'], $content['unit']) && $content['quantity'] > 0 ? ['quantity' => (float) $content['quantity'], 'unit' => (string) $content['unit']] : null;
        $compare = CourseUnits::compare($unitPrice, 'piece', $total, isset($content['count']) ? (float) $content['count'] : null, $compareUnit, $content['label'] ?? null);

        return $compare !== null ? 'soit ' . CourseUnits::price($compare['price'], $compare['label']) : 'unité différente de celle de l\'article';
    }

    /**
     * Adresse de la fiche d'un produit: celle de son nom usuel quand il en a un. Un lien qui la porte en data-card-url
     * l'ouvre dans la fenetre.
     */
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
