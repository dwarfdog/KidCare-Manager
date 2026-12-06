<?php

namespace App\Tests\Functional;

use App\Entity\CourseProduct;
use App\Form\CourseProductType;
use App\Service\Course\CourseProductManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/**
 * Fiche produit: une contenance sans unité est refusée. Vider la contenance en laissant l'unité
 * reste permis: c'est ainsi qu'on la retire (CourseProductResearchTest).
 */
final class CourseProductContentTest extends KernelTestCase
{
    public function testQuantityWithoutUnitIsRefused(): void
    {
        $form = $this->submit('500', '');
        self::assertFalse($form->isValid());
        self::assertCount(1, $form->get('contentUnit')->getErrors());
        self::assertCount(0, $form->get('packageQuantity')->getErrors());
    }

    public function testAnEmptiedQuantityWithItsUnitLeftIsAccepted(): void
    {
        self::assertTrue($this->submit('', CourseProduct::UNIT_G)->isValid());
    }

    public function testBothOrNeitherAreAccepted(): void
    {
        self::assertTrue($this->submit('500', CourseProduct::UNIT_G)->isValid());
        self::assertTrue($this->submit('', '')->isValid());
    }

    private function submit(string $quantity, string $unit): FormInterface
    {
        self::bootKernel();
        $form = static::getContainer()->get(FormFactoryInterface::class)->create(CourseProductType::class, null, ['csrf_protection' => false]);
        $form->submit([
            'name' => 'Yaourt nature',
            'defaultUnit' => CourseProduct::UNIT_PIECE,
            'compareUnit' => CourseProductManager::COMPARE_KEEP,
            'packageQuantity' => $quantity,
            'contentUnit' => $unit,
        ]);

        return $form;
    }
}
