<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\BankAnticipatedSkip;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankAnticipatedChargeRepository;
use App\Repository\BankAnticipatedSkipRepository;
use App\Repository\BankTransactionRepository;
use App\Service\Course\CourseQueue;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Ecritures des charges anticipees: creation, modification, arret, « N'aura pas lieu », rattachement d'une depense,
 * et mise a jour des reservations (une operation prevue par periode attendue, de la periode en cours aux trois
 * suivantes; supprimee, sans trace, quand sa periode se termine sans depense).
 *
 * Chaque methode publique enregistre (flush): les reservations sont recalculees a partir de la base.
 */
final class BankAnticipatedChargeManager
{
    public function __construct(
        private readonly BankAnticipatedChargeReader $reader,
        private readonly BankAnticipatedChargeRepository $chargeRepository,
        private readonly BankAnticipatedSkipRepository $skipRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankPayPeriods $periods,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
        private readonly CourseQueue $queue,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @param array<string, mixed> $data donnees du formulaire */
    public function create(User $user, array $data): BankAnticipatedCharge
    {
        $charge = (new BankAnticipatedCharge())->setUser($user);
        $this->apply($charge, $data);
        $this->entityManager->persist($charge);
        $this->entityManager->flush();
        $created = $this->synchronize($user)['created'];
        $this->auditLogger->record($user, 'bank.anticipated.create', 'bank_anticipated_charge', $charge->getPublicId(), ['created' => $created]);
        $this->entityManager->flush();

        return $charge;
    }

    /**
     * Modifie une charge. Ses reservations non modifiees manuellement sont remplacees; les autres sont gardees; les
     * depenses rattachees ne changent pas.
     *
     * @param array<string, mixed> $data
     *
     * @return array{replaced: int, kept: int}
     */
    public function update(User $user, BankAnticipatedCharge $charge, array $data): array
    {
        $this->apply($charge, $data);
        $replaced = 0;
        $kept = 0;
        foreach ($this->transactionRepository->findAnticipatedReservations($user) as $reservation) {
            if ($reservation->getAnticipatedCharge() !== $charge) {
                continue;
            }
            if ($reservation->isManuallyEdited()) {
                ++$kept;
                continue;
            }
            $this->discardReservation($reservation);
            ++$replaced;
        }
        $this->entityManager->flush();
        $this->synchronize($user);
        $this->auditLogger->record($user, 'bank.anticipated.update', 'bank_anticipated_charge', $charge->getPublicId(), ['replaced' => $replaced, 'kept' => $kept]);
        $this->entityManager->flush();

        return ['replaced' => $replaced, 'kept' => $kept];
    }

    /** Arrete une charge: ses reservations sont retirees, les depenses rattachees gardent leur lien. */
    public function stop(User $user, BankAnticipatedCharge $charge): int
    {
        $charge->stop();
        $removed = $this->removeReservations($user, $charge);
        $this->auditLogger->record($user, 'bank.anticipated.stop', 'bank_anticipated_charge', $charge->getPublicId(), ['removed' => $removed]);
        $this->entityManager->flush();

        return $removed;
    }

    /** Arrete les charges portees par un compte (archivage du compte). */
    public function stopForAccount(User $user, BankAccount $account): int
    {
        $count = 0;
        foreach ($this->chargeRepository->findActiveForAccount($user, $account) as $charge) {
            $this->stop($user, $charge);
            ++$count;
        }

        return $count;
    }

    /** « N'aura pas lieu » pour une periode en cours ou a venir: sa reservation est retiree. */
    public function skip(User $user, BankAnticipatedCharge $charge, string $periodKey, ?\DateTimeImmutable $today = null): void
    {
        $period = $this->openPeriod($user, $periodKey, $today);
        $expense = $this->reader->attachedExpense($this->reader->linkedByCharge($user, $periodKey, $periodKey), $charge, $periodKey);
        if ($expense !== null) {
            throw new \InvalidArgumentException(sprintf('Une dépense est déjà rattachée à « %s » pour la période %s : détachez-la d\'abord.', $this->reader->label($charge), self::periodText($period)));
        }
        if ($this->skipRepository->findOneFor($charge, $periodKey) === null) {
            $this->entityManager->persist(new BankAnticipatedSkip($charge, $periodKey));
        }
        $this->removeReservations($user, $charge, $periodKey);
        $this->auditLogger->record($user, 'bank.anticipated.skip', 'bank_anticipated_charge', $charge->getPublicId(), ['period' => $periodKey]);
        $this->entityManager->flush();
    }

    /** « Elle aura lieu »: annule « N'aura pas lieu » pour une periode en cours ou a venir. */
    public function unskip(User $user, BankAnticipatedCharge $charge, string $periodKey, ?\DateTimeImmutable $today = null): void
    {
        $this->openPeriod($user, $periodKey, $today);
        $skip = $this->skipRepository->findOneFor($charge, $periodKey);
        if ($skip !== null) {
            $this->entityManager->remove($skip);
        }
        $this->auditLogger->record($user, 'bank.anticipated.unskip', 'bank_anticipated_charge', $charge->getPublicId(), ['period' => $periodKey]);
        $this->entityManager->flush();
        $this->synchronize($user, $today);
    }

    /**
     * Verifie qu'une depense peut etre rattachee a la charge et rend sa periode de paie.
     *
     * @return array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable}
     */
    public function validate(User $user, BankAnticipatedCharge $charge, \DateTimeInterface $date, ?BankAccount $account, bool $isExpense, ?BankTransaction $transaction = null): array
    {
        $label = $this->reader->label($charge);
        if (!$isExpense) {
            throw new \InvalidArgumentException('Seule une dépense peut être rattachée à une charge anticipée.');
        }
        if ($transaction !== null && ($transaction->getRecurringRule() !== null || $transaction->getLoanAccount() !== null)) {
            throw new \InvalidArgumentException('Une occurrence de récurrence ou une échéance de prêt ne peut pas être rattachée à une charge anticipée : elle compte déjà comme charge.');
        }
        if ($account === null || $account->getType() !== BankAccount::TYPE_CURRENT) {
            throw new \InvalidArgumentException('Une charge anticipée ne se rattache qu\'à une dépense d\'un compte courant.');
        }
        if (!$charge->isActive() && $transaction?->getAnticipatedCharge() !== $charge) {
            throw new \InvalidArgumentException(sprintf('La charge anticipée « %s » est arrêtée.', $label));
        }
        $period = $this->periods->forDate($user, $date);
        if (!$this->reader->applies($charge, $period)) {
            if ($charge->isYearly()) {
                throw new \InvalidArgumentException(sprintf('« %s » est attendue dans la période de paie qui se termine en %s : la dépense du %s tombe dans la période %s.', $label, BankAnticipatedChargeReader::MONTHS[(int) $charge->getMonth()] ?? '?', $date->format('d/m/Y'), self::periodText($period)));
            }
            throw new \InvalidArgumentException(sprintf('La dépense du %s tombe dans la période %s, en dehors des dates de « %s ».', $date->format('d/m/Y'), self::periodText($period), $label));
        }
        $other = $this->reader->attachedExpense($this->reader->linkedByCharge($user, $period['key'], $period['key']), $charge, $period['key'], $transaction);
        if ($other !== null) {
            throw new \InvalidArgumentException(sprintf(
                '« %s » a déjà une dépense rattachée pour la période %s : « %s » du %s (%s). Une seule dépense par période.',
                $label,
                self::periodText($period),
                $this->encryption->decrypt($other->getEncryptedLabel()),
                $other->getDate()->format('d/m/Y'),
                FrenchNumber::money(abs($other->getAmount())),
            ));
        }

        return $period;
    }

    /**
     * Rattache une operation (deja enregistree ou persistee) a une charge, ou la detache ($charge null). La periode est
     * celle de sa date. La reservation de cette periode disparait; si l'operation quitte une periode pas encore
     * terminee, la reservation de celle-ci revient.
     */
    public function link(User $user, BankTransaction $transaction, ?BankAnticipatedCharge $charge): void
    {
        $previous = $transaction->getAnticipatedCharge();
        if ($charge === null) {
            if ($previous === null) {
                return;
            }
            $transaction->linkAnticipated(null, null);
            $this->auditLogger->record($user, 'bank.anticipated.detach', 'bank_transaction', $transaction->getPublicId(), ['charge' => $previous->getPublicId()]);
        } else {
            $period = $this->validate($user, $charge, $transaction->getDate(), $transaction->getAccount(), $transaction->getAmount() < 0 && !$transaction->isTransfer(), $transaction);
            $transaction->linkAnticipated($charge, $period['key']);
            foreach ($this->transactionRepository->findAnticipatedReservations($user) as $reservation) {
                if ($reservation !== $transaction && $reservation->getAnticipatedCharge() === $charge && $reservation->getAnticipatedPeriod() === $period['key']) {
                    $this->discardReservation($reservation);
                }
            }
            if ($previous !== $charge || $transaction->getId() === null) {
                $this->auditLogger->record($user, 'bank.anticipated.attach', 'bank_transaction', $transaction->getPublicId(), ['charge' => $charge->getPublicId(), 'period' => $period['key']]);
            }
        }
        $this->entityManager->persist($transaction);
        $this->entityManager->flush();
        $this->synchronize($user);
    }

    /**
     * Met les reservations a jour: supprime celles dont la periode est terminee (sans trace; archivees si quelque chose
     * y est joint, voir discardReservation) ou devenue sans objet, cree celles qui manquent pour la periode en cours et
     * les trois suivantes. Sous le verrou des ecritures de tickets du compte: une reservation qu'un ticket est en train
     * de rattacher n'est pas retiree au meme moment. Verrou reste pris: rien n'est fait, l'appel suivant le fera.
     *
     * @return array{created: int, removed: int}
     */
    public function synchronize(User $user, ?\DateTimeImmutable $today = null): array
    {
        $lock = $this->queue->receiptsWriteLock($user);
        if (!CourseQueue::waitFor($lock, 10.0)) {
            $this->logger->notice('Bank: reservations remises au prochain appel, un ticket ou une operation est en cours d\'enregistrement.');

            return ['created' => 0, 'removed' => 0];
        }
        try {
            return $this->updateReservations($user, $today);
        } finally {
            $lock->release();
        }
    }

    /** @return array{created: int, removed: int} */
    private function updateReservations(User $user, ?\DateTimeImmutable $today): array
    {
        $today ??= new \DateTimeImmutable('today');
        $counts = ['created' => 0, 'removed' => 0];
        // Sans charge active ni reservation, rien a faire: pas de calcul de periodes a chaque ouverture de l'accueil.
        $charges = $this->chargeRepository->findActiveForUser($user);
        $existing = $this->transactionRepository->findAnticipatedReservations($user);
        if ($charges === [] && $existing === []) {
            return $counts;
        }
        $this->periods->reset();
        $horizon = $this->reader->horizon($user, $today);
        $first = $horizon[0]['key'];
        $last = $horizon[count($horizon) - 1]['key'];
        $periodEnds = [];

        // Reservations terminees, ou d'une charge arretee, ou sur un compte archive.
        foreach ($existing as $reservation) {
            $charge = $reservation->getAnticipatedCharge();
            $key = (string) $reservation->getAnticipatedPeriod();
            $periodEnds[$key] ??= $this->periods->forKey($user, $key)['end'];
            if ($periodEnds[$key] < $today || $charge === null || !$charge->isActive() || $reservation->getAccount()?->isArchived()) {
                $this->discardReservation($reservation);
                ++$counts['removed'];
            }
        }
        $this->entityManager->flush();

        $linked = $this->reader->linkedByCharge($user, $first, $last);
        $skipped = $this->reader->skippedByCharge($user);
        foreach ($charges as $charge) {
            $account = $charge->getAccount();
            if ($account === null || $account->isArchived()) {
                continue;
            }
            $chargeId = (int) $charge->getId();
            foreach ($horizon as $period) {
                $entry = $linked[$chargeId][$period['key']] ?? ['reservations' => [], 'expenses' => []];
                $expected = $this->reader->applies($charge, $period) && !isset($skipped[$chargeId][$period['key']]) && $entry['expenses'] === [];
                $reservations = $entry['reservations'];
                if (!$expected) {
                    // Une depense rattachee, une periode ecartee ou plus attendue: plus de reservation.
                    foreach ($reservations as $reservation) {
                        $this->discardReservation($reservation);
                        ++$counts['removed'];
                    }
                    continue;
                }
                if ($reservations !== []) {
                    foreach (array_slice($reservations, 1) as $duplicate) {
                        $this->discardReservation($duplicate);
                        ++$counts['removed'];
                    }
                    continue;
                }
                if ($period['end'] < $today) {
                    continue;
                }
                $this->entityManager->persist($this->reservation($user, $charge, $period));
                ++$counts['created'];
            }
        }
        $this->entityManager->flush();

        return $counts;
    }

    /** @param array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable} $period */
    private function reservation(User $user, BankAnticipatedCharge $charge, array $period): BankTransaction
    {
        $account = $charge->getAccount();
        $transaction = (new BankTransaction())
            ->setUser($user)
            ->setAccount($account)
            ->setCategory($charge->getCategory())
            ->setDate(\DateTime::createFromImmutable($period['end']))
            ->setEncryptedLabel($charge->getEncryptedLabel())
            ->setSignedAmount(-$charge->getAmount(), BankTransaction::TYPE_EXPENSE)
            ->setStatus(BankTransaction::STATUS_PLANNED)
            ->setSource(BankTransaction::SOURCE_ANTICIPATED)
            ->setMember($charge->getMember() ?? $account?->getDefaultMember())
            ->linkAnticipated($charge, $period['key']);
        $this->auditLogger->record($user, 'bank.anticipated.reserve', 'bank_transaction', $transaction->getPublicId(), ['charge' => $charge->getPublicId(), 'period' => $period['key']]);

        return $transaction;
    }

    /**
     * Retire une reservation devenue sans objet. Celle qui porte un justificatif, une ventilation ou un paiement de
     * ticket est archivee plutot que supprimee (comme une operation prevue): elle sort des listes et des calculs, et ce
     * qui y est joint reste consultable dans les Archives.
     */
    private function discardReservation(BankTransaction $reservation): void
    {
        if ($this->transactionRepository->hasDependents($reservation)) {
            $reservation->archive();

            return;
        }
        $this->entityManager->remove($reservation);
    }

    private function removeReservations(User $user, BankAnticipatedCharge $charge, ?string $periodKey = null): int
    {
        $count = 0;
        foreach ($this->transactionRepository->findAnticipatedReservations($user) as $reservation) {
            if ($reservation->getAnticipatedCharge() === $charge && ($periodKey === null || $reservation->getAnticipatedPeriod() === $periodKey)) {
                $this->discardReservation($reservation);
                ++$count;
            }
        }

        return $count;
    }

    /** @return array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable} periode en cours ou a venir */
    private function openPeriod(User $user, string $periodKey, ?\DateTimeImmutable $today): array
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodKey) !== 1) {
            throw new \InvalidArgumentException('Période inconnue.');
        }
        $today ??= new \DateTimeImmutable('today');
        $period = $this->periods->forKey($user, $periodKey);
        if ($period['end'] < $today) {
            throw new \InvalidArgumentException(sprintf('La période %s est terminée.', self::periodText($period)));
        }

        return $period;
    }

    /** @param array<string, mixed> $data */
    private function apply(BankAnticipatedCharge $charge, array $data): void
    {
        $account = $data['account'] ?? null;
        if (!$account instanceof BankAccount || $account->getType() !== BankAccount::TYPE_CURRENT) {
            throw new \InvalidArgumentException('Une charge anticipée est portée par un compte courant.');
        }
        $frequency = (string) ($data['frequency'] ?? BankAnticipatedCharge::FREQUENCY_MONTHLY);
        $month = $frequency === BankAnticipatedCharge::FREQUENCY_YEARLY ? (int) ($data['month'] ?? 0) : null;
        if ($frequency === BankAnticipatedCharge::FREQUENCY_YEARLY && ($month < 1 || $month > 12)) {
            throw new \InvalidArgumentException('Choisissez le mois d\'une charge annuelle.');
        }
        $start = $data['startDate'] ?? null;
        $end = $data['endDate'] ?? null;
        $charge
            ->setAccount($account)
            ->setCategory($data['category'] ?? null)
            ->setEncryptedLabel($this->encryption->encrypt(trim((string) ($data['label'] ?? ''))) ?? '')
            ->setAmount((float) ($data['amount'] ?? 0))
            ->setFrequency($frequency)
            ->setMonth($month)
            ->setStartDate($start instanceof \DateTimeInterface ? \DateTime::createFromInterface($start) : new \DateTime('today'))
            ->setEndDate($end instanceof \DateTimeInterface ? \DateTime::createFromInterface($end) : null)
            ->setMember($data['member'] ?? null);
    }

    /** @param array{start: \DateTimeImmutable, end: \DateTimeImmutable} $period */
    public static function periodText(array $period): string
    {
        return sprintf('du %s au %s', $period['start']->format('d/m/Y'), $period['end']->format('d/m/Y'));
    }
}
