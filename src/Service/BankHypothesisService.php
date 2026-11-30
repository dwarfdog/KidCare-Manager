<?php

namespace App\Service;

use App\Entity\BankSimulation;
use App\Entity\User;
use App\Repository\BankSimulationRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Hypotheses "et si" de la tresorerie a venir: un mouvement suppose, ponctuel ou repete chaque mois,
 * que l'on peut activer ou couper. Elles s'ajoutent au scenario, jamais aux operations.
 */
final class BankHypothesisService
{
    public function __construct(
        private readonly BankSimulationRepository $repository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return list<array{entity: BankSimulation, label: string, amount: float, date: ?\DateTimeImmutable, monthly: bool, until: ?\DateTimeImmutable, enabled: bool}> */
    public function list(User $user): array
    {
        $rows = [];
        foreach ($this->repository->findBy(['user' => $user, 'archivedAt' => null], ['id' => 'ASC']) as $simulation) {
            $data = $simulation->getAssumptions();
            $rows[] = [
                'entity' => $simulation,
                'label' => $simulation->getName(),
                'amount' => round((float) ($data['amount'] ?? 0), 2),
                'date' => \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($data['date'] ?? '')) ?: null,
                'monthly' => (bool) ($data['monthly'] ?? false),
                'until' => \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($data['until'] ?? '')) ?: null,
                'enabled' => (bool) ($data['enabled'] ?? true),
            ];
        }

        return $rows;
    }

    public function add(User $user, string $label, float $amount, \DateTimeImmutable $date, bool $monthly, ?\DateTimeImmutable $until): BankSimulation
    {
        $label = trim($label);
        if ($label === '') {
            throw new \InvalidArgumentException('Donne un nom à cette hypothèse.');
        }
        if (abs($amount) < 0.005) {
            throw new \InvalidArgumentException('Le montant d\'une hypothèse ne peut pas être nul.');
        }
        if ($until !== null && $until < $date) {
            throw new \InvalidArgumentException('La fin d\'une hypothèse mensuelle doit suivre son début.');
        }
        $simulation = (new BankSimulation())->setUser($user)->setName(mb_substr($label, 0, 120))->setAssumptions([
            'amount' => round($amount, 2),
            'date' => $date->format('Y-m-d'),
            'monthly' => $monthly,
            'until' => $monthly ? $until?->format('Y-m-d') : null,
            'enabled' => true,
        ]);
        $this->entityManager->persist($simulation);

        return $simulation;
    }

    public function find(User $user, string $publicId): ?BankSimulation
    {
        return $this->repository->findOneBy(['user' => $user, 'publicId' => $publicId, 'archivedAt' => null]);
    }

    public function toggle(BankSimulation $simulation): void
    {
        $data = $simulation->getAssumptions();
        $data['enabled'] = !($data['enabled'] ?? true);
        $simulation->setAssumptions($data);
    }

    /**
     * Mouvements des hypotheses actives entre deux dates incluses.
     *
     * @return list<array{date: \DateTimeImmutable, amount: float, label: string}>
     */
    public function events(User $user, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $events = [];
        foreach ($this->list($user) as $hypothesis) {
            if (!$hypothesis['enabled'] || $hypothesis['date'] === null) {
                continue;
            }
            $end = $hypothesis['monthly'] ? min($to, $hypothesis['until'] ?? $to) : $hypothesis['date'];
            $day = (int) $hypothesis['date']->format('j');
            for ($month = $hypothesis['date']->modify('first day of this month'), $guard = 0; $guard < 600; $month = $month->modify('+1 month'), ++$guard) {
                $date = $month->setDate((int) $month->format('Y'), (int) $month->format('n'), min($day, (int) $month->format('t')));
                if ($date > $end) {
                    break;
                }
                if ($date >= $from && $date <= $to) {
                    $events[] = ['date' => $date, 'amount' => $hypothesis['amount'], 'label' => $hypothesis['label']];
                }
                if (!$hypothesis['monthly']) {
                    break;
                }
            }
        }

        return $events;
    }
}
