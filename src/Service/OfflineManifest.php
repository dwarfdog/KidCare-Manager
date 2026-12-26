<?php

namespace App\Service;

use App\Entity\CourseReceipt;
use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Repository\CourseReceiptRepository;
use App\Repository\CourseShoppingListRepository;
use App\Repository\CourseStoreRepository;
use App\Repository\MonthlyPaymentRepository;
use App\Service\Course\CourseCatalog;
use App\Twig\AppNavigationExtension;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Ce que l'appareil garde pour ouvrir l'application sans reseau: la liste des adresses que le service worker
 * (public/sw.js) va chercher en arriere-plan, une par une, quand le serveur repond.
 *
 * Profondeur: toutes les rubriques du menu de chaque espace, plus le detail de la periode en cours (comptes et prets,
 * mois en cours et mois precedent, planning et paiements de la nounou, tous les ecrans des Courses (listes, catalogue,
 * tickets sans leur image, magasins, analyses, reglages), fiches produit). Les pages de detail plus anciennes ne sont
 * gardees qu'une fois ouvertes sur l'appareil.
 *
 * Quatre sortes d'adresses:
 *  - pages: des pages entieres, relues a chaque passage (sauf « v »: relue seulement si ce jeton change);
 *  - data: ce que les pages demandent pour s'afficher (JSON des graphiques et du planning, fiches produit); « c »
 *    (couvre) dit qu'une reponse sert aussi pour toute demande de la meme adresse avec d'autres dates;
 *  - images: photos de produits et logos d'enseigne servis par l'application;
 *  - files: les fichiers compiles et les icones.
 *
 * Chaque page, donnee ou image porte son groupe (« g »). « groups » donne les groupes dans l'ordre de lecture, avec
 * le libelle que l'ecran « Hors ligne » affiche: le service worker lit les fichiers (groupe « files »), puis les
 * adresses groupe par groupe, et compte ce qu'il a garde de chacun.
 *
 * Une adresse listee doit pouvoir etre gardee: celle qui repond « no-store » (/search/index, donnees personnelles)
 * n'y est pas.
 *
 * Jamais ici: une adresse qui fait une action, la connexion, l'administration, la cle du prestataire bancaire, les
 * images et pieces jointes des tickets, les documents et exports (NEVER, le meme motif que dans sw.js).
 */
final class OfflineManifest
{
    /** Adresses jamais gardees sur l'appareil. Le service worker applique le meme motif (public/sw.js, NEVER). */
    public const NEVER = '#^/(login|logout|register|2fa|admin|connect|_wdt|_profiler|_error|email/|account/second-step|calendar/feed/|bank/sync(/|$)|bank/incoming/|bank/export/|bank/attachments/|nanny/documents/|monthly-payment/export/|reports/kidcare/export|care/calendar/[^/]+/download|courses/receipts/[^/]+/(image|attachments)/|courses/shop/|courses/upload|offline/(ping|manifest))#';

    /**
     * Groupes d'adresses, dans l'ordre de lecture, avec leur libelle d'ecran.
     *
     * @var array<string, string>
     */
    public const GROUPS = [
        'files' => 'Fichiers de l\'application',
        'base' => 'Accueil et écran « Hors ligne »',
        'courses' => 'Courses : listes, catalogue, tickets, magasins',
        'cards' => 'Courses : fiches produit',
        'images' => 'Courses : photos d\'articles et logos',
        'bank' => 'Banque',
        'nanny' => 'Nounou',
    ];

    /** Groupe des rubriques du menu de chaque espace (cle de l'espace dans App\Twig\AppNavigationExtension). */
    private const SPACE_GROUPS = ['home' => 'base', 'courses' => 'courses', 'bank' => 'bank', 'nanny' => 'nanny'];

    /** Tickets confirmes gardes d'office: les plus recents (les autres le sont une fois ouverts). */
    private const RECEIPTS = 200;

    public function __construct(
        private readonly AppNavigationExtension $navigation,
        private readonly UrlGeneratorInterface $urls,
        private readonly KidCareContext $kidCare,
        private readonly BankAccountRepository $accounts,
        private readonly MonthlyPaymentRepository $payments,
        private readonly CourseShoppingListRepository $lists,
        private readonly CourseReceiptRepository $receipts,
        private readonly CourseStoreRepository $stores,
        private readonly CourseCatalog $catalog,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * @return array{account: string, build: string, generatedAt: int, groups: list<array{k: string, label: string}>, pages: list<array{u: string, g: string, v?: string}>, data: list<array{u: string, g: string, v?: string, c?: string}>, images: list<array{u: string, g: string, v?: string}>, files: list<string>}
     */
    public function build(User $user): array
    {
        $today = new \DateTimeImmutable('today');
        $month = $today->modify('first day of this month');
        $previous = $month->modify('-1 month');
        $pages = [];
        $data = [];
        $images = [];
        // Une adresse deja listee garde son premier groupe.
        $page = function (string $group, string $route, array $parameters = [], ?string $version = null) use (&$pages): void {
            $url = $this->urls->generate($route, $parameters);
            $pages[$url] ??= $version !== null ? ['u' => $url, 'g' => $group, 'v' => $version] : ['u' => $url, 'g' => $group];
        };

        // 1. « Mes courses » et les listes en cours: ces ecrans servent en magasin, ou le reseau peut manquer.
        $page('courses', 'app_courses_index');
        foreach ($this->lists->findActiveForUser($user) as $list) {
            $page('courses', 'app_courses_shopping_list_show', ['publicId' => $list->getPublicId()]);
        }
        // L'ecran « Hors ligne »: il sert aussi d'ecran de repli pour une page qui n'est pas gardee.
        $page('base', 'app_offline_index');
        $page('base', 'app_home');

        // 2. Toutes les rubriques du menu, telles que le menu les donne (App\Twig\AppNavigationExtension).
        $navigation = $this->navigation->navigation();
        $spaces = $navigation['spaces'];
        // Courses, puis Accueil, Banque et Nounou.
        usort($spaces, static fn (array $a, array $b): int => ($a['key'] === 'courses' ? 0 : 1) <=> ($b['key'] === 'courses' ? 0 : 1));
        foreach ($spaces as $space) {
            $of = self::SPACE_GROUPS[$space['key']] ?? 'base';
            $pages[$space['url']] ??= ['u' => $space['url'], 'g' => $of];
            foreach ($space['groups'] as $group) {
                foreach ($group['items'] as $item) {
                    if (is_string($item['url'] ?? null)) {
                        $pages[$item['url']] ??= ['u' => $item['url'], 'g' => $of];
                    }
                }
            }
        }
        $page('base', 'app_notification_index');

        // 3. Courses: le reste de ses ecrans, les tickets (sans leur image), les magasins.
        $page('courses', 'app_courses_products_detail');
        // Le formulaire « Nouvel article », tel que le catalogue l'ouvre: sans reseau, le produit est garde sur
        // l'appareil et cree a l'envoi (assets/controllers/course_product_queue_controller.js).
        $page('courses', 'app_courses_product_new');
        $page('courses', 'app_courses_product_new', ['back' => $this->urls->generate('app_courses_products')]);
        $page('courses', 'app_courses_product_new', ['back' => $this->urls->generate('app_courses_products_detail')]);
        $page('courses', 'app_courses_complete');
        $page('courses', 'app_courses_product_suggestions');
        foreach ($this->receipts->findPendingReviewForUser($user) as $receipt) {
            if ($receipt->getStatus() === CourseReceipt::STATUS_PENDING_REVIEW) {
                $page('courses', 'app_courses_receipt_review', ['publicId' => $receipt->getPublicId()], self::stamp($receipt->getUpdatedAt()));
            }
        }
        foreach ($this->receipts->findConfirmedForUser($user, self::RECEIPTS) as $receipt) {
            $page('courses', 'app_courses_receipt_show', ['publicId' => $receipt->getPublicId()], self::stamp($receipt->getUpdatedAt()));
        }
        foreach ($this->stores->findActiveForUser($user) as $store) {
            $page('courses', 'app_courses_store_show', ['publicId' => $store->getPublicId()]);
        }

        // 4. Banque: comptes et prets, mois en cours et mois precedent.
        $data[] = ['u' => $this->urls->generate('app_bank_evolution'), 'g' => 'bank'];
        $data[] = ['u' => $this->urls->generate('app_bank_loans_evolution'), 'g' => 'bank'];
        foreach ($this->accounts->findActiveForUser($user) as $account) {
            $page('bank', 'app_bank_account_show', ['publicId' => $account->getPublicId()]);
            if ($account->isLoan()) {
                $page('bank', 'app_bank_loan_show', ['publicId' => $account->getPublicId()]);
                $data[] = ['u' => $this->urls->generate('app_bank_loan_evolution', ['publicId' => $account->getPublicId()]), 'g' => 'bank'];
            }
        }
        $page('bank', 'app_bank_transactions', ['range' => 'last']);
        $page('bank', 'app_bank_transactions', ['range' => 'month']);
        foreach ([$month, $previous] as $one) {
            $page('bank', 'app_bank_report', ['month' => $one->format('Y-m')]);
            $page('bank', 'app_bank_calendar', ['month' => $one->format('Y-m')]);
        }
        $page('bank', 'app_bank_loan_terms');

        // 5. Nounou: planning et paiements du mois. Seule la nounou en cours: ouvrir le planning d'une autre
        //    la rendrait « en cours » (KidCareContext::remember), ce qu'une lecture de fond ne doit pas faire.
        $nanny = $this->kidCare->current($user);
        if ($nanny !== null) {
            $id = $nanny->getPublicId();
            $page('nanny', 'app_nanny_show', ['publicId' => $id]);
            // Le planning demande ses gardes par dates: une reponse large (mois precedent a mois suivant) les couvre
            // toutes.
            $events = $this->urls->generate('app_care_events', ['publicId' => $id]);
            $data[] = ['u' => $events . '?start=' . $previous->format('Y-m-d') . '&end=' . $month->modify('+2 months')->format('Y-m-d'), 'c' => $events, 'g' => 'nanny'];
            foreach ([$month, $previous, $month->modify('+1 month')] as $one) {
                $data[] = ['u' => $this->urls->generate('app_care_summary', ['publicId' => $id, 'month' => $one->format('Y-m')]), 'g' => 'nanny'];
            }
        }
        foreach ($this->payments->findCurrentMonth($user) as $payment) {
            $page('nanny', 'app_monthly_payment_show', ['publicId' => $payment->getPublicId()]);
        }
        foreach ($this->payments->findRecentBeforeCurrentMonth($user) as $payment) {
            if ($payment->getMonth() === $previous->format('Y-m')) {
                $page('nanny', 'app_monthly_payment_show', ['publicId' => $payment->getPublicId()]);
            }
        }

        // 6. Fiches produit et photos (lues juste apres les pages des Courses: leur groupe le dit). Une fiche n'est
        // relue que si ce que le catalogue en dit a change (noms, prix, dates): chaque fiche recalcule tout le
        // catalogue, les relire toutes sans raison couterait cher.
        $client = $this->catalog->clientData($user);
        foreach ($client['items'] as $item) {
            $key = $item['key'] ?? null;
            if (!is_string($key) || $key === '') {
                continue;
            }
            $data[] = ['u' => $this->urls->generate('app_courses_card', ['key' => $key]), 'g' => 'cards', 'v' => substr(md5((string) json_encode($item)), 0, 12)];
            if (is_string($item['image'] ?? null) && str_starts_with($item['image'], '/')) {
                $images[$item['image']] = ['u' => $item['image'], 'g' => 'images', 'v' => '1'];
            }
        }
        foreach ($client['chains'] as $chain) {
            if (is_string($chain['logo'] ?? null) && str_starts_with($chain['logo'], '/')) {
                $images[$chain['logo']] = ['u' => $chain['logo'], 'g' => 'images', 'v' => '1'];
            }
        }

        $keep = static fn (array $entry): bool => !self::neverKept($entry['u']);

        return [
            'account' => (string) $user->getId(),
            'build' => $this->buildId(),
            'generatedAt' => (int) round(microtime(true) * 1000),
            'groups' => array_map(static fn (string $key, string $label): array => ['k' => $key, 'label' => $label], array_keys(self::GROUPS), array_values(self::GROUPS)),
            'pages' => array_values(array_filter($pages, $keep)),
            'data' => array_values(array_filter($data, $keep)),
            'images' => array_values(array_filter($images, $keep)),
            'files' => $this->files(),
        ];
    }

    /** Vrai pour une adresse qui ne doit jamais rester sur l'appareil. */
    public static function neverKept(string $url): bool
    {
        return preg_match(self::NEVER, (string) parse_url($url, PHP_URL_PATH)) === 1;
    }

    /**
     * Identifiant de la compilation en service: il change a chaque `npm run build` (ou `npm run dev`). Le service
     * worker s'en sert pour savoir quand les pages gardees designent d'anciens fichiers.
     */
    public function buildId(): string
    {
        $entrypoints = $this->projectDir . '/public/build/entrypoints.json';

        return is_file($entrypoints) ? substr(md5((string) md5_file($entrypoints) . filemtime($entrypoints)), 0, 16) : 'aucune';
    }

    /**
     * Fichiers compiles (public/build/manifest.json) et icones. Sans les cartes de code source, les licences ni
     * les polices .ttf (toutes ont leur version .woff2, que les navigateurs prennent).
     *
     * @return list<string>
     */
    private function files(): array
    {
        $files = ['/favicon.png', '/manifest.webmanifest', '/icons/icon-192.png', '/icons/icon-512.png'];
        $manifest = $this->projectDir . '/public/build/manifest.json';
        $entries = is_file($manifest) ? json_decode((string) file_get_contents($manifest), true) : null;
        foreach (is_array($entries) ? $entries : [] as $path) {
            if (is_string($path) && str_starts_with($path, '/build/') && preg_match('/\.(map|txt|ttf)$/', $path) !== 1) {
                $files[] = $path;
            }
        }

        return array_values(array_unique($files));
    }

    private static function stamp(\DateTimeInterface $date): string
    {
        return (string) $date->getTimestamp();
    }
}
