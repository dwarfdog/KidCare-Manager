<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\BankOperationsWrite;
use App\Service\Course\CourseQueue;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;

/**
 * Verrou des actions qui ecrivent des operations de la Banque (attribut BankOperationsWrite): celui des ecritures de
 * tickets du compte, car un ticket confirme lit et ecrit l'operation qui le paie. Il est pris avant l'action, donc
 * avant le chargement de l'operation: les controles portent sur l'etat laisse par l'ecriture precedente. Il est rendu a
 * la fin de la requete, une fois tout enregistre.
 *
 * Un verrou reste pris: rien n'est ecrit, et la page rendue garde les champs envoyes pour les renvoyer tels quels.
 */
final class BankOperationsWriteSubscriber implements EventSubscriberInterface, ResetInterface
{
    public const MESSAGE = 'Un ticket de courses ou une opération de la Banque est en cours d\'enregistrement ailleurs (autre onglet, autre appareil) : rien n\'a été enregistré. Réessayez dans un instant.';

    private const WAIT = 10.0;

    private ?LockInterface $held = null;

    public function __construct(
        private readonly CourseQueue $queue,
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urls,
        private readonly Environment $twig,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => 'onController',
            KernelEvents::FINISH_REQUEST => 'onFinish',
        ];
    }

    public function onController(ControllerEvent $event): void
    {
        $write = $event->getAttributes(BankOperationsWrite::class)[0] ?? null;
        $request = $event->getRequest();
        if (!$write instanceof BankOperationsWrite || !$event->isMainRequest() || $request->isMethodSafe()) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }
        $lock = $this->queue->receiptsWriteLock($user);
        if (CourseQueue::waitFor($lock, self::WAIT)) {
            $this->held = $lock;

            return;
        }
        if ($write->required) {
            $event->setController(fn (): Response => $this->busy($request));
        }
    }

    public function onFinish(FinishRequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->reset();
        }
    }

    public function reset(): void
    {
        $this->held?->release();
        $this->held = null;
    }

    private function busy(Request $request): Response
    {
        if ($request->isXmlHttpRequest() || str_contains((string) $request->headers->get('Accept'), 'application/json')) {
            return new JsonResponse(['error' => self::MESSAGE], Response::HTTP_CONFLICT);
        }
        $referer = (string) $request->headers->get('Referer');
        $back = str_starts_with($referer, $request->getSchemeAndHttpHost() . '/') ? $referer : $this->urls->generate('app_bank_index');

        return new Response($this->twig->render('bank/busy.html.twig', [
            'message' => self::MESSAGE,
            'action' => $request->getRequestUri(),
            'fields' => self::fields($request->request->all()),
            'back' => $back,
        ]), Response::HTTP_CONFLICT);
    }

    /**
     * Champs envoyes, a plat, avec le nom qu'ils ont dans le formulaire (« lignes[0][montant] »).
     *
     * @param array<array-key, mixed> $values
     *
     * @return list<array{name: string, value: string}>
     */
    private static function fields(array $values, string $prefix = ''): array
    {
        $fields = [];
        foreach ($values as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';
            if (is_array($value)) {
                array_push($fields, ...self::fields($value, $name));
            } else {
                $fields[] = ['name' => $name, 'value' => (string) $value];
            }
        }

        return $fields;
    }
}
