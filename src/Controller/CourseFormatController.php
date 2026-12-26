<?php

namespace App\Controller;

use App\Entity\CourseReceipt;
use App\Repository\CourseReceiptFormatRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\Course\CourseReceiptFormatManager;
use App\Service\Course\CourseReceiptImportService;
use App\Service\Course\CourseReceiptParser;
use App\Service\Course\CourseReceiptWrite;
use App\Service\Course\Reader\ConfigurableReader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Reglage, depuis un ticket importe, de la facon de lire les tickets de son enseigne: le texte lu a
 * gauche, la description de la forme au milieu, le resultat en direct a droite.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseFormatController extends AbstractController
{
    #[Route('/receipts/{publicId}/format', name: 'receipt_format', methods: ['GET', 'POST'])]
    #[CourseReceiptWrite(keepsForm: true)]
    public function format(
        string $publicId,
        Request $request,
        CourseReceiptRepository $receipts,
        CourseReceiptFormatRepository $formats,
        CourseReceiptFormatManager $manager,
        CourseReceiptImportService $importService,
        CourseReceiptParser $parser,
        EntityManagerInterface $entityManager,
    ): Response {
        $receipt = $this->receiptOr404($publicId, $receipts);
        if ($receipt->isArchived()) {
            $this->addFlash('warning', 'Ce ticket est archivé : il n\'est plus modifiable. Un format se règle depuis un ticket qui ne l\'est pas.');

            return $this->redirectToRoute('app_courses_receipts');
        }
        $rawText = $manager->rawText($receipt);
        if (trim($rawText) === '') {
            $this->addFlash('warning', 'Ce ticket n\'a pas de texte lu : il n\'y a rien sur quoi régler un format.');

            return $this->redirectToRoute('app_courses_receipt_review', ['publicId' => $publicId]);
        }

        $format = $manager->formatOf($this->getUser(), $receipt);
        $selected = $request->isMethod('POST') ? (string) $request->request->get('formatId', '') : (string) $request->query->get('format', '');
        if ($selected !== '') {
            $format = $formats->findOneForUserByPublicId($this->getUser(), $selected) ?? $format;
        }
        if ($selected === 'new') {
            $format = null;
        }

        $input = $format !== null
            ? ['name' => $format->getName(), 'detectText' => $format->getDetectText(), 'country' => $format->getCountry()] + ConfigurableReader::normalize($format->getConfig())
            : ['name' => (string) $receipt->getStoreChainGuess(), 'detectText' => '', 'country' => $receipt->getStoreCountryGuess() ?? 'FR'] + ConfigurableReader::DEFAULTS;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('courses_format_' . $publicId, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }
            $input = (array) $request->request->all('format') + $input;
            try {
                $busy = $request->attributes->get(CourseReceiptWrite::BUSY);
                if (is_string($busy)) {
                    throw new \InvalidArgumentException($busy);
                }
                $saved = $manager->save($this->getUser(), $format, $input);
                $entityManager->flush();
                $reread = $importService->reread($this->getUser(), $receipt);
                $entityManager->flush();
                $this->addFlash('success', sprintf(
                    'Format « %s » enregistré : il sert désormais à tous les tickets où figure « %s ».%s',
                    $saved->getName(),
                    $saved->getDetectText(),
                    $reread ? ' Ce ticket a été relu avec lui.' : '',
                ));

                return $this->redirectToRoute($receipt->isConfirmed() ? 'app_courses_receipt_show' : 'app_courses_receipt_review', ['publicId' => $publicId]);
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        }

        return $this->render('courses/receipt_format.html.twig', [
            'receipt' => $receipt,
            'textLines' => $parser->lines($rawText),
            'format' => $format,
            'input' => $input,
            'formats' => $formats->findActiveForUser($this->getUser()),
            'columns' => ConfigurableReader::COLUMNS,
            'labels' => ConfigurableReader::LABELS,
            'details' => ConfigurableReader::DETAILS,
        ]);
    }

    /** Apercu d'un reglage en cours de saisie: rien n'est enregistre. */
    #[Route('/receipts/{publicId}/format/preview', name: 'receipt_format_preview', methods: ['POST'])]
    public function preview(string $publicId, Request $request, CourseReceiptRepository $receipts, CourseReceiptFormatManager $manager): JsonResponse
    {
        if (!$this->isCsrfTokenValid('courses_format_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $receipt = $this->receiptOr404($publicId, $receipts);

        return $this->json($manager->preview($manager->rawText($receipt), (array) $request->request->all('format')));
    }

    #[Route('/formats/{publicId}/delete', name: 'format_delete', methods: ['POST'])]
    #[CourseReceiptWrite(receipt: 'receipt')]
    public function delete(
        string $publicId,
        Request $request,
        CourseReceiptFormatRepository $formats,
        CourseReceiptRepository $receipts,
        CourseReceiptFormatManager $manager,
        CourseReceiptImportService $importService,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('courses_format_delete_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $format = $formats->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($format === null) {
            throw $this->createNotFoundException();
        }
        $manager->delete($this->getUser(), $format);
        $entityManager->flush();

        // Le ticket d'origine est relu sans ce format: la lecture integree reprend la main.
        $receipt = $receipts->findOneForUserByPublicId($this->getUser(), (string) $request->request->get('receipt'));
        $reread = $receipt !== null && $importService->reread($this->getUser(), $receipt);
        $entityManager->flush();
        $this->addFlash('warning', sprintf('Le format « %s » est supprimé : la lecture intégrée reprend pour cette enseigne.%s', $format->getName(), $reread ? ' Ce ticket a été relu.' : ''));

        return $receipt !== null && !$receipt->isArchived()
            ? $this->redirectToRoute($receipt->isConfirmed() ? 'app_courses_receipt_show' : 'app_courses_receipt_review', ['publicId' => $receipt->getPublicId()])
            : $this->redirectToRoute('app_courses_receipts');
    }

    private function receiptOr404(string $publicId, CourseReceiptRepository $repository): CourseReceipt
    {
        $receipt = $repository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$receipt instanceof CourseReceipt) {
            throw $this->createNotFoundException();
        }

        return $receipt;
    }
}
