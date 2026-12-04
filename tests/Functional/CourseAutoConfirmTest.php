<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\BankTransactionRepository;
use App\Repository\BankTransactionSplitRepository;
use App\Repository\CourseAttachmentRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseReceiptRepository;
use App\Repository\CourseSettingsRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Lien entre les tickets et les operations deja dans la Banque, confirmation sans relecture des
 * tickets sûrs, fichier qui porte deux tickets, catalogue par magasin et fusion de produits.
 * Les tickets sont des fichiers texte inventes: aucun outil de lecture optique n'est necessaire.
 */
final class CourseAutoConfirmTest extends WebTestCase
{
    private const LIDL = <<<'TXT'
        Lidl
        FR-99000 EXEMPLEVILLE
        Article P.U.EUR Qté EUR
        Lait demi ecreme 0,98 3 2,94 A
        Bananes vrac 1,68 A
        0,845 kg x 1,99 EUR/kg
        Savon liquide 1,49 1 1,49 B
        Réduction Lidl Plus -0,10
        A payer 6,01
        %s 6,01
        4195 127750/01/33/02 %s 19:08:13
        lidl.fr
        TXT;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;
    private string $directory;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->directory = sys_get_temp_dir() . '/course-auto-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        @rmdir($this->directory);
        parent::tearDown();
    }

    /**
     * Le ticket lu juste retrouve son operation sur un AUTRE compte que le premier: il est confirme
     * sans relecture, rattache, et la repartition du ticket remplace la categorie de l'operation.
     */
    public function testASureReceiptIsConfirmedWithoutReviewAndAttachedToItsOperationOnAnyAccount(): void
    {
        [$user, $first, $second, $misc] = $this->fixture('sure');
        // Le magasin est deja connu: sans cela le ticket resterait a relire (decision du 04/12/2026).
        $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $this->operation($user, $first, $misc, 1.00, '2026-06-01', 'DEBUT DES COMPTES');
        $operation = $this->operation($user, $second, $misc, 6.01, '2026-09-07', 'CB LIDL 0509')->markVerified();
        $this->entityManager->flush();
        $this->client->loginUser($user);

        $crawler = $this->upload('lidl.txt', sprintf(self::LIDL, 'Carte', '05.09.26'));
        self::assertStringContainsString('confirmé sans relecture', $this->flashes($crawler));
        self::assertStringContainsString('Confirmé sans relecture', $crawler->filter('main')->text());

        $this->entityManager->clear();
        $receipt = static::getContainer()->get(CourseReceiptRepository::class)->findConfirmedForUser($user)[0] ?? null;
        self::assertNotNull($receipt);
        self::assertTrue($receipt->isAutoConfirmed());
        self::assertSame(['2026-09-05', 6.01, 6.01], [$receipt->getPurchaseDate()?->format('Y-m-d'), $receipt->getTotalAmount(), $receipt->getBankedAmount()]);
        self::assertSame('Lidl Exempleville', $this->encryption->decrypt($receipt->getStore()?->getEncryptedName() ?? ''));
        $payment = $receipt->getPayments()->first();
        self::assertSame($operation->getPublicId(), $payment->getBankTransaction()?->getPublicId());
        self::assertTrue($payment->isAttachedExisting());
        self::assertSame($second->getPublicId(), $payment->getAccount()?->getPublicId());

        // L'operation garde son montant, sa date et sa verification; sa repartition devient celle du ticket.
        $transactions = static::getContainer()->get(BankTransactionRepository::class);
        self::assertCount(2, $transactions->findRecentForUser($user, 10));
        $attached = $transactions->findOneForUserByPublicId($user, $operation->getPublicId());
        self::assertSame([-6.01, '2026-09-07', true], [$attached->getAmount(), $attached->getDate()->format('Y-m-d'), $attached->isVerified()]);
        $splits = [];
        foreach (static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($attached) as $split) {
            $splits[$split->getCategory()->getName()] = $split->getAmount();
        }
        ksort($splits);
        self::assertSame(['Alimentation' => -4.62, 'Hygiène- Produits d\'entretien' => -1.39], $splits);

        // Chaque ligne a cree un produit qui porte le libelle du ticket, dans la categorie proposee.
        $products = [];
        foreach (static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($user) as $product) {
            $products[$this->encryption->decrypt($product->getEncryptedName())] = $product->getCategory()?->getName();
        }
        ksort($products);
        self::assertSame(['Bananes vrac' => 'Fruits & Légumes', 'Lait demi ecreme' => 'Crèmerie & Produits laitiers', 'Savon liquide' => 'Hygiène & Beauté'], $products);
        $weighed = array_values(array_filter($receipt->getLines()->toArray(), static fn (CourseReceiptLine $line): bool => $line->getUnit() === CourseProduct::UNIT_KG));
        self::assertSame([0.845, 1.99, 1.68], [$weighed[0]->getQuantity(), $weighed[0]->getUnitPrice(), $weighed[0]->getLineTotal()]);

        // Le meme fichier envoye une seconde fois: l'ecran previent d'abord (« deja envoye »). Envoye quand
        // meme, il reste a relire: doublon possible.
        $crawler = $this->upload('lidl-bis.txt', sprintf(self::LIDL, 'Carte', '05.09.26'), true);
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('Relecture du ticket', $text);
        self::assertStringContainsString('doublon possible', $text);
        self::assertStringContainsString('Doublon possible', $text);
        // Les libelles sont maintenant reconnus dans ce magasin: rapprochements sûrs, sans mention « a verifier ».
        self::assertCount(3, $crawler->filter('[data-review-row] select[name$="[product]"] option[selected]'));
        self::assertCount(0, $crawler->filter('[data-review-approximate]'));
        $this->entityManager->clear();
        self::assertCount(1, static::getContainer()->get(CourseReceiptRepository::class)->findConfirmedForUser($user));
        self::assertCount(3, static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($user));
    }

    /**
     * Les cas qui ne sont pas sûrs restent a relire, avec la raison; un ticket d'avant les comptes reste a
     * relire lui aussi, sauf regle en entier sans carte (confirme hors Banque); le reglage coupe tout.
     */
    public function testUnsureReceiptsStayToReviewAndAReceiptOlderThanTheBankIsConfirmedOutsideItOnlyWhenPaidWithoutCard(): void
    {
        [$user, $first, $second, $misc] = $this->fixture('unsure');
        // Le magasin est deja connu: sans cela le ticket resterait a relire (decision du 04/12/2026).
        $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $this->operation($user, $first, $misc, 1.00, '2026-06-01', 'DEBUT DES COMPTES');
        // Deux operations du meme montant autour du 5 octobre, une seule autour du 11 novembre.
        $this->operation($user, $first, $misc, 6.01, '2026-10-06', 'CB LIDL A');
        $this->operation($user, $second, $misc, 6.01, '2026-10-07', 'CB LIDL B');
        $this->operation($user, $second, $misc, 6.01, '2026-11-12', 'CB LIDL C');
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $receipts = static fn (): CourseReceiptRepository => static::getContainer()->get(CourseReceiptRepository::class);

        // Avant la premiere operation de la Banque, paye par carte: rien ne peut le prouver, il reste a relire
        // (decision du 04/12/2026; avant, il etait confirme hors Banque d'office).
        $crawler = $this->upload('ancien.txt', sprintf(self::LIDL, 'Carte', '05.03.26'));
        self::assertStringContainsString('il est daté du 05/03/2026, avant la première opération de la Banque (01/06/2026) : rien ne peut le prouver', $crawler->filter('main')->text());
        // Regle en entier en especes: il n'a rien a chercher dans la Banque, il est confirme hors Banque.
        $crawler = $this->upload('ancien-especes.txt', sprintf(self::LIDL, 'Espèces', '20.02.26'));
        self::assertStringContainsString('Confirmé sans relecture', $crawler->filter('main')->text());
        $old = $receipts()->findConfirmedForUser($user)[0];
        self::assertSame([0.0, null], [$old->getBankedAmount(), $old->getPayments()->first()->getBankTransaction()]);
        self::assertCount(4, static::getContainer()->get(BankTransactionRepository::class)->findRecentForUser($user, 10));

        // Carte, mais aucune operation de ce montant autour du 5 septembre: a relire.
        $crawler = $this->upload('sans-operation.txt', sprintf(self::LIDL, 'Carte', '05.09.26'));
        self::assertStringContainsString('aucune opération de 6,01 € n\'a été trouvée', $crawler->filter('main')->text());

        // Deux operations possibles: a l'utilisateur de choisir.
        $crawler = $this->upload('deux-operations.txt', sprintf(self::LIDL, 'Carte', '05.10.26'));
        self::assertStringContainsString('2 opérations de 6,01 € sont possibles', $crawler->filter('main')->text());

        // Regle en especes: aucune operation ne le prouve, meme si une operation a ce montant.
        $crawler = $this->upload('especes.txt', sprintf(self::LIDL, 'Espèces', '10.11.26'));
        self::assertStringContainsString('réglé sans carte', $crawler->filter('main')->text());

        // Lignes qui ne tombent pas juste.
        $crawler = $this->upload('ecart.txt', str_replace('A payer 6,01', 'A payer 7,01', sprintf(self::LIDL, 'Carte', '09.11.26')));
        self::assertStringContainsString('ses lignes font 6,01 € pour un total lu de 7,01 €', $crawler->filter('main')->text());

        self::assertCount(1, $receipts()->findConfirmedForUser($user));
        self::assertCount(5, $receipts()->findPendingReviewForUser($user));

        // Reglage coupe: meme un ticket sûr passe par la relecture, sans remarque.
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($manager->getRepository(User::class)->find($user->getId()))->setAutoConfirmSure(false);
        $manager->flush();
        $crawler = $this->upload('regle-coupe.txt', sprintf(self::LIDL, 'Carte', '11.11.26'));
        self::assertStringContainsString('Relecture du ticket', $crawler->filter('main')->text());
        self::assertStringNotContainsString('Non confirmé sans relecture', $crawler->filter('main')->text());

        // L'ecran propose pourtant l'operation, quel que soit le compte, et les montants proches.
        $pending = $receipts()->findOneBy(['purchaseDate' => new \DateTime('2026-11-11')]);
        self::assertNotNull($pending);
        $this->client->request('GET', '/courses/receipts/' . $pending->getPublicId() . '/bank-candidates', ['amount' => '6.01', 'date' => '2026-11-11']);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['CB LIDL C'], array_column(array_filter($data['candidates'], static fn (array $candidate): bool => $candidate['proposed']), 'label'));
        self::assertSame('Second compte', $data['candidates'][0]['accountName']);
        self::assertSame($second->getPublicId(), $data['candidates'][0]['account']);
        $this->client->request('GET', '/courses/receipts/' . $pending->getPublicId() . '/bank-candidates', ['amount' => '6.61', 'date' => '2026-11-11']);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame([], array_filter($data['candidates'], static fn (array $candidate): bool => $candidate['proposed']));
        self::assertSame(['CB LIDL C'], array_column($data['near'], 'label'));
    }

    /**
     * Decisions du 04/12/2026: un magasin lu mais inconnu ne se cree plus sans relecture, et un prix lu qui
     * declenche l'alerte de la relecture (au moins le double, ou au plus la moitie, du dernier prix connu)
     * laisse le ticket a relire. Les dates suivent le jour du test: le dernier prix connu a un age limite.
     */
    public function testAnUnknownStoreOrAPriceAlertLeavesTheReceiptToReview(): void
    {
        [$user, $first, , $misc] = $this->fixture('alerte');
        // Un produit « Savon » existe: « Savon liquide » lui ressemble, sans lui avoir jamais ete associe.
        $this->product($user, 'Savon', static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user, 'name' => 'Hygiène & Beauté']));
        $day = static fn (int $ago): \DateTimeImmutable => new \DateTimeImmutable('today -' . $ago . ' days');
        $this->operation($user, $first, $misc, 1.00, $day(60)->format('Y-m-d'), 'DEBUT DES COMPTES');
        $this->operation($user, $first, $misc, 6.01, $day(19)->format('Y-m-d'), 'CB LIDL');
        $this->operation($user, $first, $misc, 12.01, $day(4)->format('Y-m-d'), 'CB LIDL');
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $receipts = static fn (): CourseReceiptRepository => static::getContainer()->get(CourseReceiptRepository::class);
        $stores = static fn (): array => static::getContainer()->get(CourseStoreRepository::class)->findActiveForUser($user);

        // Magasin inconnu: le ticket, lu juste, reste a relire et aucun magasin n'est cree.
        $crawler = $this->upload('inconnu.txt', sprintf(self::LIDL, 'Carte', $day(10)->format('d.m.y')));
        self::assertStringContainsString('le magasin « Lidl Exempleville » n\'est pas reconnu à coup sûr', $crawler->filter('main')->text());
        self::assertCount(0, $stores());
        self::assertCount(0, $receipts()->findConfirmedForUser($user));
        // A la relecture, le produit propose par ressemblance est signale (decision du 04/12/2026), lui seul.
        self::assertSame(['Savon'], $crawler->filter('[data-review-row] select[name$="[product]"] option[selected]')->each(static fn ($option): string => trim($option->text())));
        self::assertCount(1, $crawler->filter('[data-review-approximate]'));
        self::assertStringContainsString('Rapprochement approché, à vérifier', $crawler->filter('[data-review-approximate]')->text());

        // Le magasin existe: le ticket suivant est confirme, ses prix entrent dans le releve.
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->persist((new CourseStore())->setUser($manager->getRepository(User::class)->find($user->getId()))->setEncryptedName($this->encryption->encrypt('Lidl Exempleville') ?? '')->setChain('Lidl')->setCountry('FR'));
        $manager->flush();
        $crawler = $this->upload('connu.txt', sprintf(self::LIDL, 'Carte', $day(20)->format('d.m.y')));
        self::assertStringContainsString('Confirmé sans relecture', $crawler->filter('main')->text());
        self::assertCount(1, $stores());

        // Le lait lu a 2,98 € au lieu de 0,98 €: l'operation existe, les lignes tombent juste, mais le
        // prix vaut trois fois le dernier connu. Le ticket reste a relire, avec la raison.
        $ticket = str_replace(['Lait demi ecreme 0,98 3 2,94 A', 'A payer 6,01', 'Carte 6,01'], ['Lait demi ecreme 2,98 3 8,94 A', 'A payer 12,01', 'Carte 12,01'], sprintf(self::LIDL, 'Carte', $day(5)->format('d.m.y')));
        $crawler = $this->upload('alerte.txt', $ticket);
        self::assertStringContainsString('le prix lu pour « Lait demi ecreme » (2,98 €) vaut 3,04 fois le dernier prix connu (0,98 €, le ' . $day(20)->format('d/m/Y') . ') : à vérifier', $crawler->filter('main')->text());
        self::assertCount(1, $receipts()->findConfirmedForUser($user));
        self::assertCount(2, $receipts()->findPendingReviewForUser($user));
    }

    /** Une bande Auchan Drive de deux commandes: deux tickets, deux paiements, deux operations. */
    public function testAFileCarryingTwoReceiptsCreatesTwoReceiptsEachAttachedToItsOwnOperation(): void
    {
        [$user, $first, $second, $misc] = $this->fixture('strip');
        // Le magasin est deja connu: sans cela les tickets resteraient a relire (decision du 04/12/2026).
        $this->store($user, 'Auchan Drive Exempleville', 'Auchan', 'FR');
        $this->operation($user, $first, $misc, 1.00, '2026-06-01', 'DEBUT DES COMPTES');
        $big = $this->operation($user, $first, $misc, 13.58, '2026-10-13', 'CB AUCHAN DRIVE');
        $small = $this->operation($user, $second, $misc, 1.08, '2026-10-13', 'CB AUCHAN DRIVE');
        // Une operation egale a la somme existe aussi: chaque ticket a la sienne, elle n'est pas touchee.
        $sum = $this->operation($user, $first, $misc, 14.66, '2026-10-13', 'CB AUTRE CHOSE');
        $this->entityManager->flush();
        $this->client->loginUser($user);

        $crawler = $this->upload('drive.txt', "AuchanDrive EXEMPLEVILLE\nTel : 01.00.00.00.00\n12:24:40 12/10/2026\nSite : 000\nCaisse : 1 Ticket : 8240\nCROQUETTES CHAT 2 9,49 18,98\nSous-Total 2 PRODUITS 18,98\nCROQUETTES CHAT -5,40\nTOTAL 2 PRODUITS 13,58 €\nPaiement CARTE BANCAIRE 13,58 €\nPAIEMENT A LA BORNE\n12:25:10 12/10/2026\nSite : 000\nCaisse : 1 Ticket : 8241\nOEUFS X6 1 1,08 1,08\nTOTAL 1 PRODUIT 1,08 €\nPaiement CARTE BANCAIRE 1,08 €\n");
        self::assertStringContainsString('Ce fichier portait 2 tickets', $this->flashes($crawler));
        self::assertStringContainsString('2 confirmé(s) sans relecture', $this->flashes($crawler));

        $this->entityManager->clear();
        $confirmed = static::getContainer()->get(CourseReceiptRepository::class)->findConfirmedForUser($user);
        self::assertCount(2, $confirmed);
        $byPart = [];
        foreach ($confirmed as $receipt) {
            $byPart[$receipt->getFilePart()] = [$receipt->getTotalAmount(), $receipt->getPayments()->first()->getBankTransaction()?->getPublicId(), count(static::getContainer()->get(CourseAttachmentRepository::class)->findActiveForReceipt($receipt))];
        }
        ksort($byPart);
        self::assertSame([1 => [13.58, $big->getPublicId(), 1], 2 => [1.08, $small->getPublicId(), 1]], $byPart);
        // Un seul magasin pour les deux.
        self::assertCount(1, static::getContainer()->get(CourseStoreRepository::class)->findActiveForUser($user));
        self::assertSame([], static::getContainer()->get(\App\Repository\CourseReceiptPaymentRepository::class)->findForTransaction($user, $sum));
    }

    /**
     * Seconde possibilite: les deux commandes d'une bande sont reglees en UNE operation. Les deux tickets
     * se la partagent, sa repartition les reunit; archiver un ticket la refait avec l'autre, archiver le
     * dernier lui rend sa categorie.
     */
    public function testTwoReceiptsPaidInOneOperationShareItAndItsSplitFollowsThem(): void
    {
        [$user, $first, $second, $misc] = $this->fixture('shared');
        // Le magasin est deja connu: sans cela les tickets resteraient a relire (decision du 04/12/2026).
        $this->store($user, 'Auchan Drive Exempleville', 'Auchan', 'FR');
        $this->operation($user, $first, $misc, 1.00, '2026-06-01', 'DEBUT DES COMPTES');
        $operation = $this->operation($user, $second, $misc, 14.66, '2026-10-13', 'CB AUCHAN DRIVE')->markVerified();
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $state = function () use ($user, $operation): array {
            $manager = static::getContainer()->get(EntityManagerInterface::class);
            $manager->clear();
            $transaction = static::getContainer()->get(BankTransactionRepository::class)->findOneForUserByPublicId($manager->getRepository(User::class)->find($user->getId()), $operation->getPublicId());
            $splits = [];
            foreach (static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($transaction) as $split) {
                $splits[$split->getCategory()->getName()] = $split->getAmount();
            }
            ksort($splits);

            return [$transaction->getCategory()?->getName(), $splits, $transaction->getAmount()];
        };

        $crawler = $this->upload('drive.txt', "AuchanDrive EXEMPLEVILLE\nTel : 01.00.00.00.00\n12:24:40 12/10/2026\nSite : 000\nCaisse : 1 Ticket : 8240\nCROQUETTES CHAT 2 9,49 18,98\nSous-Total 2 PRODUITS 18,98\nCROQUETTES CHAT -5,40\nTOTAL 2 PRODUITS 13,58 €\nPaiement CARTE BANCAIRE 13,58 €\nPAIEMENT A LA BORNE\n12:25:10 12/10/2026\nSite : 000\nCaisse : 1 Ticket : 8241\nOEUFS X6 1 1,08 1,08\nTOTAL 1 PRODUIT 1,08 €\nPaiement CARTE BANCAIRE 1,08 €\n");
        self::assertStringContainsString('2 confirmé(s) sans relecture', $this->flashes($crawler));

        $receipts = static fn (): CourseReceiptRepository => static::getContainer()->get(CourseReceiptRepository::class);
        $byPart = [];
        foreach ($receipts()->findConfirmedForUser($user) as $receipt) {
            $byPart[$receipt->getFilePart()] = $receipt;
            self::assertSame($operation->getPublicId(), $receipt->getPayments()->first()->getBankTransaction()?->getPublicId());
        }
        self::assertSame([13.58, 1.08], [$byPart[1]->getPayments()->first()->getAmount(), $byPart[2]->getPayments()->first()->getAmount()]);
        // L'operation garde son montant; sa repartition reunit les deux tickets.
        self::assertSame(['Animaux', ['Alimentation' => -1.08, 'Animaux' => -13.58], -14.66], $state());

        // Depuis la Banque, l'operation montre ses deux tickets; chaque ticket dit qu'elle est partagee.
        $page = $this->client->request('GET', '/bank/transactions/' . $operation->getPublicId() . '/edit');
        self::assertCount(2, $page->filter('a[href^="/courses/receipts/"]'));
        $shown = $this->client->request('GET', '/courses/receipts/' . $byPart[2]->getPublicId());
        self::assertStringContainsString('opération de 14,66 € partagée', $shown->filter('main')->text());

        // Archiver le petit ticket: sa part retrouve la categorie d'avant, celle de l'autre reste.
        $this->client->request('POST', '/courses/receipts/' . $byPart[2]->getPublicId() . '/archive', ['_token' => (string) $shown->filter('form[action$="/archive"] input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects();
        self::assertSame(['Animaux', ['Animaux' => -13.58, 'Divers' => -1.08], -14.66], $state());

        // Archiver le dernier: l'operation redevient ce qu'elle etait.
        $shown = $this->client->request('GET', '/courses/receipts/' . $byPart[1]->getPublicId());
        $this->client->request('POST', '/courses/receipts/' . $byPart[1]->getPublicId() . '/archive', ['_token' => (string) $shown->filter('form[action$="/archive"] input[name="_token"]')->attr('value')]);
        self::assertSame(['Divers', [], -14.66], $state());
    }

    /**
     * Deux tickets de la meme enseigne, dans deux fichiers, a un jour d'ecart: le premier attend (aucune
     * operation a son montant), l'arrivee du second revele l'operation qui les regle tous les deux. A deux
     * jours d'ecart, rien n'est rapproche. Un ticket dont l'operation est deja portee est un doublon probable.
     */
    public function testSeparateFilesOneDayApartShareAnOperationAndATakenOperationFlagsADuplicate(): void
    {
        [$user, $first, $second, $misc] = $this->fixture('pairs');
        // Le magasin est deja connu: sans cela le ticket resterait a relire (decision du 04/12/2026).
        $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $this->operation($user, $first, $misc, 1.00, '2026-06-01', 'DEBUT DES COMPTES');
        $shared = $this->operation($user, $second, $misc, 10.63, '2026-09-07', 'CB LIDL');
        $this->operation($user, $first, $misc, 10.63, '2026-10-08', 'CB LIDL OCTOBRE');
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $receipts = static fn (): CourseReceiptRepository => static::getContainer()->get(CourseReceiptRepository::class);
        $small = str_replace(["Savon liquide 1,49 1 1,49 B\n", "Réduction Lidl Plus -0,10\n", 'A payer 6,01', 'Carte 6,01'], ['', '', 'A payer 4,62', 'Carte 4,62'], implode("\n", array_map('trim', explode("\n", sprintf(self::LIDL, 'Carte', '06.09.26')))));

        // Premier ticket seul: aucune operation de 6,01, et personne avec qui partager.
        $crawler = $this->upload('lundi.txt', sprintf(self::LIDL, 'Carte', '05.09.26'));
        self::assertStringContainsString('aucune opération de 6,01 € n\'a été trouvée', $crawler->filter('main')->text());
        $waiting = $receipts()->findPendingReviewForUser($user)[0];
        // L'ecran de relecture ne propose rien d'autre que de creer.
        $this->client->request('GET', '/courses/receipts/' . $waiting->getPublicId() . '/bank-candidates', ['amount' => '6.01', 'date' => '2026-09-05']);
        self::assertSame([], json_decode((string) $this->client->getResponse()->getContent(), true)['candidates']);

        // Second ticket, le lendemain: 6,01 + 4,62 = 10,63, l'operation les regle tous les deux.
        $crawler = $this->upload('mardi.txt', $small);
        self::assertStringContainsString('Confirmé sans relecture', $crawler->filter('main')->text());
        $confirmed = $receipts()->findConfirmedForUser($user);
        self::assertCount(2, $confirmed);
        foreach ($confirmed as $receipt) {
            self::assertSame($shared->getPublicId(), $receipt->getPayments()->first()->getBankTransaction()?->getPublicId());
            self::assertTrue($receipt->isAutoConfirmed());
        }
        self::assertSame([], $receipts()->findPendingReviewForUser($user));

        // A deux jours d'ecart, deux tickets ne sont pas rapproches d'une operation egale a leur somme.
        $this->upload('octobre-1.txt', sprintf(self::LIDL, 'Carte', '05.10.26'));
        $crawler = $this->upload('octobre-3.txt', str_replace('06.09.26', '07.10.26', $small));
        self::assertStringContainsString('aucune opération de 4,62 € n\'a été trouvée', $crawler->filter('main')->text());
        self::assertCount(2, $receipts()->findPendingReviewForUser($user));

        // Un autre ticket paye 6,01 par carte le 5 septembre (plus un bon): l'operation de ce jour-la est
        // deja portee en entier par les deux premiers; rien ne lui reste. Avec une operation de 6,01 deja
        // portee par un ticket, le suivant est son doublon probable.
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $owner = $manager->getRepository(User::class)->find($user->getId());
        $taken = (new BankTransaction())->setUser($owner)->setAccount($manager->getRepository(BankAccount::class)->find($first->getId()))->setCategory($manager->getRepository(BankCategory::class)->find($misc->getId()))
            ->setDate(new \DateTime('2026-11-06'))->setEncryptedLabel($this->encryption->encrypt('CB LIDL NOVEMBRE') ?? '')->setSignedAmount(6.01, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL)->setSource(BankTransaction::SOURCE_IMPORT);
        $manager->persist($taken);
        $manager->flush();
        $crawler = $this->upload('novembre.txt', sprintf(self::LIDL, 'Carte', '05.11.26'));
        self::assertStringContainsString('Confirmé sans relecture', $crawler->filter('main')->text());
        $withVoucher = str_replace(['Réduction Lidl Plus -0,10', 'A payer 6,01', 'Carte 6,01'], ["Réduction Lidl Plus -0,10\nMachin extra 2,00 1 2,00 B", 'A payer 8,01', "Bon 2,00\nCarte 6,01"], sprintf(self::LIDL, 'Carte', '06.11.26'));
        $crawler = $this->upload('novembre-bis.txt', $withVoucher);
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('doublon probable du ticket du 05/11/2026 (Lidl Exempleville), qui porte déjà l\'opération de 6,01 € du 06/11/2026', $text);
        self::assertStringContainsString('Doublon possible', $text);
        $duplicate = $receipts()->findOneBy(['purchaseDate' => new \DateTime('2026-11-06')]);
        $this->client->request('GET', '/courses/receipts/' . $duplicate->getPublicId() . '/bank-candidates', ['amount' => '6.01', 'date' => '2026-11-06']);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame([], $data['candidates']);
        self::assertStringContainsString('ticket de 6,01 € du 05/11/2026', $data['taken'][0]['receipt']);
    }

    /**
     * Catalogue par magasin, libelles par enseigne et fusion de deux produits; les categories de
     * Courses pointent vers leur categorie de la Banque, creee si elle manque.
     */
    public function testTheStorePageComparesPricesAndTwoProductsOfTheSameItemCanBeMerged(): void
    {
        [$user] = $this->fixture('catalogue');
        $bankCategories = static::getContainer()->get(BankCategoryRepository::class);
        foreach (['Animaux', 'À classer', 'Papeterie', 'Bricolage & Jardin', 'Maison & Décoration', 'Hygiène- Produits d\'entretien', 'Enfants', 'Loisirs', 'Sport', 'Habillement / Chaussures'] as $name) {
            self::assertNotNull($bankCategories->findOneByName($user, $name), $name);
        }
        $parents = [];
        foreach (static::getContainer()->get(CourseCategoryRepository::class)->findActiveForUser($user) as $category) {
            $parents[$category->getName()] = $category->getParentCategory()?->getName();
        }
        self::assertSame(['Alimentation', 'Animaux', 'À classer', 'Hygiène- Produits d\'entretien'], [$parents['Boissons'], $parents['Animalerie'], $parents['Autres'], $parents['Entretien & Maison']]);
        // Une seconde passe ne change plus rien.
        self::assertSame([], static::getContainer()->get(CourseCategorySeeder::class)->remap($user));

        $dairy = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user, 'name' => 'Crèmerie & Produits laitiers']);
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $kaufland = $this->store($user, 'Kaufland Exempelstadt', 'Kaufland', 'DE');
        $milk = $this->product($user, 'Lait demi ecreme', $dairy);
        $milch = $this->product($user, 'K.Fettarme Milch', $dairy);
        $this->confirmedReceipt($user, $lidl, '2026-09-05', [['Lait demi ecreme', $milk, 1.10]]);
        $this->confirmedReceipt($user, $kaufland, '2026-09-12', [['K.Fettarme Milch', $milch, 0.95]]);
        $this->entityManager->flush();
        $this->client->loginUser($user);

        // Deux produits separes: rien a comparer.
        $crawler = $this->client->request('GET', '/courses/stores/' . $lidl->getPublicId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Pas de prix comparable ailleurs', $crawler->filter('tbody')->text());

        // Fusion du produit allemand dans le produit francais.
        $crawler = $this->client->request('GET', '/courses/products/' . $milch->getPublicId() . '/edit');
        $form = $crawler->filter('form[action$="/merge"]')->form(['target' => $milk->getPublicId()]);
        $this->client->submit($form);
        self::assertResponseRedirects('/courses/analytics?product=' . $milk->getPublicId());
        $crawler = $this->client->followRedirect();
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('« Lait demi ecreme »', $text);
        self::assertStringContainsString('« K.Fettarme Milch »', $text);
        self::assertStringContainsString('Kaufland', $text);

        $this->entityManager->clear();
        $products = static::getContainer()->get(CourseProductRepository::class);
        self::assertCount(1, $products->findActiveForUser($user));
        self::assertCount(2, static::getContainer()->get(CourseReceiptLineRepository::class)->findConfirmedForProduct($user, $products->findActiveForUser($user)[0]));

        // Le magasin francais montre maintenant le prix allemand, moins cher.
        $crawler = $this->client->request('GET', '/courses/stores/' . $lidl->getPublicId());
        $row = $crawler->filter('tbody tr')->first()->text();
        self::assertStringContainsString('0,95 € / pièce', $row);
        self::assertStringContainsString('Kaufland Exempelstadt', $row);
        self::assertStringContainsString('ici 15,8 % plus cher', $row);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/courses/products');
        self::assertResponseIsSuccessful();
    }

    /**
     * Une ligne que rien ne classe va dans "Autres", donc dans "À classer" cote Banque. Une fois le
     * produit classe, le ticket confirme et la repartition de son operation suivent. Deux magasins
     * crees pour le meme point de vente se fusionnent.
     */
    public function testClassifyingAProductUpdatesConfirmedReceiptsAndTheirBankSplitAndStoresCanBeMerged(): void
    {
        [$user, $first, $second, $misc] = $this->fixture('classify');
        // Le magasin est deja connu: sans cela le ticket resterait a relire (decision du 04/12/2026).
        $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $this->operation($user, $first, $misc, 1.00, '2026-06-01', 'DEBUT DES COMPTES');
        $operation = $this->operation($user, $second, $misc, 7.01, '2026-09-06', 'CB LIDL');
        $duplicateStore = $this->store($user, 'Lidl Exemple Centre', 'Lidl', 'FR');
        $this->entityManager->flush();
        $this->client->loginUser($user);

        $ticket = str_replace(['Réduction Lidl Plus -0,10', 'A payer 6,01', 'Carte 6,01'], ["Réduction Lidl Plus -0,10\nMachin extra 1,00 1 1,00 B", 'A payer 7,01', 'Carte 7,01'], sprintf(self::LIDL, 'Carte', '05.09.26'));
        $crawler = $this->upload('lidl.txt', $ticket);
        self::assertStringContainsString('Confirmé sans relecture', $crawler->filter('main')->text());
        $splits = function () use ($user, $operation): array {
            $manager = static::getContainer()->get(EntityManagerInterface::class);
            $manager->clear();
            $transaction = static::getContainer()->get(BankTransactionRepository::class)->findOneForUserByPublicId($manager->getRepository(User::class)->find($user->getId()), $operation->getPublicId());
            $found = [];
            foreach (static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($transaction) as $split) {
                $found[$split->getCategory()->getName()] = $split->getAmount();
            }
            ksort($found);

            return $found;
        };
        self::assertSame(['Alimentation' => -4.62, 'Hygiène- Produits d\'entretien' => -1.39, 'À classer' => -1.0], $splits());

        // La page de classement ne montre que ce produit; on le range dans les boissons.
        $crawler = $this->client->request('GET', '/courses/products/classify');
        self::assertSame(['Machin extra'], $crawler->filter('form label')->each(static fn ($label): string => trim($label->text())));
        $drinks = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['name' => 'Boissons']);
        $form = $crawler->filter('form')->form();
        $select = $crawler->filter('form select')->attr('name');
        $form[$select] = $drinks->getPublicId();
        $this->client->submit($form);
        self::assertResponseRedirects('/courses/products/classify');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('1 produit(s) classé(s). 1 ligne(s) de ticket ont suivi', $this->flashes($crawler));
        self::assertStringContainsString('Tous les produits ont une catégorie', $crawler->filter('main')->text());
        self::assertSame(['Alimentation' => -5.62, 'Hygiène- Produits d\'entretien' => -1.39], $splits());

        // Fusion du magasin du ticket dans l'autre magasin de la meme enseigne.
        $receipts = static::getContainer()->get(CourseReceiptRepository::class);
        $created = $receipts->findConfirmedForUser($user)[0]->getStore();
        self::assertSame('Lidl Exempleville', $this->encryption->decrypt($created->getEncryptedName()));
        $crawler = $this->client->request('GET', '/courses/stores/' . $created->getPublicId() . '/edit');
        $this->client->submit($crawler->filter('form[action$="/merge"]')->form(['target' => $duplicateStore->getPublicId()]));
        self::assertResponseRedirects('/courses/stores/' . $duplicateStore->getPublicId());
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('1 ticket(s) repris', $this->flashes($crawler));
        self::assertStringContainsString('Machin extra', $crawler->filter('tbody')->text());
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $stores = static::getContainer()->get(CourseStoreRepository::class)->findActiveForUser($user);
        self::assertSame(['Lidl Exemple Centre'], array_map(fn (CourseStore $store): string => $this->encryption->decrypt($store->getEncryptedName()), $stores));
        self::assertSame($duplicateStore->getPublicId(), $receipts->findConfirmedForUser($user)[0]->getStore()?->getPublicId());

        // Le meme en-tete, sur un nouveau ticket, designe maintenant le magasin garde; ses libelles y sont connus.
        $crawler = $this->upload('lidl-suivant.txt', str_replace('A payer 6,01', 'A payer 9,99', sprintf(self::LIDL, 'Carte', '20.09.26')));
        self::assertSame($duplicateStore->getPublicId(), $crawler->filter('select[name="store"] option[selected]')->attr('value'));
        self::assertCount(3, $crawler->filter('[data-review-row] select[name$="[product]"] option[selected]'));
    }

    /**
     * Decisions du 04/12/2026: la Banque nomme les familles des Courses qu'une categorie porte avant de
     * l'archiver (l'archivage reste possible), et la commande de rattachement ne deplace plus une famille
     * deja rattachee a une categorie en service; elle rattache celles dont la categorie est archivee.
     */
    public function testArchivingABankCategoryNamesItsCourseFamiliesAndTheRemapLeavesAttachedFamiliesAlone(): void
    {
        [$user] = $this->fixture('avertie');
        $this->client->loginUser($user);
        $families = static fn (): CourseCategoryRepository => static::getContainer()->get(CourseCategoryRepository::class);
        $bank = static fn (): BankCategoryRepository => static::getContainer()->get(BankCategoryRepository::class);
        $owner = static fn (): User => static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->find($user->getId());
        $parentOf = static fn (string $family): ?string => $families()->findOneBy(['user' => $owner(), 'name' => $family])?->getParentCategory()?->getName();

        // Un rattachement choisi a la main (« Animalerie » vers « Alimentation ») n'est plus remis au defaut.
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $families()->findOneBy(['user' => $owner(), 'name' => 'Animalerie'])->setParentCategory($bank()->findOneByName($owner(), 'Alimentation'));
        $manager->flush();
        self::assertSame([], static::getContainer()->get(CourseCategorySeeder::class)->remap($owner()));
        self::assertSame('Alimentation', $parentOf('Animalerie'));

        // La liste des categories de la Banque previent avant l'archivage, seulement la ou une famille est rattachee.
        $hygiene = $bank()->findOneByName($owner(), 'Hygiène- Produits d\'entretien');
        $crawler = $this->client->request('GET', '/bank/categories');
        $form = $crawler->filter('form[action="/bank/categories/' . $hygiene->getPublicId() . '/archive"]');
        self::assertStringContainsString('les familles des Courses « Entretien & Maison », « Hygiène & Beauté » y sont rattachées', (string) $form->attr('data-confirm-text-value'));
        $plain = $crawler->filter('form[action="/bank/categories/' . $bank()->findOneByName($owner(), 'Divers')->getPublicId() . '/archive"]');
        self::assertStringNotContainsString('des Courses', (string) $plain->attr('data-confirm-text-value'));

        // L'archivage reste possible, et le dit encore.
        $this->client->submit($form->form());
        self::assertResponseRedirects('/bank/categories');
        self::assertStringContainsString('les familles des Courses « Entretien & Maison », « Hygiène & Beauté » y sont rattachées', $this->flashes($this->client->followRedirect()));
        self::assertTrue(static::getContainer()->get(EntityManagerInterface::class)->getRepository(BankCategory::class)->find($hygiene->getId())->isArchived());

        // La commande de rattachement ne s'occupe que de ces deux familles: leur categorie est archivee.
        $changes = static::getContainer()->get(CourseCategorySeeder::class)->remap($owner());
        self::assertEqualsCanonicalizing(['Entretien & Maison', 'Hygiène & Beauté'], array_column($changes, 'category'));
        $attached = $families()->findOneBy(['user' => $owner(), 'name' => 'Hygiène & Beauté'])->getParentCategory();
        self::assertSame(['Hygiène- Produits d\'entretien', false], [$attached->getName(), $attached->isArchived()]);
        self::assertSame('Alimentation', $parentOf('Animalerie'));
    }

    /**
     * Une famille des Courses rattachee a une categorie de la Banque archivee entre-temps: la Banque refuse
     * d'y ventiler une depense. Le ticket n'est alors ni confirme ni ecrit a moitie, et un produit reclasse
     * ne casse rien: les tickets que la Banque refuse de repartir restent comme ils etaient.
     */
    public function testAnArchivedBankCategoryRefusesTheReceiptBeforeAnythingIsWrittenAndNeverBreaksAReclassification(): void
    {
        [$user, $first, $second, $misc] = $this->fixture('archivee');
        // Le magasin est deja connu: sans cela le ticket resterait a relire (decision du 04/12/2026).
        $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $this->operation($user, $first, $misc, 1.00, '2026-06-01', 'DEBUT DES COMPTES');
        $operation = $this->operation($user, $second, $misc, 7.01, '2026-09-06', 'CB LIDL');
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $ticket = str_replace(['Réduction Lidl Plus -0,10', 'A payer 6,01', 'Carte 6,01'], ["Réduction Lidl Plus -0,10\nMachin extra 1,00 1 1,00 B", 'A payer 7,01', 'Carte 7,01'], sprintf(self::LIDL, 'Carte', '05.09.26'));
        $state = function () use ($user, $operation): array {
            $manager = static::getContainer()->get(EntityManagerInterface::class);
            $manager->clear();
            $transaction = static::getContainer()->get(BankTransactionRepository::class)->findOneForUserByPublicId($manager->getRepository(User::class)->find($user->getId()), $operation->getPublicId());
            $found = [];
            foreach (static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($transaction) as $split) {
                $found[$split->getCategory()->getName()] = $split->getAmount();
            }
            ksort($found);

            return [$transaction->getCategory()?->getName(), $found];
        };
        $archive = function (bool $archived) use ($user): void {
            $manager = static::getContainer()->get(EntityManagerInterface::class);
            $category = $manager->getRepository(BankCategory::class)->findOneBy(['user' => $manager->getRepository(User::class)->find($user->getId()), 'name' => 'Hygiène- Produits d\'entretien']);
            self::assertNotNull($category);
            // (L'entite de la Banque ne sait qu'archiver: le retour en arriere de l'essai passe par une requete.)
            $manager->createQuery(sprintf('UPDATE %s c SET c.archivedAt = :at WHERE c = :category', BankCategory::class))->setParameter('at', $archived ? new \DateTime() : null)->setParameter('category', $category)->execute();
            $manager->clear();
        };

        // 1. La categorie est archivee avant l'envoi: le ticket reste a relire, avec la raison, et rien n'est ecrit.
        $archive(true);
        $crawler = $this->upload('lidl.txt', $ticket);
        self::assertStringContainsString('Relecture du ticket', $crawler->filter('main')->text());
        self::assertSame(['Divers', []], $state());
        $receipts = static::getContainer()->get(CourseReceiptRepository::class);
        self::assertCount(0, $receipts->findConfirmedForUser($user));
        $pending = $receipts->findPendingReviewForUser($user)[0] ?? null;
        self::assertNotNull($pending);
        self::assertCount(0, $pending->getPayments());
        self::assertCount(4, $pending->getLines());
        self::assertStringContainsString('« Hygiène & Beauté » est rattachée à la catégorie « Hygiène- Produits d\'entretien » de la Banque, qui est archivée', implode(' ', $pending->getReadingNotes()));

        // 2. La categorie retablie, la verification confirme le ticket.
        $archive(false);
        $this->client->request('POST', '/courses/receipts/recheck', ['_token' => $this->client->request('GET', '/courses/receipts')->filter('form[action$="/receipts/recheck"] input[name="_token"]')->attr('value')]);
        self::assertSame(['Alimentation', ['Alimentation' => -4.62, 'Hygiène- Produits d\'entretien' => -1.39, 'À classer' => -1.0]], $state());

        // 3. Archivee de nouveau, puis un produit est classe: la Banque refuse de refaire la repartition de ce
        // ticket. Pas d'erreur: la ligne garde sa famille d'avant, l'operation sa repartition, et l'ecran le dit.
        $archive(true);
        $crawler = $this->client->request('GET', '/courses/products/classify');
        $drinks = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['name' => 'Boissons']);
        $form = $crawler->filter('form')->form();
        $form[$crawler->filter('form select')->attr('name')] = $drinks->getPublicId();
        $this->client->submit($form);
        self::assertResponseRedirects('/courses/products/classify');
        self::assertStringContainsString('1 ticket(s) confirmé(s) n\'ont pas suivi', $this->flashes($this->client->followRedirect()));
        self::assertSame(['Alimentation', ['Alimentation' => -4.62, 'Hygiène- Produits d\'entretien' => -1.39, 'À classer' => -1.0]], $state());
        $line = array_values(array_filter($receipts->findConfirmedForUser($user)[0]->getLines()->toArray(), fn (CourseReceiptLine $line): bool => $this->encryption->decrypt($line->getEncryptedRawLabel()) === 'Machin extra'))[0];
        // (La famille « Autres » des Courses est celle que la Banque range dans « À classer ».)
        self::assertSame('Autres', $line->getCategory()?->getName());
        self::assertSame('Boissons', $line->getProduct()?->getCategory()?->getName());
    }

    /** @return array{0: User, 1: BankAccount, 2: BankAccount, 3: BankCategory} */
    private function fixture(string $username): array
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $first = (new BankAccount())->setUser($user)->setEncryptedName($this->encryption->encrypt('Compte courant') ?? '')->setType(BankAccount::TYPE_CURRENT);
        $second = (new BankAccount())->setUser($user)->setEncryptedName($this->encryption->encrypt('Second compte') ?? '')->setType(BankAccount::TYPE_CURRENT);
        $food = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        $misc = (new BankCategory())->setUser($user)->setName('Divers')->setType(BankCategory::TYPE_EXPENSE);
        foreach ([$user, $first, $second, $food, $misc] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        // Les categories de Courses par defaut, rattachees a leur categorie de la Banque.
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($user);

        return [$user, $first, $second, $misc];
    }

    private function operation(User $user, BankAccount $account, BankCategory $category, float $amount, string $date, string $label): BankTransaction
    {
        $transaction = (new BankTransaction())
            ->setUser($user)
            ->setAccount($account)
            ->setCategory($category)
            ->setDate(new \DateTime($date))
            ->setEncryptedLabel($this->encryption->encrypt($label) ?? '')
            ->setSignedAmount(abs($amount), BankTransaction::TYPE_EXPENSE)
            ->setStatus(BankTransaction::STATUS_REAL)
            ->setSource(BankTransaction::SOURCE_IMPORT);
        $this->entityManager->persist($transaction);
        $this->entityManager->flush();

        return $transaction;
    }

    private function store(User $user, string $name, string $chain, string $country): CourseStore
    {
        $store = (new CourseStore())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setChain($chain)->setCountry($country);
        $this->entityManager->persist($store);

        return $store;
    }

    private function product(User $user, string $name, \App\Entity\CourseCategory $category): CourseProduct
    {
        $product = (new CourseProduct())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE);
        $this->entityManager->persist($product);

        return $product;
    }

    /** @param list<array{0: string, 1: CourseProduct, 2: float}> $lines */
    private function confirmedReceipt(User $user, CourseStore $store, string $date, array $lines): CourseReceipt
    {
        $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime($date))->setTotalAmount(array_sum(array_column($lines, 2)));
        foreach ($lines as [$label, $product, $total]) {
            $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($this->encryption->encrypt($label) ?? '')->setProduct($product)->setCategory($product->getCategory())->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($total)->setLineTotal($total)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $receipt->markConfirmed();
        $this->entityManager->persist($receipt);

        return $receipt;
    }

    /** Envoie un ticket texte par l'ecran d'import et suit la redirection. */
    /** @param bool $sentBefore le meme fichier a deja ete envoye: l'avertissement est attendu, puis « Envoyer quand meme » */
    private function upload(string $name, string $content, bool $sentBefore = false): \Symfony\Component\DomCrawler\Crawler
    {
        // Le texte du heredoc est indente: chaque ligne est ramenee a gauche, comme sur un vrai ticket.
        file_put_contents($this->directory . '/' . $name, implode("\n", array_map('trim', explode("\n", $content))) . "\n");
        $crawler = $this->client->request('GET', '/courses/upload');
        $form = $crawler->filter('main form')->form();
        $field = $form->get('course_receipt_upload[file]');
        self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\FileFormField::class, $field);
        $field->upload($this->directory . '/' . $name);
        $crawler = $this->client->submit($form);
        if ($sentBefore) {
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Ce fichier a déjà été envoyé', $crawler->filter('[data-duplicate-upload]')->text());
            $this->client->submit($crawler->filter('[data-duplicate-upload] form')->form());
        }
        self::assertResponseRedirects();

        return $this->client->followRedirect();
    }

    private function flashes(\Symfony\Component\DomCrawler\Crawler $crawler): string
    {
        $flashes = json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true);

        return is_array($flashes) ? implode(' ', array_merge(...array_values($flashes))) : '';
    }
}
