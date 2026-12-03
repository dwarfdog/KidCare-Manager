<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\Course\Ai\CourseAiJournal;
use App\Service\Course\Ai\CourseCatalogueTidier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Journal de Claude: ce qu'il propose pour les noms usuels (a accepter ou refuser, un par un ou par lot) et
 * ce qu'il a fait de lui-meme (a annuler apres coup). Voir App\Service\Course\Ai\CourseAiJournal.
 */
#[Route('/courses/journal', name: 'app_courses_journal')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CourseAiJournalController extends AbstractController
{
    #[Route('', name: '', methods: ['GET'])]
    public function index(CourseAiJournal $journal): Response
    {
        return $this->render('courses/journal.html.twig', [
            'pending' => $journal->pending($this->account()),
            'history' => $journal->history($this->account()),
        ]);
    }

    /** Accepte, refuse ou annule les changements coches (ids[]), ou tous ceux en attente d'un lot (batch). */
    #[Route('/decide', name: '_decide', methods: ['POST'])]
    public function decide(Request $request, CourseAiJournal $journal, CourseCatalogueTidier $tidier, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_journal', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }
        $user = $this->account();
        $action = (string) $request->request->get('action');
        $ids = array_values(array_filter(array_map('strval', $request->request->all('ids'))));
        $batch = (string) $request->request->get('batch', '');
        if ($ids === [] && $batch !== '' && in_array($action, ['accept', 'refuse'], true)) {
            foreach ($journal->pending($user) as $lot) {
                if ($lot['batch'] === $batch) {
                    $ids = array_column($lot['changes'], 'id');
                }
            }
        }
        if ($ids === [] || !in_array($action, ['accept', 'refuse', 'undo'], true)) {
            $this->addFlash('error', 'Cochez au moins un changement.');

            return $this->redirectToRoute('app_courses_journal');
        }

        $counts = ['applied' => 0, 'stale' => 0, 'refused' => 0, 'undone' => 0, 'partial' => 0, 'touched' => 0];
        // Du plus ancien au plus recent pour accepter, l'inverse pour annuler: l'ordre dans lequel Claude a travaille.
        sort($ids);
        foreach ($action === 'undo' ? array_reverse($ids) : $ids as $id) {
            $change = $journal->find($user, $id);
            if ($change === null) {
                continue;
            }
            if ($action === 'accept') {
                $result = $journal->accept($user, $change);
            } elseif ($action === 'refuse') {
                $result = $journal->refuse($user, $change) ? 'refused' : 'ignored';
            } else {
                $result = $journal->undo($user, $change);
            }
            if (isset($counts[$result])) {
                ++$counts[$result];
            }
            $entityManager->flush();
        }
        if ($counts['applied'] > 0 || $counts['undone'] > 0 || $counts['partial'] > 0) {
            // Les noms usuels ont bouge: fiches identiques a reunir, noms vides a archiver.
            $tidier->finish($user);
            $entityManager->flush();
        }

        $plural = static fn (int $count, string $one, string $many): string => $count . ' ' . ($count > 1 ? $many : $one);
        $said = [];
        if ($counts['applied'] > 0) {
            $said[] = $plural($counts['applied'], 'changement accepté', 'changements acceptés');
        }
        if ($counts['refused'] > 0) {
            $said[] = $plural($counts['refused'], 'proposition refusée : elle ne sera plus présentée', 'propositions refusées : elles ne seront plus présentées');
        }
        if ($counts['undone'] > 0) {
            $said[] = $plural($counts['undone'], 'changement annulé', 'changements annulés');
        }
        if ($counts['partial'] > 0) {
            $said[] = $plural($counts['partial'], 'changement annulé en partie (le reste de la fiche avait été retouché depuis)', 'changements annulés en partie (le reste des fiches avait été retouché depuis)');
        }
        if ($said !== []) {
            $this->addFlash('success', ucfirst(implode(', ', $said)) . '.');
        }
        if ($counts['stale'] > 0) {
            $this->addFlash('warning', $plural($counts['stale'], 'proposition n\'avait plus cours (le nom a changé entre-temps) : elle est retirée.', 'propositions n\'avaient plus cours (les noms ont changé entre-temps) : elles sont retirées.'));
        }
        if ($counts['touched'] > 0) {
            $this->addFlash('warning', $plural($counts['touched'], 'changement n\'a pas été annulé : la fiche a été retouchée depuis.', 'changements n\'ont pas été annulés : les fiches ont été retouchées depuis.'));
        }

        return $this->redirectToRoute('app_courses_journal');
    }

    private function account(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
