<?php

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Tous les formulaires de l'application (src/Form), envoyes vides puis avec des espaces: le formulaire repond par ses
 * messages, jamais par une erreur. Un formulaire ajoute plus tard y entre de lui-meme.
 */
final class EmptyFormFieldsTest extends KernelTestCase
{
    private static bool $created = false;

    /** @return iterable<string, array{class-string<AbstractType<mixed>>}> */
    public static function types(): iterable
    {
        foreach (glob(dirname(__DIR__, 2) . '/src/Form/*Type.php') ?: [] as $path) {
            /** @var class-string<AbstractType<mixed>> $class */
            $class = 'App\\Form\\' . basename($path, '.php');
            yield basename($path, '.php') => [$class];
        }
    }

    /**
     * @dataProvider types
     *
     * @param class-string<AbstractType<mixed>> $class
     */
    public function testAnEmptyFieldNeverStopsTheForm(string $class): void
    {
        // Les controles d'unicite lisent la base, qu'aucun de ces cas ne modifie: une creation suffit.
        if (!self::$created) {
            $manager = static::getContainer()->get(EntityManagerInterface::class);
            $schemaTool = new SchemaTool($manager);
            $schemaTool->dropSchema($manager->getMetadataFactory()->getAllMetadata());
            $schemaTool->createSchema($manager->getMetadataFactory()->getAllMetadata());
            self::$created = true;
        }
        $user = (new User())->setUsername('formulaire')->setEmail('formulaire@example.test');
        static::getContainer()->get(TokenStorageInterface::class)->setToken(new PostAuthenticationToken($user, 'main', $user->getRoles()));
        foreach (['', '   '] as $empty) {
            $form = $this->form($class);
            $form->submit(self::filled($form, $empty));
            self::assertTrue($form->isSubmitted());
            foreach (self::texts($form) as $field) {
                $data = $form->getData();
                $name = (string) $field->getPropertyPath();
                if (!is_object($data) || !$field->getConfig()->getMapped() || !method_exists($data, 'set' . ucfirst($name))) {
                    continue;
                }
                $type = (new \ReflectionMethod($data, 'set' . ucfirst($name)))->getParameters()[0]->getType();
                self::assertTrue($type === null || $type->allowsNull() || $field->getData() !== null, sprintf('%s.%s : « empty_data » manque.', $class, $name));
            }
        }
    }

    /**
     * @param class-string<AbstractType<mixed>> $class
     *
     * @return FormInterface<mixed>
     */
    private function form(string $class): FormInterface
    {
        // Les options obligatoires d'un formulaire sont des listes de choix: vides ici.
        $type = static::getContainer()->get('form.registry')->getType($class);
        $options = ['csrf_protection' => false];
        foreach ($type->getOptionsResolver()->getMissingOptions() as $missing) {
            $options[$missing] = [];
        }

        return static::getContainer()->get(FormFactoryInterface::class)->create($class, null, $options);
    }

    /**
     * @param FormInterface<mixed> $form
     *
     * @return array<string, mixed>
     */
    private static function filled(FormInterface $form, string $value): array
    {
        $fields = [];
        foreach ($form as $name => $child) {
            $fields[$name] = count($child) > 0 && $child->getConfig()->getCompound() ? self::filled($child, $value) : $value;
        }

        return $fields;
    }

    /**
     * @param FormInterface<mixed> $form
     *
     * @return list<FormInterface<mixed>>
     */
    private static function texts(FormInterface $form): array
    {
        return array_values(array_filter(iterator_to_array($form), static fn (FormInterface $child): bool => $child->getConfig()->getType()->getInnerType() instanceof \Symfony\Component\Form\Extension\Core\Type\TextType || $child->getConfig()->getType()->getParent()?->getInnerType() instanceof \Symfony\Component\Form\Extension\Core\Type\TextType));
    }
}
