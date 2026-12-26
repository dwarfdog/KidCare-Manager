<?php

namespace App\Tests\Support;

use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\CourseOffer;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Des prix et des offres inventes pour « Bonnes affaires » (CourseDealsTest et tests/e2e/shop-panels.spec.js).
 *
 * Montres: Lessive (prix le plus bas), Comte (offre, autre marque), Jus (offre, moins cher ailleurs), Miel (offre a
 * venir).
 */
final class DealsFixture
{
    /** @var array<string, CourseStore> */
    public array $stores = [];

    /** @var array<string, CourseProductGroup> */
    public array $types = [];

    /** @var array<string, CourseProduct> */
    public array $articles = [];

    private CourseCategory $family;

    public function __construct(private readonly EntityManagerInterface $manager, private readonly BankEncryptionService $encryption, CourseCategorySeeder $seeder, private readonly User $user)
    {
        if ($manager->getRepository(BankCategory::class)->findOneBy(['user' => $user, 'name' => 'Alimentation']) === null) {
            $manager->persist((new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE));
            $manager->flush();
        }
        $seeder->ensureForUser($user);
        $this->family = Readable::one($manager->getRepository(CourseCategory::class), 'name', 'Épicerie salée', ['user' => $user]) ?? throw new \LogicException('Famille absente.');
        foreach (['Auchan' => true, 'Super U' => true, 'Carrefour' => false] as $chain => $usual) {
            $this->stores[$chain] = (new CourseStore())->setUser($user)->setEncryptedName($this->secret($chain . ' Exempleville'))->setChain($chain)->setCountry('FR')->setUsual($usual);
            $manager->persist($this->stores[$chain]);
        }

        // 11,00 puis 10,50 €/kg; offre a 8,90 €/kg sur une marque jamais achetee, avec une condition.
        $this->type('Comté', 'kg');
        $this->article('comte', 'Comté', 'Entremont', 250, 'g');
        $this->article('juraflore', 'Comté', 'Juraflore', 500, 'g');
        $this->buy('comte', 'Auchan', 40, 2.75);
        $this->buy('comte', 'Super U', 12, 2.625);
        $this->offer('juraflore', 'Auchan', -1, 5, 4.45, 'pour 2 achetés');

        // Offre a 1,80 €/l, mais une autre marque reste a 1,20 €/l dans le meme magasin.
        $this->type('Jus d\'orange', 'l');
        $this->article('andros', 'Jus d\'orange', 'Andros', 1, 'l');
        $this->article('jusU', 'Jus d\'orange', 'Marque U', 1, 'l');
        $this->buy('andros', 'Auchan', 30, 2.0);
        $this->buy('andros', 'Auchan', 8, 2.0);
        $this->shelf('jusU', 'Super U', 3, 1.2);
        $this->offer('andros', 'Super U', 0, 3, 1.8);

        // 4,00 puis 4,20 €/l; vue a 3,30 €/l il y a 5 jours: le plus bas des 12 mois, 21 % sous le dernier prix paye.
        $this->type('Lessive', 'l');
        $this->article('skip', 'Lessive', 'Skip', 3, 'l');
        $this->buy('skip', 'Auchan', 100, 12.0);
        $this->buy('skip', 'Auchan', 50, 12.6);
        $this->buy('skip', 'Super U', 20, 12.6);
        $this->shelf('skip', 'Auchan', 5, 9.9);

        // Dernier achat en promotion: le repere est le prix normal, 12,00 €/kg. Offre dans deux jours.
        $this->type('Miel', 'kg');
        $this->article('miel', 'Miel', 'Lune de Miel', 500, 'g');
        $this->buy('miel', 'Auchan', 45, 6.0);
        $this->buy('miel', 'Auchan', 15, 6.0, 1.0);
        $this->offer('miel', 'Super U', 2, 9, 5.0);

        // Jamais montres: contenu inconnu; achete un seul jour; magasin hors des habitudes; offre finie.
        $this->type('Moutarde', 'kg');
        $this->article('moutarde', 'Moutarde', 'Maille');
        $this->buy('moutarde', 'Auchan', 45, 2.0);
        $this->buy('moutarde', 'Auchan', 15, 2.0);
        $this->offer('moutarde', 'Auchan', -1, 5, 1.0);
        $this->type('Sirop', 'l');
        $this->article('sirop', 'Sirop', 'Teisseire', 1, 'l');
        $this->buy('sirop', 'Auchan', 15, 3.0);
        $this->offer('sirop', 'Auchan', -1, 5, 1.0);
        $this->type('Biscuits', 'kg');
        $this->article('biscuits', 'Biscuits', 'Lu', 200, 'g');
        $this->buy('biscuits', 'Auchan', 45, 2.0);
        $this->buy('biscuits', 'Auchan', 15, 2.0);
        $this->offer('biscuits', 'Carrefour', -1, 5, 1.0);
        $this->offer('biscuits', 'Auchan', -9, -1, 1.0);
        $manager->flush();
    }

    private function type(string $name, string $compare): void
    {
        $this->types[$name] = (new CourseProductGroup())->setUser($this->user)->setEncryptedName($this->secret($name))->setCompare($compare);
        $this->manager->persist($this->types[$name]);
    }

    private function article(string $key, string $type, string $brand, ?float $quantity = null, ?string $unit = null): void
    {
        $this->articles[$key] = (new CourseProduct())->setUser($this->user)->setEncryptedName($this->secret(mb_strtoupper($type . ' ' . $brand)))->setEncryptedBrand($this->secret($brand))->setCategory($this->family)
            ->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($this->types[$type])->setPackageQuantity($quantity)->setContentUnit($unit);
        $this->manager->persist($this->articles[$key]);
    }

    public function buy(string $article, string $store, int $ago, float $price, float $discount = 0.0): void
    {
        $product = $this->articles[$article];
        $receipt = (new CourseReceipt())->setUser($this->user)->setStore($this->stores[$store])->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('today -' . $ago . ' days'))->setTotalAmount($price - $discount);
        $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->secret('ARTICLE'))->setProduct($product)->setCategory($product->getCategory())->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($price)->setLineTotal($price)->setDiscountAmount($discount)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        $receipt->markConfirmed();
        $this->manager->persist($receipt);
    }

    public function shelf(string $article, string $store, int $ago, float $price): void
    {
        $this->observation($article, $store, $ago, $price, CoursePriceObservation::SOURCE_SHELF);
    }

    public function observation(string $article, string $store, int $ago, float $price, string $source): void
    {
        $this->manager->persist((new CoursePriceObservation())->setUser($this->user)->setProduct($this->articles[$article])->setStore($this->stores[$store])->setSource($source)->setObservedOn(new \DateTime('today -' . $ago . ' days'))->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($price));
    }

    /** @param int $from debut, en jours a partir d'aujourd'hui */
    public function offer(string $article, string $store, int $from, int $to, float $price, ?string $note = null): void
    {
        $day = static fn (int $in): \DateTime => (new \DateTime('today'))->modify(sprintf('%+d days', $in));
        $this->manager->persist((new CourseOffer())->setUser($this->user)->setProduct($this->articles[$article])->setStore($this->stores[$store])->setUnitPrice($price)->setUnit(CourseProduct::UNIT_PIECE)->setStartsOn($day($from))->setEndsOn($day($to))->setNote($note));
    }

    private function secret(string $text): string
    {
        return (string) $this->encryption->encrypt($text);
    }
}
