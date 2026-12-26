<?php

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Model\CourseParsedPayment;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/**
 * Un compte a part pour tests/e2e/receipt-payment.spec.js et bank-statement.spec.js: trois comptes de la Banque, une charge anticipee, et des
 * tickets dont l'operation est sur un compte ou un autre.
 *
 * Tout est invente. Ecrit sur la sortie les identifiants (JSON).
 */
final class E2eReceiptPaymentFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $encryption = $container->get(BankEncryptionService::class);
        $secret = static fn (string $text): string => (string) $encryption->encrypt($text);
        $name = 'e2e-paiement-' . bin2hex(random_bytes(4));
        $user = (new User())->setUsername($name)->setEmail($name . '@example.test')->setEmailVerified(true);
        $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'e2e-password'));
        $manager->persist($user);
        $manager->flush();
        $store = (new CourseStore())->setUser($user)->setEncryptedName($secret('Marché Exemple'))->setChain('Exemple')->setCountry('FR');
        $bank = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        $family = (new CourseCategory())->setUser($user)->setName('Épicerie')->setParentCategory($bank);
        $product = (new CourseProduct())->setUser($user)->setEncryptedName($secret('PATE GRAND POT'))->setCategory($family);
        $accounts = [];
        foreach (['main' => ['Compte courant', BankAccount::TYPE_CURRENT], 'joint' => ['Compte joint', BankAccount::TYPE_CURRENT], 'savings' => ['Livret', BankAccount::TYPE_SAVINGS]] as $key => [$label, $type]) {
            $accounts[$key] = (new BankAccount())->setUser($user)->setEncryptedName($secret($label))->setType($type);
        }
        $charge = (new BankAnticipatedCharge())->setUser($user)->setAccount($accounts['main'])->setCategory($bank)->setEncryptedLabel($secret('Marché du mois'))
            ->setAmount(60)->setFrequency(BankAnticipatedCharge::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('2026-01-01'));
        foreach ([$store, $bank, $family, $product, ...array_values($accounts), $charge] as $entity) {
            $manager->persist($entity);
        }
        // Livret: deux operations de meme montant, pour l'apercu d'un releve.
        $accounts['savings']->setInitialBalanceDate(new \DateTime('2026-01-01'));
        foreach (['2026-06-06' => 'Achat un', '2026-06-07' => 'Achat deux'] as $date => $label) {
            $manager->persist((new BankTransaction())->setUser($user)->setAccount($accounts['savings'])->setDate(new \DateTime($date))->setEncryptedLabel($secret($label))->setSignedAmount(20, BankTransaction::TYPE_EXPENSE));
        }
        // Nom => date, montant, compte de l'operation (null: aucune), compte choisi a l'envoi, operation creee par le
        // ticket confirme.
        $receipts = [];
        foreach ([
            'elsewhere' => ['2026-11-07', 12.0, 'joint', null, false],
            'chosen' => ['2026-10-07', 13.0, 'joint', 'main', false],
            'own' => ['2026-09-07', 14.0, 'main', null, true],
            'charge' => ['2026-08-07', 15.0, null, null, false],
        ] as $key => [$date, $price, $on, $picked, $created]) {
            $operation = $on === null ? null : (new BankTransaction())->setUser($user)->setAccount($accounts[$on])->setCategory($bank)->setDate(new \DateTime($date))
                ->setEncryptedLabel($secret($created ? 'Courses - Marché Exemple' : 'MARCHE EXEMPLE'))->setSignedAmount($price, BankTransaction::TYPE_EXPENSE);
            $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
                ->setPurchaseDate(new \DateTime($date))->setTotalAmount($price)->setDetectedTotal($price)->setAccount($picked !== null ? $accounts[$picked] : null)
                ->setDetectedPayments([['label' => 'CB', 'amount' => $price, 'kind' => CourseParsedPayment::KIND_CARD]]);
            $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($secret('PATE GRAND'))->setProduct($product)->setCategory($family)
                ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($price)->setLineTotal($price)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
            if ($operation !== null) {
                $manager->persist($operation);
            }
            if ($created) {
                $operation?->setSource(BankTransaction::SOURCE_COURSES);
                $receipt->markConfirmed();
                $receipt->addPayment((new CourseReceiptPayment())->setUser($user)->setKind(CourseParsedPayment::KIND_CARD)->setAmount($price)->setAccount($accounts[$on])->setBankTransaction($operation));
            }
            $manager->persist($receipt);
            $receipts[$key] = $receipt;
        }
        $manager->flush();
        echo json_encode(['account' => $user->getUsername()] + array_map(static fn (CourseReceipt $receipt): ?string => $receipt->getPublicId(), $receipts), JSON_THROW_ON_ERROR);
        self::ensureKernelShutdown();
    }
}

E2eReceiptPaymentFixtureLoader::load();
