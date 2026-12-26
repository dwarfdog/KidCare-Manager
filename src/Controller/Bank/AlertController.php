<?php

namespace App\Controller\Bank;

use App\Entity\BankAlertSetting;
use App\Repository\BankAlertSettingRepository;
use App\Repository\BankRecurringRuleRepository;
use App\Repository\BankTransactionRepository;
use App\Service\BankAlertService;
use App\Service\BankLoanCalculator;
use App\Service\BankNaturalSorter;
use App\Service\BankRecurringRuleManager;
use App\Service\BankTransactionManager;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AlertController extends AbstractController
{
    use BankControllerTrait;

    public function __construct(
        private readonly BankAlertSettingRepository $settings,
        private readonly BankAlertService $alerts,
        private readonly BankRecurringRuleRepository $ruleRepository,
        private readonly BankRecurringRuleManager $ruleManager,
        private readonly BankLoanCalculator $loanCalculator,
        private readonly BankNaturalSorter $sorter,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @param array<string, string> $typed saisie d'un formulaire refuse */
    #[Route('/alerts', name: 'alerts', methods: ['GET'])]
    public function alerts(BankTransactionRepository $transactionRepository, BankTransactionManager $transactionManager, array $typed = []): Response
    {
        $user = $this->currentUser();
        $targets = $this->targets();
        $global = $this->settings->findGlobalForUser($user);

        $overrides = [];
        foreach ($this->settings->findAllForUser($user) as $setting) {
            if (!$setting->isGlobal()) {
                $overrides[] = ['setting' => $setting, 'label' => $targets[$setting->getTargetType()][$setting->getTargetPublicId()] ?? null];
            }
        }

        return $this->render('bank/alerts.html.twig', [
            'globalActive' => $global?->isActive() ?? true,
            'globalDelay' => $global?->getDelayDays() ?? BankAlertSetting::DEFAULT_DELAY_DAYS,
            'overrides' => $overrides,
            'targets' => $targets,
            'pending' => $transactionRepository->findUnverifiedGenerated($user, null, 50),
            'transactionManager' => $transactionManager,
            'maxDelay' => BankAlertSetting::MAX_DELAY_DAYS,
            'typed' => $typed,
        ]);
    }

    #[Route('/alerts/save', name: 'alert_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $this->requireCsrf($request, 'bank_alert_save');
        $user = $this->currentUser();
        $targetType = (string) $request->request->get('target_type', BankAlertSetting::TARGET_GLOBAL);
        $targetId = (string) $request->request->get('target_public_id', '');
        $delay = RequestText::whole($request->request->get('delay', (string) BankAlertSetting::DEFAULT_DELAY_DAYS));

        try {
            if ($delay === null || $delay > BankAlertSetting::MAX_DELAY_DAYS) {
                throw new \InvalidArgumentException(sprintf('Le délai doit être compris entre 0 et %d jours.', BankAlertSetting::MAX_DELAY_DAYS));
            }
            if ($targetType === BankAlertSetting::TARGET_GLOBAL) {
                $setting = $this->alerts->globalSetting($user);
            } else {
                if (!isset($this->targets()[$targetType][$targetId])) {
                    throw new \InvalidArgumentException('Choisissez une récurrence ou un prêt dans la liste.');
                }
                $setting = $this->settings->findOneForTarget($user, $targetType, $targetId) ?? (new BankAlertSetting())->setUser($user)->setTarget($targetType, $targetId);
                $this->entityManager->persist($setting);
            }
            $setting->setDelayDays($delay)->setActive($request->request->getBoolean('active'));
            $this->entityManager->flush();
            $this->addFlash('success', 'Réglage enregistré.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->refusedForm($request, 'alerts', 'app_bank_alerts');
        }

        return $this->redirectToRoute('app_bank_alerts');
    }

    #[Route('/alerts/{publicId}/delete', name: 'alert_delete', methods: ['POST'])]
    public function delete(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_alert_delete_' . $publicId);
        $setting = $this->settings->findOneForUser($this->currentUser(), $publicId);
        if ($setting === null || $setting->isGlobal()) {
            throw $this->createNotFoundException();
        }
        $this->entityManager->remove($setting);
        $this->entityManager->flush();
        $this->addFlash('warning', 'Réglage individuel supprimé : le réglage général s\'applique de nouveau.');

        return $this->redirectToRoute('app_bank_alerts');
    }

    /**
     * Cibles possibles d'un reglage individuel, par type, triees par libelle.
     *
     * @return array<string, array<string, string>> type de cible => (identifiant public => libelle)
     */
    private function targets(): array
    {
        $user = $this->currentUser();

        $rules = [];
        foreach ($this->ruleRepository->findActiveForUser($user) as $rule) {
            $rules[$rule->getPublicId()] = $this->ruleManager->label($rule);
        }
        $loans = [];
        $overview = $this->loanCalculator->overview($user);
        foreach ([BankLoanCalculator::STATUS_ACTIVE, BankLoanCalculator::STATUS_INCOMPLETE] as $status) {
            foreach ($overview[$status] as $loan) {
                $loans[$loan['account']->getPublicId()] = $loan['name'];
            }
        }
        uasort($rules, fn (string $left, string $right): int => $this->sorter->compare($left, $right));
        uasort($loans, fn (string $left, string $right): int => $this->sorter->compare($left, $right));

        return [BankAlertSetting::TARGET_RECURRING => $rules, BankAlertSetting::TARGET_LOAN => $loans];
    }
}
