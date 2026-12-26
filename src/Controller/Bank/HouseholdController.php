<?php

namespace App\Controller\Bank;

use App\Entity\BankHouseholdMember;
use App\Repository\BankHouseholdMemberRepository;
use App\Repository\BankReportingRepository;
use App\Service\BankHouseholdService;
use App\Service\BankRequestResolver;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Usage a deux: les personnes du foyer, ce que chacune depense et sa contribution aux charges communes.
 */
#[Route('/bank/household', name: 'app_bank_household')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class HouseholdController extends AbstractController
{
    use BankControllerTrait;

    private const PERIODS = ['3' => '3 mois', '6' => '6 mois', '12' => '12 mois'];

    public function __construct(
        private readonly BankHouseholdMemberRepository $memberRepository,
        private readonly BankHouseholdService $household,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @param array<string, string> $typed saisie d'un formulaire refuse */
    #[Route('', name: '', methods: ['GET'])]
    public function index(Request $request, BankReportingRepository $reporting, array $typed = []): Response
    {
        $user = $this->currentUser();
        $today = new \DateTimeImmutable('today');
        $period = (string) $request->query->get('period', '3');
        if (!isset(self::PERIODS[$period])) {
            $period = '3';
        }
        // Mois termines seulement, et jamais avant le debut du suivi.
        $to = $today->modify('first day of this month')->modify('-1 day');
        $from = $to->modify('first day of this month')->modify('-' . ((int) $period - 1) . ' months');
        $first = $reporting->firstRealDate($user);
        if ($first !== null && $from < $first->modify('first day of this month')) {
            $from = $first->modify('first day of this month');
        }

        return $this->render('bank/household.html.twig', [
            'overview' => $from <= $to ? $this->household->overview($user, $from, $to) : null,
            'members' => $this->memberRepository->findActiveForUser($user),
            'periods' => self::PERIODS,
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'typed' => $typed,
        ]);
    }

    #[Route('/members', name: '_member_save', methods: ['POST'])]
    public function memberSave(Request $request): Response
    {
        $this->requireCsrf($request, 'bank_household_member');
        $user = $this->currentUser();
        $publicId = (string) $request->request->get('member', '');
        $member = $publicId !== '' ? $this->memberRepository->findOneForUser($user, $publicId) : null;
        $name = trim((string) $request->request->get('name'));
        try {
            $share = FrenchNumber::typed($request->request->get('share'), true);
        } catch (\InvalidArgumentException $refusal) {
            $this->addFlash('error', 'Part attendue : ' . $refusal->getMessage());

            return $this->refusedForm($request, 'index', 'app_bank_household');
        }
        if ($name === '' || ($share !== null && ($share < 0 || $share > 100))) {
            $this->addFlash('error', $name === '' ? 'Le prénom est obligatoire.' : 'La part attendue est un pourcentage entre 0 et 100.');

            return $this->refusedForm($request, 'index', 'app_bank_household');
        }
        if ($member === null) {
            $member = (new BankHouseholdMember())->setUser($user);
            $this->entityManager->persist($member);
        }
        $member->setName($name)->setColor((string) $request->request->get('color', '#0f766e'))->setSharePercent($share)->setIsCaredChild($request->request->getBoolean('cared_child'));
        $this->entityManager->flush();
        $this->addFlash('success', sprintf('%s enregistré(e).', $member->getName()));

        return $this->redirectToRoute('app_bank_household');
    }

    #[Route('/members/{publicId}/archive', name: '_member_archive', methods: ['POST'])]
    public function memberArchive(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_household_member_archive_' . $publicId);
        $member = $this->memberRepository->findOneForUser($this->currentUser(), $publicId);
        if ($member === null) {
            throw $this->createNotFoundException();
        }
        $member->archive();
        $this->entityManager->flush();
        $this->addFlash('warning', sprintf('%s retiré(e) des listes. Ses opérations gardent son nom.', $member->getName()));

        return $this->redirectToRoute('app_bank_household');
    }
}
