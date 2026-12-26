<?php

namespace App\Controller\Bank;

use App\Entity\BankAsset;
use App\Repository\BankAssetRepository;
use App\Service\BankNetWorthService;
use App\Service\BankRequestResolver;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class NetWorthController extends AbstractController
{
    use BankControllerTrait;

    public function __construct(
        private readonly BankAssetRepository $assets,
        private readonly BankNetWorthService $netWorth,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/net-worth', name: 'net_worth', methods: ['GET', 'POST'])]
    public function netWorth(Request $request): Response
    {
        $user = $this->currentUser();
        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'bank_asset_save');
            try {
                $publicId = (string) $request->request->get('asset', '');
                $asset = $publicId !== '' ? $this->assets->findOneForUser($user, $publicId) : (new BankAsset())->setUser($user);
                if ($asset === null || $asset->getArchivedAt() !== null) {
                    throw new \InvalidArgumentException('Élément de patrimoine introuvable.');
                }
                $name = trim((string) $request->request->get('name'));
                $value = FrenchNumber::typed($request->request->get('value'));
                $date = BankRequestResolver::parseDate((string) $request->request->get('date')) ?? new \DateTimeImmutable('today');
                if ($name === '') {
                    throw new \InvalidArgumentException('Le nom est obligatoire.');
                }
                if ($value === null || $value < 0) {
                    throw new \InvalidArgumentException('La valeur doit être un montant positif (une dette se saisit avec le type « Dette »).');
                }
                if ($date > new \DateTimeImmutable('today')) {
                    throw new \InvalidArgumentException('La date de l\'estimation ne peut pas être dans le futur.');
                }

                $asset->setName(mb_substr($name, 0, 120))->setType((string) $request->request->get('type'));
                $this->entityManager->persist($asset);
                $this->netWorth->record($asset, $value, $date);
                $this->entityManager->flush();
                $this->addFlash('success', 'Valeur enregistrée.');

                return $this->redirectToRoute('app_bank_net_worth');
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        }

        $assets = $this->assets->findActiveForUser($user);

        return $this->render('bank/net_worth.html.twig', [
            'assets' => $assets,
            'snapshot' => $this->netWorth->snapshot($user),
            'history' => $this->netWorth->history($user, $assets),
            // Apres un refus, la saisie reste dans la page (un enregistrement renvoie a une page neuve).
            'typed' => array_filter($request->request->all(), 'is_scalar'),
        ]);
    }

    #[Route('/net-worth/{publicId}/archive', name: 'asset_archive', methods: ['POST'])]
    public function assetArchive(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_asset_archive_' . $publicId);
        $asset = $this->assets->findOneForUser($this->currentUser(), $publicId);
        if ($asset === null) {
            throw $this->createNotFoundException();
        }
        $asset->archive();
        $this->entityManager->flush();
        $this->addFlash('warning', 'Élément de patrimoine archivé.');

        return $this->redirectToRoute('app_bank_net_worth');
    }
}
