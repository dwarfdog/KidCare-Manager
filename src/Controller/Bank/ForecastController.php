<?php

namespace App\Controller\Bank;

use App\Service\BankAccountManager;
use App\Service\BankForecastService;
use App\Service\BankHypothesisService;
use App\Service\BankRequestResolver;
use App\Service\BankSpendingBaseline;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ForecastController extends AbstractController
{
    use BankControllerTrait;

    public function __construct(
        private readonly BankRequestResolver $resolver,
        private readonly BankForecastService $forecast,
        private readonly BankAccountManager $accountManager,
        private readonly BankHypothesisService $hypotheses,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/calendar', name: 'calendar', methods: ['GET'])]
    public function calendar(Request $request): Response
    {
        $user = $this->currentUser();
        $today = new \DateTimeImmutable('today');
        $month = \DateTimeImmutable::createFromFormat('!Y-m', (string) $request->query->get('month', '')) ?: $today->modify('first day of this month');
        // Au-dela de deux ans, la projection n'a plus de sens; avant le debut du suivi non plus.
        $month = max($today->modify('first day of this month')->modify('-24 months'), min($month, $today->modify('first day of this month')->modify('+24 months')));
        $account = $this->resolver->accountFromQuery($user, $request, 'account');
        $accounts = $account !== null && !$account->isLoan() ? [$account] : null;

        return $this->render('bank/calendar.html.twig', [
            'view' => $this->forecast->monthView($user, $month, $accounts, $today),
            'today' => $today,
            'previous' => $month->modify('-1 month'),
            'next' => $month->modify('+1 month'),
            'account' => $account,
            'accounts' => $this->forecast->operatingAccounts($user),
            'accountManager' => $this->accountManager,
        ]);
    }

    /**
     * Tresorerie a venir: les engagements connus, puis un scenario qui y ajoute les depenses courantes
     * habituelles, les entrees non recurrentes (moyennes modifiables) et les hypotheses "et si".
     *
     * @param array<string, string> $typed saisie d'un formulaire refuse
     */
    #[Route('/forecast', name: 'forecast', methods: ['GET'])]
    public function forecast(Request $request, BankSpendingBaseline $baseline, array $typed = []): Response
    {
        $user = $this->currentUser();
        $today = new \DateTimeImmutable('today');
        $months = $request->query->getInt('months', 12);
        if (!in_array($months, [6, 12, 18, 24], true)) {
            $months = 12;
        }
        $accounts = $this->forecast->spendableAccounts($user);
        $average = $baseline->monthly($user, $accounts, 3, $today);
        // Les deux montants du scenario viennent de la moyenne, sauf s'ils sont saisis dans la page.
        $scenario = $refused = [];
        foreach (['spending' => ['Dépenses courantes par mois', $average['expense']], 'income' => ['Entrées non récurrentes par mois', $average['income']]] as $field => [$what, $usual]) {
            $scenario[$field] = max(0.0, $usual);
            try {
                $scenario[$field] = BankRequestResolver::typedAmount($request->query->get($field), $what) ?? $scenario[$field];
            } catch (\InvalidArgumentException $refusal) {
                $refused[$field] = $request->query->getString($field);
                $this->addFlash('error', $refusal->getMessage() . sprintf(' Le calcul ci-dessous garde la moyenne (%s).', FrenchNumber::money($scenario[$field])));
            }
        }
        ['spending' => $spending, 'income' => $income] = $scenario;

        // La part nounou ne se retire que des depenses moyennes: un montant saisi est pris tel quel.
        $nannyShare = abs($spending - $average['expense']) < 0.005 ? $average['nanny'] : 0.0;

        $projection = $this->forecast->monthlyProjection($user, $months, $accounts, $today);
        $end = $today->modify('first day of this month')->modify('+' . $months . ' months')->modify('last day of this month');
        $projection = $this->forecast->withScenario($projection, $spending, $income, $this->hypotheses->events($user, $today->modify('+1 day'), $end), $today, $nannyShare);

        return $this->render('bank/forecast.html.twig', [
            'projection' => $projection,
            'months' => $months,
            'average' => $average,
            'spending' => $spending,
            'income' => $income,
            'customized' => $request->query->has('spending') || $request->query->has('income'),
            'nanny_share' => $nannyShare,
            'hypotheses' => $this->hypotheses->list($user),
            'typed' => $typed,
            'refused' => $refused,
            'today' => $today,
        ]);
    }

    #[Route('/forecast/hypotheses', name: 'hypothesis_add', methods: ['POST'])]
    public function hypothesisAdd(Request $request): Response
    {
        $this->requireCsrf($request, 'bank_hypothesis');
        $date = BankRequestResolver::parseDate((string) $request->request->get('date'));
        $sign = $request->request->get('direction') === 'income' ? 1 : -1;
        try {
            $amount = BankRequestResolver::typedAmount($request->request->get('amount'), 'Montant', signed: true);
            if ($amount === null || $date === null) {
                throw new \InvalidArgumentException('Indiquez un montant et une date pour l\'hypothèse.');
            }
            if ($sign > 0 && $amount < 0) {
                throw new \InvalidArgumentException(sprintf('« %s » est négatif, et une entrée ne peut pas l\'être : choisissez « Dépense », ou écrivez le montant sans le signe « - ».', mb_substr(trim((string) $request->request->get('amount')), 0, 40)));
            }
            $this->hypotheses->add(
                $this->currentUser(),
                (string) $request->request->get('label'),
                $sign * abs($amount),
                $date,
                $request->request->getBoolean('monthly'),
                BankRequestResolver::parseDate((string) $request->request->get('until')),
            );
            $this->entityManager->flush();
            $this->addFlash('success', 'Hypothèse ajoutée au scénario.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->refusedForm($request, 'forecast', 'app_bank_forecast', [], $this->forecastQuery($request));
        }

        return $this->redirectToRoute('app_bank_forecast', $this->forecastQuery($request));
    }

    #[Route('/forecast/hypotheses/{publicId}/{action}', name: 'hypothesis_action', requirements: ['action' => 'toggle|delete'], methods: ['POST'])]
    public function hypothesisAction(string $publicId, string $action, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_hypothesis_' . $publicId);
        $hypothesis = $this->hypotheses->find($this->currentUser(), $publicId);
        if ($hypothesis === null) {
            throw $this->createNotFoundException();
        }
        if ($action === 'delete') {
            $this->entityManager->remove($hypothesis);
            $this->addFlash('warning', 'Hypothèse supprimée.');
        } else {
            $this->hypotheses->toggle($hypothesis);
        }
        $this->entityManager->flush();

        return $this->redirectToRoute('app_bank_forecast', $this->forecastQuery($request));
    }

    /** Les simulations "et si" vivent dans la tresorerie a venir. */
    #[Route('/simulations', name: 'simulations', methods: ['GET'])]
    public function simulations(): Response
    {
        return $this->redirectToRoute('app_bank_forecast');
    }

    /** @return array<string, string> reglages de la page a conserver apres une action */
    private function forecastQuery(Request $request): array
    {
        $query = [];
        foreach (['months', 'spending', 'income'] as $name) {
            $value = (string) $request->request->get('keep_' . $name, '');
            if ($value !== '') {
                $query[$name] = $value;
            }
        }

        return $query;
    }
}
