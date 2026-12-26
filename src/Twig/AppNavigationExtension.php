<?php

namespace App\Twig;

use App\Entity\User;
use App\Repository\BankTransactionRepository;
use App\Repository\CourseLabelReadingRepository;
use App\Repository\CourseOfflineConflictRepository;
use App\Repository\CourseReceiptRepository;
use App\Repository\MonthlyPaymentRepository;
use App\Service\Course\CourseBudgetStatus;
use App\Service\KidCareContext;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Plan de navigation de l'application, en un seul endroit: la barre laterale (ordinateur), la barre du bas et les
 * pastilles de rubrique (telephone) et la recherche rapide (Ctrl+K) le lisent tous ici.
 *
 * Quatre espaces (Accueil, Nounou, Banque, Courses), chacun avec ses rubriques rangees en groupes. Une rubrique est
 * active quand la route courante commence par l'un de ses prefixes.
 *
 * Cinq compteurs « a faire » (Operations, Tickets, Paiements, Conflits et Prix d'etiquettes de Courses), et le nombre
 * d'objectifs du « Budget courses » depasses ou en passe de l'etre (Depenses), affiches seulement s'ils valent au moins
 * 1; raccourcis (premier groupe de chaque espace) sur l'Accueil et les pages hors espace.
 */
final class AppNavigationExtension extends AbstractExtension
{
    /** @var array<string, mixed>|null plan calcule une fois par requete */
    private ?array $cache = null;

    public function __construct(
        private readonly RequestStack $requests,
        private readonly UrlGeneratorInterface $urls,
        private readonly Security $security,
        private readonly KidCareContext $kidCare,
        private readonly BankTransactionRepository $transactions,
        private readonly CourseReceiptRepository $receipts,
        private readonly MonthlyPaymentRepository $payments,
        private readonly CourseOfflineConflictRepository $conflicts,
        private readonly CourseBudgetStatus $courseBudget,
        private readonly CourseLabelReadingRepository $labels,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('app_navigation', $this->navigation(...)),
        ];
    }

    /**
     * @return array{spaces: list<array<string, mixed>>, current: ?array<string, mixed>, page: ?array<string, mixed>, shortcuts: list<array<string, mixed>>, nannies: array<int, \App\Entity\Nanny>, nanny: ?\App\Entity\Nanny}
     */
    public function navigation(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $route = (string) ($this->requests->getCurrentRequest()?->attributes->get('_route') ?? '');
        $user = $this->security->getUser();
        $nannies = $user instanceof User ? $this->kidCare->nannies($user) : [];
        $nanny = $user instanceof User ? $this->kidCare->current($user) : null;
        $nannyId = $nanny?->getPublicId();
        // Compteurs « a faire »: cinq requetes COUNT par page, seulement pour un utilisateur connecte.
        $counts = $user instanceof User
            ? [
                'verify' => $this->transactions->countUnverifiedGenerated($user),
                'receipts' => $this->receipts->countPendingReviewForUser($user),
                'unpaid' => $this->payments->countUnpaidBeforeMonth($user, (new \DateTimeImmutable())->format('Y-m')),
                'conflicts' => $this->conflicts->countOpenForUser($user),
                'labels' => $this->labels->countForUser($user),
                // Sans objectif enregistre: une seule petite requete.
                'budget' => count($this->courseBudget->status($user)['signals'] ?? []),
            ]
            : ['verify' => 0, 'receipts' => 0, 'unpaid' => 0, 'conflicts' => 0, 'labels' => 0, 'budget' => 0];

        $spaces = [
            [
                'key' => 'home', 'label' => 'Accueil', 'icon' => 'house', 'route' => 'app_home', 'exact' => ['app_home'], 'prefixes' => [],
                'groups' => [],
            ],
            [
                'key' => 'nanny', 'label' => 'Nounou', 'icon' => 'children', 'route' => 'app_care_index', 'params' => $nannyId ? ['publicId' => $nannyId] : [],
                'prefixes' => ['app_care_', 'app_nanny_', 'app_monthly_payment_', 'app_kidcare_report'],
                'groups' => [
                    ['key' => 'nanny-main', 'label' => null, 'items' => [
                        ['label' => 'Planning', 'icon' => 'calendar-week', 'route' => 'app_care_index', 'params' => $nannyId ? ['publicId' => $nannyId] : [], 'exact' => ['app_care_index']],
                        ['label' => 'Paiements', 'icon' => 'euro-sign', 'route' => 'app_monthly_payment_index', 'prefixes' => ['app_monthly_payment_'], 'badge' => self::badge($counts['unpaid'], '%d paiement d\'un mois passé pas encore marqué payé', '%d paiements de mois passés pas encore marqués payés, toutes nounous confondues')],
                        ['label' => 'Nounous', 'icon' => 'user-group', 'route' => 'app_nanny_index', 'prefixes' => ['app_nanny_'], 'except' => ['app_nanny_document']],
                        ['label' => 'Modèles', 'icon' => 'clone', 'route' => 'app_care_template_index', 'prefixes' => ['app_care_template_']],
                    ]],
                    ['key' => 'nanny-tools', 'label' => 'Outils', 'items' => [
                        ['label' => 'Indisponibilités', 'icon' => 'calendar-xmark', 'route' => 'app_care_absence_index', 'params' => ['publicId' => $nannyId], 'prefixes' => ['app_care_absence'], 'needs' => $nannyId !== null],
                        ['label' => 'Documents', 'icon' => 'folder-open', 'route' => 'app_nanny_documents', 'params' => ['publicId' => $nannyId], 'prefixes' => ['app_nanny_document'], 'needs' => $nannyId !== null],
                        ['label' => 'Calendrier à partager', 'icon' => 'calendar-days', 'route' => 'app_care_calendar_manage', 'params' => ['publicId' => $nannyId], 'prefixes' => ['app_care_calendar'], 'needs' => $nannyId !== null],
                        ['label' => 'Rapports et exports', 'icon' => 'chart-column', 'route' => 'app_kidcare_report', 'params' => $nannyId ? ['nanny' => $nannyId] : [], 'prefixes' => ['app_kidcare_report']],
                    ]],
                ],
            ],
            [
                'key' => 'bank', 'label' => 'Banque', 'icon' => 'building-columns', 'route' => 'app_bank_index', 'prefixes' => ['app_bank_'],
                'groups' => [
                    ['key' => 'bank-main', 'label' => null, 'items' => [
                        ['label' => 'Tableau de bord', 'icon' => 'gauge', 'route' => 'app_bank_index', 'exact' => ['app_bank_index']],
                        ['label' => 'Opérations', 'icon' => 'list-ul', 'route' => 'app_bank_transactions', 'prefixes' => ['app_bank_transaction', 'app_bank_attachment', 'app_bank_transfer'], 'except' => ['app_bank_transactions_categorize'], 'badge' => self::badge($counts['verify'], '%d opération à vérifier : une récurrence ou une échéance de prêt passée en réelle toute seule', '%d opérations à vérifier : récurrences et échéances de prêt passées en réelles toutes seules')],
                        ['label' => 'Comptes', 'icon' => 'building-columns', 'route' => 'app_bank_accounts', 'prefixes' => ['app_bank_account']],
                    ]],
                    ['key' => 'bank-entry', 'label' => 'Saisir et ranger', 'items' => [
                        ['label' => 'Import d\'un fichier', 'icon' => 'file-import', 'route' => 'app_bank_import', 'prefixes' => ['app_bank_import', 'app_bank_incoming']],
                        ['label' => 'Contrôle du solde', 'icon' => 'check-double', 'route' => 'app_bank_balance_check', 'prefixes' => ['app_bank_balance_check']],
                        ['label' => 'Catégoriser en série', 'icon' => 'wand-magic-sparkles', 'route' => 'app_bank_transactions_categorize', 'prefixes' => ['app_bank_transactions_categorize']],
                    ]],
                    ['key' => 'bank-plan', 'label' => 'Prévoir', 'items' => [
                        ['label' => 'Récurrences', 'icon' => 'repeat', 'route' => 'app_bank_recurring', 'prefixes' => ['app_bank_recurring']],
                        ['label' => 'Charges anticipées', 'icon' => 'hourglass-half', 'route' => 'app_bank_anticipated', 'prefixes' => ['app_bank_anticipated']],
                        ['label' => 'Calendrier des échéances', 'icon' => 'calendar-days', 'route' => 'app_bank_calendar', 'prefixes' => ['app_bank_calendar']],
                        ['label' => 'Trésorerie à venir', 'icon' => 'chart-area', 'route' => 'app_bank_forecast', 'prefixes' => ['app_bank_forecast', 'app_bank_hypothesis']],
                    ]],
                    ['key' => 'bank-loans', 'label' => 'Prêts', 'items' => [
                        ['label' => 'Prêts', 'icon' => 'hand-holding-dollar', 'route' => 'app_bank_loans', 'prefixes' => ['app_bank_loans', 'app_bank_loan_show', 'app_bank_loan_re', 'app_bank_loan_cl', 'app_bank_loan_de', 'app_bank_loan_terms']],
                        ['label' => 'Capacité d\'emprunt', 'icon' => 'gauge-high', 'route' => 'app_bank_loan_capacity', 'prefixes' => ['app_bank_loan_capacity']],
                    ]],
                    ['key' => 'bank-analyze', 'label' => 'Analyser', 'items' => [
                        ['label' => 'Budgets', 'icon' => 'scale-balanced', 'route' => 'app_bank_budgets', 'prefixes' => ['app_bank_budgets', 'app_bank_budget_edit', 'app_bank_budget_archive']],
                        ['label' => 'Analyses', 'icon' => 'chart-pie', 'route' => 'app_bank_analytics', 'prefixes' => ['app_bank_analytics']],
                        ['label' => 'Bilan mensuel', 'icon' => 'file-lines', 'route' => 'app_bank_report', 'prefixes' => ['app_bank_report']],
                        ['label' => 'Besoins, envies, épargne', 'icon' => 'chart-simple', 'route' => 'app_bank_budget_split', 'prefixes' => ['app_bank_budget_split']],
                    ]],
                    ['key' => 'bank-wealth', 'label' => 'Épargne et patrimoine', 'items' => [
                        ['label' => 'Épargne et objectifs', 'icon' => 'bullseye', 'route' => 'app_bank_goals', 'prefixes' => ['app_bank_goal', 'app_bank_savings']],
                        ['label' => 'Patrimoine', 'icon' => 'sack-dollar', 'route' => 'app_bank_net_worth', 'prefixes' => ['app_bank_net_worth', 'app_bank_asset']],
                    ]],
                    ['key' => 'bank-config', 'label' => 'Réglages', 'items' => [
                        ['label' => 'Foyer', 'icon' => 'people-roof', 'route' => 'app_bank_household', 'prefixes' => ['app_bank_household']],
                        ['label' => 'Catégories', 'icon' => 'tags', 'route' => 'app_bank_categories', 'prefixes' => ['app_bank_categories', 'app_bank_category_edit', 'app_bank_category_archive', 'app_bank_category_family']],
                        ['label' => 'Règles de catégorisation', 'icon' => 'code-branch', 'route' => 'app_bank_category_rules', 'prefixes' => ['app_bank_category_rule']],
                        ['label' => 'Alertes', 'icon' => 'bell', 'route' => 'app_bank_alerts', 'prefixes' => ['app_bank_alert']],
                        ['label' => 'Synchronisation bancaire', 'icon' => 'rotate', 'route' => 'app_bank_sync', 'prefixes' => ['app_bank_sync']],
                    ]],
                ],
            ],
            [
                'key' => 'courses', 'label' => 'Courses', 'icon' => 'basket-shopping', 'route' => 'app_courses_index', 'prefixes' => ['app_courses_'],
                'groups' => [
                    ['key' => 'courses-main', 'label' => null, 'items' => [
                        ['label' => 'Mes courses', 'icon' => 'list-check', 'route' => 'app_courses_index', 'exact' => ['app_courses_index', 'app_courses_shopping_list_show', 'app_courses_shopping_list_new']],
                        ['label' => 'Catalogue', 'icon' => 'basket-shopping', 'route' => 'app_courses_products', 'prefixes' => ['app_courses_product', 'app_courses_card', 'app_courses_complete']],
                        ['label' => 'Comparer', 'icon' => 'scale-balanced', 'route' => 'app_courses_analytics', 'prefixes' => ['app_courses_analytics']],
                        ['label' => 'Tickets', 'icon' => 'receipt', 'route' => 'app_courses_receipts', 'prefixes' => ['app_courses_receipt', 'app_courses_attachment', 'app_courses_format'], 'badge' => self::badge($counts['receipts'], '%d ticket à relire, en cours de lecture ou en échec', '%d tickets à relire, en cours de lecture ou en échec')],
                        ['label' => 'Magasins', 'icon' => 'shop', 'route' => 'app_courses_stores', 'prefixes' => ['app_courses_store', 'app_courses_chain']],
                    ]],
                    ['key' => 'courses-follow', 'label' => 'Suivi', 'items' => [
                        ['label' => 'Dépenses', 'icon' => 'chart-pie', 'route' => 'app_courses_dashboard', 'prefixes' => ['app_courses_dashboard'], 'badge' => self::badge($counts['budget'], '%d objectif de dépenses des courses dépassé, ou qui le serait à ce rythme', '%d objectifs de dépenses des courses dépassés, ou qui le seraient à ce rythme')],
                        ['label' => 'Offres', 'icon' => 'percent', 'route' => 'app_courses_offers', 'prefixes' => ['app_courses_offer']],
                        ['label' => 'Relevé de prix', 'icon' => 'file-excel', 'route' => 'app_courses_price_survey', 'prefixes' => ['app_courses_price_survey']],
                        ['label' => 'Toutes les listes', 'icon' => 'rectangle-list', 'route' => 'app_courses_shopping_lists', 'exact' => ['app_courses_shopping_lists']],
                        ['label' => 'Étiquettes à valider', 'icon' => 'tag', 'route' => 'app_courses_labels', 'prefixes' => ['app_courses_label'], 'badge' => self::badge($counts['labels'], '%d étiquette photographiée sans réseau dont le prix attend votre validation', '%d étiquettes photographiées sans réseau dont les prix attendent votre validation')],
                        ['label' => 'Conflits', 'icon' => 'code-compare', 'route' => 'app_courses_conflicts', 'prefixes' => ['app_courses_conflict'], 'badge' => self::badge($counts['conflicts'], '%d conflit ou refus à régler : une action faite sans réseau n\'a pas pu s\'appliquer toute seule', '%d conflits ou refus à régler : des actions faites sans réseau n\'ont pas pu s\'appliquer toutes seules')],
                        ['label' => 'Journal de Claude', 'icon' => 'clock-rotate-left', 'route' => 'app_courses_journal', 'prefixes' => ['app_courses_journal']],
                    ]],
                    ['key' => 'courses-config', 'label' => 'Réglages', 'items' => [
                        ['label' => 'Familles et sous-catégories', 'icon' => 'tags', 'route' => 'app_courses_categories', 'prefixes' => ['app_courses_categor', 'app_courses_subcategor']],
                        ['label' => 'Profils d\'import', 'icon' => 'file-import', 'route' => 'app_courses_import_profiles', 'prefixes' => ['app_courses_import_profile']],
                        ['label' => 'Réglages', 'icon' => 'gear', 'route' => 'app_courses_settings', 'prefixes' => ['app_courses_settings']],
                    ]],
                ],
            ],
        ];

        $current = null;
        $page = null;
        foreach ($spaces as &$space) {
            $space['url'] = $this->urls->generate($space['route'], $space['params'] ?? []);
            $space['active'] = self::matches($route, $space);
            foreach ($space['groups'] as &$group) {
                $group['active'] = false;
                foreach ($group['items'] as &$item) {
                    $enabled = $item['needs'] ?? true;
                    $item['url'] = $enabled ? $this->urls->generate($item['route'], array_filter($item['params'] ?? [], static fn ($value): bool => $value !== null)) : null;
                    $item['hint'] = $enabled ? null : 'Ajoutez d\'abord une nounou.';
                    $item['active'] = $space['active'] && self::matches($route, $item);
                    if ($item['active']) {
                        $group['active'] = true;
                        $page = $item;
                    }
                }
                unset($item);
            }
            unset($group);
            if ($space['active']) {
                $current = $space;
            }
        }
        unset($space);

        // Raccourcis (Accueil et pages hors espace): le premier groupe, sans titre, de chaque espace qui en a.
        $shortcuts = [];
        foreach ($spaces as $space) {
            if ($space['groups'] !== []) {
                $shortcuts[] = ['key' => $space['key'], 'label' => $space['label'], 'icon' => $space['icon'], 'url' => $space['url'], 'items' => $space['groups'][0]['items']];
            }
        }

        return $this->cache = ['spaces' => $spaces, 'current' => $current, 'page' => $page, 'shortcuts' => $shortcuts, 'nannies' => $nannies, 'nanny' => $nanny];
    }

    /**
     * Pastille d'une rubrique: le nombre, et le texte complet lu par un lecteur d'ecran et montre au survol (« 13
     * opérations à vérifier : récurrences et échéances de prêt passées en réelles toutes seules »).
     *
     * @return array{count: int, text: string}|null
     */
    private static function badge(int $count, string $one, string $many): ?array
    {
        if ($count < 1) {
            return null;
        }

        return ['count' => $count, 'text' => sprintf($count > 1 ? $many : $one, $count)];
    }

    /** @param array<string, mixed> $entry */
    private static function matches(string $route, array $entry): bool
    {
        foreach ($entry['except'] ?? [] as $prefix) {
            if (str_starts_with($route, $prefix)) {
                return false;
            }
        }
        if (in_array($route, $entry['exact'] ?? [], true)) {
            return true;
        }
        foreach ($entry['prefixes'] ?? [] as $prefix) {
            if (str_starts_with($route, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
