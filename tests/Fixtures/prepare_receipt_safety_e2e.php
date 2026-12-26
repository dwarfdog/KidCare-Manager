<?php

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseAttachment;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Model\CourseParsedPayment;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseReceiptAutoConfirmer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/**
 * Un compte a part (« e2e-codes ») pour tests/e2e/receipt-safety.spec.js: un ticket a relire dont une ligne porte un
 * code-barres deja sur un autre article, une ligne inconnue, et un ticket confirme dont l'article a un type.
 *
 * Tout est invente. Ecrit sur la sortie les identifiants (JSON).
 */
final class E2eReceiptSafetyFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $encryption = $container->get(BankEncryptionService::class);
        $secret = static fn (string $text): string => (string) $encryption->encrypt($text);
        $suffix = bin2hex(random_bytes(4));
        // Un compte neuf a chaque passage: le ticket relu par l'essai precedent n'est plus a relire.
        $user = (new User())->setUsername('e2e-codes-' . $suffix)->setEmail('e2e-codes-' . $suffix . '@example.test')->setEmailVerified(true);
        $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'e2e-password'));
        // Le compte d'abord: l'empreinte d'un code-barres depend de lui.
        $manager->persist($user);
        $manager->flush();
        $store = (new CourseStore())->setUser($user)->setEncryptedName($secret('Marché Exemple'))->setChain('Exemple')->setCountry('FR');
        $bank = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        $family = (new CourseCategory())->setUser($user)->setName('Épicerie')->setParentCategory($bank);
        $type = (new CourseProductGroup())->setUser($user)->setEncryptedName($secret('Pâte à tartiner'));
        $holder = (new CourseProduct())->setUser($user)->setEncryptedName($secret('PATE GRAND POT'))->setCategory($family)->setGroup($type)->setBarcode('3017620422003');
        $other = (new CourseProduct())->setUser($user)->setEncryptedName($secret('PATE PETIT POT'))->setCategory($family);
        foreach ([$user, $bank, $store, $family, $type, $holder, $other] as $entity) {
            $manager->persist($entity);
        }
        $receipts = [];
        foreach (['pending' => [['PATE PETIT', $other, '3017620422003'], ['INCONNU XYZ', null, null]], 'confirmed' => [['PATE GRAND', $holder, null]]] as $name => $lines) {
            $total = 3.0 * count($lines);
            $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_PHOTO)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
                ->setPurchaseDate(new \DateTime('2026-11-07'))->setTotalAmount($total)->setDetectedTotal($total);
            foreach ($lines as [$label, $product, $code]) {
                $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($secret($label))->setProduct($product)->setCategory($family)->setBarcode($code)
                    ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(3.0)->setLineTotal(3.0)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
            }
            if ($name === 'confirmed') {
                $receipt->markConfirmed();
            }
            $manager->persist($receipt);
            $receipts[$name] = $receipt;
        }
        // Le ticket a relire: paye en partie en bons. Le ticket confirme: range autrement dans la Banque, et son
        // fichier est perdu.
        $receipts['pending']->setReadingNotes([CourseReceiptAutoConfirmer::NOTE_PREFIX . ' : aucune opération de 4,00 € dans la Banque.'])
            ->setDetectedPayments([['label' => 'BON', 'amount' => 2.0, 'kind' => 'voucher'], ['label' => 'CB', 'amount' => 4.0, 'kind' => 'card']]);
        $leisure = (new BankCategory())->setUser($user)->setName('Loisirs et sorties')->setType(BankCategory::TYPE_EXPENSE);
        $account = (new BankAccount())->setUser($user)->setEncryptedName($secret('Compte courant'))->setType(BankAccount::TYPE_CURRENT);
        $operation = (new BankTransaction())->setUser($user)->setAccount($account)->setCategory($leisure)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($secret('MARCHE EXEMPLE'))
            ->setType(BankTransaction::TYPE_EXPENSE)->setSignedAmount(3.0, BankTransaction::TYPE_EXPENSE)->setReceiptSplit(str_repeat('0', 40));
        $receipts['confirmed']->addPayment((new CourseReceiptPayment())->setUser($user)->setKind(CourseParsedPayment::KIND_CARD)->setAmount(3.0)->setAccount($account)->setBankTransaction($operation));
        // Une operation de 11 € dont un premier ticket porte 3 €, retouchee dans la Banque, et le ticket de 8 € a
        // relire qui prend le reste.
        $shared = (new BankTransaction())->setUser($user)->setAccount($account)->setCategory($leisure)->setDate(new \DateTime('2026-10-20'))->setEncryptedLabel($secret('MARCHE EXEMPLE'))
            ->setType(BankTransaction::TYPE_EXPENSE)->setSignedAmount(11.0, BankTransaction::TYPE_EXPENSE)->setReceiptSplit(str_repeat('0', 40));
        $manager->persist($shared);
        foreach (['sharing' => 3.0, 'joining' => 8.0] as $name => $price) {
            $receipts[$name] = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
                ->setPurchaseDate(new \DateTime('2026-10-20'))->setTotalAmount($price)->setDetectedTotal($price);
            $receipts[$name]->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($secret('PATE GRAND'))->setProduct($holder)->setCategory($family)
                ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($price)->setLineTotal($price)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
            $manager->persist($receipts[$name]);
        }
        $receipts['sharing']->markConfirmed();
        $receipts['sharing']->addPayment((new CourseReceiptPayment())->setUser($user)->setKind(CourseParsedPayment::KIND_CARD)->setAmount(3.0)->setAccount($account)->setBankTransaction($shared));
        $receipts['joining']->setDetectedPayments([['label' => 'CB', 'amount' => 8.0, 'kind' => CourseParsedPayment::KIND_CARD]]);
        // Un ticket seul sur une operation qui existait avant lui, retouchee depuis dans la Banque.
        $before = (new BankTransaction())->setUser($user)->setAccount($account)->setCategory($leisure)->setDate(new \DateTime('2026-09-15'))->setEncryptedLabel($secret('MARCHE EXEMPLE'))
            ->setType(BankTransaction::TYPE_EXPENSE)->setSignedAmount(5.0, BankTransaction::TYPE_EXPENSE)->setReceiptSplit(str_repeat('0', 40));
        $manager->persist($before);
        $receipts['alone'] = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('2026-09-15'))->setTotalAmount(5.0)->setDetectedTotal(5.0);
        $receipts['alone']->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($secret('PATE GRAND'))->setProduct($holder)->setCategory($family)
            ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(5.0)->setLineTotal(5.0)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        $receipts['alone']->markConfirmed();
        $receipts['alone']->addPayment((new CourseReceiptPayment())->setUser($user)->setKind(CourseParsedPayment::KIND_CARD)->setAmount(5.0)->setAccount($account)->setBankTransaction($before)
            ->setAttachedExisting(true)->setPreviousState(['category' => $bank->getPublicId(), 'splits' => []]));
        $manager->persist($receipts['alone']);
        // Ticket compose d'un seul ajustement sans famille.
        $receipts['unfiled'] = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('2026-08-10'))->setTotalAmount(4.0)->setDetectedTotal(4.0)->setDetectedPayments([['label' => 'CB', 'amount' => 4.0, 'kind' => CourseParsedPayment::KIND_CARD]]);
        $receipts['unfiled']->addLine((new CourseReceiptLine())->setUser($user)->setKind(CourseReceiptLine::KIND_ADJUSTMENT)->setEncryptedRawLabel($secret('ARRONDI'))
            ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setLineTotal(4.0)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        $manager->persist($receipts['unfiled']);
        // Ticket confirme dont le paiement n'a plus d'operation, avec une operation libre du meme montant; et ticket
        // qui paie une part d'une operation plus grande.
        foreach (['detached' => ['2026-07-05', 6.0, 6.0], 'part' => ['2026-06-05', 30.0, 50.0]] as $name => [$date, $price, $amount]) {
            $free = (new BankTransaction())->setUser($user)->setAccount($account)->setCategory($bank)->setDate(new \DateTime($date))->setEncryptedLabel($secret('MARCHE EXEMPLE'))->setSignedAmount($amount, BankTransaction::TYPE_EXPENSE);
            $manager->persist($free);
            $receipts[$name] = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
                ->setPurchaseDate(new \DateTime($date))->setTotalAmount($price)->setDetectedTotal($price);
            $receipts[$name]->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($secret('PATE GRAND'))->setProduct($holder)->setCategory($family)
                ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($price)->setLineTotal($price)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
            $receipts[$name]->markConfirmed();
            $receipts[$name]->addPayment((new CourseReceiptPayment())->setUser($user)->setKind(CourseParsedPayment::KIND_CARD)->setAmount($price)->setAccount($account)->setBankTransaction($name === 'part' ? $free : null)->setAttachedExisting($name === 'part'));
            $manager->persist($receipts[$name]);
        }
        $lost = (new CourseAttachment())->setUser($user)->setReceipt($receipts['confirmed'])->setEncryptedOriginalName($secret('ticket.jpg'))->setMimeType('image/jpeg')->setMeasures(10, str_repeat('a', 64))
            ->setEncrypted(true)->setMissingAcceptedAt(new \DateTimeImmutable('2026-12-23'));
        // A relire, date d'un jour sans operation proche: « Créer une nouvelle opération » y est pose d'office.
        $receipts['fresh'] = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('2026-03-02'))->setTotalAmount(6.0)->setDetectedTotal(6.0);
        $receipts['fresh']->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($secret('PATE GRAND'))->setProduct($holder)->setCategory($family)
            ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(6.0)->setLineTotal(6.0)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        $manager->persist($receipts['fresh']);
        // Article sans type de produit, dont le seul achat est paye par une operation verifiee.
        $sponge = (new CourseProduct())->setUser($user)->setEncryptedName($secret('EPONGE'))->setCategory($family);
        $games = (new CourseCategory())->setUser($user)->setName('Jeux')->setParentCategory($leisure);
        $paid = (new BankTransaction())->setUser($user)->setAccount($account)->setCategory($bank)->setDate(new \DateTime('2026-05-04'))->setEncryptedLabel($secret('MARCHE EXEMPLE'))->setSignedAmount(7.0, BankTransaction::TYPE_EXPENSE)->markVerified();
        $receipts['verified'] = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('2026-05-04'))->setTotalAmount(7.0)->setDetectedTotal(7.0);
        $receipts['verified']->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($secret('EPONGE'))->setProduct($sponge)->setCategory($family)
            ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(7.0)->setLineTotal(7.0)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        $receipts['verified']->markConfirmed();
        $receipts['verified']->addPayment((new CourseReceiptPayment())->setUser($user)->setKind(CourseParsedPayment::KIND_CARD)->setAmount(7.0)->setAccount($account)->setBankTransaction($paid));
        foreach ([$sponge, $games, $paid, $receipts['verified']] as $entity) {
            $manager->persist($entity);
        }
        foreach ([$leisure, $account, $operation, $lost] as $entity) {
            $manager->persist($entity);
        }
        // Article range dans « Autres », dont le seul achat est paye par une operation verifiee.
        $various = (new BankCategory())->setUser($user)->setName('Dépenses diverses')->setType(BankCategory::TYPE_EXPENSE);
        $rest = (new CourseCategory())->setUser($user)->setName('Autres')->setParentCategory($various);
        $candle = (new CourseProduct())->setUser($user)->setEncryptedName($secret('BOUGIE'))->setCategory($rest);
        $lit = (new BankTransaction())->setUser($user)->setAccount($account)->setCategory($bank)->setDate(new \DateTime('2026-04-20'))->setEncryptedLabel($secret('MARCHE EXEMPLE'))->setSignedAmount(9.0, BankTransaction::TYPE_EXPENSE)->markVerified();
        $receipts['unsorted'] = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('2026-04-20'))->setTotalAmount(9.0)->setDetectedTotal(9.0);
        $receipts['unsorted']->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($secret('BOUGIE'))->setProduct($candle)->setCategory($rest)
            ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(9.0)->setLineTotal(9.0)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        $receipts['unsorted']->markConfirmed();
        $receipts['unsorted']->addPayment((new CourseReceiptPayment())->setUser($user)->setKind(CourseParsedPayment::KIND_CARD)->setAmount(9.0)->setAccount($account)->setBankTransaction($lit));
        foreach ([$various, $rest, $candle, $lit, $receipts['unsorted']] as $entity) {
            $manager->persist($entity);
        }
        // Ticket confirme de 300 lignes et une remise: sa correction envoie plus de champs que PHP n'en lit par defaut.
        $long = (new BankTransaction())->setUser($user)->setAccount($account)->setCategory($bank)->setDate(new \DateTime('2026-04-03'))->setEncryptedLabel($secret('MARCHE EXEMPLE'))->setSignedAmount(295.0, BankTransaction::TYPE_EXPENSE);
        $receipts['long'] = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('2026-04-03'))->setTotalAmount(295.0)->setDetectedTotal(295.0);
        for ($line = 1; $line <= 300; ++$line) {
            $receipts['long']->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($secret('PATE GRAND ' . $line))->setProduct($holder)->setCategory($family)
                ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(1.0)->setLineTotal(1.0)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $receipts['long']->addLine((new CourseReceiptLine())->setUser($user)->setKind(CourseReceiptLine::KIND_ADJUSTMENT)->setEncryptedRawLabel($secret('REMISE'))->setCategory($family)
            ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setLineTotal(-5.0)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        $receipts['long']->markConfirmed();
        $receipts['long']->addPayment((new CourseReceiptPayment())->setUser($user)->setKind(CourseParsedPayment::KIND_CARD)->setAmount(295.0)->setAccount($account)->setBankTransaction($long)->setAttachedExisting(true));
        $manager->persist($long);
        $manager->persist($receipts['long']);
        $manager->flush();
        $container->get(CourseSettingsRepository::class)->forUser($user)->setAiPlanChosen(15)->setAiPlanPaid(15)->setFallbackBankCategory($bank);
        $manager->flush();
        echo json_encode(['account' => $user->getUsername(), 'holder' => $holder->getPublicId(), 'other' => $other->getPublicId(), 'sponge' => $sponge->getPublicId(), 'family' => $family->getPublicId()] + array_map(static fn (CourseReceipt $receipt): ?string => $receipt->getPublicId(), $receipts), JSON_THROW_ON_ERROR);
        self::ensureKernelShutdown();
    }
}

E2eReceiptSafetyFixtureLoader::load();
