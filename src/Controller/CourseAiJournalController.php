<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\BankOperationsWrite;
use App\Service\Course\Ai\CourseAiJournal;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseCatalogueTidier;
use App\Service\Course\Ai\CourseTidyBatch;
use App\Service\Course\CourseChains;
use App\Service\Course\CourseQueue;
use App\Service\RequestText;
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
    use FreesSession;

    #[Route('', name: '', methods: ['GET'])]
    public function index(Request $request, CourseAiJournal $journal, CourseTidyBatch $batch, CourseQueue $queue): Response
    {
        $user = $this->account();
        // Sans tache planifiee, l'ouverture de cette page verifie si le lot est termine.
        $run = $batch->latest($user);
        if ($run !== null && $run['open'] && ($run['checkedAt'] ?? $run['startedAt']) < new \DateTimeImmutable('-5 minutes')) {
            $queue->advanceTidy();
        }
        // Les changements se lisent par nature: un grand rangement en fait des centaines.
        $filters = [
            'types' => ['label' => 'Types renommés ou réunis', 'kinds' => [CourseAiJournal::KIND_RENAME, CourseAiJournal::KIND_JOIN]],
            'articles' => ['label' => 'Articles changés de type', 'kinds' => [CourseAiJournal::KIND_MOVE, CourseAiJournal::KIND_NAME]],
            'fiches' => ['label' => 'Fiches complétées', 'kinds' => [CourseAiJournal::KIND_FILL]],
            'unites' => ['label' => 'Unités de comparaison', 'kinds' => [CourseAiJournal::KIND_UNIT]],
        ];
        $counts = $journal->historyCounts($user);
        foreach ($filters as $key => $filter) {
            $filters[$key]['count'] = array_sum(array_intersect_key($counts, array_flip($filter['kinds'])));
        }
        $kind = isset($filters[(string) $request->query->get('kind')]) ? (string) $request->query->get('kind') : '';
        $search = trim((string) $request->query->get('q', ''));
        $total = $kind !== '' ? $filters[$kind]['count'] : array_sum($counts);
        // Sans filtre, les 300 derniers; avec un filtre ou une recherche, tout ce qui y repond.
        $limit = $kind !== '' || $search !== '' ? 5000 : 300;
        $history = $journal->history($user, $limit, $kind !== '' ? $filters[$kind]['kinds'] : null);
        if ($search !== '') {
            $needle = CourseChains::fold($search);
            foreach ($history as $index => $lot) {
                $history[$index]['changes'] = array_values(array_filter($lot['changes'], static fn (array $change): bool => str_contains(CourseChains::fold($change['text'] . ' ' . implode(' ', $change['details'])), $needle)));
            }
            $history = array_values(array_filter($history, static fn (array $lot): bool => $lot['changes'] !== []));
        }

        return $this->render('courses/journal.html.twig', [
            'run' => $run,
            'offer' => $run !== null && $run['open'] ? null : $batch->offer($user),
            'pending' => $journal->pending($user),
            'history' => $history,
            'filters' => $filters,
            'kind' => $kind,
            'search' => $search,
            'total' => $total,
            'shown' => array_sum(array_map(static fn (array $lot): int => count($lot['changes']), $history)),
        ]);
    }

    /** Envoie le rangement complet par lot (payant): seulement apres confirmation de l'estimation affichee. */
    #[Route('/ranger-tout', name: '_start_tidy', methods: ['POST'])]
    public function startTidy(Request $request, CourseTidyBatch $batch): Response
    {
        if (!$this->isCsrfTokenValid('courses_journal', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }
        $this->freeSession($request);
        try {
            $run = $batch->start($this->account(), null, null, (float) $request->request->get('max', '0'));
            foreach ($batch->errors() as $error) {
                $this->addFlash('warning', $error);
            }
            if ($run->isOpen() && !$run->hasLeft()) {
                $this->addFlash('info', 'Le rangement est prêt, mais rien n\'est encore parti. Vous pouvez l\'annuler ci-dessous.');
            } elseif ($run->isOpen()) {
                $this->addFlash('success', 'Rangement complet envoyé à Claude. Résultat attendu sous 1 h le plus souvent, 24 h au plus.');
            } else {
                $this->addFlash('error', 'Le rangement n\'a pas pu partir : le détail est ci-dessous, famille par famille.');
            }
        } catch (CourseAiException $exception) {
            $this->addFlash('error', $exception->getMessage() . ' Rien n\'a été envoyé.');
        }

        return $this->redirectToRoute('app_courses_journal');
    }

    /** Arrete le rangement complet envoye par lot. */
    #[Route('/annuler-rangement', name: '_cancel_tidy', methods: ['POST'])]
    public function cancelTidy(Request $request, CourseTidyBatch $batch): Response
    {
        if (!$this->isCsrfTokenValid('courses_journal', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }
        $run = $batch->open($this->account());
        if ($run === null) {
            $this->addFlash('warning', 'Ce rangement était déjà terminé.');

            return $this->redirectToRoute('app_courses_journal');
        }
        $this->freeSession($request);
        try {
            $kept = $batch->cancel($run);
            if ($kept > 0) {
                $this->addFlash('warning', sprintf('Annulation faite en partie : %d demande%s déjà partie%s n\'%s pas pu être arrêtée%s. Claude ira jusqu\'au bout : leur résultat sera payé et appliqué, et s\'annule ici.', $kept, $kept > 1 ? 's' : '', $kept > 1 ? 's' : '', $kept > 1 ? 'ont' : 'a', $kept > 1 ? 's' : ''));

                return $this->redirectToRoute('app_courses_journal');
            }
            $this->addFlash('success', $run->isOpen()
                ? 'Annulation demandée. Ce que Claude avait déjà commencé peut encore finir : c\'est alors payé et appliqué, et s\'annule ici.'
                : 'Le rangement est annulé.');
        } catch (CourseAiException $exception) {
            $this->addFlash('error', $exception->getMessage() . ' Le rangement n\'est pas annulé.');
        }

        return $this->redirectToRoute('app_courses_journal');
    }

    /** Accepte, refuse ou annule les changements coches (ids[]), ou tous ceux en attente d'un lot (batch). */
    #[Route('/decide', name: '_decide', methods: ['POST'])]
    #[BankOperationsWrite]
    public function decide(Request $request, CourseAiJournal $journal, CourseCatalogueTidier $tidier, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_journal', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }
        $user = $this->account();
        $action = (string) $request->request->get('action');
        // Retour au meme filtre du journal.
        $back = array_filter(['kind' => (string) $request->request->get('kind', ''), 'q' => trim((string) $request->request->get('q', ''))], static fn (string $value): bool => $value !== '');
        $ids = array_values(array_filter(RequestText::all($request->request->all('ids'))));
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

            return $this->redirectToRoute('app_courses_journal', $back);
        }

        $counts = ['applied' => 0, 'stale' => 0, 'refused' => 0, 'undone' => 0, 'partial' => 0, 'touched' => 0, 'gone' => 0];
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
            // Les noms usuels ont change: fiches identiques a reunir, noms vides a archiver.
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
            $this->addFlash('warning', $plural($counts['stale'], 'proposition n\'avait plus cours (le nom a changé ou l\'article a été archivé entre-temps) : elle est retirée.', 'propositions n\'avaient plus cours (les noms ont changé ou les articles ont été archivés entre-temps) : elles sont retirées.'));
        }
        if ($counts['touched'] > 0) {
            $this->addFlash('warning', $plural($counts['touched'], 'changement n\'a pas été annulé : la fiche a été retouchée depuis.', 'changements n\'ont pas été annulés : les fiches ont été retouchées depuis.'));
        }
        if ($counts['gone'] > 0) {
            $this->addFlash('warning', $plural($counts['gone'], 'changement n\'a pas été annulé : l\'article ou le type de produit a été archivé ou réuni à un autre depuis.', 'changements n\'ont pas été annulés : les articles ou les types de produit ont été archivés ou réunis à d\'autres depuis.'));
        }

        return $this->redirectToRoute('app_courses_journal', $back);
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
