<?php

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

require dirname(__DIR__) . '/bootstrap.php';

/**
 * Un processus a part, lance par CourseReceiptWriteLockTest: ouvre la page d'un ticket, attend que les autres processus
 * en soient au meme point, puis envoie le formulaire donne (JSON sur l'entree) avec le jeton de la page.
 *
 * Ecrit la reponse (JSON).
 *
 *   php tests/Fixtures/post_receipt_process.php <dossier commun> <rang> <nombre de processus>
 */
final class ReceiptPostProcess extends WebTestCase
{
    /** @param list<string> $arguments */
    public static function send(array $arguments): void
    {
        [, $folder, $rank, $count] = $arguments;
        $task = json_decode((string) stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
        $client = self::createClient();
        $user = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['username' => $task['user']]);
        if ($user === null) {
            throw new \RuntimeException('Compte introuvable.');
        }
        $client->loginUser($user);
        $token = $client->request('GET', $task['url'])->filter('form[data-controller~="course-receipt-review"] input[name="_token"]')->attr('value');
        touch($folder . '/pret-' . $rank);
        $end = microtime(true) + 60;
        while (count(glob($folder . '/pret-*') ?: []) < (int) $count && microtime(true) < $end) {
            usleep(1000);
        }
        $client->request('POST', $task['url'], ['_token' => $token] + $task['body']);
        echo "\n" . json_encode(['status' => $client->getResponse()->getStatusCode(), 'location' => $client->getResponse()->headers->get('Location')], JSON_THROW_ON_ERROR);
        self::ensureKernelShutdown();
    }
}

ReceiptPostProcess::send($argv);
