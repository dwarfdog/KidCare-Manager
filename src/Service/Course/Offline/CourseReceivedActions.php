<?php

namespace App\Service\Course\Offline;

use App\Doctrine\WriteTransaction;
use App\Entity\CourseOfflineAction;
use App\Entity\User;
use App\Repository\CourseOfflineActionRepository;
use App\Service\Course\CourseShopListEditor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un enregistrement fait en ligne que l'appareil gardera si la reponse se perd (prix vu en rayon, reglages d'une fiche,
 * article corrige ou supprime): l'ecran lui donne un identifiant (en-tete HEADER, assets/lib/courses_queue.js), retenu
 * ici avec l'enregistrement, dans la meme transaction.
 *
 * Renvoye, ou rejoue par la file (CourseOfflineReplay), il n'est pas refait.
 */
final class CourseReceivedActions
{
    public const HEADER = 'X-Maisonnee-Action';

    public function __construct(
        private readonly CourseOfflineActionRepository $actions,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param string               $op  nom de l'action dans la file (CourseOfflineReplay)
     * @param callable(): Response $do  l'enregistrement; seule une reponse reussie est retenue
     * @param string|null          $key cle de la fiche visee: si la reponse en donne une autre, la suite de la file la suit
     */
    public function once(User $user, Request $request, string $op, callable $do, ?string $key = null): Response
    {
        $id = trim((string) $request->headers->get(self::HEADER, ''));
        if ($id === '' || strlen($id) > 40) {
            return $do();
        }
        // Ouverte avant de chercher l'action: la meme, envoyee deux fois en meme temps, n'est faite que par la premiere.
        $connection = $this->entityManager->getConnection();
        WriteTransaction::begin($connection);
        try {
            $known = $this->actions->knownAmong($user, [$id])[$id] ?? null;
            if ($known !== null) {
                $connection->commit();
                $answer = $known->getResult()['answer'] ?? [];

                return new JsonResponse(['ok' => true, 'message' => 'Déjà enregistré : rien n\'a été fait une seconde fois.'] + (is_array($answer) ? $answer : []));
            }
            $response = $do();
            if ($response->isSuccessful()) {
                $data = json_decode((string) $response->getContent(), true);
                $answer = array_intersect_key(is_array($data) ? $data : [], ['key' => 1, 'gone' => 1, 'redirect' => 1, 'kind' => 1, 'until' => 1]);
                $moved = $key !== null && is_string($answer['key'] ?? null) && $answer['key'] !== $key;
                $this->entityManager->persist((new CourseOfflineAction())
                    ->setUser($user)
                    ->setActionId($id)
                    ->setOp($op)
                    ->setMadeAtMs(CourseShopListEditor::nowMs())
                    ->setOutcome(CourseOfflineAction::APPLIED)
                    ->setResult(['answer' => $answer] + ($moved ? ['map' => [$key => $answer['key']]] : [])));
                $this->entityManager->flush();
            }
            $connection->commit();
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $error;
        }

        return $response;
    }
}
