<?php

namespace App\Tests\Unit\Bank;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankCategoryRule;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankCategoryRuleRepository;
use App\Service\BankCategoryRuleMatcher;
use App\Service\BankEncryptionService;
use PHPUnit\Framework\TestCase;

final class BankCategoryRuleMatcherTest extends TestCase
{
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        $this->encryption = new BankEncryptionService(base64_encode(str_repeat('k', 32)));
    }

    public function testTheMostPreciseRuleWins(): void
    {
        $food = (new BankCategory())->setName('Alimentation');
        $fuel = (new BankCategory())->setName('Essence');
        $rules = [
            (new BankCategoryRule())->setCategory($food)->setMatchType(BankCategoryRule::MATCH_CONTAINS)->setPattern('carrefour')->setPriority(900),
            (new BankCategoryRule())->setCategory($fuel)->setMatchType(BankCategoryRule::MATCH_STARTS)->setPattern('carrefour station')->setPriority(1),
        ];

        $transaction = $this->transaction('CARREFOUR STATION 42');
        $winner = $this->matcher($rules)->apply(new User(), $transaction);

        self::assertSame($rules[1], $winner, 'Une correspondance plus stricte passe avant une priorite plus elevee.');
        self::assertSame($fuel, $transaction->getCategory());
    }

    public function testAnExistingCategoryIsNeverOverwritten(): void
    {
        $kept = (new BankCategory())->setName('Choisie');
        $rules = [(new BankCategoryRule())->setCategory((new BankCategory())->setName('Autre'))->setMatchType(BankCategoryRule::MATCH_CONTAINS)->setPattern('loyer')];
        $transaction = $this->transaction('Loyer')->setCategory($kept);

        self::assertNull($this->matcher($rules)->apply(new User(), $transaction));
        self::assertSame($kept, $transaction->getCategory());
    }

    public function testAPathologicalRegexNeverBlocksNorMatches(): void
    {
        $rules = [(new BankCategoryRule())->setCategory((new BankCategory())->setName('Piege'))->setMatchType(BankCategoryRule::MATCH_REGEX)->setPattern('/^(a+)+$/')];
        $transaction = $this->transaction(str_repeat('a', 40) . '!');

        $start = microtime(true);
        self::assertNull($this->matcher($rules)->apply(new User(), $transaction));
        self::assertLessThan(2.0, microtime(true) - $start);
        self::assertNull($transaction->getCategory());
    }

    public function testInvalidPatternsAreRefused(): void
    {
        $matcher = $this->matcher([]);
        $matcher->assertValidPattern(BankCategoryRule::MATCH_REGEX, '/netflix|spotify/i');
        $matcher->assertValidPattern(BankCategoryRule::MATCH_CONTAINS, 'netflix');

        foreach ([[BankCategoryRule::MATCH_CONTAINS, ''], [BankCategoryRule::MATCH_REGEX, 'netflix('], [BankCategoryRule::MATCH_CONTAINS, str_repeat('x', 201)]] as [$type, $pattern]) {
            try {
                $matcher->assertValidPattern($type, $pattern);
                self::fail('Le motif aurait du etre refuse: ' . $pattern);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @param list<BankCategoryRule> $rules */
    private function matcher(array $rules): BankCategoryRuleMatcher
    {
        $repository = $this->createMock(BankCategoryRuleRepository::class);
        $repository->method('findActiveForUser')->willReturn($rules);

        return new BankCategoryRuleMatcher($repository, $this->encryption);
    }

    private function transaction(string $label): BankTransaction
    {
        return (new BankTransaction())
            ->setAccount(new BankAccount())
            ->setEncryptedLabel((string) $this->encryption->encrypt($label))
            ->setSignedAmount(25, BankTransaction::TYPE_EXPENSE);
    }
}
