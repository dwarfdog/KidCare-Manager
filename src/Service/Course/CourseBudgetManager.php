<?php

namespace App\Service\Course;

use App\Entity\CourseBudget;
use App\Entity\User;
use App\Repository\CourseBudgetRepository;
use App\Repository\CourseCategoryRepository;
use App\Service\BankPayPeriods;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Enregistre le « Budget courses »: il vaut pour la periode de paie en cours et les suivantes, jamais pour les passees.
 */
final class CourseBudgetManager
{
    private const MAX_CENTS = 9_999_999;

    public function __construct(
        private readonly CourseBudgetRepository $budgets,
        private readonly CourseCategoryRepository $categories,
        private readonly BankPayPeriods $periods,
        private readonly CourseBudgetStatus $status,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param string                $amount  objectif global tel que saisi; vide: plus d'objectif
     * @param list<mixed>           $counted identifiants des familles cochees
     * @param array<array-key, mixed> $amounts objectifs par famille tels que saisis
     * @return array{saved: bool, removed: bool, ignored: list<string>, tooMuch: ?int} ignored: familles decochees dont le montant n'est pas garde;
     *                                                                 tooMuch: somme des objectifs par famille quand elle depasse l'objectif global
     * @throws \InvalidArgumentException message a montrer; rien n'est enregistre
     */
    public function save(User $user, string $amount, array $counted, array $amounts): array
    {
        $global = self::cents($amount, 'L\'objectif global');
        $key = $this->periods->forDate($user, new \DateTimeImmutable('today'))['key'];
        $inForce = $this->budgets->findInForce($user, $key);
        $excluded = [];
        $goals = [];
        $ignored = [];
        $active = [];
        // Seules les familles du compte sont lues: un identifiant venu d'ailleurs est sans effet.
        foreach ($this->categories->findActiveForUser($user) as $category) {
            $id = $category->getPublicId();
            $active[$id] = true;
            $goal = self::cents($amounts[$id] ?? '', 'L\'objectif de la famille « ' . $category->getName() . ' »');
            if (!in_array($id, $counted, true)) {
                $excluded[] = $id;
                if ($goal !== null) {
                    $ignored[] = $category->getName();
                }
            } elseif ($goal !== null) {
                $goals[$id] = $goal;
            }
        }
        if ($global === null && $goals !== []) {
            throw new \InvalidArgumentException('Indiquez d\'abord l\'objectif global : les objectifs par famille en sont le détail.');
        }
        if ($global !== null && $active !== [] && count($excluded) === count($active)) {
            throw new \InvalidArgumentException('Cochez au moins une famille : sans elle, aucune dépense ne serait comptée.');
        }
        if ($global === null && $inForce?->getAmountCents() === null) {
            return ['saved' => false, 'removed' => false, 'ignored' => [], 'tooMuch' => null];
        }
        // Une famille archivee n'est plus a l'ecran: elle reste hors budget si elle l'etait.
        foreach ($inForce?->getExcludedFamilies() ?? [] as $id) {
            if (!isset($active[$id])) {
                $excluded[] = $id;
            }
        }
        $budget = $inForce !== null && $inForce->getPeriodKey() === $key ? $inForce : new CourseBudget($user, $key);
        $budget->change($global, $excluded, $goals);
        $this->entityManager->persist($budget);
        $this->entityManager->flush();
        $this->status->reset();
        $sum = array_sum($goals);

        return ['saved' => true, 'removed' => $global === null, 'ignored' => $ignored, 'tooMuch' => $global !== null && $sum > $global ? $sum : null];
    }

    private static function cents(mixed $value, string $what): ?int
    {
        $text = is_string($value) ? trim($value) : '';
        $amount = FrenchNumber::parse($text);
        // Un objectif s'ecrit au centime: trois decimales sont refusees au lieu d'etre arrondies.
        if ($text !== '' && ($amount === null || preg_match('/\.\d{3}/', FrenchNumber::canonical($text)) === 1)) {
            throw new \InvalidArgumentException(sprintf('%s (« %s ») doit être un montant en euros, par exemple 600 ou 85,50.', $what, mb_substr($text, 0, 40)));
        }
        if ($amount === null) {
            return null;
        }
        $cents = (int) round(min($amount, self::MAX_CENTS) * 100);
        if ($cents < 100 || $cents > self::MAX_CENTS) {
            throw new \InvalidArgumentException($what . ' doit être compris entre ' . FrenchNumber::money(1, 0) . ' et ' . FrenchNumber::money(self::MAX_CENTS / 100, 0) . '.');
        }

        return $cents;
    }
}
