<?php

namespace App\Tests\Functional;

use App\Entity\CourseProduct;
use App\Form\CourseProductType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/**
 * Formulaire d'un produit: un contenu sans unite est refuse.
 *
 * Vider le contenu en laissant l'unite reste permis: c'est ainsi qu'il se retire (CourseProductResearchTest). Le
 * contenu ne se donne qu'en poids ou en volume, un nombre de pieces se saisit dans « Nombre d'unités dans le paquet »,
 * et le formulaire n'a pas de champ d'unite de comparaison (elle se regle sur la fiche du type).
 */
final class CourseProductContentTest extends KernelTestCase
{
    public function testQuantityWithoutUnitIsRefused(): void
    {
        $form = $this->submit('500', '');
        self::assertFalse($form->isValid());
        self::assertCount(1, $form->get('contentUnit')->getErrors());
        self::assertCount(0, $form->get('unitQuantity')->getErrors());
    }

    public function testAnEmptiedQuantityWithItsUnitLeftIsAccepted(): void
    {
        self::assertTrue($this->submit('', CourseProduct::UNIT_G)->isValid());
    }

    public function testBothOrNeitherAreAccepted(): void
    {
        self::assertTrue($this->submit('500', CourseProduct::UNIT_G)->isValid());
        self::assertTrue($this->submit('', '')->isValid());
        // Un nombre d'unites seul (12 oeufs) se passe de contenu.
        self::assertTrue($this->submit('', '', '12')->isValid());
        self::assertTrue($this->submit('1,15', CourseProduct::UNIT_L, '6')->isValid());
    }

    public function testAContentIsAWeightOrAVolumeAndTheCountIsPositive(): void
    {
        // « pièce » n'est pas une unite de contenu.
        self::assertFalse($this->submit('6', CourseProduct::UNIT_PIECE)->isValid());
        self::assertFalse($this->submit('', '', '0')->isValid());
        self::assertFalse($this->submit('-250', CourseProduct::UNIT_G)->isValid());
        // Un nombre que l'arrondi au millieme ramene a zero est refuse aussi.
        self::assertFalse($this->submit('', '', '0,0004')->isValid());
        self::assertFalse($this->submit('0,0004', CourseProduct::UNIT_G)->isValid());
        self::assertTrue($this->submit('0,001', CourseProduct::UNIT_G)->isValid());
    }

    public function testTheFormHasNoComparisonFieldAndNoFamilyForAnArticleOfAType(): void
    {
        $form = $this->submit('', '');
        self::assertFalse($form->has('compareUnit'));
        self::assertFalse($form->has('packageQuantity'));
        self::assertTrue($form->has('category'));
        self::bootKernel();
        $typed = static::getContainer()->get(FormFactoryInterface::class)->create(CourseProductType::class, null, ['csrf_protection' => false, 'with_family' => false]);
        self::assertFalse($typed->has('category'));
        self::assertFalse($typed->has('subcategory'));
        // « Vendu »: trois choix; une ancienne valeur (g, ml) reste proposee a l'article qui la porte.
        self::assertSame(['piece', 'kg', 'l'], array_values($typed->get('defaultUnit')->getConfig()->getOption('choices')));
        $legacy = static::getContainer()->get(FormFactoryInterface::class)->create(CourseProductType::class, null, ['csrf_protection' => false, 'current_unit' => CourseProduct::UNIT_ML]);
        self::assertContains('ml', $legacy->get('defaultUnit')->getConfig()->getOption('choices'));
    }

    private function submit(string $quantity, string $unit, string $count = ''): FormInterface
    {
        self::bootKernel();
        $form = static::getContainer()->get(FormFactoryInterface::class)->create(CourseProductType::class, null, ['csrf_protection' => false]);
        $form->submit([
            'name' => 'Yaourt nature',
            'defaultUnit' => CourseProduct::UNIT_PIECE,
            'unitCount' => $count,
            'unitQuantity' => $quantity,
            'contentUnit' => $unit,
        ]);

        return $form;
    }
}
