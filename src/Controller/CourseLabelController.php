<?php

namespace App\Controller;

use App\Entity\CourseLabelReading;
use App\Entity\CourseOfflineAction;
use App\Entity\CourseOfflineConflict;
use App\Entity\CourseProduct;
use App\Entity\CourseStore;
use App\Repository\CourseLabelReadingRepository;
use App\Repository\CourseOfflineActionRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseLabelAiReader;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseMergedArticle;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseReadingException;
use App\Service\Course\CourseShelfPrices;
use App\Service\Course\CourseUnits;
use App\Service\Course\Label\CourseLabelPhotoStore;
use App\Service\Course\Label\CourseLabelReader;
use App\Service\Course\Label\CourseLabelView;
use App\Service\Course\Offline\CourseOfflineConflicts;
use App\Service\Course\Offline\CourseOfflineFields;
use App\Service\Course\CourseQueue;
use App\Service\Course\Offline\CourseOfflineReplay;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * « Photographier l'étiquette »: lit l'etiquette de rayon d'un article deja choisi, dans un magasin deja choisi.
 *  - en ligne (read, ask): la lecture revient a l'ecran, rien n'est enregistre;
 *  - prise sans reseau (offline): la lecture attend dans « Prix d'étiquettes à valider » (index, save, dismiss).
 * La photo est supprimee des qu'elle est lue. Une exception: prise sans reseau et sans aucun prix lu, elle est gardee
 * (CourseLabelPhotoStore) jusqu'a la decision de l'utilisateur: Claude (askKept), prix tape (save), ou rien (dismiss).
 * Un prix ne s'enregistre que par l'utilisateur.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CourseLabelController extends AbstractController
{
    use FreesSession;

    private const ULID = '[0-9A-HJKMNP-TV-Z]{26}';
    private const TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const UNREAD = 'Le serveur n\'a pas pu lire cette étiquette : tapez le prix à la main.';
    private const FRESH = ['Cache-Control' => 'no-store'];

    public function __construct(
        private readonly CourseLabelReadingRepository $readings,
        private readonly CourseProductRepository $products,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseCatalog $catalog,
        private readonly CourseLabelReader $reader,
        private readonly CourseLabelPhotoStore $photos,
        private readonly CourseMergedArticle $merged,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Lecture par le serveur (champs: file, product, store). Rien n'est enregistre. */
    #[Route('/labels/read', name: 'label_read', methods: ['POST'])]
    public function read(Request $request, CourseLabelAiReader $claude): JsonResponse
    {
        return $this->withPhoto($request, function (CourseProduct $product, CourseStore $store, string $path) use ($claude): JsonResponse {
            try {
                $reading = $this->reader->read($path, $store->getCountry());
            } catch (\RuntimeException $exception) {
                $this->logger->error('Etiquette non lue: ' . $exception->getMessage(), ['reason' => $exception->getPrevious()?->getMessage()]);

                return $this->json(['error' => CourseReadingException::shown($exception, self::UNREAD)], 422, self::FRESH);
            }
            $shown = CourseLabelView::present($reading + ['language' => CourseLabelReader::language($store->getCountry())], $product);

            return $this->json(['reading' => $shown, 'claude' => $shown['empty'] ? $claude->offer($this->getUser()) : null], 200, self::FRESH);
        });
    }

    /** « Demander à Claude »: seulement par le bouton, quand la lecture locale n'a trouve aucun prix. Appel payant. */
    #[Route('/labels/ask', name: 'label_ask', methods: ['POST'])]
    public function ask(Request $request, CourseLabelAiReader $claude, CourseQueue $queue): JsonResponse
    {
        return $this->withPhoto($request, function (CourseProduct $product, CourseStore $store, string $path) use ($claude, $queue): JsonResponse {
            $type = (string) (new \finfo(\FILEINFO_MIME_TYPE))->file($path);
            // Double appui ou deux onglets: la meme photo ne part qu'une fois a la fois.
            $lock = $queue->taskLock('label_ask_' . (int) $product->getUser()?->getId() . '_' . sha1_file($path));
            if (!$lock->acquire()) {
                return $this->json(['error' => 'Claude lit déjà cette étiquette : attendez sa réponse.'], 409, self::FRESH);
            }
            try {
                $reading = $claude->read($this->getUser(), (string) file_get_contents($path), $type);
            } catch (CourseAiException $exception) {
                return $this->json(['error' => $exception->getMessage()], 422, self::FRESH);
            } finally {
                $lock->release();
            }

            return $this->json(['reading' => CourseLabelView::present($reading + ['by' => 'claude'], $product), 'claude' => null], 200, self::FRESH);
        });
    }

    /**
     * « Corriger la fiche », ou completer une fiche sans contenu, avec le contenu lu (count, each, unit): un geste de
     * l'utilisateur, avec l'ancien et le nouveau contenu montres.
     */
    #[Route('/products/{publicId}/label-content', name: 'label_content', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function content(string $publicId, Request $request, CourseProductManager $manager): JsonResponse
    {
        $this->guard($request);
        $product = $this->products->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($product === null) {
            throw $this->createNotFoundException('Article introuvable.');
        }
        ['moved' => $moved, 'problem' => $problem] = $this->merged->article($this->getUser(), $product);
        if ($moved !== null || $problem !== null) {
            // La fiche gardee par une reunion a son propre contenu: elle ne se corrige que depuis elle-meme.
            return $this->json(['error' => ($moved ?? $problem) . ' : aucune fiche n\'a été changée.'], 422, self::FRESH);
        }
        $data = $request->request->all();
        $content = CourseShelfPrices::content(['contentCount' => $data['count'] ?? '', 'contentEach' => $data['each'] ?? '', 'contentUnit' => $data['unit'] ?? '']);
        if ($content === null) {
            return $this->json(['error' => 'Ce contenu n\'a pas été compris.'], 422, self::FRESH);
        }
        $manager->applyContent($product, ($data['count'] ?? '') !== '' ? $content['count'] : null, $content['quantity'] / $content['count'], $content['unit']);
        $this->entityManager->flush();
        $this->catalog->reset();

        return $this->json(['ok' => true, 'message' => 'Le contenu de l\'article est enregistré.'], 200, self::FRESH);
    }

    /**
     * Une etiquette photographiee sans reseau (champs: id, at, account, product, store, label, file). Meme contrat que
     * l'envoi d'une photo de ticket (CourseConflictController::receipt): l'appareil retire sa copie sur « outcome ».
     * Une lecture impossible sur ce serveur (langue absente, Tesseract en panne) repond 503, et un refus 422, avec sa
     * raison: la photo reste sur l'appareil, qui montre cette raison.
     *
     * Article ou magasin reuni a un autre entre-temps: l'etiquette va a celui qui est garde, et « Conflits » le nomme.
     */
    #[Route('/offline/label', name: 'offline_label', methods: ['POST'])]
    public function offline(Request $request, CourseOfflineActionRepository $actions, CourseOfflineConflicts $conflicts, CourseOfflineFields $fields): JsonResponse
    {
        $this->guard($request);
        $user = $this->getUser();
        $file = $request->files->get('file');
        $path = $file instanceof UploadedFile ? $file->getPathname() : null;
        try {
            if (!CourseOfflineReplay::ownedBy($user, [['account' => $request->request->get('account')]])) {
                return $this->json(['error' => 'Cette photo a été gardée sur cet appareil par un autre compte : elle n\'a pas été enregistrée.', 'account' => false], 409, self::FRESH);
            }
            $id = trim((string) $request->request->get('id', ''));
            if ($id === '' || strlen($id) > 40) {
                return $this->json(['error' => 'Cet envoi n\'a pas été compris.'], 422, self::FRESH);
            }
            $known = $actions->knownAmong($user, [$id])[$id] ?? null;
            if ($known !== null && $known->getOutcome() !== CourseOfflineAction::APPLIED) {
                return $this->json(['error' => $known->getResult()['message'] ?? 'Cette étiquette a été refusée.'], 422, self::FRESH);
            }
            if ($known !== null) {
                return $this->json(['outcome' => $known->getOutcome(), 'message' => $known->getResult()['message'] ?? null], 200, self::FRESH);
            }
            $at = CourseOfflineReplay::ms(CourseOfflineReplay::onServerClock([['at' => $request->request->get('at')]], $request->request->get('now'))[0]['at']);
            $finish = function (string $outcome, array $result) use ($user, $id, $at): JsonResponse {
                $this->entityManager->persist((new CourseOfflineAction())->setUser($user)->setActionId($id)->setOp('label.photo')->setMadeAtMs($at)->setOutcome($outcome)->setResult($result));
                $this->entityManager->flush();

                return $this->json(['outcome' => $outcome] + $result, 200, self::FRESH);
            };
            $product = $this->products->findOneForUserByPublicId($user, (string) $request->request->get('product'));
            ['product' => $product, 'moved' => $moved, 'own' => $own, 'problem' => $gone] = $this->merged->article($user, $product);
            ['store' => $store, 'moved' => $storeMoved, 'problem' => $storeGone] = $this->merged->store($user, $request->request->get('store'));
            $gone ??= $storeGone;
            $problem = $gone !== null ? $gone . ' : l\'étiquette photographiée n\'a pas été lue.' : self::fileProblem($file);
            if ($problem !== null || $product === null || $store === null || $path === null) {
                return $this->json(['error' => $problem], 422, self::FRESH);
            }
            $this->freeSession($request);
            try {
                $reading = $this->reader->read($path, $store->getCountry());
            } catch (\RuntimeException $exception) {
                $this->logger->error('Etiquette non lue: ' . $exception->getMessage(), ['reason' => $exception->getPrevious()?->getMessage()]);

                return $this->json(['error' => CourseReadingException::shown($exception, self::UNREAD)], 503, self::FRESH);
            }
            $pending = new CourseLabelReading($user, $product, $store, $reading + ['language' => CourseLabelReader::language($store->getCountry())], CourseOfflineReplay::moment($at));
            if ($own !== null) {
                $pending->keepOwn($own);
            }
            $said = CourseMergedArticle::said($moved, $storeMoved);
            if ($said !== null) {
                $conflicts->record($user, CourseOfflineConflict::KIND_NOTICE, ['id' => $id, 'op' => 'label.photo'], $at, CourseOfflineConflict::TARGET_SHELF, $product->getPublicId(), $fields->productLabel($product), null, 'Étiquette de rayon photographiée', null, $said . ' : l\'étiquette y a été rattachée. Son prix attend votre validation dans « Prix d\'étiquettes à valider ».', []);
            }
            $this->photos->purge();
            // Aucun prix lu: la photo reste en attente d'une action manuelle. Si elle ne peut pas etre gardee, l'envoi
            // echoue et l'appareil garde la sienne.
            if ($reading['prices'] === []) {
                $this->photos->keep($pending->getPublicId(), (string) file_get_contents($path));
            }
            try {
                $this->entityManager->persist($pending);

                return $finish(CourseOfflineAction::APPLIED, []);
            } catch (\Throwable $exception) {
                $this->photos->forget($pending->getPublicId());
                throw $exception;
            }
        } finally {
            self::forget($path);
        }
    }

    #[Route('/labels', name: 'labels', methods: ['GET'])]
    public function index(CourseOfflineFields $fields, BankEncryptionService $encryption, CourseLabelAiReader $claude): Response
    {
        $this->photos->purge();
        $rows = [];
        $offer = null;
        foreach ($this->readings->findForUser($this->getUser()) as $reading) {
            $product = $reading->getProduct();
            $keptUntil = $this->photos->keptUntil($reading->getPublicId());
            $offer ??= $keptUntil !== null ? $claude->offer($this->getUser()) : null;
            $rows[] = [
                'id' => $reading->getPublicId(),
                'product' => $product,
                'label' => $fields->productLabel($product),
                'store' => $encryption->decrypt($reading->getStore()->getEncryptedName()),
                'storeId' => $reading->getStore()->getPublicId(),
                // Contenu garde de l'article photographie, reuni depuis a celui-ci.
                'own' => CourseMergedArticle::contentText($reading->getOwn()),
                'closed' => $product->isArchived() || $reading->getStore()->isArchived(),
                'takenAt' => $reading->getTakenAt(),
                'reading' => CourseLabelView::present($reading->getReading(), $product),
                'keptUntil' => $keptUntil,
                'claude' => $keptUntil !== null ? $offer : null,
            ];
        }

        return $this->render('courses/labels.html.twig', ['rows' => $rows, 'keepDays' => CourseLabelPhotoStore::KEEP_DAYS]);
    }

    /** La photo gardee, pour taper le prix en la regardant. */
    #[Route('/labels/{publicId}/photo', name: 'label_photo', requirements: ['publicId' => self::ULID], methods: ['GET'])]
    public function photo(string $publicId): Response
    {
        $reading = $this->readings->findOneForUserByPublicId($this->getUser(), $publicId);
        $photo = $reading !== null ? $this->photos->read($reading->getPublicId()) : null;
        if ($photo === null) {
            throw $this->createNotFoundException('Photo introuvable.');
        }

        return new Response($photo, 200, self::FRESH + ['Content-Type' => (string) (new \finfo(\FILEINFO_MIME_TYPE))->buffer($photo), 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * « Demander à Claude » sur la photo gardee: seulement par le bouton. Appel payant. La lecture remplace celle qui
     * attendait et la photo est supprimee; si l'appel echoue, la photo reste.
     */
    #[Route('/labels/{publicId}/ask', name: 'label_ask_kept', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function askKept(string $publicId, Request $request, CourseLabelAiReader $claude, LockFactory $locks): JsonResponse
    {
        $this->guard($request);
        $reading = $this->readings->findOneForUserByPublicId($this->getUser(), $publicId) ?? throw $this->createNotFoundException('Étiquette introuvable.');
        if ($reading->getProduct()->isArchived() || $reading->getStore()->isArchived()) {
            return $this->json(['error' => 'Cet article ou ce magasin a été archivé depuis la photo : son prix ne peut plus être enregistré.'], 422, self::FRESH);
        }
        $this->freeSession($request);
        // Deux appareils, ou deux onglets: une seule demande payante part.
        $lock = $locks->createLock(CourseQueue::lockName($this->entityManager->getConnection(), 'course-label-ask-' . $publicId), 300);
        if (!$lock->acquire()) {
            return $this->json(['error' => 'Claude relit déjà cette étiquette : rechargez la page dans un instant.'], 409, self::FRESH);
        }
        try {
            $photo = $this->photos->read($publicId);
            if ($photo === null) {
                return $this->json(['error' => 'La photo n\'est plus sur le serveur : rechargez la page.'], 409, self::FRESH);
            }
            try {
                $read = $claude->read($this->getUser(), $photo, (string) (new \finfo(\FILEINFO_MIME_TYPE))->buffer($photo)) + ['by' => 'claude'];
            } catch (CourseAiException $exception) {
                return $this->json(['error' => $exception->getMessage() . ' La photo reste gardée.'], 422, self::FRESH);
            }
            $reading->replaceReading($read);
            $this->entityManager->flush();
            $this->photos->forget($publicId);

            return $this->json(['reading' => CourseLabelView::present($read, $reading->getProduct()), 'claude' => null], 200, self::FRESH);
        } finally {
            $lock->release();
        }
    }

    /** Le prix choisi ou tape par l'utilisateur, date du moment de la photo. */
    #[Route('/labels/{publicId}/save', name: 'label_save', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function save(string $publicId, Request $request, CourseShelfPrices $shelf): Response
    {
        $this->guard($request);
        $user = $this->getUser();
        $reading = $this->readings->findOneForUserByPublicId($user, $publicId) ?? throw $this->createNotFoundException('Étiquette introuvable.');
        if ($reading->getProduct()->isArchived()) {
            $this->addFlash('error', 'Cet article est archivé : son prix ne peut plus être enregistré.');

            return $this->redirectToRoute('app_courses_labels');
        }
        $data = ['store' => $reading->getStore()->getPublicId()] + $request->request->all();
        $newer = !filter_var($data['promo'] ?? false, FILTER_VALIDATE_BOOL) ? $shelf->notedAfter($user, $reading->getProduct(), $data['store'], $reading->getTakenAt(), $reading->getOwn(), $data) : null;
        if ($newer !== null) {
            $this->addFlash('error', sprintf(
                'Un prix plus récent a déjà été noté ce jour-là pour cet article dans ce magasin (%s, le %s) : il n\'a pas été remplacé. Vous pouvez écarter cette étiquette.',
                CourseUnits::amount($newer->getUnitPrice(), $newer->getUnit()),
                $newer->getRecordedAt()->format('d/m/Y à H:i'),
            ));

            return $this->redirectToRoute('app_courses_labels');
        }
        $result = $shelf->submit($user, $reading->getProduct(), $data, $reading->getTakenAt(), $reading->getOwn());
        if ($result['error'] !== null) {
            $this->addFlash('error', $result['error']);

            return $this->redirectToRoute('app_courses_labels');
        }
        $this->entityManager->remove($reading);
        $this->entityManager->flush();
        $this->photos->forget($publicId);
        $this->catalog->reset();
        $this->addFlash($result['known'] ? 'info' : 'success', $result['known'] ? CourseShelfPrices::ALREADY : ($result['kind'] === 'offer'
            ? sprintf('Promotion enregistrée avec vos offres, du %s au %s.', $reading->getTakenAt()->format('d/m/Y'), $result['until']?->format('d/m/Y'))
            : sprintf('Prix vu en rayon enregistré, daté du %s.', $reading->getTakenAt()->format('d/m/Y'))));

        return $this->redirectToRoute('app_courses_labels');
    }

    /** « Écarter »: la lecture est oubliee, aucun prix n'est enregistre. */
    #[Route('/labels/{publicId}/dismiss', name: 'label_dismiss', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function dismiss(string $publicId, Request $request): Response
    {
        $this->guard($request);
        $reading = $this->readings->findOneForUserByPublicId($this->getUser(), $publicId) ?? throw $this->createNotFoundException('Étiquette introuvable.');
        $this->entityManager->remove($reading);
        $this->entityManager->flush();
        $this->photos->forget($publicId);
        $this->addFlash('success', 'Étiquette écartée : aucun prix n\'a été enregistré.');

        return $this->redirectToRoute('app_courses_labels');
    }

    /** @param \Closure(CourseProduct, CourseStore, string): JsonResponse $use */
    private function withPhoto(Request $request, \Closure $use): JsonResponse
    {
        $this->guard($request);
        $file = $request->files->get('file');
        $path = $file instanceof UploadedFile ? $file->getPathname() : null;
        try {
            $product = $this->products->findOneForUserByPublicId($this->getUser(), (string) $request->request->get('product'));
            if ($product === null) {
                throw $this->createNotFoundException('Article introuvable.');
            }
            // Article ou magasin reuni a un autre: la lecture se compare a celui qui est garde.
            ['product' => $product, 'problem' => $gone] = $this->merged->article($this->getUser(), $product);
            if ($product === null) {
                return $this->json(['error' => $gone . ' : l\'étiquette n\'a pas été lue.'], 422, self::FRESH);
            }
            $store = $this->merged->store($this->getUser(), $request->request->get('store'))['store'];
            if ($store === null) {
                return $this->json(['error' => 'Choisissez d\'abord le magasin : la langue de lecture dépend de son pays.'], 422, self::FRESH);
            }
            $problem = self::fileProblem($file);
            if ($problem !== null || $path === null) {
                return $this->json(['error' => $problem], 422, self::FRESH);
            }
            $this->freeSession($request);

            return $use($product, $store, $path);
        } finally {
            self::forget($path);
        }
    }

    private static function fileProblem(mixed $file): ?string
    {
        return match (true) {
            !$file instanceof UploadedFile => 'Aucune photo n\'a été reçue.',
            !$file->isValid() => 'La photo n\'est pas arrivée entière : reprenez-la.',
            $file->getSize() > self::MAX_BYTES => 'Cette photo est trop lourde (10 Mo au plus).',
            !in_array($file->getMimeType(), self::TYPES, true) => 'Ce fichier n\'est pas une photo lisible (JPEG, PNG ou WebP).',
            default => null,
        };
    }

    /** Le fichier recu n'est jamais laisse sur place. */
    private static function forget(?string $path): void
    {
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    private function guard(Request $request): void
    {
        if (!$this->isCsrfTokenValid(CourseShopController::CSRF, (string) ($request->request->get('_token') ?? $request->headers->get('X-CSRF-Token')))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide : rechargez la page.');
        }
    }
}
