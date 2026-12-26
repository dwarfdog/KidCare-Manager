<?php

namespace App\Controller;

use App\Entity\CareSlotPreset;
use App\Entity\Nanny;
use App\Repository\CareSlotPresetRepository;
use App\Repository\NannyRepository;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Vignettes: creneaux prets a l'emploi a glisser sur un jour du planning. */
#[Route('/care/presets', name: 'app_care_preset_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CarePresetController extends AbstractController
{
    public function __construct(
        private readonly CareSlotPresetRepository $presets,
        private readonly NannyRepository $nannies,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** Cree une vignette, ou modifie celle dont l'identifiant est transmis. */
    #[Route('', name: 'save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('care_preset', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $user = $this->getUser();
        $nanny = $this->nannies->findOneByPublicId((string) $request->request->get('nanny'));
        if (!$nanny instanceof Nanny || !$nanny->isAssignedTo($user)) {
            throw $this->createNotFoundException();
        }
        $publicId = trim((string) $request->request->get('preset'));
        $preset = $publicId !== '' ? $this->presets->findOneForUser($user, $publicId) : null;
        try {
            if ($preset === null) {
                $preset = (new CareSlotPreset())->setUser($user)->setPosition(count($this->presets->findActive($user)));
                $this->entityManager->persist($preset);
            }
            $preset
                ->setTimes(self::time((string) $request->request->get('start_time')), self::time((string) $request->request->get('end_time')))
                ->setMealsCount((int) $request->request->get('meals', 0))
                ->setLabel($request->request->get('label'))
                ->setNanny($request->request->getBoolean('all_nannies') ? null : $nanny);
            $this->entityManager->flush();
            $this->addFlash('success', 'Vignette enregistrée.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_care_index', ['publicId' => $nanny->getPublicId(), 'currentDate' => $this->currentDate($request)]);
    }

    /**
     * Enregistre le tableau des vignettes en une fois: lignes modifiees, lignes a retirer, lignes nouvelles.
     * Une ligne dont l'horaire est illisible est laissee telle qu'elle etait et signalee; les autres sont enregistrees.
     */
    #[Route('/batch', name: 'batch', methods: ['POST'])]
    public function batch(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('care_preset_batch', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $user = $this->getUser();
        $nannies = [];
        foreach ($this->nannies->findAssignedToUser($user) as $nanny) {
            $nannies[$nanny->getPublicId()] = $nanny;
        }
        $created = 0;
        $changed = 0;
        $removed = 0;
        $errors = [];

        foreach ($request->request->all('rows') as $publicId => $row) {
            $preset = is_array($row) ? $this->presets->findOneForUser($user, (string) $publicId) : null;
            if ($preset === null) {
                continue;
            }
            if (($row['remove'] ?? '') === '1') {
                $preset->archive();
                ++$removed;
                continue;
            }
            $before = [$preset->getStartTime(), $preset->getEndTime(), $preset->getMealsCount(), $preset->getLabel(), $preset->getNanny()?->getPublicId()];
            try {
                $this->fill($preset, $row, $nannies, false);
            } catch (\InvalidArgumentException $exception) {
                $errors[] = sprintf('%s - %s : %s', $before[0], $before[1], $exception->getMessage());
                continue;
            }
            if ($before !== [$preset->getStartTime(), $preset->getEndTime(), $preset->getMealsCount(), $preset->getLabel(), $preset->getNanny()?->getPublicId()]) {
                ++$changed;
            }
        }

        foreach ($request->request->all('new') as $row) {
            if (!is_array($row) || (trim(RequestText::of($row['start_time'] ?? null)) === '' && trim(RequestText::of($row['end_time'] ?? null)) === '')) {
                continue;
            }
            $preset = (new CareSlotPreset())->setUser($user);
            try {
                $this->fill($preset, $row, $nannies, true);
            } catch (\InvalidArgumentException $exception) {
                $errors[] = sprintf('nouvelle ligne « %s - %s » : %s', trim(RequestText::of($row['start_time'] ?? null)), trim(RequestText::of($row['end_time'] ?? null)), $exception->getMessage());
                continue;
            }
            $this->entityManager->persist($preset);
            ++$created;
        }
        $this->entityManager->flush();

        $parts = array_filter([
            $created > 0 ? sprintf('%d ajoutée%s', $created, $created > 1 ? 's' : '') : null,
            $changed > 0 ? sprintf('%d modifiée%s', $changed, $changed > 1 ? 's' : '') : null,
            $removed > 0 ? sprintf('%d retirée%s', $removed, $removed > 1 ? 's' : '') : null,
        ]);
        if ($parts !== []) {
            $this->addFlash('success', 'Vignettes enregistrées : ' . implode(', ', $parts) . '. Les gardes déjà créées ne changent pas.');
        } elseif ($errors === []) {
            $this->addFlash('info', 'Aucun changement à enregistrer.');
        }
        foreach ($errors as $error) {
            $this->addFlash('error', 'Vignette non enregistrée (' . $error . ')');
        }

        return $this->redirectToRoute('app_care_template_index', ['tab' => 'vignettes']);
    }

    #[Route('/{publicId}/delete', name: 'delete', methods: ['POST'])]
    public function delete(string $publicId, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('care_preset_delete_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $preset = $this->presets->findOneForUser($this->getUser(), $publicId);
        if ($preset === null) {
            throw $this->createNotFoundException();
        }
        $preset->archive();
        $this->entityManager->flush();
        $this->addFlash('warning', 'Vignette retirée. Les gardes déjà créées ne changent pas.');
        $nanny = $this->nannies->findOneByPublicId((string) $request->request->get('nanny'));

        return $this->redirectToRoute('app_care_index', array_filter(['publicId' => $nanny?->getPublicId(), 'currentDate' => $nanny !== null ? $this->currentDate($request) : null]));
    }

    /**
     * Reporte une ligne du tableau sur une vignette. Le champ "nanny" vide signifie "toutes les nounous";
     * absent (une seule nounou: la colonne n'est pas affichee), il laisse la vignette comme elle est.
     *
     * @param array<array-key, mixed>  $row
     * @param array<string, Nanny>     $nannies nounous de l'utilisateur, par identifiant public
     */
    private function fill(CareSlotPreset $preset, array $row, array $nannies, bool $isNew): void
    {
        $nanny = $isNew ? null : $preset->getNanny();
        if (array_key_exists('nanny', $row)) {
            $key = trim(RequestText::of($row['nanny']));
            if ($key !== '' && !isset($nannies[$key])) {
                throw new \InvalidArgumentException('Nounou inconnue.');
            }
            $nanny = $key !== '' ? $nannies[$key] : null;
        }
        $preset
            ->setTimes(self::time(RequestText::of($row['start_time'] ?? null)), self::time(RequestText::of($row['end_time'] ?? null)))
            ->setMealsCount((int) ($row['meals'] ?? 0))
            ->setLabel(isset($row['label']) ? RequestText::of($row['label']) : null)
            ->setNanny($nanny);
    }

    /** Accepte "06:45" comme "6:45" ou "645"; refuse le reste. */
    private static function time(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (preg_match('/^(\d{1,2})\D+(\d{1,2})$/', trim($value), $match) === 1) {
            $digits = sprintf('%02d%02d', $match[1], $match[2]);
        } elseif (strlen($digits) <= 2 && $digits !== '') {
            $digits = sprintf('%02d00', $digits);
        } elseif (strlen($digits) === 3) {
            $digits = '0' . $digits;
        }
        if (strlen($digits) !== 4 || (int) substr($digits, 0, 2) > 23 || (int) substr($digits, 2) > 59) {
            throw new \InvalidArgumentException('Horaire invalide : saisissez par exemple 06:45.');
        }

        return substr($digits, 0, 2) . ':' . substr($digits, 2);
    }

    private function currentDate(Request $request): ?string
    {
        $date = (string) $request->request->get('current_date');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }
}
