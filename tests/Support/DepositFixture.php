<?php

namespace App\Tests\Support;

use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Des boissons inventees et leurs consignes, a ajouter au catalogue invente (CatalogueFixture): une bouteille, un pack
 * de six, un jus dont la consigne n'a pas la meme quantite, une eau suivie de deux consignes.
 */
final class DepositFixture
{
    /** @var array<string, CourseProduct> */
    public array $articles = [];

    public CourseReceipt $receipt;

    public function __construct(public EntityManagerInterface $manager, private readonly BankEncryptionService $encryption, public User $user, CatalogueFixture $catalogue)
    {
        $drinks = Readable::one($manager->getRepository(CourseCategory::class), 'name', 'Boissons', ['user' => $user]);
        foreach (['bouteille' => ['Cola', 'COLA 1L', 1000, null], 'pack' => ['Cola', 'COLA PACK 6X50CL', 3000, 6], 'jus' => ['Jus', 'JUS POMME 1L', 1000, null], 'eau' => ['Eau', 'EAU GAZEUSE 1L', 1000, null]] as $key => [$type, $label, $content, $count]) {
            $group = $manager->getRepository(CourseProductGroup::class)->find($this->types[$type] ?? 0) ?? (new CourseProductGroup())->setUser($user)->setEncryptedName($this->secret($type))->setCompare('l');
            $manager->persist($group);
            $manager->flush();
            $this->types[$type] = (int) $group->getId();
            $this->articles[$key] = (new CourseProduct())->setUser($user)->setEncryptedName($this->secret($label))->setCategory($drinks)->setGroup($group)->setDefaultUnit(CourseProduct::UNIT_PIECE)->setPackageQuantity($content)->setContentUnit('ml')->setUnitCount($count);
            $manager->persist($this->articles[$key]);
        }
        $deposit = CourseReceiptLine::KIND_DEPOSIT;
        $this->receipt = $this->receipt($catalogue, [
            ['COLA 1L', 2, 2.00, 'bouteille'], ['Pfandartikel', 2, 0.50, $deposit],
            ['COLA PACK 6X50CL', 1, 3.60, 'pack'], ['PFAND', 6, 1.50, $deposit],
            ['JUS POMME 1L', 1, 1.20, 'jus'], ['PFAND', 3, 0.75, $deposit],
            ['EAU GAZEUSE 1L', 1, 0.80, 'eau'], ['PFAND', 1, 0.15, $deposit], ['PFAND KASTEN', 1, 3.10, $deposit],
        ]);
        $manager->flush();
    }

    /** @var array<string, int> */
    private array $types = [];

    /**
     * @param list<array{string, int, float, string}> $rows libelle, quantite, total, article (cle) ou nature de la ligne
     */
    public function receipt(CatalogueFixture $catalogue, array $rows): CourseReceipt
    {
        $receipt = (new CourseReceipt())->setUser($this->user)->setStore($catalogue->stores['Kaufland'])->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('today'))->setTotalAmount(array_sum(array_column($rows, 2)));
        foreach ($rows as [$label, $quantity, $total, $what]) {
            $product = $this->articles[$what] ?? null;
            $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->secret($label))->setKind($product !== null ? CourseReceiptLine::KIND_PRODUCT : $what)->setProduct($product)
                ->setCategory($what === CourseReceiptLine::KIND_ADJUSTMENT ? null : $this->articles['bouteille']->getCategory())->setQuantity($quantity)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(round($total / $quantity, 4))->setLineTotal($total)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $receipt->markConfirmed();
        $this->manager->persist($receipt);
        $this->manager->flush();

        return $receipt;
    }

    private function secret(string $text): string
    {
        return (string) $this->encryption->encrypt($text);
    }
}
