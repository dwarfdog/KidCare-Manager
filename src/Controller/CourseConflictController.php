<?php

namespace App\Controller;

use App\Entity\CourseOfflineAction;
use App\Entity\CourseOfflineConflict;
use App\Entity\CourseReceipt;
use App\Form\CourseReceiptUploadType;
use App\Repository\BankAccountRepository;
use App\Repository\CourseImportProfileRepository;
use App\Repository\CourseOfflineActionRepository;
use App\Repository\CourseOfflineConflictRepository;
use App\Service\BankOperationsWrite;
use App\Service\Course\CourseListWrite;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseReadingException;
use App\Service\Course\CourseReceiptImportService;
use App\Service\Course\CourseTimeLimit;
use App\Service\Course\Offline\CourseOfflineConflicts;
use App\Service\Course\Offline\CourseOfflineReplay;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Courses sans reseau, cote serveur, hors liste de courses: l'ecran « Conflits » (ce que les actions faites
 * sans reseau n'ont pas pu faire seules) et la reception d'une photo de ticket gardee sur l'appareil.
 * Le rejeu des actions lui-meme est dans CourseShopController::replay (il rend l'etat des listes).
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CourseConflictController extends AbstractController
{
    use FreesSession;

    private const ULID = '[0-9A-HJKMNP-TV-Z]{26}';

    public function __construct(
        private readonly CourseOfflineConflicts $conflicts,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/conflicts', name: 'conflicts', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('courses/conflicts.html.twig', ['conflicts' => $this->conflicts->open($this->getUser())]);
    }

    /** Nombre de conflits et d'actions refusees qui attendent: lu par le bandeau apres un envoi. */
    #[Route('/conflicts/count', name: 'conflicts_count', methods: ['GET'])]
    public function count(): JsonResponse
    {
        return $this->json(['count' => $this->conflicts->count($this->getUser())], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/conflicts/{publicId}/resolve', name: 'conflict_resolve', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    #[BankOperationsWrite(required: false)]
    #[CourseListWrite(back: 'app_courses_conflicts')]
    public function resolve(string $publicId, Request $request, CourseOfflineConflictRepository $repository): Response
    {
        if (!$this->isCsrfTokenValid('courses_conflict_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide : rechargez la page.');
        }
        $conflict = $repository->findOneForUserByPublicId($this->getUser(), $publicId) ?? throw $this->createNotFoundException('Conflit introuvable.');
        $choice = (string) $request->request->get('choice');
        if (!in_array($choice, [CourseOfflineConflict::MINE, CourseOfflineConflict::THEIRS], true)) {
            throw $this->createNotFoundException('Choix inconnu.');
        }
        $notices = [];
        $error = $this->conflicts->resolve($this->getUser(), $conflict, $choice, $notices);
        if ($error !== null) {
            $this->addFlash('error', 'Ce choix n\'a pas pu être appliqué : ' . $error);
        } elseif (!in_array($conflict->getKind(), CourseOfflineConflict::TO_READ, true)) {
            $this->addFlash('success', $choice === CourseOfflineConflict::MINE ? 'Votre choix a été appliqué.' : 'Rien n\'a été changé sur le serveur.');
            foreach ($notices as $notice) {
                $this->addFlash('info', $notice);
            }
        }

        return $this->redirectToRoute('app_courses_conflicts');
    }

    /**
     * Une photo de ticket prise sans reseau, envoyee par l'appareil au retour du reseau (champs: id, at, file, et
     * bankAccount et profile: le compte et le profil d'import choisis sur « Importer un ticket », s'il y en a; asSent: 1
     * pour une image a garder telle quelle).
     * Memes regles que l'envoi en ligne (formulaire CourseReceiptUploadType, CourseReceiptImportService); le
     * meme fichier deja envoye n'est pas enregistre une seconde fois; une photo deja recue (id) non plus.
     * Reponse: { outcome: applied | rejected, message?, receipt? }: l'appareil retire alors sa copie (« rejected »:
     * photo deja envoyee). Un fichier refuse ou illisible repond 422 { error }: la photo reste sur l'appareil, qui
     * montre la raison.
     */
    #[Route('/offline/receipt', name: 'offline_receipt', methods: ['POST'])]
    public function receipt(Request $request, CourseOfflineActionRepository $actions, CourseReceiptImportService $importService, CourseQueue $queue, BankAccountRepository $accounts, CourseImportProfileRepository $profiles): JsonResponse
    {
        if (!$this->isCsrfTokenValid(CourseShopController::CSRF, (string) $request->headers->get('X-CSRF-Token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide : rechargez la page.');
        }
        $user = $this->getUser();
        if (!CourseOfflineReplay::ownedBy($user, [['account' => $request->request->get('account')]])) {
            // Photo gardee sur l'appareil par un autre compte: elle n'entre pas dans celui-ci.
            return $this->json(['error' => 'Cette photo a été gardée sur cet appareil par un autre compte : elle n\'a pas été enregistrée.', 'account' => false], 409, ['Cache-Control' => 'no-store']);
        }
        $id = trim((string) $request->request->get('id', ''));
        if ($id === '' || strlen($id) > 40) {
            return $this->json(['error' => 'Cet envoi n\'a pas été compris.'], 422, ['Cache-Control' => 'no-store']);
        }
        $known = $actions->knownAmong($user, [$id])[$id] ?? null;
        if ($known !== null) {
            return $this->json(['outcome' => $known->getOutcome(), 'message' => $known->getResult()['message'] ?? null, 'receipt' => $known->getResult()['receipt'] ?? null], 200, ['Cache-Control' => 'no-store']);
        }
        $at = CourseOfflineReplay::ms(CourseOfflineReplay::onServerClock([['at' => $request->request->get('at')]], $request->request->get('now'))[0]['at']);
        $row = ['id' => $id, 'op' => 'receipt.photo'];
        $file = $request->files->get('file');
        $taken = 'Photo de ticket prise le ' . CourseOfflineReplay::moment($at)->format('d/m/Y à H:i');
        // Le constat de reception: ecrit avec ce qu'il constate (ticket ou refus), jamais apres.
        $note = function (string $outcome, array $result) use ($user, $id, $at): void {
            $this->entityManager->persist((new CourseOfflineAction())->setUser($user)->setActionId($id)->setOp('receipt.photo')->setMadeAtMs($at)->setOutcome($outcome)->setResult($result));
        };
        $refuse = function (string $message) use ($user, $row, $at, $taken, $note): JsonResponse {
            $this->conflicts->record($user, CourseOfflineConflict::KIND_REJECTED, $row, $at, CourseOfflineConflict::TARGET_RECEIPT, null, $taken, null, null, null, $message, []);
            $note(CourseOfflineAction::REJECTED, ['message' => $message]);
            $this->entityManager->flush();

            return $this->json(['outcome' => CourseOfflineAction::REJECTED, 'message' => $message], 200, ['Cache-Control' => 'no-store']);
        };
        // Fichier impossible a prendre: la photo reste sur l'appareil, qui montre la raison.
        $kept = fn (string $message): JsonResponse => $this->json(['error' => $message], 422, ['Cache-Control' => 'no-store']);
        $form = $this->createForm(CourseReceiptUploadType::class, [], ['csrf_protection' => false]);
        $form->submit(['file' => $file instanceof UploadedFile ? $file : null]);
        if (!$file instanceof UploadedFile || !$form->isValid()) {
            $messages = [];
            foreach ($form->getErrors(true) as $error) {
                $messages[] = $error->getMessage();
            }

            return $kept($messages !== [] ? implode(' ', $messages) : 'Aucun fichier n\'a été reçu.');
        }
        $previous = $importService->sentBefore($user, $file);
        if ($previous !== null && $previous->getReceipt() !== null) {
            return $refuse('Cette photo avait déjà été envoyée le ' . $previous->getCreatedAt()->format('d/m/Y à H:i') . ' : elle n\'a pas été enregistrée une seconde fois.');
        }
        // Le compte et le profil choisis sans reseau, s'ils peuvent toujours l'etre (memes choix que la page d'envoi).
        $gone = [];
        $account = $profile = null;
        if (($choice = trim((string) $request->request->get('bankAccount', ''))) !== '') {
            $account = $accounts->findOneForUserByPublicId($user, $choice);
            if ($account === null || $account->isArchived() || $account->isLoan()) {
                $account = null;
                $gone[] = 'Le compte choisi ne peut plus payer un ticket : choisissez-en un autre à la relecture.';
            }
        }
        if (($choice = trim((string) $request->request->get('profile', ''))) !== '') {
            $profile = $profiles->findOneForUserByPublicId($user, $choice);
            if ($profile === null) {
                $gone[] = 'Le profil d\'import choisi n\'existe plus : le fichier a été lu sans profil.';
            }
        }
        $together = function (CourseReceipt $receipt) use ($user, $row, $at, $gone, $note): void {
            $note(CourseOfflineAction::APPLIED, ['receipt' => $receipt->getPublicId()]);
            if ($gone !== []) {
                // Le ticket est pris quand meme: seul le choix qui n'est plus possible est rendu, avec sa raison.
                $this->conflicts->record($user, CourseOfflineConflict::KIND_REJECTED, $row, $at, CourseOfflineConflict::TARGET_RECEIPT, $receipt->getPublicId(), 'Choix fait avec le ticket envoyé le ' . CourseOfflineReplay::moment($at)->format('d/m/Y à H:i'), null, null, null, implode(' ', $gone) . ' Le ticket, lui, est bien enregistré.', []);
            }
        };
        try {
            // Comme l'envoi en ligne: une image est seulement enregistree ici, sa lecture se fait a part.
            $receipt = $importService->import($user, $file, $account, $profile, true, null, $together, $request->request->get('asSent') === '1');
        } catch (CourseReadingException $exception) {
            // Une panne du serveur, elle, n'est pas un refus: l'envoi echoue et l'appareil garde sa photo.
            return $kept($exception->getMessage());
        }
        $this->entityManager->flush();
        if ($receipt->getStatus() === CourseReceipt::STATUS_PROCESSING && !$queue->read($receipt)) {
            $this->freeSession($request);
            CourseTimeLimit::allow(300);
            $importService->readPending($receipt);
            $this->entityManager->flush();
        }
        $queue->prepareView($receipt);

        $this->entityManager->flush();

        return $this->json(['outcome' => CourseOfflineAction::APPLIED, 'receipt' => $receipt->getPublicId()], 200, ['Cache-Control' => 'no-store']);
    }
}
