<?php

namespace App\Service\Course;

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
use App\Entity\CourseStoreAlias;
use App\Entity\User;
use App\Model\CourseParsedPayment;
use App\Repository\BankAccountRepository;
use App\Repository\BankAnticipatedChargeRepository;
use App\Repository\BankTransactionRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseReceiptPaymentRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankAnticipatedChargeManager;
use App\Service\BankEncryptionService;
use App\Service\FrenchCount;
use App\Service\FrenchNumber;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Valide et confirme l'ecran de relecture d'un ticket.
 *
 * Regles:
 *  - une ligne de produit a un produit, une categorie, un montant avant remise et une remise eventuelle;
 *    une ligne de consigne a une categorie mais pas de produit; une ligne d'ajustement (remise sur tout
 *    le ticket, ecart valide) n'a ni l'un ni l'autre et se repartit sur les categories du ticket;
 *  - la somme payee des lignes doit etre egale au total a payer saisi: le ticket ne se confirme pas
 *    avec un ecart;
 *  - le total a payer est regle en une ou plusieurs parties; chaque partie a un compte de la Banque
 *    ou est "hors Banque" (bon d'achat, cagnotte, especes). Seules les parties avec un compte portent
 *    une operation, creee ou rattachee (voir App\Service\Course\CourseBankBridge), et les categories
 *    y sont reparties au prorata.
 *
 * Un ticket deja confirme se corrige par le meme chemin: ses operations sont mises a jour, liberees
 * ou remplacees selon les nouveaux paiements.
 */
final class CourseReceiptReviewService implements ResetInterface
{
    /** Valeurs du champ "operation" d'un paiement. */
    public const OPERATION_NEW = 'new';

    /** Valeur du champ "compte" d'un paiement hors Banque. */
    public const ACCOUNT_OUTSIDE = 'outside';

    /** Reponses a « ce code-barres est déjà sur l'article X »: il passe a l'article choisi, ou il reste ou il est. */
    public const BARCODE_MOVE = 'move';
    public const BARCODE_KEEP = 'keep';

    /**
     * Reponses a « la répartition a été modifiée dans la Banque », quand un ticket est corrige, ou quand il rejoint ou
     * quitte une operation que d'autres tickets portent: la garder, ou la refaire.
     *
     * Sans reponse, elle est gardee.
     */
    public const SPLIT_KEEP = 'keep';
    public const SPLIT_REDO = 'redo';

    /** @var array<string, CourseProduct> produits crees pendant la confirmation en cours, par nom normalise */
    private array $createdProducts = [];

    /** Magasin cree pendant la confirmation en cours. */
    private ?CourseStore $createdStore = null;

    /** @var array<string, CourseProduct>|null produits du catalogue par nom normalise, lus une fois par confirmation */
    private ?array $catalogByName = null;

    /** @var list<string> remarques a montrer apres la confirmation (operation restee dans la Banque...) */
    private array $notices = [];

    /** @var list<array{transaction: BankTransaction, charge: BankAnticipatedCharge, new: bool}> rattachements a une charge anticipee a ecrire en fin de confirmation */
    private array $chargeLinks = [];

    /** @var list<\InvalidArgumentException|\DomainException> refus de la confirmation en cours, dans l'ordre de la verification */
    private array $refusals = [];

    public function __construct(
        private readonly CourseReceiptLineRepository $lineRepository,
        private readonly CourseCategoryRepository $categoryRepository,
        private readonly CourseProductRepository $productRepository,
        private readonly CourseStoreRepository $storeRepository,
        private readonly BankAccountRepository $accountRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly CourseReceiptPaymentRepository $paymentRepository,
        private readonly CourseProductMatcher $productMatcher,
        private readonly CourseStoreMatcher $storeMatcher,
        private readonly CourseBankBridge $bankBridge,
        private readonly CourseBankMatcher $bankMatcher,
        private readonly BankEncryptionService $encryption,
        private readonly CourseAuditLogger $auditLogger,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseBankDistribution $distribution,
        private readonly CourseBankFallback $bankFallback,
        private readonly CourseProductOrganizer $organizer,
        private readonly CourseProductManager $productManager,
        private readonly CourseArticles $articles,
        private readonly CourseProductGroupRepository $groupRepository,
        private readonly CourseBarcodeLookup $barcodeLookup,
        private readonly CourseTypeSuccession $succession,
        private readonly BankAnticipatedChargeRepository $chargeRepository,
        private readonly BankAnticipatedChargeManager $chargeManager,
    ) {
    }

    /**
     * L'ouvrier de la file garde les services d'un travail a l'autre, mais pas les entites: rien de lu pendant un
     * travail ne sert au suivant.
     */
    public function reset(): void
    {
        $this->chargeLinks = [];
        $this->createdProducts = [];
        $this->createdStore = null;
        $this->catalogByName = null;
    }

    /** @return list<string> remarques de la derniere confirmation ou du dernier archivage */
    public function notices(): array
    {
        return $this->notices;
    }

    /**
     * @param array<int, array<string, mixed>> $rows        lignes saisies
     * @param array<int, array<string, mixed>> $paymentRows parties du reglement saisies
     * @param array<array-key, mixed>|null      $splitChoices par operation (identifiant public), SPLIT_KEEP ou SPLIT_REDO; null
     *                                                        en traitement automatique: refuse si un choix est requis
     * @param string|null $bankCategory identifiant public de la categorie de la Banque des montants sans categorie active
     * @param string      $dateRefusal  message du refus quand $purchaseDate est null
     *
     * @throws CourseReceiptRefused      une saisie refusee, ou plusieurs a la fois (CourseReceiptRefused::$all)
     * @throws CourseBankCategoryMissing si un montant n'a pas de categorie, qu'aucune n'est indiquee, et que rien d'autre n'est refuse
     */
    public function confirm(
        User $user,
        CourseReceipt $receipt,
        ?string $storePublicId,
        string $newStoreName,
        ?\DateTimeInterface $purchaseDate,
        array $rows,
        array $paymentRows,
        ?float $totalToPay,
        ?array $splitChoices = [],
        ?string $bankCategory = null,
        string $dateRefusal = 'Indiquez la date d\'achat du ticket.',
        string $totalRefusal = 'Indiquez le total à payer du ticket.',
    ): CourseReceipt {
        $this->notices = [];
        $this->refusals = [];
        $this->chargeLinks = [];
        $this->createdProducts = [];
        $this->createdStore = null;
        $this->catalogByName = null;
        if ($receipt->isArchived()) {
            throw new \DomainException('Ce ticket est archivé : il n\'est plus modifiable.');
        }

        try {
            return $this->doConfirm($user, $receipt, $storePublicId, $newStoreName, $purchaseDate, $rows, $paymentRows, $totalToPay, $splitChoices, $bankCategory, $dateRefusal, $totalRefusal);
        } catch (\InvalidArgumentException|\DomainException $exception) {
            // Saisie refusee: le magasin et les produits prepares pour ce ticket ne doivent pas etre
            // enregistres par un flush ulterieur.
            foreach ($this->createdProducts as $product) {
                $this->entityManager->detach($product);
            }
            if ($this->createdStore !== null) {
                $this->entityManager->detach($this->createdStore);
            }
            $this->createdProducts = [];
            $this->createdStore = null;

            throw $exception;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $paymentRows
     * @param array<array-key, mixed>|null      $splitChoices
     */
    private function doConfirm(
        User $user,
        CourseReceipt $receipt,
        ?string $storePublicId,
        string $newStoreName,
        ?\DateTimeInterface $purchaseDate,
        array $rows,
        array $paymentRows,
        ?float $totalToPay,
        ?array $splitChoices,
        ?string $bankCategory,
        string $dateRefusal,
        string $totalRefusal,
    ): CourseReceipt {
        if ($purchaseDate === null) {
            $this->refuse($dateRefusal, 'purchaseDate');
        }
        $store = $this->resolveStore($user, $receipt, $storePublicId, $newStoreName);
        if ($store === null) {
            $this->refuse('Choisissez un magasin existant ou saisissez son nom pour en créer un nouveau.', 'store');
        }

        $lines = $this->normalizeRows($user, $rows, $this->archivedKept($receipt, $rows));
        if ($lines === [] && !$this->refusesAmount('lines')) {
            $this->refuse('Le ticket doit contenir au moins une ligne.', 'lines[0][rawLabel]');
        }

        $paid = round(array_sum(array_map(static fn (array $line): float => $line['paid'], $lines)), 2);
        if ($totalToPay === null) {
            $this->refuse($totalRefusal, 'totalToPay');
        } else {
            $totalToPay = round($totalToPay, 2);
            if ($totalToPay < 0) {
                $this->refuse('Le total à payer ne peut pas être négatif.', 'totalToPay');
            } elseif ($lines !== [] && !$this->refusesAmount('lines') && abs($paid - $totalToPay) >= 0.005) {
                $this->refuse(sprintf(
                    'La somme des lignes (%s) n\'est pas égale au total à payer (%s). Corrigez une ligne, ou ajoutez une ligne d\'ajustement de %s.',
                    $this->euros($paid),
                    $this->euros($totalToPay),
                    $this->euros($totalToPay - $paid),
                ), 'totalToPay');
            }
        }

        $payments = $this->normalizePayments($user, $receipt, $paymentRows, $totalToPay, $purchaseDate, $paid);
        // Les questions de la Banque dependent des montants et des familles: elles ne se posent qu'une fois ceux-ci
        // acceptes.
        $refusedFields = array_map(CourseReceiptRefused::fieldOf(...), $this->refusals);
        if ($totalToPay === null || array_diff($refusedFields, ['store', 'purchaseDate']) !== []) {
            throw $this->refused();
        }

        $totals = $this->distribution->categoryTotals($lines, $totalToPay);
        $keptSplits = $this->attempt(fn (): array => $this->keptSplits($user, $receipt, $payments, $splitChoices, $totals));
        if ($keptSplits !== null) {
            // Une repartition conservee n'est pas reecrite: aucune verification.
            $written = array_values(array_filter($payments, static fn (array $payment): bool => $payment['operation'] === null || !isset($keptSplits[$payment['operation']->getPublicId()])));
            $this->attempt(fn (): CourseReceipt => $receipt->setFallbackBankCategory($this->unfiledCategory($user, $receipt, $totals, $written, $bankCategory)));
            $this->attempt(function () use ($user, $receipt, $payments, $keptSplits): void {
                $this->assertLeavable($user, $receipt, $payments, $keptSplits);
            });
        }
        if ($this->refusals !== [] || $keptSplits === null || $store === null || $purchaseDate === null) {
            throw $this->refused();
        }

        // A partir d'ici, aucune saisie n'est refusee: les ecritures commencent.
        // Contenus et nombres d'unites gardes a la reunion de deux articles: ils suivent la ligne de meme libelle et de
        // meme article.
        $kept = [];
        // Confiance de la lecture, reprise par chaque ligne enregistree sans changement.
        $confidences = [];
        foreach ($this->lineRepository->findForReceipt($receipt) as $existing) {
            $confidences[$this->readingKey((string) $this->encryption->decrypt($existing->getEncryptedRawLabel()), $existing->getKind(), $existing->getQuantity(), $existing->getUnitPrice(), $existing->getLineTotal())][] = $existing->getConfidence();
            if ($existing->getProduct() !== null) {
                // Une place par ligne, meme sans rien de garde: deux lignes de meme libelle gardent chacune le leur.
                $kept[$existing->getProduct()->getPublicId() . '|' . $this->encryption->decrypt($existing->getEncryptedRawLabel())][] = [$existing->getUnitCount(), $existing->getKeptQuantity(), $existing->getKeptUnit()];
            }
            $receipt->removeLine($existing);
            $this->entityManager->remove($existing);
        }
        foreach ($lines as $data) {
            $reading = $this->readingKey($data['rawLabel'], $data['kind'], $data['quantity'], $data['unitPrice'], $data['lineTotal']);
            $line = (new CourseReceiptLine())
                ->setUser($user)
                ->setEncryptedRawLabel($this->encryption->encrypt($data['rawLabel']) ?? '')
                ->setKind($data['kind'])
                ->setProduct($data['product'])
                ->setCategory($data['category'])
                ->setQuantity($data['quantity'])
                ->setUnit($data['unit'])
                ->setUnitPrice($data['unitPrice'])
                ->setLineTotal($data['lineTotal'])
                ->setDiscountAmount($data['discount'])
                ->setBarcode($data['barcode'])
                // Contenu propre a cet achat (poids, volume ou nombre de pieces), saisi a la relecture.
                ->setContent($data['contentQuantity'], $data['contentUnit'])
                // Une ligne saisie ou corrigee est sure; une ligne inchangee garde la confiance de sa lecture.
                ->setConfidence(isset($confidences[$reading][0]) ? array_shift($confidences[$reading]) : CourseReceiptLine::CONFIDENCE_HIGH);
            $key = $data['product']?->getPublicId() . '|' . $data['rawLabel'];
            if (isset($kept[$key][0])) {
                [$count, $quantity, $unit] = array_shift($kept[$key]);
                $line->setUnitCount($count)->setKeptContent($quantity, $unit);
            }

            $receipt->addLine($line);
            $this->entityManager->persist($line);
            if ($data['product'] !== null) {
                $this->productMatcher->learn($user, $data['rawLabel'], $data['product'], $store);
                if ($data['barcode'] !== null) {
                    $this->placeBarcode($user, $data['product'], $data['barcode'], $data['barcodeChoice']);
                }
                $this->proposeLabelContent($data['product'], $data['rawLabel']);
            }
        }

        $storeGuess = $this->encryption->decrypt($receipt->getEncryptedStoreNameGuess());
        if ($storeGuess !== '') {
            $this->storeMatcher->learn($user, $storeGuess, $store);
        }

        // Ce que le ticket avait ecrit sur les operations qu'il a creees, avant de prendre les nouvelles valeurs.
        $written = ['label' => $this->bankBridge->labelOf($receipt->getStore(), $receipt->getPurchaseDate()), 'date' => $receipt->getPurchaseDate()];
        $receipt->setStore($store);
        $receipt->setPurchaseDate(\DateTime::createFromInterface($purchaseDate));
        $receipt->setTotalAmount($totalToPay);

        $this->writePayments($user, $receipt, $payments, $totals, $totalToPay, $store, $keptSplits, $written);

        $receipt->markConfirmed();
        // Une confirmation a la main efface la marque "confirme sans relecture" (la confirmation automatique la
        // repose).
        $receipt->setAutoConfirmedAt(null);
        $this->auditLogger->record($user, 'courses.receipt.confirm', 'course_receipt', $receipt->getPublicId(), [
            'lines' => count($lines),
            'total' => $receipt->getTotalAmount(),
            'store' => $store->getPublicId(),
            'payments' => count($payments),
        ]);
        $this->writeChargeLinks($user);

        return $receipt;
    }

    /** Note un refus et laisse la suite de la saisie se verifier; un champ deja refuse garde son premier message. */
    private function refuse(string $message, string $field): void
    {
        if (!in_array($field, array_map(CourseReceiptRefused::fieldOf(...), $this->refusals), true)) {
            $this->refusals[] = new CourseReceiptRefused($message, $field);
        }
    }

    /**
     * Lance une verification qui leve son refus, et le note; null si elle a refuse.
     *
     * @template T
     *
     * @param callable(): T $check
     *
     * @return T|null
     */
    private function attempt(callable $check): mixed
    {
        try {
            return $check();
        } catch (\InvalidArgumentException|\DomainException $refusal) {
            $this->refusals[] = $refusal;

            return null;
        }
    }

    /**
     * Un montant ou une remise des lignes (« lines ») ou des paiements (« payments ») est refuse: leur somme ne dit
     * rien.
     */
    private function refusesAmount(string $group): bool
    {
        return preg_grep('/^' . $group . '\[\d+\]\[(lineTotal|discount|amount)\]$/', array_map(CourseReceiptRefused::fieldOf(...), $this->refusals)) !== [];
    }

    /** Le refus a lever: seul, il garde sa nature; a plusieurs, ils partent ensemble. */
    private function refused(): \InvalidArgumentException|\DomainException
    {
        if ($this->refusals === []) {
            return new \DomainException('La saisie n\'a pas pu être enregistrée.');
        }

        return count($this->refusals) === 1 ? $this->refusals[0] : CourseReceiptRefused::several($this->refusals);
    }

    /**
     * Categorie de la Banque des montants de ce ticket sans categorie active; null si tout est categorise ou si celle
     * par defaut s'applique.
     *
     * Elle ne s'applique pas a une famille rattachee a une categorie archivee.
     *
     * @param list<array{category: BankCategory, cents: int}>                                                              $totals
     * @param list<array{kind:string, amount:float, account:?\App\Entity\BankAccount, operation:?BankTransaction, isNew:bool}> $payments
     */
    private function unfiledCategory(User $user, CourseReceipt $receipt, array $totals, array $payments, ?string $publicId): ?BankCategory
    {
        $unfiled = $this->distribution->unfiled($user, $receipt, $totals, array_map(fn (array $payment): array => $payment + [
            'operationAmount' => $payment['operation'] === null || $this->changesAmount($user, $receipt, $payment['operation'], $payment['amount']) ? $payment['amount'] : $payment['operation']->getAbsoluteAmount(),
        ], $payments));
        if ($unfiled['amount'] < 0.005) {
            return null;
        }
        $chosen = $this->bankFallback->choice($user, $publicId);
        if ($chosen === null && ($unfiled['archived'] !== [] || $this->bankFallback->get($user) === null)) {
            throw $this->distribution->ask($user, $unfiled['amount'], $unfiled['archived'], $unfiled['rest']);
        }

        return $chosen;
    }

    /**
     * Verifie, avant toute ecriture, que les operations partagees dont le ticket est detache restent reparties.
     *
     * @param list<array{operation: ?BankTransaction}> $payments operations conservees
     * @param array<string, true>                       $keptSplits
     */
    private function assertLeavable(User $user, CourseReceipt $receipt, array $payments, array $keptSplits): void
    {
        $used = array_filter(array_column($payments, 'operation'));
        foreach ($receipt->getPayments() as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction !== null && !$transaction->isArchived() && !in_array($transaction, $used, true) && !isset($keptSplits[$transaction->getPublicId()])) {
                $this->distribution->assertLeavable($user, $transaction, $receipt);
            }
        }
    }

    /**
     * Le code-barres d'une ligne rejoint l'article choisi, sauf si un autre article en service le porte deja: la
     * relecture pose alors la question, et seul « le déplacer » le deplace.
     *
     * Sans reponse, il n'est pas ecrit: jamais deux articles avec le meme code.
     */
    private function placeBarcode(User $user, CourseProduct $product, string $code, ?string $choice): void
    {
        $own = $product->getBarcode();
        if ($own !== null && CourseBarcodeLookup::same($own, $code)) {
            return;
        }
        $holder = $this->barcodeLookup->holder($user, $product, $code);
        foreach ($this->createdProducts as $created) {
            // Un article cree par ce meme ticket n'est pas encore dans la base.
            $holder ??= $created !== $product && CourseBarcodeLookup::same((string) $created->getBarcode(), $code) ? $created : null;
        }
        if ($holder === null) {
            if ($own === null) {
                $product->setBarcode($code);
            }

            return;
        }
        if ($choice !== self::BARCODE_MOVE) {
            return;
        }
        $holder->setBarcode(null)->setBarcodeSource(null);
        // Valeur saisie manuellement: exclue des traitements automatiques.
        $product->setBarcode($code)->setBarcodeSource(CourseProduct::BARCODE_SOURCE_USER);
        $this->auditLogger->record($user, 'courses.product.barcode_move', 'course_product', $product->getPublicId(), ['from' => $holder->getPublicId()]);
        $this->notices[] = sprintf('Le code-barres %s est maintenant sur l\'article « %s » ; « %s » ne l\'a plus.', $code, $this->articles->label($product), $this->articles->label($holder));
    }

    /**
     * Un contenu lu dans le libelle du ticket n'est jamais ecrit sur l'article: il est propose a cote de ses champs,
     * comme une proposition de Claude (« Reprendre » le recopie).
     *
     * Une proposition deja en attente est gardee.
     */
    private function proposeLabelContent(CourseProduct $product, string $rawLabel): void
    {
        if ($product->getPackageQuantity() !== null || $product->getProposedContent() !== null || $product->getProposedCount() !== null) {
            return;
        }
        $content = CourseContentParser::parse($rawLabel);
        if ($content === null) {
            return;
        }
        if ($content['unit'] !== CourseProduct::UNIT_PIECE) {
            $product->proposeContent($content['quantity'], $content['unit'], CourseProduct::PROPOSED_BY_TICKET);
            // « 6X1,15L »: 6,9 l en 6 unites.
            $count = $product->getUnitCount() === null ? CourseContentParser::units($rawLabel) : null;
            if ($count !== null) {
                $product->proposeCount($count, CourseProduct::PROPOSED_BY_TICKET);
            }
        } elseif ($product->getUnitCount() === null) {
            $product->proposeCount($content['quantity'], CourseProduct::PROPOSED_BY_TICKET);
        }
    }

    /**
     * Archive un ticket et libere ses operations: une operation creee par le ticket est archivee dans la
     * Banque (sauf si elle est verifiee ou reconnue dans un releve: elle y reste telle quelle), une
     * operation rattachee retrouve sa categorie d'avant.
     *
     * @param array<array-key, mixed> $splitChoices par operation partagee avec d'autres tickets, SPLIT_KEEP ou SPLIT_REDO
     */
    public function archive(User $user, CourseReceipt $receipt, array $splitChoices = []): void
    {
        $this->notices = [];
        $keptSplits = $this->keptWhenLeaving($user, $receipt, $splitChoices);
        $this->assertLeavable($user, $receipt, [], $keptSplits);
        foreach ($receipt->getPayments() as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction !== null) {
                $this->releasePayment($user, $receipt, $payment, $transaction, true, isset($keptSplits[$transaction->getPublicId()]));
            }
        }
        $receipt->archive();
        $this->auditLogger->record($user, 'courses.receipt.archive', 'course_receipt', $receipt->getPublicId());
    }

    /**
     * Corrige, sur un ticket deja confirme, quel produit correspond a une ligne, sans rouvrir le ticket.
     *
     * Ne touche ni aux montants ni a la categorie: la Banque n'est pas concernee. Met a jour la memoire magasin +
     * libelle -> produit pour les prochains tickets du meme magasin.
     */
    public function reassignLineProduct(User $user, CourseReceiptLine $line, CourseProduct $product): void
    {
        $receipt = $line->getReceipt();
        $store = $receipt?->getStore();
        if ($receipt === null || $store === null || !$receipt->isConfirmed() || $receipt->isArchived() || !$line->isProduct()) {
            throw new \DomainException('Ce ticket ne peut pas être corrigé (magasin manquant, ticket non confirmé ou archivé, ou ligne sans article).');
        }

        $rawLabel = $this->encryption->decrypt($line->getEncryptedRawLabel());
        if ($product->isArchived() && $line->getProduct() !== $product) {
            throw new \DomainException($this->archivedRefusal($user, $product, $rawLabel) . ' Rien n\'a été changé.');
        }
        $line->setProduct($product);
        $this->productMatcher->learn($user, $rawLabel, $product, $store);

        $this->auditLogger->record($user, 'courses.receipt_line.reassign_product', 'course_receipt_line', $line->getPublicId(), [
            'receipt' => $receipt->getPublicId(),
            'product' => $product->getPublicId(),
        ]);
    }

    /**
     * Sur un ticket deja confirme, rattache une ligne a un nouvel article, decrit par le choix de l'article (memes
     * champs qu'a la relecture: newType, newTypeName, newBrand, newPrecision, newCount, newEach, newContentUnit).
     *
     * L'article porte le libelle de la ligne et sa categorie. Creation explicite: un article du meme nom n'est jamais
     * repris a sa place.
     *
     * @param array<string, mixed> $fields
     */
    public function reassignLineToNewArticle(User $user, CourseReceiptLine $line, array $fields): CourseProduct
    {
        $receipt = $line->getReceipt();
        if ($receipt === null || $receipt->getStore() === null || !$receipt->isConfirmed() || $receipt->isArchived() || !$line->isProduct()) {
            throw new \DomainException('Ce ticket ne peut pas être corrigé (magasin manquant, ticket non confirmé ou archivé, ou ligne sans article).');
        }
        $this->createdProducts = [];
        $product = $this->resolveProduct($user, ['product' => '', 'newProductName' => (string) $this->encryption->decrypt($line->getEncryptedRawLabel()), 'newCreate' => '1'] + $fields, $line->getCategory());
        if ($product === null) {
            throw new \DomainException('Cette ligne n\'a pas de libellé : le nouvel article n\'a pas pu être créé.');
        }
        $this->reassignLineProduct($user, $line, $product);

        return $product;
    }

    /**
     * Pose ou retire, sur un ticket deja confirme, le contenu propre a une ligne (poids, volume ou nombre de pieces de
     * cet achat), sans rouvrir le ticket.
     *
     * Ne touche ni a l'article, ni aux montants, ni a la Banque: seul le prix a l'unite de cet achat change (le releve
     * des prix suit a l'enregistrement). Sans contenu, ce que la reunion de deux articles avait garde sur la ligne est
     * retire aussi.
     */
    public function setLineContent(User $user, CourseReceiptLine $line, ?float $quantity, ?string $unit): void
    {
        $receipt = $line->getReceipt();
        if ($receipt === null || !$receipt->isConfirmed() || $receipt->isArchived() || !$line->isProduct()) {
            throw new \DomainException('Le contenu de cette ligne ne peut pas être corrigé (ticket non confirmé ou archivé, ou ligne sans article).');
        }
        if ($quantity !== null && (round($quantity, 3) <= 0 || !in_array($unit, CourseReceiptLine::CONTENT_UNITS, true))) {
            throw new \DomainException('Le contenu doit être un nombre plus grand que zéro, avec son unité (g, kg, ml, l ou pièces).');
        }
        $line->setContent($quantity, $unit);
        if ($quantity === null) {
            $line->forgetKept();
        }
        $this->auditLogger->record($user, 'courses.receipt_line.content', 'course_receipt_line', $line->getPublicId(), [
            'receipt' => $receipt->getPublicId(),
            'set' => $quantity !== null,
        ]);
    }

    /** Ce qui identifie une ligne lue: son libelle, sa nature, sa quantite, son prix et son montant. */
    private function readingKey(string $label, string $kind, float $quantity, ?float $unitPrice, float $lineTotal): string
    {
        // Sans prix lu, l'enregistrement le deduit du montant et de la quantite.
        $price = $kind === CourseReceiptLine::KIND_PRODUCT ? $unitPrice ?? ($quantity > 0 ? $lineTotal / $quantity : 0.0) : 0.0;

        return sprintf('%s|%s|%.3f|%.4f|%.2f', trim($label), $kind, $quantity, round($price, 4), $lineTotal);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, true>                 $archivedKept rangs des lignes qui gardent leur article archive (archivedKept())
     * @return list<array{rawLabel:string, kind:string, product:?CourseProduct, category:?CourseCategory, quantity:float, unit:string, unitPrice:?float, lineTotal:float, discount:float, paid:float, barcode:?string, contentQuantity:?float, contentUnit:?string, barcodeChoice:?string}>
     */
    private function normalizeRows(User $user, array $rows, array $archivedKept): array
    {
        $normalized = [];
        $position = -1;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            ++$position;
            $rawLabel = trim(RequestText::of($row['rawLabel'] ?? null));
            $lineTotal = round($this->typedNumber($row, 'lineTotal', 'le montant', $rawLabel !== '' ? $rawLabel : 'sans libellé', $position) ?? 0.0, 2);
            if ($rawLabel === '' && abs($lineTotal) < 0.005) {
                continue;
            }
            $named = $rawLabel !== '' ? $rawLabel : 'sans libellé';
            if ($rawLabel === '') {
                $this->refuse('Chaque ligne doit avoir un libellé.', "lines[$position][rawLabel]");
            }
            $kind = RequestText::of($row['kind'] ?? null, CourseReceiptLine::KIND_PRODUCT);
            $kind = in_array($kind, CourseReceiptLine::KINDS, true) ? $kind : CourseReceiptLine::KIND_PRODUCT;

            $categoryPublicId = trim(RequestText::of($row['category'] ?? null));
            $category = $categoryPublicId !== '' ? $this->categoryRepository->findOneForUserByPublicId($user, $categoryPublicId) : null;

            if ($kind === CourseReceiptLine::KIND_ADJUSTMENT) {
                if (abs($lineTotal) < 0.005) {
                    $this->refuse(sprintf('La ligne d\'ajustement « %s » doit avoir un montant (négatif pour une remise).', $named), "lines[$position][lineTotal]");
                }
                $normalized[] = $this->row($rawLabel, $kind, null, $category, 1.0, CourseProduct::UNIT_PIECE, null, $lineTotal, 0.0, null);
                continue;
            }

            if ($category === null) {
                $this->refuse(sprintf('La ligne « %s » doit avoir une famille.', $named), "lines[$position][category]");
            }
            $quantityRaw = $this->typedNumber($row, 'quantity', 'la quantité', $named, $position) ?? 1.0;
            // La quantite est gardee avec trois decimales: une valeur qui s'y arrondit a zero vaut zero.
            if (round($quantityRaw, 3) <= 0) {
                $this->refuse(sprintf('La ligne « %s » doit avoir une quantité positive.', $named), "lines[$position][quantity]");
            }
            $quantity = $quantityRaw;

            if ($kind === CourseReceiptLine::KIND_DEPOSIT) {
                if (abs($lineTotal) < 0.005) {
                    $this->refuse(sprintf('La ligne de consigne « %s » doit avoir un montant (négatif pour une consigne rendue).', $named), "lines[$position][lineTotal]");
                }
                $normalized[] = $this->row($rawLabel, $kind, null, $category, $quantity, CourseProduct::UNIT_PIECE, round($lineTotal / $quantity, 4), $lineTotal, 0.0, null);
                continue;
            }

            if ($lineTotal <= 0) {
                $this->refuse(sprintf('La ligne « %s » doit avoir un montant strictement positif. Pour une remise, utilisez le champ Remise de la ligne ou une ligne d\'ajustement.', $named), "lines[$position][lineTotal]");
            }
            $discount = round($this->typedNumber($row, 'discount', 'la remise', $named, $position) ?? 0.0, 2);
            if ($discount < 0 || ($lineTotal > 0 && $discount > $lineTotal + 0.005)) {
                $this->refuse(sprintf('La remise de la ligne « %s » doit être comprise entre 0 et le montant de la ligne.', $named), "lines[$position][discount]");
            }
            // Sans article choisi ni nom donne, le nouvel article porte le libelle de la ligne (ce que dit l'ecran).
            $product = null;
            try {
                $product = $this->resolveProduct($user, ['newProductName' => trim(RequestText::of($row['newProductName'] ?? null)) ?: $rawLabel, 'field' => "lines[$position][product]"] + $row, $category);
                if ($product !== null && $product->isArchived() && !isset($archivedKept[$position])) {
                    $this->refuse($this->archivedRefusal($user, $product, $named), "lines[$position][product]");
                }
                if ($product === null && $rawLabel !== '') {
                    $this->refuse(sprintf('La ligne « %s » doit avoir un article (existant ou nouveau).', $named), "lines[$position][product]");
                }
            } catch (\InvalidArgumentException|\DomainException $refusal) {
                $this->refuse($refusal->getMessage(), "lines[$position][product]");
            }
            $unit = RequestText::of($row['unit'] ?? null, CourseProduct::UNIT_PIECE);
            $unitPrice = $this->typedNumber($row, 'unitPrice', 'le prix normal à l\'unité', $named, $position);
            $barcode = preg_replace('/\D/', '', RequestText::of($row['barcode'] ?? null)) ?? '';
            // Contenu propre a cet achat, facultatif: un poids, un volume ou un nombre de pieces.
            $contentRaw = trim(RequestText::of($row['contentQuantity'] ?? null));
            $contentQuantity = $this->typedNumber($row, 'contentQuantity', 'le contenu', $named, $position);
            $contentUnit = RequestText::of($row['contentUnit'] ?? null);
            if ($contentRaw !== '' && ($contentQuantity === null || round($contentQuantity, 3) <= 0 || !in_array($contentUnit, CourseReceiptLine::CONTENT_UNITS, true))) {
                $this->refuse(sprintf('Le contenu de la ligne « %s » doit être un nombre plus grand que zéro avec son unité (g, kg, ml, l ou pièces), ou rester vide.', $named), "lines[$position][contentQuantity]");
            }

            $normalized[] = $this->row(
                $rawLabel,
                $kind,
                $product,
                $category,
                $quantity,
                in_array($unit, CourseProduct::UNITS, true) ? $unit : CourseProduct::UNIT_PIECE,
                // Sans prix unitaire saisi, il se deduit du montant avant remise et de la quantite.
                $unitPrice ?? round($lineTotal / $quantity, 4),
                $lineTotal,
                $discount,
                strlen($barcode) >= 8 && strlen($barcode) <= 14 ? $barcode : null,
                $contentQuantity,
                $contentQuantity !== null ? $contentUnit : null,
                in_array($row['barcodeChoice'] ?? null, [self::BARCODE_MOVE, self::BARCODE_KEEP], true) ? $row['barcodeChoice'] : null,
            );
        }

        return $normalized;
    }

    /**
     * Un nombre saisi sur une ligne: null si le champ est vide.
     *
     * Un texte qui n'est pas un nombre est refuse au lieu de devenir 0 ou 1 en silence.
     *
     * @param array<string, mixed> $row
     */
    private function typedNumber(array $row, string $field, string $what, string $rawLabel, int $position): ?float
    {
        $typed = is_scalar($row[$field] ?? null) ? trim((string) $row[$field]) : '';
        if ($typed === '') {
            return null;
        }

        $number = CourseNumbers::tryParse($typed);
        if ($number === null) {
            $this->refuse(sprintf('La ligne « %s », %s : %s', $rawLabel, $what, FrenchNumber::refusal($typed)), "lines[$position][$field]");
        }

        return $number;
    }

    /**
     * @return array{rawLabel:string, kind:string, product:?CourseProduct, category:?CourseCategory, quantity:float, unit:string, unitPrice:?float, lineTotal:float, discount:float, paid:float, barcode:?string, contentQuantity:?float, contentUnit:?string, barcodeChoice:?string}
     */
    private function row(string $rawLabel, string $kind, ?CourseProduct $product, ?CourseCategory $category, float $quantity, string $unit, ?float $unitPrice, float $lineTotal, float $discount, ?string $barcode, ?float $contentQuantity = null, ?string $contentUnit = null, ?string $barcodeChoice = null): array
    {
        return [
            'rawLabel' => $rawLabel,
            'kind' => $kind,
            'product' => $product,
            'category' => $category,
            'quantity' => $quantity,
            'unit' => $unit,
            'unitPrice' => $unitPrice,
            'lineTotal' => $lineTotal,
            'discount' => $discount,
            'paid' => round($lineTotal - $discount, 2),
            'barcode' => $barcode,
            'contentQuantity' => $contentQuantity,
            'contentUnit' => $contentUnit,
            'barcodeChoice' => $barcodeChoice,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param float                            $paid somme payee des lignes
     *
     * @return list<array{kind:string, amount:float, account:?\App\Entity\BankAccount, operation:?BankTransaction, isNew:bool, charge?:?BankAnticipatedCharge}>
     */
    private function normalizePayments(User $user, CourseReceipt $receipt, array $rows, ?float $totalToPay, ?\DateTimeInterface $purchaseDate, float $paid): array
    {
        $current = [];
        foreach ($receipt->getPayments() as $payment) {
            if ($payment->getBankTransaction() !== null) {
                $current[$payment->getBankTransaction()->getPublicId()] = $payment;
            }
        }

        $normalized = [];
        $used = [];
        $charges = [];
        $sum = 0.0;
        $position = -1;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            ++$position;
            $accountValue = trim(RequestText::of($row['account'] ?? null));
            try {
                $amount = round(FrenchNumber::typed($row['amount'] ?? null) ?? 0.0, 2);
            } catch (\InvalidArgumentException $refusal) {
                $this->refuse('Montant d\'un paiement : ' . $refusal->getMessage(), "payments[$position][amount]");
                continue;
            }
            if (abs($amount) < 0.005 && $accountValue === '') {
                continue;
            }
            if ($amount <= 0) {
                $this->refuse('Chaque partie du paiement doit avoir un montant strictement positif.', "payments[$position][amount]");
            }
            $kind = RequestText::of($row['kind'] ?? null, CourseParsedPayment::KIND_CARD);
            $kind = in_array($kind, CourseReceiptPayment::KINDS, true) ? $kind : CourseParsedPayment::KIND_OTHER;
            $label = CourseReceiptPayment::KIND_LABELS[$kind];
            $sum += $amount;

            if ($accountValue === '') {
                $this->refuse(sprintf('Paiement « %s » de %s : choisissez le compte qui a payé, ou « Hors Banque ».', $label, $this->euros($amount)), "payments[$position][account]");
                continue;
            }
            if ($accountValue === self::ACCOUNT_OUTSIDE) {
                $normalized[] = ['kind' => $kind, 'amount' => $amount, 'account' => null, 'operation' => null, 'isNew' => false];
                continue;
            }

            $account = $this->accountRepository->findOneForUserByPublicId($user, $accountValue);
            if ($account === null || $account->isLoan() || $account->isArchived()) {
                $this->refuse(sprintf('Paiement « %s » : le compte choisi n\'est pas un compte actif.', $label), "payments[$position][account]");
                continue;
            }

            $operationValue = trim(RequestText::of($row['operation'] ?? null));
            if ($operationValue === '') {
                $this->refuse(sprintf('Paiement « %s » de %s : choisissez l\'opération de la Banque à rattacher, ou « Créer une nouvelle opération ».', $label, $this->euros($amount)), "payments[$position][operation]");
                continue;
            }
            if ($operationValue === self::OPERATION_NEW) {
                $charge = $this->chosenCharge($user, RequestText::of($row['charge'] ?? null), $account, $purchaseDate, "payments[$position][charge]");
                if ($charge !== null && in_array($charge, $charges, true)) {
                    $this->refuse('Cette charge anticipée est déjà cochée pour une autre partie du paiement : une seule dépense par période.', "payments[$position][charge]");
                }
                $charges[] = $charge;
                $normalized[] = ['kind' => $kind, 'amount' => $amount, 'account' => $account, 'operation' => null, 'isNew' => true, 'charge' => $charge];
                continue;
            }

            $operation = $this->transactionRepository->findOneForUserByPublicId($user, $operationValue);
            if ($operation === null || isset($used[$operation->getPublicId()])) {
                $this->refuse(sprintf('Paiement « %s » : l\'opération choisie est introuvable ou déjà prise par une autre partie du paiement.', $label), "payments[$position][operation]");
                continue;
            }
            $used[$operation->getPublicId()] = true;
            $isCurrent = isset($current[$operation->getPublicId()]);
            $createdByReceipt = $isCurrent && !$current[$operation->getPublicId()]->isAttachedExisting();
            // Creee par ce ticket mais portee aussi par d'autres: son montant ne depend pas de ce seul ticket.
            $editable = $createdByReceipt && !$this->bankMatcher->isFrozen($operation) && !$operation->isArchived() && !$operation->isTransfer() && $this->paymentRepository->findForTransaction($user, $operation, $receipt) === [];
            if (!$editable) {
                // Operation deja dans la Banque (rattachee, verifiee, ou reconnue dans un releve): elle
                // garde son compte et son montant, le paiement doit donc s'y accorder.
                if (!$this->bankMatcher->canCarry($operation)) {
                    $this->refuse(sprintf('Paiement « %s » : l\'opération choisie ne peut pas porter ce ticket (archivée, virement, recette ou réservation d\'une charge anticipée).', $label), "payments[$position][operation]");
                    continue;
                }
                // L'operation apporte son compte: celui choisi dans le formulaire s'efface devant lui.
                $account = $operation->getAccount() ?? $account;
                // Une operation peut porter plusieurs tickets (deux commandes reglees en une fois): le
                // paiement doit tenir dans ce qu'il lui reste a porter.
                $remaining = $this->bankMatcher->remaining($user, $operation, $receipt);
                if ($remaining < 0.005) {
                    $this->refuse(sprintf('Paiement « %s » : l\'opération choisie (%s) est déjà portée en entier par un autre ticket. Si c\'est le même achat, ce ticket est un doublon : archivez-le.', $label, $this->euros($operation->getAbsoluteAmount())), "payments[$position][operation]");
                    continue;
                }
                // Le paiement prend tout ce qui reste a porter, ou une part seulement quand l'operation
                // regle aussi d'autres tickets a relire de la meme enseigne (a un jour d'ecart au plus).
                $partial = $amount < $remaining - 0.005;
                $sharedWithOthers = false;
                // Un paiement deja enregistre qui garde son operation et son montant n'est pas remis en cause, meme
                // quand les autres tickets de l'operation ont ete archives.
                $carried = $isCurrent ? $current[$operation->getPublicId()]->getAmount() : null;
                $unchanged = $carried !== null && abs($carried - $amount) < 0.005;
                if ($purchaseDate === null) {
                    // Sans date, l'operation commune a plusieurs tickets ne peut pas etre reconnue.
                    $sharedWithOthers = true;
                } elseif ($partial && !$unchanged) {
                    foreach ($this->bankMatcher->sharedCandidates($user, $amount, $purchaseDate, $receipt, $this->bankMatcher->sharingPartners($user, $receipt, $purchaseDate)) as $option) {
                        $sharedWithOthers = $sharedWithOthers || $option['transaction'] === $operation;
                    }
                }
                if ($carried !== null && !$unchanged && ($amount > $remaining + 0.005 || ($partial && !$sharedWithOthers))) {
                    $this->refuse(sprintf(
                        'Paiement « %1$s » : ce ticket porte %2$s d\'une opération de la Banque de %3$s, qui garde son montant ; cette part ne peut pas passer à %4$s. Trois possibilités : remettre %2$s et, si besoin, ajouter un second paiement pour la différence ; choisir une autre opération ; ou choisir « Créer une nouvelle opération » (l\'opération de %3$s reste alors dans la Banque, détachée de ce ticket).',
                        $label,
                        $this->euros($carried),
                        $this->euros($operation->getAbsoluteAmount()),
                        $this->euros($amount),
                    ), "payments[$position][operation]");
                    continue;
                }
                if ($amount > $remaining + 0.005 || ($partial && !$unchanged && !$sharedWithOthers)) {
                    $this->refuse(sprintf(
                        'Paiement « %s » : l\'opération choisie est de %s%s, le paiement de %s. Les deux montants doivent être égaux, sauf si l\'opération règle en une fois ce ticket et d\'autres tickets à relire de la même enseigne ; sinon, créez une nouvelle opération.',
                        $label,
                        $this->euros($operation->getAbsoluteAmount()),
                        $remaining < $operation->getAbsoluteAmount() - 0.005 ? sprintf(', dont %s restent à porter', $this->euros($remaining)) : '',
                        $this->euros($amount),
                    ), "payments[$position][operation]");
                    continue;
                }
            } elseif ($purchaseDate !== null) {
                $this->assertChargeFollows($user, $receipt, $operation, $account, $purchaseDate, "payments[$position][account]");
            }
            $normalized[] = ['kind' => $kind, 'amount' => $amount, 'account' => $account, 'operation' => $operation, 'isNew' => false];
        }

        // Des paiements egaux a la somme des lignes sont justes: c'est le total, deja refuse, qui est a corriger.
        $onlyTotalIsWrong = abs($sum - $paid) < 0.005 && in_array('totalToPay', array_map(CourseReceiptRefused::fieldOf(...), $this->refusals), true);
        if ($totalToPay !== null && !$onlyTotalIsWrong && !$this->refusesAmount('payments') && abs($sum - $totalToPay) >= 0.005) {
            $this->refuse(sprintf(
                'La somme des paiements (%s) doit être égale au total à payer (%s).',
                $this->euros($sum),
                $this->euros($totalToPay),
            ), 'payments[0][amount]');
        }

        return $normalized;
    }

    /** Charge anticipee cochee pour une depense a creer; null sans case cochee, ou quand elle est refusee. */
    private function chosenCharge(User $user, string $publicId, BankAccount $account, ?\DateTimeInterface $date, string $field): ?BankAnticipatedCharge
    {
        if (trim($publicId) === '' || $date === null) {
            return null;
        }
        $charge = $this->chargeRepository->findOneForUserByPublicId($user, trim($publicId));
        if ($charge === null) {
            $this->refuse('La charge anticipée cochée n\'existe plus : décochez-la.', $field);

            return null;
        }
        try {
            $this->chargeManager->validate($user, $charge, $date, $account, true);
        } catch (\InvalidArgumentException $exception) {
            $this->refuse($exception->getMessage(), $field);

            return null;
        }

        return $charge;
    }

    /**
     * Une operation creee par le ticket et rattachee a une charge anticipee change de compte ou de date avec lui: refuse
     * quand la charge ne peut plus la porter.
     */
    private function assertChargeFollows(User $user, CourseReceipt $receipt, BankTransaction $operation, BankAccount $account, \DateTimeInterface $purchaseDate, string $field): void
    {
        $charge = $operation->getAnticipatedCharge();
        $date = $this->bankBridge->dateAfter($operation, $purchaseDate, $receipt->getPurchaseDate());
        if ($charge === null || ($operation->getAccount() === $account && $operation->getDate()->format('Y-m-d') === $date->format('Y-m-d'))) {
            return;
        }
        try {
            $this->chargeManager->validate($user, $charge, $date, $account, true, $operation);
        } catch (\InvalidArgumentException $exception) {
            $this->refuse($exception->getMessage() . ' L\'opération de ce ticket est rattachée à cette charge anticipée : détachez-la d\'abord sur sa page dans la Banque, ou gardez sa date et son compte.', $field);
        }
    }

    /**
     * Rattache les depenses creees a la charge cochee, et remet dans la bonne periode celles qui ont change de date ou de
     * compte. En dernier: le rattachement enregistre tout et met les reservations a jour.
     */
    private function writeChargeLinks(User $user): void
    {
        $links = $this->chargeLinks;
        $this->chargeLinks = [];
        foreach ($links as ['transaction' => $transaction, 'charge' => $charge, 'new' => $new]) {
            $this->chargeManager->link($user, $transaction, $charge);
            if ($new) {
                $this->notices[] = sprintf('La dépense de %s créée dans la Banque est rattachée à la charge anticipée « %s » : elle y remplace la réservation de sa période de paie.', $this->euros($transaction->getAbsoluteAmount()), $this->encryption->decrypt($charge->getEncryptedLabel()));
            }
        }
    }

    /**
     * Les operations dont la repartition a ete retouchee dans la Banque et que cette confirmation reecrirait: celles
     * que le ticket garde ou rejoint, et celles qu'il quitte.
     *
     * Chacune n'est refaite que sur demande explicite. A lire avant d'avoir rien ecrit.
     *
     * @param list<array{kind:string, amount:float, account:?\App\Entity\BankAccount, operation:?BankTransaction, isNew:bool}> $payments
     * @param array<array-key, mixed>|null $choices null: traitement sans interaction, aucune reponse possible
     * @param list<array{category: BankCategory, cents: int}> $totals ce que ce ticket apporte, par categorie
     *
     * @return array<string, true> par identifiant public d'operation
     */
    private function keptSplits(User $user, CourseReceipt $receipt, array $payments, ?array $choices, array $totals): array
    {
        $kept = [];
        $used = [];
        foreach ($payments as $payment) {
            $operation = $payment['operation'];
            if ($operation === null) {
                continue;
            }
            $used[$operation->getPublicId()] = true;
            $split = $this->distribution->retouchedSplit($user, $operation, $receipt);
            if ($split === null) {
                if ($choices === null && $this->distribution->rewritesVerifiedSplit($user, $operation, $receipt, $totals, $payment['amount'])) {
                    throw new \DomainException(sprintf('L\'opération du %s (%s) est vérifiée, et ce ticket en changerait la répartition par catégorie : à vous de confirmer ce ticket.', $operation->getDate()->format('d/m/Y'), $this->euros($operation->getAbsoluteAmount())));
                }
                continue;
            }
            if ($choices === null) {
                throw new \DomainException(sprintf('La répartition par catégorie de l\'opération du %s (%s) a été faite ou modifiée dans la Banque : à vous de dire si elle est gardée ou refaite.', $operation->getDate()->format('d/m/Y'), $this->euros($operation->getAbsoluteAmount())));
            }
            if (($choices[$split['id']] ?? null) === self::SPLIT_REDO) {
                continue;
            }
            // Une ventilation tombe juste avec le montant de son operation: s'il change, elle ne peut pas rester telle
            // quelle. Une operation que le ticket ne peut pas changer a ete verifiee avec le paiement: elle garde son
            // montant.
            if (count($split['parts']) > 1 && $this->changesAmount($user, $receipt, $operation, $payment['amount'])) {
                throw new \InvalidArgumentException(sprintf(
                    'La répartition par catégorie de l\'opération du %s a été modifiée dans la Banque, et son montant passerait de %s à %s : elle ne peut pas être gardée telle quelle. Choisissez « La refaire d\'après le ticket corrigé », ou gardez le montant de ce paiement.',
                    $operation->getDate()->format('d/m/Y'),
                    $this->euros($operation->getAbsoluteAmount()),
                    $this->euros($payment['amount']),
                ));
            }
            $kept[$split['id']] = true;
        }

        return $kept + array_diff_key($this->keptWhenLeaving($user, $receipt, $choices ?? []), $used);
    }

    /**
     * Les operations dont la repartition retouchee est gardee quand ce ticket les quitte: sans cela, elle serait
     * refaite d'apres les autres tickets qui les portent, ou remise comme avant le ticket.
     *
     * @param array<array-key, mixed> $choices
     *
     * @return array<string, true> par identifiant public d'operation
     */
    private function keptWhenLeaving(User $user, CourseReceipt $receipt, array $choices): array
    {
        $kept = [];
        foreach ($this->distribution->retouchedSplits($user, $receipt) as $split) {
            if ($split['leaving'] && ($choices[$split['id']] ?? null) !== self::SPLIT_REDO) {
                $kept[$split['id']] = true;
            }
        }

        return $kept;
    }

    /** L'operation, creee par ce ticket et portee par lui seul, suit le montant corrige (voir writePayments()). */
    private function changesAmount(User $user, CourseReceipt $receipt, BankTransaction $operation, float $amount): bool
    {
        if (abs($operation->getAbsoluteAmount() - $amount) < 0.005 || $this->bankMatcher->isFrozen($operation)) {
            return false;
        }
        $created = false;
        foreach ($receipt->getPayments() as $payment) {
            $created = $created || ($payment->getBankTransaction() === $operation && !$payment->isAttachedExisting());
        }

        return $created && $this->paymentRepository->findForTransaction($user, $operation, $receipt) === [];
    }

    /**
     * Ecrit les paiements du ticket et leurs operations, et libere les operations des anciens paiements
     * qui ne sont plus utilisees.
     *
     * @param list<array{kind:string, amount:float, account:?\App\Entity\BankAccount, operation:?BankTransaction, isNew:bool, charge?:?BankAnticipatedCharge}> $payments
     * @param list<array{category: BankCategory, cents: int}>                                                              $totals
     * @param array<string, true>                                                                                              $keptSplits operations dont la repartition retouchee dans la Banque est gardee
     * @param array{label: string, date: ?\DateTimeInterface}                                                                  $written    libelle et date que le ticket avait ecrits sur ses operations
     */
    private function writePayments(User $user, CourseReceipt $receipt, array $payments, array $totals, float $totalToPay, CourseStore $store, array $keptSplits, array $written): void
    {
        $previous = [];
        foreach ($receipt->getPayments()->toArray() as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction !== null) {
                $previous[$transaction->getPublicId()] = ['attached' => $payment->isAttachedExisting(), 'state' => $payment->getPreviousState(), 'amount' => $payment->getAmount(), 'account' => $payment->getAccount()];
            }
        }
        $kept = [];
        foreach ($payments as $data) {
            if ($data['operation'] !== null) {
                $kept[$data['operation']->getPublicId()] = true;
            }
        }
        foreach ($receipt->getPayments()->toArray() as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction !== null && !isset($kept[$transaction->getPublicId()])) {
                $this->releasePayment($user, $receipt, $payment, $transaction, false, isset($keptSplits[$transaction->getPublicId()]));
            }
            $receipt->removePayment($payment);
            $this->entityManager->remove($payment);
        }

        $date = $receipt->getPurchaseDate() ?? new \DateTime('today');
        foreach ($payments as $position => $data) {
            $payment = (new CourseReceiptPayment())
                ->setUser($user)
                ->setKind($data['kind'])
                ->setAmount($data['amount'])
                ->setAccount($data['account'])
                ->setPosition($position);
            $receipt->addPayment($payment);
            $this->entityManager->persist($payment);
            if ($data['account'] === null) {
                continue;
            }

            $transaction = $data['operation'];
            if ($transaction === null) {
                $transaction = $this->bankBridge->createExpense($user, $receipt, $data['account'], $data['amount'], $date, $store);
                if (($data['charge'] ?? null) !== null) {
                    $this->chargeLinks[] = ['transaction' => $transaction, 'charge' => $data['charge'], 'new' => true];
                }
            } elseif (isset($previous[$transaction->getPublicId()])) {
                // Operation que le ticket portait deja: elle garde son origine (creee ou rattachee).
                $payment->setAttachedExisting($previous[$transaction->getPublicId()]['attached']);
                $payment->setPreviousState($previous[$transaction->getPublicId()]['state']);
                if (!$payment->isAttachedExisting() && !$this->bankMatcher->isFrozen($transaction) && $this->paymentRepository->findForTransaction($user, $transaction, $receipt) === []) {
                    $before = $previous[$transaction->getPublicId()];
                    [$account, $day] = [$transaction->getAccount(), $transaction->getDate()->format('Y-m-d')];
                    $this->noteTyped($transaction, $this->bankBridge->updateCreated($transaction, $data['account'], $data['amount'], $date, $store, $written + ['amount' => $before['amount'], 'account' => $before['account']]));
                    $charge = $transaction->getAnticipatedCharge();
                    if ($charge !== null && ($transaction->getAccount() !== $account || $transaction->getDate()->format('Y-m-d') !== $day)) {
                        $this->chargeLinks[] = ['transaction' => $transaction, 'charge' => $charge, 'new' => false];
                    }
                }
            } else {
                // Operation deja portee par un autre ticket: l'etat a lui rendre est celui d'avant le premier.
                $others = $this->paymentRepository->findForTransaction($user, $transaction, $receipt);
                $payment->setAttachedExisting(true);
                $payment->setPreviousState($others !== [] ? $others[0]->getPreviousState() : $this->bankBridge->snapshot($transaction));
                $this->auditLogger->record($user, 'courses.receipt.attach', 'course_receipt', $receipt->getPublicId(), ['transaction' => $transaction->getPublicId(), 'shared' => $others !== []]);
            }
            $payment->setBankTransaction($transaction);
        }

        $done = [];
        foreach ($receipt->getPayments() as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction !== null && !isset($done[spl_object_id($transaction)])) {
                $done[spl_object_id($transaction)] = true;
                if (isset($keptSplits[$transaction->getPublicId()])) {
                    $this->bankBridge->markKept($transaction);
                    $this->notices[] = sprintf('La répartition par catégorie de l\'opération du %s (%s), faite ou modifiée dans la Banque, y est gardée telle quelle. Si elle n\'est pas celle du ticket, la page du ticket montre la différence.', $transaction->getDate()->format('d/m/Y'), $this->euros($transaction->getAbsoluteAmount()));
                    continue;
                }
                $this->distribution->applyCategoriesOf($user, $transaction, $receipt, true);
            }
        }
    }

    /**
     * Dit ce que deviennent les valeurs saisies dans la Banque sur une operation creee par le ticket.
     *
     * @param array{label?: string, date?: \DateTimeInterface, amount?: float, account?: ?\App\Entity\BankAccount} $typed voir CourseBankBridge::updateCreated()
     */
    private function noteTyped(BankTransaction $transaction, array $typed): void
    {
        $kept = array_values(array_filter([
            isset($typed['label']) ? sprintf('son libellé « %s »', $typed['label']) : null,
            isset($typed['date']) ? sprintf('sa date (%s)', $typed['date']->format('d/m/Y')) : null,
        ]));
        $name = sprintf('L\'opération de ce ticket (%s) a été modifiée dans la Banque', $this->euros($transaction->getAbsoluteAmount()));
        if ($kept !== []) {
            $this->notices[] = sprintf('%s : %s y %s.', $name, implode(' et ', $kept), count($kept) > 1 ? 'sont gardés tels quels' : (isset($typed['label']) ? 'est gardé tel quel' : 'est gardée telle quelle'));
        }
        if (isset($typed['amount'])) {
            $this->notices[] = sprintf('%s : son montant, qui y était de %s, est remis à celui du paiement du ticket.', $name, $this->euros($typed['amount']));
        }
        if (array_key_exists('account', $typed)) {
            $this->notices[] = sprintf('%s : son compte, qui y était « %s », est remis à celui choisi sur le ticket, « %s ».', $name, $this->encryption->decrypt((string) $typed['account']?->getEncryptedName()), $this->encryption->decrypt((string) $transaction->getAccount()?->getEncryptedName()));
        }
    }

    /**
     * Retire a une operation le paiement d'un ticket.
     *
     * Si d'autres tickets la portent encore, elle reste dans la Banque (meme si ce ticket l'avait creee: elle passe
     * alors au premier des autres) et sa repartition est refaite avec eux, sauf si elle a ete retouchee dans la Banque
     * et qu'il la garde ($keepSplit); sinon elle retrouve son etat d'avant. Creee par le ticket, elle disparait, ou est
     * archivee quand elle porte un ajout fait dans la Banque.
     *
     * @param bool $archiveCreated le ticket est archive: l'operation qu'il a creee est archivee, pas supprimee
     */
    private function releasePayment(User $user, CourseReceipt $receipt, \App\Entity\CourseReceiptPayment $payment, BankTransaction $transaction, bool $archiveCreated, bool $keepSplit): void
    {
        $carriers = $this->paymentRepository->findForTransaction($user, $transaction, $receipt);
        $others = count($carriers);
        $added = $archiveCreated || $payment->isAttachedExisting() || $carriers !== [] ? [] : $this->bankBridge->additions($transaction);
        $outcome = match (true) {
            $payment->isAttachedExisting() && ($carriers !== [] || $keepSplit) => $this->bankBridge->detach($user, $payment, $keepSplit),
            $carriers === [] => $this->bankBridge->release($user, $payment, $archiveCreated),
            default => $this->bankBridge->handOver($user, $payment, $carriers[0]),
        };
        if ($others > 0) {
            if ($transaction->isArchived() || $transaction->isTransfer()) {
                // Une operation archivee ou devenue un virement interne ne se ventile pas: elle reste telle quelle.
                $this->noteRelease(CourseBankBridge::RELEASE_LEFT, $transaction);

                return;
            }
            if (!$keepSplit) {
                $this->distribution->applyCategoriesOf($user, $transaction, $receipt, false);
            }
            $this->notices[] = FrenchCount::format('L\'opération du %s (%s) est détachée de ce ticket ; elle reste portée par %d autre(s) ticket(s), et sa répartition%s.', $transaction->getDate()->format('d/m/Y'), $this->euros($transaction->getAbsoluteAmount()), $others, $keepSplit ? ', faite ou modifiée dans la Banque, y est gardée telle quelle' : ' a été refaite');

            return;
        }
        if ($keepSplit && $outcome === CourseBankBridge::RELEASE_DETACHED) {
            $this->notices[] = sprintf('L\'opération du %s (%s) est détachée du ticket ; sa répartition, faite ou modifiée dans la Banque, y est gardée telle quelle.', $transaction->getDate()->format('d/m/Y'), $this->euros($transaction->getAbsoluteAmount()));

            return;
        }
        $this->noteRelease($outcome, $transaction, $added);
    }

    /**
     * Depuis la page d'un ticket confirme: la repartition gardee dans la Banque (famille changee, commande, correction
     * sans reponse...) est refaite d'apres les tickets de l'operation.
     *
     * Uniquement sur demande explicite.
     */
    public function redoSplit(User $user, CourseReceipt $receipt, string $transactionPublicId): void
    {
        foreach ($receipt->isConfirmed() && !$receipt->isArchived() ? $receipt->getPayments() : [] as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction !== null && $transaction->getPublicId() === $transactionPublicId && !$transaction->isArchived()) {
                $this->distribution->applyCategoriesOf($user, $transaction, $receipt, true);
                $this->auditLogger->record($user, 'courses.receipt.redo_split', 'course_receipt', $receipt->getPublicId(), ['transaction' => $transactionPublicId]);

                return;
            }
        }
        throw new \DomainException('Cette opération n\'est plus celle de ce ticket : rien n\'a été changé dans la Banque.');
    }

    /** @param list<string> $added ce que l'operation a recu dans la Banque (voir CourseBankBridge::additions()) */
    private function noteRelease(?string $outcome, BankTransaction $transaction, array $added = []): void
    {
        $unrestored = $this->bankBridge->takeUnrestoredSplit();
        $what = sprintf('du %s (%s)', $transaction->getDate()->format('d/m/Y'), $this->euros($transaction->getAbsoluteAmount()));
        if ($outcome === CourseBankBridge::RELEASE_KEPT) {
            $this->notices[] = sprintf('L\'opération %s est restée dans la Banque : elle est vérifiée ou reconnue dans un relevé. Elle n\'est plus liée au ticket.', $what);
        } elseif ($outcome === CourseBankBridge::RELEASE_LEFT) {
            $this->notices[] = sprintf($transaction->isArchived()
                ? 'L\'opération %s n\'est plus liée au ticket. Elle était déjà archivée dans la Banque : elle n\'y a pas changé.'
                : 'L\'opération %s n\'est plus liée au ticket. C\'est un virement interne : elle n\'a pas changé dans la Banque.', $what);
        } elseif ($outcome === CourseBankBridge::RELEASE_DETACHED) {
            $this->notices[] = sprintf('L\'opération %s est détachée du ticket et a retrouvé sa catégorie d\'avant.', $what) . ($unrestored !== null ? ' ' . $unrestored : '');
        } elseif ($outcome === CourseBankBridge::RELEASE_ARCHIVED && $added !== []) {
            $this->notices[] = sprintf('L\'opération %s, créée par le ticket, est archivée dans la Banque et non supprimée, car elle porte des ajouts faits dans la Banque : %s. Elle ne compte plus dans le solde et reste consultable dans les Archives.', $what, implode(', ', $added));
        } elseif ($outcome === CourseBankBridge::RELEASE_ARCHIVED) {
            $this->notices[] = sprintf('L\'opération %s, créée par le ticket, est archivée dans la Banque : elle ne compte plus dans le solde et reste consultable dans les Archives.', $what);
        } elseif ($outcome === CourseBankBridge::RELEASE_REMOVED) {
            $this->notices[] = sprintf('L\'opération %s, créée par le ticket, est retirée de la Banque.', $what);
        }
    }

    /** Refus d'un article archive sur une ligne qui ne le portait pas; propose celui qui l'a repris, s'il y en a un. */
    private function archivedRefusal(User $user, CourseProduct $product, string $label): string
    {
        $heir = $this->succession->heir($user, $product);

        return $heir !== null
            ? sprintf('Ligne « %s » : l\'article « %s » a été fusionné dans « %s ». Choisissez « %3$s » ou un autre article.', $label, $this->articles->label($product), $this->articles->label($heir))
            : sprintf('Ligne « %s » : l\'article « %s » est archivé. Choisissez un autre article, ou rétablissez-le d\'abord depuis les Archives.', $label, $this->articles->label($product));
    }

    /**
     * Lignes envoyees qui gardent un article archive que le ticket portait deja: la ligne de meme libelle, ou celle dont
     * le libelle vient d'etre corrige. Autant de lignes au plus que le ticket en a avec cet article.
     *
     * @param array<int, mixed> $rows
     *
     * @return array<int, true> par rang de ligne
     */
    private function archivedKept(CourseReceipt $receipt, array $rows): array
    {
        $carried = [];
        foreach ($receipt->getLines() as $line) {
            if ($line->getProduct()?->isArchived()) {
                $carried[$line->getProduct()->getPublicId()][] = trim((string) $this->encryption->decrypt($line->getEncryptedRawLabel()));
            }
        }
        if ($carried === []) {
            return [];
        }
        $wanted = [];
        $labels = [];
        foreach (array_values(array_filter($rows, 'is_array')) as $position => $row) {
            $label = trim(RequestText::of($row['rawLabel'] ?? null));
            $labels[$label] = true;
            $id = trim(RequestText::of($row['product'] ?? null));
            if (isset($carried[$id])) {
                $wanted[$position] = [$id, $label];
            }
        }
        $kept = [];
        foreach ([true, false] as $sameLabel) {
            foreach ($wanted as $position => [$id, $label]) {
                foreach (isset($kept[$position]) ? [] : $carried[$id] as $index => $before) {
                    if ($sameLabel ? $before === $label : !isset($labels[$before])) {
                        $kept[$position] = true;
                        unset($carried[$id][$index]);
                        break;
                    }
                }
            }
        }

        return $kept;
    }

    /**
     * L'article d'une ligne: celui qui est choisi, sinon un nouvel article nomme newProductName.
     *
     * Un nouvel article peut etre decrit des sa creation (choix de l'article): son type de produit (existant:
     * newType, ou nouveau: newTypeName), sa marque, sa precision et son contenu.
     * Un article du meme nom deja au catalogue est repris au lieu d'en creer un second, sauf quand la creation est
     * explicite (newCreate, bouton « Créer cet article ») ou que l'article est decrit: c'est alors un article a part
     * (le pack d'une eau dont la bouteille porte le meme libelle sur le ticket). field: nom du champ de la ligne dans
     * le formulaire, repris par un refus (CourseReceiptRefused).
     *
     * @param array<string, mixed> $row
     */
    private function resolveProduct(User $user, array $row, ?CourseCategory $category): ?CourseProduct
    {
        $productPublicId = trim(RequestText::of($row['product'] ?? null));
        if ($productPublicId !== '') {
            $product = $this->productRepository->findOneForUserByPublicId($user, $productPublicId);
            if ($product !== null) {
                return $product;
            }
        }

        $newProductName = trim(RequestText::of($row['newProductName'] ?? null));
        if ($newProductName === '') {
            return null;
        }
        $details = [];
        foreach (['newType', 'newTypeName', 'newBrand', 'newPrecision', 'newCount', 'newEach'] as $field) {
            $value = is_scalar($row[$field] ?? null) ? trim((string) $row[$field]) : '';
            if ($value !== '') {
                $details[$field] = $value;
            }
        }
        foreach (['newCount' => 'Le nombre d\'unités', 'newEach' => 'Le contenu d\'une unité'] as $field => $what) {
            if (isset($details[$field]) && round(CourseNumbers::tryParse($details[$field]) ?? 0.0, 3) <= 0) {
                throw new CourseReceiptRefused(sprintf('%s du nouvel article « %s » doit être un nombre plus grand que zéro (« %s » n\'en est pas un).', $what, $newProductName, mb_substr($details[$field], 0, 40)), $row['field'] ?? '');
            }
        }
        if (isset($details['newEach'])) {
            $details['newContentUnit'] = is_scalar($row['newContentUnit'] ?? null) ? (string) $row['newContentUnit'] : '';
        }
        $explicit = ($row['newCreate'] ?? '') === '1' || $details !== [];

        // Deux lignes du meme ticket qui decrivent le meme nouvel article n'en creent qu'un.
        $key = CourseStoreAlias::normalize($newProductName) . ($explicit ? '|' . md5((string) json_encode($details)) : '');
        if (isset($this->createdProducts[$key])) {
            return $this->createdProducts[$key];
        }
        if (!$explicit) {
            // Le catalogue est lu et dechiffre une fois par confirmation, pas une fois par ligne.
            if ($this->catalogByName === null) {
                $this->catalogByName = [];
                foreach ($this->productMatcher->buildCatalog($user) as $entry) {
                    $this->catalogByName[$entry['normalizedName']] ??= $entry['product'];
                }
            }
            if (isset($this->catalogByName[$key])) {
                return $this->catalogByName[$key];
            }
        }
        // Le type choisi est verifie avant de creer quoi que ce soit.
        $typeName = $details['newTypeName'] ?? '';
        if (isset($details['newType'])) {
            $type = $this->groupRepository->findOneForUserByPublicId($user, $details['newType']);
            if ($type === null || $type->isArchived()) {
                throw new CourseReceiptRefused(sprintf('Le type de produit choisi pour le nouvel article « %s » n\'existe plus : choisissez-en un autre.', $newProductName), $row['field'] ?? '');
            }
            $typeName = $this->organizer->groupName($type);
        }

        $product = (new CourseProduct())
            ->setUser($user)
            ->setEncryptedName($this->encryption->encrypt($newProductName) ?? '')
            ->setCategory($category);

        $this->entityManager->persist($product);
        $this->createdProducts[$key] = $product;

        if ($typeName !== '') {
            // L'article rejoint le type (cree au besoin) et en prend la famille et la sous-categorie.
            $this->organizer->assign($user, $product, $typeName);
        }
        if (isset($details['newBrand'])) {
            $product->setEncryptedBrand($this->encryption->encrypt(mb_substr($details['newBrand'], 0, 120)));
        }
        if (isset($details['newPrecision'])) {
            $this->articles->setPrecision($product, $details['newPrecision']);
        }
        if (isset($details['newCount']) || isset($details['newEach'])) {
            $this->productManager->applyContent($product, $details['newCount'] ?? null, $details['newEach'] ?? null, $details['newContentUnit'] ?? null);
        }

        return $product;
    }

    private function resolveStore(User $user, CourseReceipt $receipt, ?string $storePublicId, string $newStoreName): ?CourseStore
    {
        if ($storePublicId !== null && $storePublicId !== '') {
            $store = $this->storeRepository->findOneForUserByPublicId($user, $storePublicId);
            if ($store !== null) {
                return $store;
            }
        }

        $newStoreName = trim($newStoreName);
        if ($newStoreName === '') {
            return null;
        }

        // Un magasin du meme nom existe deja: il est repris au lieu d'en creer un second.
        $key = CourseStoreAlias::normalize($newStoreName);
        foreach ($this->storeRepository->findActiveForUser($user) as $existing) {
            if (CourseStoreAlias::normalize($this->encryption->decrypt($existing->getEncryptedName())) === $key) {
                return $existing;
            }
        }

        $store = (new CourseStore())
            ->setUser($user)
            ->setEncryptedName($this->encryption->encrypt($newStoreName) ?? '')
            ->setChain($receipt->getStoreChainGuess())
            ->setCountry($receipt->getStoreCountryGuess());

        $this->entityManager->persist($store);
        $this->createdStore = $store;

        return $store;
    }

    private function euros(float $amount): string
    {
        return FrenchNumber::money($amount);
    }

}
