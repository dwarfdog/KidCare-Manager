<?php

namespace App\Controller\Bank;

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\User;
use App\Form\BankAnticipatedChargeType;
use App\Repository\BankAnticipatedChargeRepository;
use App\Service\BankAccountManager;
use App\Service\BankAnticipatedChargeManager;
use App\Service\BankAnticipatedChargeReader;
use App\Service\BankChoiceProvider;
use App\Service\BankOperationsWrite;
use App\Service\BankRequestResolver;
use App\Service\BankTransactionManager;
use App\Service\FrenchCount;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Page « Charges anticipées » et actions sur leurs periodes (« N'aura pas lieu », « Elle aura lieu », detacher). */
#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AnticipatedChargeController extends AbstractController
{
    use BankControllerTrait;

    public function __construct(
        private readonly BankAnticipatedChargeManager $manager,
        private readonly BankAnticipatedChargeReader $reader,
        private readonly BankAnticipatedChargeRepository $chargeRepository,
        private readonly BankChoiceProvider $choices,
        private readonly BankRequestResolver $resolver,
        private readonly BankAccountManager $accountManager,
        private readonly BankTransactionManager $transactionManager,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/anticipated-charges', name: 'anticipated', methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function index(Request $request): Response
    {
        $user = $this->currentUser();
        $form = $this->form($user, ['startDate' => new \DateTime('today'), 'frequency' => BankAnticipatedCharge::FREQUENCY_MONTHLY]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $charge = $this->manager->create($user, $form->getData());
                $this->addFlash('success', sprintf('Charge anticipée « %s » créée : son montant est réservé dans chaque période attendue.', $this->reader->label($charge)));

                return $this->redirectToRoute('app_bank_anticipated');
            } catch (\InvalidArgumentException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        // Les reservations sont a jour a l'ouverture de la page (fin de periode passee, nouvelle periode).
        $this->manager->synchronize($user);

        return $this->render('bank/anticipated.html.twig', [
            'overview' => $this->reader->overview($user),
            'form' => $form,
            'showForm' => $form->isSubmitted(),
            'accountManager' => $this->accountManager,
            'transactionManager' => $this->transactionManager,
        ]);
    }

    #[Route('/anticipated-charges/{publicId}/edit', name: 'anticipated_edit', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function edit(string $publicId, Request $request): Response
    {
        $user = $this->currentUser();
        $charge = $this->charge($user, $publicId);
        if (!$charge->isActive()) {
            $this->addFlash('error', 'Cette charge anticipée est arrêtée.');

            return $this->redirectToRoute('app_bank_anticipated');
        }
        $form = $this->form($user, [
            'label' => $this->reader->label($charge),
            'amount' => $charge->getAmount(),
            'account' => $charge->getAccount(),
            'category' => $charge->getCategory(),
            'frequency' => $charge->getFrequency(),
            'month' => $charge->getMonth(),
            'member' => $charge->getMember(),
            'startDate' => $charge->getStartDate(),
            'endDate' => $charge->getEndDate(),
        ], $charge);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $result = $this->manager->update($user, $charge, $form->getData());
                $this->addFlash('success', FrenchCount::format(
                    'Charge anticipée modifiée : %d réservation(s) recalculée(s)%s. Les dépenses déjà rattachées ne changent pas.',
                    $result['replaced'],
                    $result['kept'] > 0 ? FrenchCount::format(', %d réservation(s) retouchée(s) à la main conservée(s)', $result['kept']) : '',
                ));

                return $this->redirectToRoute('app_bank_anticipated');
            } catch (\InvalidArgumentException $exception) {
                $form->addError(new FormError($exception->getMessage()));
                $this->entityManager->refresh($charge);
            }
        }

        return $this->render('bank/anticipated_form.html.twig', ['form' => $form, 'charge' => $charge, 'label' => $this->reader->label($charge)]);
    }

    #[Route('/anticipated-charges/{publicId}/stop', name: 'anticipated_stop', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['POST'])]
    #[BankOperationsWrite]
    public function stop(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_anticipated_stop_' . $publicId);
        $user = $this->currentUser();
        $charge = $this->charge($user, $publicId);
        $removed = $this->manager->stop($user, $charge);
        $this->addFlash('warning', FrenchCount::format('Charge anticipée « %s » arrêtée : %d réservation(s) retirée(s). Les dépenses rattachées gardent leur lien.', $this->reader->label($charge), $removed));

        return $this->redirectToRoute('app_bank_anticipated');
    }

    #[Route('/anticipated-charges/{publicId}/skip', name: 'anticipated_skip', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['POST'])]
    #[BankOperationsWrite]
    public function skip(string $publicId, Request $request): Response
    {
        $period = (string) $request->request->get('period', '');
        $this->requireCsrf($request, 'bank_anticipated_period_' . $publicId . '_' . $period);
        $user = $this->currentUser();
        $charge = $this->charge($user, $publicId);
        try {
            $this->manager->skip($user, $charge, $period);
            $this->addFlash('info', sprintf('« %s » n\'aura pas lieu sur la période %s : sa réservation est retirée du reste à vivre.', $this->reader->label($charge), BankAnticipatedChargeManager::periodText($this->reader->period($user, $period))));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->back($request);
    }

    #[Route('/anticipated-charges/{publicId}/unskip', name: 'anticipated_unskip', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['POST'])]
    #[BankOperationsWrite]
    public function unskip(string $publicId, Request $request): Response
    {
        $period = (string) $request->request->get('period', '');
        $this->requireCsrf($request, 'bank_anticipated_period_' . $publicId . '_' . $period);
        $user = $this->currentUser();
        $charge = $this->charge($user, $publicId);
        try {
            $this->manager->unskip($user, $charge, $period);
            $this->addFlash('success', sprintf('« %s » aura lieu sur la période %s : son montant est de nouveau réservé.', $this->reader->label($charge), BankAnticipatedChargeManager::periodText($this->reader->period($user, $period))));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->back($request);
    }

    #[Route('/transactions/{publicId}/anticipated-detach', name: 'anticipated_detach', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['POST'])]
    #[BankOperationsWrite]
    public function detach(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_anticipated_detach_' . $publicId);
        $user = $this->currentUser();
        $transaction = $this->resolver->transaction($user, $publicId);
        $charge = $transaction->getAnticipatedCharge();
        if ($charge !== null && !$transaction->isAnticipatedReservation()) {
            $this->manager->link($user, $transaction, null);
            $this->addFlash('warning', sprintf('Dépense détachée de « %s ». Si sa période n\'est pas terminée, la réservation revient.', $this->reader->label($charge)));
        }

        return $this->redirectToRoute('app_bank_transaction_edit', ['publicId' => $publicId]);
    }

    /** Charges auxquelles rattacher une depense en cours de saisie (meme categorie ou libelle proche). */
    #[Route('/anticipated-charges/suggest', name: 'anticipated_suggest', methods: ['GET'])]
    public function suggest(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $label = trim((string) $request->query->get('label', ''));
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->query->get('date', '')) ?: new \DateTimeImmutable('today');
        $category = $request->query->get('category', '') !== '' ? $this->resolver->categoryFromQuery($user, $request, 'category') : null;
        $account = $request->query->get('account', '') !== '' ? $this->resolver->accountFromQuery($user, $request, 'account') : null;
        $exclude = null;
        $excludeId = (string) $request->query->get('exclude', '');
        if (preg_match('/^[0-9A-Z]{26}$/', $excludeId) === 1) {
            $exclude = $this->resolver->transaction($user, $excludeId);
        }

        $suggestions = [];
        foreach ($this->reader->suggestions($user, $label, $category, $date, $account, $exclude) as $suggestion) {
            $suggestions[] = [
                'id' => $suggestion['charge']->getPublicId(),
                'label' => $suggestion['label'],
                'amount' => $suggestion['charge']->getAmount(),
                'period' => BankAnticipatedChargeManager::periodText($suggestion['period']),
                'reasons' => $suggestion['reasons'],
            ];
        }

        return $this->json(['suggestions' => $suggestions]);
    }

    /** @param array<string, mixed> $data */
    private function form(User $user, array $data, ?BankAnticipatedCharge $charge = null): FormInterface
    {
        $accounts = array_filter(
            $this->choices->accounts($user, $charge?->getAccount()),
            static fn (BankAccount $account): bool => $account->getType() === BankAccount::TYPE_CURRENT,
        );

        return $this->createForm(BankAnticipatedChargeType::class, $data, [
            'account_choices' => $accounts,
            'category_choices' => $this->choices->expenseCategories($user, $charge?->getCategory()),
            'member_choices' => $this->choices->members($user),
        ]);
    }

    private function charge(User $user, string $publicId): BankAnticipatedCharge
    {
        $charge = $this->chargeRepository->findOneForUserByPublicId($user, $publicId);
        if ($charge === null) {
            throw $this->createNotFoundException();
        }

        return $charge;
    }

    /** Retour a la page d'origine (chemin interne seulement), sinon a la page des charges anticipees. */
    private function back(Request $request): RedirectResponse
    {
        $back = (string) $request->request->get('_back', '');
        // Chemin interne seulement: ni « // », ni barre oblique inverse, ni caractere de controle (un navigateur retire
        // tabulations et retours a la ligne, ce qui pourrait refaire un « // »).
        if ($back !== '' && str_starts_with($back, '/') && !str_starts_with($back, '//') && !str_contains($back, '\\') && preg_match('/[\x00-\x1f\x7f]/', $back) !== 1) {
            return $this->redirect($back);
        }

        return $this->redirectToRoute('app_bank_anticipated');
    }
}
