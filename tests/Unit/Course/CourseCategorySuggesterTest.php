<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseCategory;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySuggester;
use PHPUnit\Framework\TestCase;

/**
 * Classement automatique d'une ligne de ticket: mots courants, puis corrections de l'utilisateur.
 */
final class CourseCategorySuggesterTest extends TestCase
{
    public function testACategoryIsSuggestedFromCommonWordsThenFromWhatTheUserAlreadyClassified(): void
    {
        $encryption = new BankEncryptionService(base64_encode(str_repeat('c', 32)));
        $dairy = $this->category(1, 'Cremerie & Produits laitiers');
        $drinks = $this->category(2, 'Boissons');
        $hygiene = $this->category(3, 'Hygiene & Beaute');
        $pets = $this->category(4, 'Animalerie');

        $categories = $this->createMock(CourseCategoryRepository::class);
        $categories->method('findActiveForUser')->willReturn([$dairy, $drinks, $hygiene, $pets]);
        $lines = $this->createMock(CourseReceiptLineRepository::class);
        // L'utilisateur a deja classe deux fois "KLC ..." en hygiene, et "MONSTER" en boissons.
        $lines->method('findConfirmedForUser')->willReturn([
            $this->line($encryption, 'KLC Allzweckrein.', $hygiene),
            $this->line($encryption, 'KLC Seife sensitiv', $hygiene),
            $this->line($encryption, 'MONSTER ENERGY BTE', $drinks),
        ]);
        $suggester = new CourseCategorySuggester($categories, $lines, $encryption);
        $user = new User();

        // Mots courants, en francais et en allemand, sans tenir compte des accents ni de la casse.
        self::assertSame($dairy, $suggester->suggest($user, 'EMMENTAL RAPE 200G'));
        self::assertSame($dairy, $suggester->suggest($user, 'Zott Sahnejoghurt'));
        self::assertSame($pets, $suggester->suggest($user, 'CROQ.CHAT POISSON PURINA 3KG'));
        // Une consigne allemande va avec les boissons.
        self::assertSame($drinks, $suggester->suggest($user, 'Pfandartikel', CourseReceiptLine::KIND_DEPOSIT));
        // Ce que l'utilisateur a deja classe passe devant: "KLC" seul ne dit rien a la liste de mots.
        self::assertSame($hygiene, $suggester->suggest($user, 'KLC Duschgel'));
        self::assertSame($drinks, $suggester->suggest($user, 'MONSTER ULTRA'));
        // Rien de connu: pas de proposition, et jamais pour une ligne d'ajustement.
        self::assertNull($suggester->suggest($user, 'ARTICLE DIVERS 4711'));
        self::assertNull($suggester->suggest($user, 'Remise fromage', CourseReceiptLine::KIND_ADJUSTMENT));
    }

    /**
     * L'ordre des categories tranche les libelles a deux lectures, et seul ce que l'utilisateur a relu
     * lui-meme apprend quelque chose: ni un ticket confirme sans relecture, ni la categorie de repli.
     */
    public function testProcessedFoodPassesBeforeProduceAndUnreviewedReceiptsTeachNothing(): void
    {
        $encryption = new BankEncryptionService(base64_encode(str_repeat('c', 32)));
        $produce = $this->category(1, 'Fruits & Legumes');
        $drinks = $this->category(2, 'Boissons');
        $sweet = $this->category(3, 'Epicerie sucree');
        $hygiene = $this->category(4, 'Hygiene & Beaute');
        $cleaning = $this->category(5, 'Entretien & Maison');
        $toys = $this->category(6, 'Jouets & Loisirs');
        $baby = $this->category(7, 'Bebe');
        $dairy = $this->category(8, 'Cremerie & Produits laitiers');
        $other = $this->category(9, 'Autres');

        $categories = $this->createMock(CourseCategoryRepository::class);
        $categories->method('findActiveForUser')->willReturn([$produce, $drinks, $sweet, $hygiene, $cleaning, $toys, $baby, $dairy, $other]);
        $automatic = $this->line($encryption, 'Fuet extra', $produce);
        $automatic->getReceipt()?->setAutoConfirmedAt(new \DateTime());
        $lines = $this->createMock(CourseReceiptLineRepository::class);
        $lines->method('findConfirmedForUser')->willReturn([
            // Classe par la machine, jamais relu: n'apprend rien.
            $automatic,
            // Range dans le repli par l'utilisateur: n'apprend rien non plus.
            $this->line($encryption, 'Truc extra', $other),
        ]);
        $suggester = new CourseCategorySuggester($categories, $lines, $encryption);
        $user = new User();

        self::assertSame($drinks, $suggester->suggest($user, 'Pur jus de pomme'));
        self::assertSame($sweet, $suggester->suggest($user, 'Chausson aux pommes'));
        self::assertSame($hygiene, $suggester->suggest($user, 'Savon au lait d\'amande'));
        self::assertSame($produce, $suggester->suggest($user, 'Pomme de terre 2,5kg'));
        self::assertSame($dairy, $suggester->suggest($user, 'Beurre demi-sel'));
        // "couché" n'est pas une couche; un mot-cle long se reconnait colle a un autre mot.
        self::assertSame($toys, $suggester->suggest($user, 'animal en peluche réversible couché'));
        self::assertSame($cleaning, $suggester->suggest($user, 'KLCToilettenpapier'));
        // "extra" figure dans un ticket jamais relu et dans le repli: il ne pese rien.
        self::assertSame($drinks, $suggester->suggest($user, 'Café en grain extra'));
        self::assertNull($suggester->suggest($user, 'Machin extra'));
    }

    private function category(int $id, string $name): CourseCategory
    {
        $category = (new CourseCategory())->setName($name);
        (new \ReflectionProperty(CourseCategory::class, 'id'))->setValue($category, $id);

        return $category;
    }

    private function line(BankEncryptionService $encryption, string $label, CourseCategory $category): CourseReceiptLine
    {
        return (new CourseReceiptLine())->setReceipt(new CourseReceipt())->setEncryptedRawLabel($encryption->encrypt($label) ?? '')->setCategory($category);
    }
}
