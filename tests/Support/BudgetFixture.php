<?php

namespace App\Tests\Support;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\CourseCategory;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Un salaire mensuel et des tickets inventes pour le « Budget courses » (CourseBudgetPagesTest et
 * tests/e2e/course-budget.spec.js).
 *
 * La periode en cours va d'il y a 20 jours a dans 9 jours: le dernier salaire et le prochain sont des occurrences
 * deplacees.
 */
final class BudgetFixture
{
    public BankRecurringRule $salary;

    public function __construct(private readonly EntityManagerInterface $manager, private readonly BankEncryptionService $encryption, private readonly User $user)
    {
        $account = (new BankAccount())->setUser($user)->setEncryptedName($this->secret('Compte du salaire'))->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(0)->setInitialBalanceDate(new \DateTime('2025-01-01'));
        $manager->persist($account);
        // Jour theorique: celui du prochain salaire, pour que la cle de la periode ne depende pas du jour du test.
        $next = new \DateTimeImmutable('today +10 days');
        $day = min(28, (int) $next->format('j'));
        $this->salary = (new BankRecurringRule())->setUser($user)->setAccount($account)->setEncryptedLabel($this->secret('Salaire'))->setSignedAmount(2000)
            ->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('2025-01-' . $day))->setActive(true)->setSalaryReference(true);
        $manager->persist($this->salary);
        $slot = $next->modify('first day of this month');
        foreach ([[0, 'today +10 days', false], [-1, 'today -20 days', true], [-2, 'today -50 days', true], [-3, 'today -80 days', true], [-4, 'today -110 days', true]] as [$shift, $date, $real]) {
            $month = $slot->modify($shift . ' months');
            $manager->persist((new BankTransaction())->setUser($user)->setAccount($account)->setDate(new \DateTime($date))->setOccurrenceDate(new \DateTime($month->format('Y-m-') . sprintf('%02d', $day)))
                ->setEncryptedLabel($this->secret('Salaire'))->setSignedAmount(2000)->setNature(BankTransaction::NATURE_INCOME)
                ->setStatus($real ? BankTransaction::STATUS_REAL : BankTransaction::STATUS_PLANNED)->setSource(BankTransaction::SOURCE_RECURRING)->setRecurringRule($this->salary));
        }
        $manager->flush();
    }

    /** @param array<string, float|int> $families euros par famille; une cle vide: ajustement sans famille */
    public function receipt(int $ago, array $families, bool $confirmed = true): CourseReceipt
    {
        $receipt = (new CourseReceipt())->setUser($this->user)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('today -' . $ago . ' days'))->setTotalAmount(array_sum($families));
        foreach ($families as $name => $euros) {
            $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->secret('LIGNE'))->setKind($name === '' ? CourseReceiptLine::KIND_ADJUSTMENT : CourseReceiptLine::KIND_PRODUCT)
                ->setCategory($name === '' ? null : $this->family($name))->setQuantity(1)->setUnit('piece')->setLineTotal($euros)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $confirmed ? $receipt->markConfirmed() : $receipt->setStatus(CourseReceipt::STATUS_PENDING_REVIEW);
        $this->manager->persist($receipt);

        return $receipt;
    }

    public function family(string $name): CourseCategory
    {
        return Readable::one($this->manager->getRepository(CourseCategory::class), 'name', $name, ['user' => $this->user]) ?? throw new \LogicException('Famille absente: ' . $name);
    }

    public static function bankCategory(User $user): BankCategory
    {
        return (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
    }

    private function secret(string $text): string
    {
        return (string) $this->encryption->encrypt($text);
    }
}
