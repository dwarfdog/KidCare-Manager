<?php

namespace App\Controller;

use App\Service\Course\CourseDates;
use App\Repository\CourseShoppingListRepository;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseHabit;
use App\Service\Course\CourseOrder;
use App\Service\Course\CoursePendingUploadStore;
use App\Service\Course\CoursePriceSurveyBuilder;
use App\Service\Course\CoursePriceSurveyImporter;
use App\Service\Course\CoursePriceSurveyReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Releve de prix: un fichier Excel des articles choisis, a remplir en magasin (au stylo ou dans un tableur), puis
 * renvoye ici. Rien n'est enregistre avant la confirmation de l'apercu; chaque prix garde devient un prix vu en rayon.
 * Le telechargement est un POST: le service worker ne garde jamais le fichier, et sans reseau la page le dit
 * (assets/controllers/network_controller.js).
 */
#[Route('/courses/price-survey', name: 'app_courses_price_survey')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CoursePriceSurveyController extends AbstractController
{
    private const CSRF = 'courses_price_survey';
    private const KIND = 'price-survey';
    private const EXPIRED = 'Cet aperçu a expiré ou a déjà été confirmé : envoyez le fichier de nouveau.';

    #[Route('', name: '', methods: ['GET'])]
    public function index(Request $request, CourseCatalog $catalog, CoursePriceSurveyBuilder $builder, CourseShoppingListRepository $lists): Response
    {
        $user = $this->getUser();
        $built = $catalog->build($user);
        $listRows = [];
        foreach ($lists->findActiveForUser($user) as $list) {
            $listRows[] = ['id' => $list->getPublicId(), 'name' => $list->getName()] + $builder->listSize($user, $list);
        }
        $wanted = (string) $request->query->get('list', '');
        $selected = in_array($wanted, array_column($listRows, 'id'), true) ? $wanted : null;

        // L'arbre famille > sous-categorie > type, dans l'ordre du fichier.
        $tree = [];
        foreach ($builder->select($user, CoursePriceSurveyBuilder::SCOPE_ALL) as ['entry' => $entry]) {
            $family = (string) $entry['family'];
            $sub = (string) $entry['sub'];
            $tree[$family] ??= ['name' => $entry['familyName'], 'subs' => []];
            $tree[$family]['subs'][$sub] ??= ['name' => $entry['subName'] ?? 'Sans sous-catégorie', 'types' => []];
            $tree[$family]['subs'][$sub]['types'][$entry['key']] ??= ['key' => $entry['key'], 'name' => $entry['name'], 'articles' => count($entry['articles'])];
        }
        $counts = [
            'usual' => count($builder->select($user, CoursePriceSurveyBuilder::SCOPE_USUAL)),
            'all' => count($builder->select($user, CoursePriceSurveyBuilder::SCOPE_ALL)),
        ];

        return $this->render('courses/price_survey.html.twig', [
            'lists' => $listRows,
            'selectedList' => $selected,
            'scope' => $selected !== null ? CoursePriceSurveyBuilder::SCOPE_LIST : ($counts['usual'] > 0 ? CoursePriceSurveyBuilder::SCOPE_USUAL : CoursePriceSurveyBuilder::SCOPE_ALL),
            'tree' => $tree,
            'counts' => $counts,
            'usualWords' => CourseHabit::words(),
            'stores' => CourseOrder::sort($built['stores'], static fn (array $store): string => $store['name']),
            'columns' => ['product' => CoursePriceSurveyBuilder::PRODUCT_COLUMNS, 'store' => CoursePriceSurveyBuilder::STORE_COLUMNS],
            'maxPrices' => CoursePriceSurveyBuilder::MAX_PRICES,
            'maxUpload' => intdiv(CoursePriceSurveyReader::MAX_UPLOAD, 1048576),
            'csrf' => self::CSRF,
        ]);
    }

    #[Route('/file', name: '_file', methods: ['POST'])]
    public function download(Request $request, CoursePriceSurveyBuilder $builder, CourseShoppingListRepository $lists): Response
    {
        $this->guard($request);
        $user = $this->getUser();
        $scope = (string) $request->request->get('scope', '');
        $list = null;
        if ($scope === CoursePriceSurveyBuilder::SCOPE_LIST) {
            $list = $lists->findOneForUserByPublicId($user, (string) $request->request->get('list', ''));
            if ($list === null) {
                $this->addFlash('error', 'Choisissez la liste de courses du relevé.');

                return $this->redirectToRoute('app_courses_price_survey');
            }
        }
        try {
            $rows = $builder->select($user, $scope, $list, array_values(array_filter(explode(',', (string) $request->request->get('picks', '')))));
            $stores = array_values(array_filter($request->request->all('stores'), is_string(...)));
            $contents = $builder->contents($builder->build($user, $rows, array_values(array_unique($stores))));
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());

            return $this->redirectToRoute('app_courses_price_survey', $list !== null ? ['list' => $list->getPublicId()] : []);
        }

        return new Response($contents, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'releve-prix-' . date('Y-m-d') . '.xlsx'),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * L'apercu d'un fichier rempli. Rien n'est enregistre; le fichier est garde chiffre une heure, le temps de
     * confirmer. Un magasin dont la date est vide dans le fichier la fait d'abord demander: l'apercu se calcule avec
     * elle.
     */
    #[Route('/preview', name: '_preview', methods: ['GET', 'POST'])]
    public function preview(Request $request, CoursePriceSurveyReader $reader, CoursePriceSurveyImporter $importer, CoursePendingUploadStore $pending): Response
    {
        if (!$request->isMethod('POST')) {
            // Adresse rouverte apres coup: l'apercu se refait en envoyant le fichier.
            return $this->redirectToRoute('app_courses_price_survey');
        }
        $this->guard($request);
        $user = $this->getUser();
        $kept = null;
        try {
            if ($request->request->has('file')) {
                $kept = $this->kept($pending, $request);
                $file = $kept['file'];
            } else {
                $file = $this->uploaded($request);
            }
            $today = new \DateTimeImmutable('today');
            $survey = $reader->read($file->getPathname());
            $undated = $importer->undated($user, $survey);
            $given = $request->request->all('dates');
            $dates = [];
            $errors = [];
            foreach (array_keys($undated) as $id) {
                if (!isset($given[$id])) {
                    continue;
                }
                $date = CourseDates::day($given[$id]);
                if ($date === null || $date > $today) {
                    $errors[$id] = $date === null ? 'Indiquez une date valide.' : 'La date du relevé ne peut pas être dans le futur.';
                } else {
                    $dates[$id] = $date;
                }
            }
            if (count($dates) < count($undated)) {
                return $this->render('courses/price_survey_dates.html.twig', [
                    'fileName' => $file->getClientOriginalName(),
                    'stores' => $undated,
                    'values' => array_map(static fn (\DateTimeImmutable $date): string => $date->format('Y-m-d'), $dates + self::dates($kept['context'] ?? [])),
                    'errors' => $errors,
                    'today' => $today->format('Y-m-d'),
                    'token' => $this->keep($pending, $file, $today, $dates),
                    'csrf' => self::CSRF,
                ], new Response(null, $errors !== [] ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
            }
            $preview = $importer->preview($user, $survey, $today, $dates);
            if ($preview['lines'] === []) {
                $this->addFlash('warning', 'Ce fichier ne contient aucun nouveau prix : les cases « Nouveau prix » sont vides.');

                return $this->redirectToRoute('app_courses_price_survey');
            }

            return $this->render('courses/price_survey_preview.html.twig', [
                'fileName' => $file->getClientOriginalName(),
                'preview' => $preview,
                'datesChosen' => $undated !== [],
                'token' => $this->keep($pending, $file, $today, $dates),
                'variation' => (int) round(CoursePriceSurveyImporter::VARIATION * 100),
                'csrf' => self::CSRF,
            ]);
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());

            return $this->redirectToRoute('app_courses_price_survey');
        } finally {
            if ($kept !== null) {
                @unlink($kept['file']->getPathname());
            }
        }
    }

    #[Route('/import', name: '_import', methods: ['POST'])]
    public function import(Request $request, CoursePriceSurveyReader $reader, CoursePriceSurveyImporter $importer, CoursePendingUploadStore $pending): Response
    {
        $this->guard($request);
        $kept = null;
        try {
            $kept = $this->kept($pending, $request);
            $today = CourseDates::day($kept['context']['today'] ?? null) ?? throw new \DomainException(self::EXPIRED);
            // Le fichier est relu et tout est reverifie, aux dates de l'apercu: la page n'envoie que les cases gardees.
            $preview = $importer->preview($this->getUser(), $reader->read($kept['file']->getPathname()), $today, self::dates($kept['context']));
            $result = $importer->record($this->getUser(), $preview, array_values(array_filter(explode(',', (string) $request->request->get('keep', '')))));
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());

            return $this->redirectToRoute('app_courses_price_survey');
        } finally {
            if ($kept !== null) {
                @unlink($kept['file']->getPathname());
            }
        }
        if ($result['recorded'] === 0) {
            $this->addFlash('warning', 'Aucun prix enregistré : aucune ligne n\'était cochée.');
        } else {
            $this->addFlash('success', ($result['recorded'] > 1 ? $result['recorded'] . ' prix vus en rayon enregistrés' : '1 prix vu en rayon enregistré')
                . ($result['replaced'] > 0 ? ', dont ' . $result['replaced'] . ' à la place d\'un prix du même jour' : '')
                . ' : vos comparaisons et vos listes en tiennent compte dès maintenant.');
        }

        return $this->redirectToRoute('app_courses_price_survey');
    }

    private function uploaded(Request $request): UploadedFile
    {
        $file = $request->files->get('survey');
        if (!$file instanceof UploadedFile) {
            throw new \DomainException('Choisissez le fichier .xlsx rempli.');
        }
        if (!$file->isValid()) {
            throw new \DomainException(in_array($file->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true) ? 'Ce fichier est trop lourd.' : 'Le fichier n\'est pas arrivé en entier : envoyez-le de nouveau.');
        }
        if (strtolower($file->getClientOriginalExtension()) !== 'xlsx') {
            throw new \DomainException('Seul un fichier Excel .xlsx est accepté. Dans votre tableur, enregistrez au format « Classeur Excel (.xlsx) ».');
        }

        return $file;
    }

    /** @param array<string, \DateTimeImmutable> $dates dates choisies a l'ecran, par magasin */
    private function keep(CoursePendingUploadStore $pending, UploadedFile $file, \DateTimeImmutable $today, array $dates): string
    {
        return $pending->keep($this->getUser(), $file, [
            'kind' => self::KIND,
            'today' => $today->format('Y-m-d'),
            'dates' => json_encode(array_map(static fn (\DateTimeImmutable $date): string => $date->format('Y-m-d'), $dates), JSON_THROW_ON_ERROR),
        ]);
    }

    /** @return array{file: UploadedFile, context: array<string, string|null>} */
    private function kept(CoursePendingUploadStore $pending, Request $request): array
    {
        $kept = $pending->take($this->getUser(), (string) $request->request->get('file', ''));
        if ($kept === null) {
            throw new \DomainException(self::EXPIRED);
        }
        if (($kept['context']['kind'] ?? null) !== self::KIND) {
            @unlink($kept['file']->getPathname());
            throw new \DomainException(self::EXPIRED);
        }

        return $kept;
    }

    /**
     * @param array<string, string|null> $context
     *
     * @return array<string, \DateTimeImmutable>
     */
    private static function dates(array $context): array
    {
        $dates = json_decode($context['dates'] ?? '{}', true);

        return array_filter(array_map(CourseDates::day(...), is_array($dates) ? $dates : []));
    }

    private function guard(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide : rechargez la page.');
        }
    }
}
