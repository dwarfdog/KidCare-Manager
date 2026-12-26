<?php

namespace App\Tests\Unit\Course;

use App\Entity\User;
use App\Service\Course\CoursePendingUploadStore;
use App\Service\DocumentEncryptionService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Envoi d'un ticket garde une heure en attente d'une decision: le fichier et ce qui l'accompagne (nom d'origine,
 * compte, contexte) sont chiffres sur le disque.
 */
final class CoursePendingUploadStoreTest extends KernelTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->directory = sys_get_temp_dir() . '/course_pending_test_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->directory);
        parent::tearDown();
    }

    public function testNothingAboutAPendingUploadIsLeftInClearOnTheDisk(): void
    {
        $encryption = static::getContainer()->get(DocumentEncryptionService::class);
        $store = new CoursePendingUploadStore($encryption, $this->directory);
        $owner = $this->account(7);
        $source = (string) tempnam(sys_get_temp_dir(), 'ticket_');
        file_put_contents($source, 'contenu inventé du ticket');

        $token = $store->keep($owner, new UploadedFile($source, 'Ticket de Jean Dupont.pdf', 'application/pdf', null, true), ['account' => '12', 'profile' => null]);
        @unlink($source);
        $meta = (string) file_get_contents($this->directory . '/' . $token . '.json');
        self::assertStringStartsWith('v1:', $meta);
        foreach (['Dupont', 'user', 'account', 'pdf'] as $clear) {
            self::assertStringNotContainsString($clear, $meta);
        }
        self::assertStringNotContainsString('contenu', (string) file_get_contents($this->directory . '/' . $token . '.bin'));

        // Un autre compte ne le reprend pas; son proprietaire, si, une seule fois.
        self::assertNull($store->take($this->account(8), $token));
        $taken = $store->take($owner, $token);
        self::assertNotNull($taken);
        self::assertSame(['Ticket de Jean Dupont.pdf', 'contenu inventé du ticket', ['account' => '12', 'profile' => null]], [$taken['file']->getClientOriginalName(), file_get_contents($taken['file']->getPathname()), $taken['context']]);
        @unlink($taken['file']->getPathname());
        self::assertNull($store->take($owner, $token));

        // Un envoi garde en clair (une heure au plus) se reprend encore.
        $old = str_repeat('ab', 16);
        file_put_contents($this->directory . '/' . $old . '.bin', $encryption->encrypt('ancien contenu'));
        file_put_contents($this->directory . '/' . $old . '.json', json_encode(['user' => 7, 'name' => 'ancien.pdf', 'mime' => 'application/pdf', 'context' => ['account' => '3']]));
        $taken = $store->take($owner, $old);
        self::assertNotNull($taken);
        self::assertSame(['ancien.pdf', 'ancien contenu', ['account' => '3']], [$taken['file']->getClientOriginalName(), file_get_contents($taken['file']->getPathname()), $taken['context']]);
        @unlink($taken['file']->getPathname());
    }

    /**
     * Le menage de toutes les cinq minutes ne laisse rien au-dela d'une heure; la suppression d'un compte emporte ses
     * envois.
     */
    public function testExpiredUploadsAreErasedAndADeletedAccountLeavesNone(): void
    {
        $store = new CoursePendingUploadStore(static::getContainer()->get(DocumentEncryptionService::class), $this->directory);
        $keep = function (int $account) use ($store): string {
            $source = (string) tempnam(sys_get_temp_dir(), 'ticket_');
            file_put_contents($source, 'contenu inventé');
            $token = $store->keep($this->account($account), new UploadedFile($source, 'ticket.pdf', 'application/pdf', null, true), []);
            @unlink($source);

            return $token;
        };
        [$leaving, $staying] = [$keep(7), $keep(8)];
        $old = str_repeat('cd', 16);
        file_put_contents($this->directory . '/' . $old . '.bin', 'x');
        file_put_contents($this->directory . '/' . $old . '.json', json_encode(['user' => 7, 'name' => 'ancien.pdf']));

        $store->discardAllFor(7);
        foreach ([$leaving, $old] as $token) {
            self::assertSame([], glob($this->directory . '/' . $token . '.*'));
        }
        self::assertCount(2, glob($this->directory . '/' . $staying . '.*') ?: []);

        foreach (glob($this->directory . '/' . $staying . '.*') ?: [] as $path) {
            touch($path, time() - 3700);
        }
        $store->purge();
        self::assertSame([], glob($this->directory . '/*'));
    }

    private function account(int $id): User
    {
        $user = (new User())->setUsername('compte' . $id);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }
}
