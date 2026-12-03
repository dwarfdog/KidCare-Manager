<?php

namespace App\Service\Course;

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
use App\Repository\BankCategoryRepository;
use App\Repository\BankTransactionRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseReceiptPaymentRepository;
use App\Repository\CourseReceiptRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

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
final class CourseReceiptReviewService
{
    /** Valeurs du champ "operation" d'un paiement. */
    public const OPERATION_NEW = 'new';

    /** Valeur du champ "compte" d'un paiement hors Banque. */
    public const ACCOUNT_OUTSIDE = 'outside';

    /** @var array<string, CourseProduct> produits crees pendant la confirmation en cours, par nom normalise */
    private array $createdProducts = [];

    /** Magasin cree pendant la confirmation en cours. */
    private ?CourseStore $createdStore = null;

    /** @var list<string> remarques a montrer apres la confirmation (operation restee dans la Banque...) */
    private array $notices = [];

    public function __construct(
        private readonly CourseReceiptLineRepository $lineRepository,
        private readonly CourseCategoryRepository $categoryRepository,
        private readonly CourseProductRepository $productRepository,
        private readonly CourseStoreRepository $storeRepository,
        private readonly BankCategoryRepository $bankCategoryRepository,
        private readonly BankAccountRepository $accountRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly CourseReceiptPaymentRepository $paymentRepository,
        private readonly CourseProductMatcher $productMatcher,
        private readonly CourseStoreMatcher $storeMatcher,
        private readonly CourseBankBridge $bankBridge,
        private readonly BankEncryptionService $encryption,
        private readonly CourseAuditLogger $auditLogger,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseReceiptRepository $receiptRepository,
    ) {
    }

    /** @return list<string> remarques de la derniere confirmation ou du dernier archivage */
    public function notices(): array
    {
        return $this->notices;
    }

    /**
     * @param array<int, array<string, mixed>> $rows        lignes saisies
     * @param array<int, array<string, mixed>> $paymentRows parties du reglement saisies
     */
    public function confirm(
        User $user,
        CourseReceipt $receipt,
        ?string $storePublicId,
        string $newStoreName,
        \DateTimeInterface $purchaseDate,
        array $rows,
        array $paymentRows,
        ?float $totalToPay,
    ): CourseReceipt {
        $this->notices = [];
        $this->createdProducts = [];
        $this->createdStore = null;
        if ($receipt->isArchived()) {
            throw new \DomainException('Ce ticket est archivé : il n\'est plus modifiable.');
        }

        try {
            return $this->doConfirm($user, $receipt, $storePublicId, $newStoreName, $purchaseDate, $rows, $paymentRows, $totalToPay);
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
     */
    private function doConfirm(
        User $user,
        CourseReceipt $receipt,
        ?string $storePublicId,
        string $newStoreName,
        \DateTimeInterface $purchaseDate,
        array $rows,
        array $paymentRows,
        ?float $totalToPay,
    ): CourseReceipt {
        $store = $this->resolveStore($user, $receipt, $storePublicId, $newStoreName);
        if ($store === null) {
            throw new \InvalidArgumentException('Choisissez un magasin existant ou saisissez son nom pour en créer un nouveau.');
        }

        $lines = $this->normalizeRows($user, $rows);
        if ($lines === []) {
            throw new \InvalidArgumentException('Le ticket doit contenir au moins une ligne.');
        }

        $paid = round(array_sum(array_map(static fn (array $line): float => $line['paid'], $lines)), 2);
        if ($totalToPay === null) {
            throw new \InvalidArgumentException('Indiquez le total à payer du ticket.');
        }
        $totalToPay = round($totalToPay, 2);
        if ($totalToPay < 0) {
            throw new \InvalidArgumentException('Le total à payer ne peut pas être négatif.');
        }
        if (abs($paid - $totalToPay) >= 0.005) {
            throw new \InvalidArgumentException(sprintf(
                'La somme des lignes (%s €) n\'est pas égale au total à payer (%s €). Corrigez une ligne, ou ajoutez une ligne d\'ajustement de %s €.',
                $this->euros($paid),
                $this->euros($totalToPay),
                $this->euros($totalToPay - $paid),
            ));
        }

        $payments = $this->normalizePayments($user, $receipt, $paymentRows, $totalToPay, $purchaseDate);
        $totals = $this->categoryTotals($lines, $totalToPay);

        // A partir d'ici, plus aucune saisie n'est refusee: on ecrit.
        foreach ($this->lineRepository->findForReceipt($receipt) as $existing) {
            $receipt->removeLine($existing);
            $this->entityManager->remove($existing);
        }
        foreach ($lines as $data) {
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
                ->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH);

            $receipt->addLine($line);
            $this->entityManager->persist($line);
            if ($data['product'] !== null) {
                $this->productMatcher->learn($user, $data['rawLabel'], $data['product'], $store);
                if ($data['barcode'] !== null && $data['product']->getBarcode() === null) {
                    $data['product']->setBarcode($data['barcode']);
                }
                // La contenance lue dans le libelle complete un produit qui n'en a pas encore.
                if ($data['product']->getPackageQuantity() === null && ($content = CourseContentParser::parse($data['rawLabel'])) !== null) {
                    $data['product']->setPackageQuantity($content['quantity'])->setContentUnit($content['unit']);
                }
            }
        }

        $storeGuess = $this->encryption->decrypt($receipt->getEncryptedStoreNameGuess());
        if ($storeGuess !== '') {
            $this->storeMatcher->learn($user, $storeGuess, $store);
        }

        $receipt->setStore($store);
        $receipt->setPurchaseDate(\DateTime::createFromInterface($purchaseDate));
        $receipt->setTotalAmount($totalToPay);

        $this->writePayments($user, $receipt, $payments, $totals, $totalToPay, $store);

        $receipt->markConfirmed();
        // Une confirmation a la main efface la marque "confirme sans relecture" (l'automate la repose).
        $receipt->setAutoConfirmedAt(null);
        $this->auditLogger->record($user, 'courses.receipt.confirm', 'course_receipt', $receipt->getPublicId(), [
            'lines' => count($lines),
            'total' => $receipt->getTotalAmount(),
            'store' => $store->getPublicId(),
            'payments' => count($payments),
        ]);

        return $receipt;
    }

    /**
     * Archive un ticket et libere ses operations: une operation creee par le ticket est archivee dans la
     * Banque (sauf si elle est verifiee ou reconnue dans un releve: elle y reste telle quelle), une
     * operation rattachee retrouve sa categorie d'avant.
     */
    public function archive(User $user, CourseReceipt $receipt): void
    {
        $this->notices = [];
        $this->releaseAll($user, $receipt, true);
        $receipt->archive();
        $this->auditLogger->record($user, 'courses.receipt.archive', 'course_receipt', $receipt->getPublicId());
    }

    /**
     * Un produit a change de categorie: ses lignes des tickets confirmes suivent (celles qui portaient
     * encore l'ancienne categorie; une ligne classee autrement a la main est gardee), et la repartition
     * des operations de ces tickets est refaite. Sans cela, une depense rangee dans "A classer" y
     * resterait dans la Banque meme une fois le produit classe.
     *
     * @param list<array{product: CourseProduct, from: ?CourseCategory}> $changes produits deja reclasses, avec leur categorie d'avant
     * @return array{lines: int, receipts: int} lignes reclassees et tickets dont la repartition a ete refaite
     */
    public function followProductCategories(User $user, array $changes): array
    {
        $from = [];
        $products = [];
        foreach ($changes as $change) {
            if ($change['product']->getId() !== null && $change['product']->getCategory() !== null && $change['product']->getCategory() !== $change['from']) {
                $from[$change['product']->getId()] = $change['from'];
                $products[] = $change['product'];
            }
        }
        if ($products === []) {
            return ['lines' => 0, 'receipts' => 0];
        }

        $lines = 0;
        $receipts = [];
        foreach ($this->lineRepository->findConfirmedForProducts($user, $products) as $line) {
            $product = $line->getProduct();
            $receipt = $line->getReceipt();
            if ($product === null || $receipt === null || $line->getCategory() !== $from[$product->getId()]) {
                continue;
            }
            $line->setCategory($product->getCategory());
            ++$lines;
            $receipts[spl_object_id($receipt)] = $receipt;
        }
        foreach ($receipts as $receipt) {
            $this->reapplyCategories($user, $receipt);
        }
        if ($lines > 0) {
            $this->auditLogger->record($user, 'courses.product.recategorize', 'course_product', $products[0]->getPublicId(), ['products' => count($products), 'lines' => $lines, 'receipts' => count($receipts)]);
        }

        return ['lines' => $lines, 'receipts' => count($receipts)];
    }

    /**
     * Refait la repartition par categorie des operations de tous les tickets confirmes. A appeler quand
     * le rattachement des categories de Courses a celles de la Banque a change
     * (app:courses:remap-categories): sans cela, les operations deja ecrites gardaient l'ancienne categorie.
     *
     * @return int nombre de tickets dont la repartition a ete refaite
     */
    public function reapplyAllCategories(User $user): int
    {
        $count = 0;
        $offset = 0;
        do {
            $receipts = $this->receiptRepository->findConfirmedForUser($user, 200, $offset);
            foreach ($receipts as $receipt) {
                foreach ($receipt->getPayments() as $payment) {
                    if ($payment->getBankTransaction() !== null && !$payment->getBankTransaction()->isArchived()) {
                        $this->reapplyCategories($user, $receipt);
                        ++$count;
                        break;
                    }
                }
            }
            $offset += 200;
        } while (count($receipts) === 200);

        return $count;
    }

    /** Refait la repartition par categorie des operations d'un ticket confirme, d'apres ses lignes. */
    private function reapplyCategories(User $user, CourseReceipt $receipt): void
    {
        foreach ($receipt->getPayments() as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction !== null && !$transaction->isArchived()) {
                $this->applyCategoriesOf($user, $transaction, $receipt, true);
            }
        }
    }

    /**
     * Corrige, sur un ticket DEJA confirme, quel produit correspond a une ligne, sans rouvrir le ticket.
     * Ne touche ni aux montants ni a la categorie: la Banque n'est pas concernee. Met a jour la memoire
     * magasin + libelle -> produit pour les prochains tickets du meme magasin.
     */
    public function reassignLineProduct(User $user, CourseReceiptLine $line, CourseProduct $product): void
    {
        $receipt = $line->getReceipt();
        $store = $receipt?->getStore();
        if ($receipt === null || $store === null || !$receipt->isConfirmed() || !$line->isProduct()) {
            throw new \DomainException('Ce ticket ne peut pas être corrigé (magasin manquant, ticket non confirmé, ou ligne sans produit).');
        }

        $rawLabel = $this->encryption->decrypt($line->getEncryptedRawLabel());
        $line->setProduct($product);
        $this->productMatcher->learn($user, $rawLabel, $product, $store);

        $this->auditLogger->record($user, 'courses.receipt_line.reassign_product', 'course_receipt_line', $line->getPublicId(), [
            'receipt' => $receipt->getPublicId(),
            'product' => $product->getPublicId(),
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<array{rawLabel:string, kind:string, product:?CourseProduct, category:?CourseCategory, quantity:float, unit:string, unitPrice:?float, lineTotal:float, discount:float, paid:float, barcode:?string}>
     */
    private function normalizeRows(User $user, array $rows): array
    {
        $normalized = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawLabel = trim((string) ($row['rawLabel'] ?? ''));
            $lineTotal = round($this->toFloat((string) ($row['lineTotal'] ?? '0')), 2);
            if ($rawLabel === '' && abs($lineTotal) < 0.005) {
                continue;
            }
            if ($rawLabel === '') {
                throw new \InvalidArgumentException('Chaque ligne doit avoir un libellé.');
            }
            $kind = (string) ($row['kind'] ?? CourseReceiptLine::KIND_PRODUCT);
            $kind = in_array($kind, CourseReceiptLine::KINDS, true) ? $kind : CourseReceiptLine::KIND_PRODUCT;

            $categoryPublicId = trim((string) ($row['category'] ?? ''));
            $category = $categoryPublicId !== '' ? $this->categoryRepository->findOneForUserByPublicId($user, $categoryPublicId) : null;

            if ($kind === CourseReceiptLine::KIND_ADJUSTMENT) {
                if (abs($lineTotal) < 0.005) {
                    throw new \InvalidArgumentException(sprintf('La ligne d\'ajustement « %s » doit avoir un montant (négatif pour une remise).', $rawLabel));
                }
                $normalized[] = $this->row($rawLabel, $kind, null, $category, 1.0, CourseProduct::UNIT_PIECE, null, $lineTotal, 0.0, null);
                continue;
            }

            if ($category === null) {
                throw new \InvalidArgumentException(sprintf('La ligne « %s » doit avoir une catégorie.', $rawLabel));
            }
            $quantityRaw = $this->toFloat((string) ($row['quantity'] ?? '1'));
            if ($quantityRaw < 0) {
                throw new \InvalidArgumentException(sprintf('La ligne « %s » doit avoir une quantité positive.', $rawLabel));
            }
            $quantity = $quantityRaw ?: 1.0;

            if ($kind === CourseReceiptLine::KIND_DEPOSIT) {
                if (abs($lineTotal) < 0.005) {
                    throw new \InvalidArgumentException(sprintf('La ligne de consigne « %s » doit avoir un montant (négatif pour une consigne rendue).', $rawLabel));
                }
                $normalized[] = $this->row($rawLabel, $kind, null, $category, $quantity, CourseProduct::UNIT_PIECE, round($lineTotal / $quantity, 4), $lineTotal, 0.0, null);
                continue;
            }

            if ($lineTotal <= 0) {
                throw new \InvalidArgumentException(sprintf('La ligne « %s » doit avoir un montant strictement positif. Pour une remise, utilisez le champ Remise de la ligne ou une ligne d\'ajustement.', $rawLabel));
            }
            $discount = round($this->toFloat((string) ($row['discount'] ?? '0')), 2);
            if ($discount < 0 || $discount > $lineTotal + 0.005) {
                throw new \InvalidArgumentException(sprintf('La remise de la ligne « %s » doit être comprise entre 0 et le montant de la ligne.', $rawLabel));
            }
            $product = $this->resolveProduct($user, (string) ($row['product'] ?? ''), (string) ($row['newProductName'] ?? ''), $category);
            if ($product === null) {
                throw new \InvalidArgumentException(sprintf('La ligne « %s » doit avoir un produit (existant ou nouveau).', $rawLabel));
            }
            $unit = (string) ($row['unit'] ?? CourseProduct::UNIT_PIECE);
            $unitPriceRaw = trim((string) ($row['unitPrice'] ?? ''));
            $barcode = preg_replace('/\D/', '', (string) ($row['barcode'] ?? '')) ?? '';

            $normalized[] = $this->row(
                $rawLabel,
                $kind,
                $product,
                $category,
                $quantity,
                in_array($unit, CourseProduct::UNITS, true) ? $unit : CourseProduct::UNIT_PIECE,
                // Sans prix unitaire saisi, il se deduit du montant avant remise et de la quantite.
                $unitPriceRaw !== '' ? $this->toFloat($unitPriceRaw) : round($lineTotal / $quantity, 4),
                $lineTotal,
                $discount,
                strlen($barcode) >= 8 ? $barcode : null,
            );
        }

        return $normalized;
    }

    /**
     * @return array{rawLabel:string, kind:string, product:?CourseProduct, category:?CourseCategory, quantity:float, unit:string, unitPrice:?float, lineTotal:float, discount:float, paid:float, barcode:?string}
     */
    private function row(string $rawLabel, string $kind, ?CourseProduct $product, ?CourseCategory $category, float $quantity, string $unit, ?float $unitPrice, float $lineTotal, float $discount, ?string $barcode): array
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
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<array{kind:string, amount:float, account:?\App\Entity\BankAccount, operation:?BankTransaction, isNew:bool}>
     */
    private function normalizePayments(User $user, CourseReceipt $receipt, array $rows, float $totalToPay, \DateTimeInterface $purchaseDate): array
    {
        $current = [];
        foreach ($receipt->getPayments() as $payment) {
            if ($payment->getBankTransaction() !== null) {
                $current[$payment->getBankTransaction()->getPublicId()] = $payment;
            }
        }

        $normalized = [];
        $used = [];
        $sum = 0.0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $amount = round($this->toFloat((string) ($row['amount'] ?? '0')), 2);
            $accountValue = trim((string) ($row['account'] ?? ''));
            if (abs($amount) < 0.005 && $accountValue === '') {
                continue;
            }
            if ($amount <= 0) {
                throw new \InvalidArgumentException('Chaque partie du paiement doit avoir un montant strictement positif.');
            }
            $kind = (string) ($row['kind'] ?? CourseParsedPayment::KIND_CARD);
            $kind = in_array($kind, CourseReceiptPayment::KINDS, true) ? $kind : CourseParsedPayment::KIND_OTHER;
            $label = CourseReceiptPayment::KIND_LABELS[$kind];

            if ($accountValue === '') {
                throw new \InvalidArgumentException(sprintf('Paiement « %s » de %s € : choisissez le compte qui a payé, ou « Hors Banque ».', $label, $this->euros($amount)));
            }
            $sum += $amount;
            if ($accountValue === self::ACCOUNT_OUTSIDE) {
                $normalized[] = ['kind' => $kind, 'amount' => $amount, 'account' => null, 'operation' => null, 'isNew' => false];
                continue;
            }

            $account = $this->accountRepository->findOneForUserByPublicId($user, $accountValue);
            if ($account === null || $account->isLoan() || $account->isArchived()) {
                throw new \InvalidArgumentException(sprintf('Paiement « %s » : le compte choisi n\'est pas un compte actif.', $label));
            }

            $operationValue = trim((string) ($row['operation'] ?? ''));
            if ($operationValue === '') {
                throw new \InvalidArgumentException(sprintf('Paiement « %s » de %s € : choisissez l\'opération de la Banque à rattacher, ou « Créer une nouvelle opération ».', $label, $this->euros($amount)));
            }
            if ($operationValue === self::OPERATION_NEW) {
                $normalized[] = ['kind' => $kind, 'amount' => $amount, 'account' => $account, 'operation' => null, 'isNew' => true];
                continue;
            }

            $operation = $this->transactionRepository->findOneForUserByPublicId($user, $operationValue);
            if ($operation === null || isset($used[$operation->getPublicId()])) {
                throw new \InvalidArgumentException(sprintf('Paiement « %s » : l\'opération choisie est introuvable ou déjà prise par une autre partie du paiement.', $label));
            }
            $used[$operation->getPublicId()] = true;
            $isCurrent = isset($current[$operation->getPublicId()]);
            $createdByReceipt = $isCurrent && !$current[$operation->getPublicId()]->isAttachedExisting();
            $editable = $createdByReceipt && !$this->bankBridge->isFrozen($operation) && !$operation->isArchived();
            if (!$editable) {
                // Operation deja dans la Banque (rattachee, verifiee, ou reconnue dans un releve): elle
                // garde son compte et son montant, le paiement doit donc s'y accorder.
                if (!$this->bankBridge->canCarry($operation)) {
                    throw new \InvalidArgumentException(sprintf('Paiement « %s » : l\'opération choisie ne peut pas porter ce ticket (archivée, virement ou recette).', $label));
                }
                // L'operation apporte son compte: celui choisi dans le formulaire s'efface devant lui.
                $account = $operation->getAccount() ?? $account;
                // Une operation peut porter plusieurs tickets (deux commandes reglees en une fois): le
                // paiement doit tenir dans ce qu'il lui reste a porter.
                $remaining = $this->bankBridge->remaining($user, $operation, $receipt);
                if ($remaining < 0.005) {
                    throw new \InvalidArgumentException(sprintf('Paiement « %s » : l\'opération choisie (%s €) est déjà portée en entier par un autre ticket. Si c\'est le même achat, ce ticket est un doublon : archivez-le.', $label, $this->euros($operation->getAbsoluteAmount())));
                }
                // Le paiement prend tout ce qui reste a porter, ou une part seulement quand l'operation
                // regle aussi d'autres tickets a relire de la meme enseigne (a un jour d'ecart au plus).
                $partial = $amount < $remaining - 0.005;
                $sharedWithOthers = false;
                if ($partial) {
                    foreach ($this->bankBridge->sharedCandidates($user, $amount, $purchaseDate, $receipt, $this->bankBridge->sharingPartners($user, $receipt, $purchaseDate)) as $option) {
                        $sharedWithOthers = $sharedWithOthers || $option['transaction'] === $operation;
                    }
                }
                if ($amount > $remaining + 0.005 || ($partial && !$sharedWithOthers)) {
                    throw new \InvalidArgumentException(sprintf(
                        'Paiement « %s » : l\'opération choisie est de %s €%s, le paiement de %s €. Les deux montants doivent être égaux, sauf si l\'opération règle en une fois ce ticket et d\'autres tickets à relire de la même enseigne ; sinon, créez une nouvelle opération.',
                        $label,
                        $this->euros($operation->getAbsoluteAmount()),
                        $remaining < $operation->getAbsoluteAmount() - 0.005 ? sprintf(', dont %s € restent à porter', $this->euros($remaining)) : '',
                        $this->euros($amount),
                    ));
                }
            }
            $normalized[] = ['kind' => $kind, 'amount' => $amount, 'account' => $account, 'operation' => $operation, 'isNew' => false];
        }

        if (abs($sum - $totalToPay) >= 0.005) {
            throw new \InvalidArgumentException(sprintf(
                'La somme des paiements (%s €) doit être égale au total à payer (%s €).',
                $this->euros($sum),
                $this->euros($totalToPay),
            ));
        }

        return $normalized;
    }

    /**
     * Montant paye par categorie de la Banque pour tout le ticket. Les lignes d'ajustement sans
     * categorie sont reparties au prorata; la somme rendue est exactement le total a payer.
     *
     * @param list<array{kind:string, category:?CourseCategory, paid:float}> $lines
     * @return list<array{category: BankCategory, cents: int}>
     */
    private function categoryTotals(array $lines, float $totalToPay): array
    {
        $byParent = [];
        foreach ($lines as $line) {
            $parent = $line['category']?->getParentCategory();
            if ($parent === null) {
                continue;
            }
            $key = $parent->getPublicId();
            $byParent[$key] ??= ['category' => $parent, 'cents' => 0];
            $byParent[$key]['cents'] += (int) round($line['paid'] * 100);
        }
        // Une categorie dont le solde est nul ou negatif (consigne rendue) ne porte rien.
        $byParent = array_filter($byParent, static fn (array $entry): bool => $entry['cents'] > 0);
        if ($byParent === []) {
            return [];
        }

        return $this->allocate(array_values($byParent), (int) round($totalToPay * 100));
    }

    /**
     * Repartit un montant (en centimes) entre des categories au prorata de leur poids, sans perdre
     * un centime: les centimes restants vont aux plus gros restes.
     *
     * @param list<array{category: BankCategory, cents: int}> $weights
     * @return list<array{category: BankCategory, cents: int}>
     */
    private function allocate(array $weights, int $cents): array
    {
        $total = array_sum(array_map(static fn (array $weight): int => $weight['cents'], $weights));
        if ($total <= 0 || $cents <= 0) {
            return [];
        }
        $shares = [];
        $given = 0;
        foreach ($weights as $index => $weight) {
            $exact = $cents * $weight['cents'] / $total;
            $shares[$index] = ['category' => $weight['category'], 'cents' => (int) floor($exact), 'rest' => $exact - floor($exact)];
            $given += $shares[$index]['cents'];
        }
        $order = array_keys($shares);
        usort($order, static fn (int $a, int $b): int => $shares[$b]['rest'] <=> $shares[$a]['rest']);
        for ($i = 0; $given < $cents; ++$i, ++$given) {
            ++$shares[$order[$i % count($order)]]['cents'];
        }

        return array_map(static fn (array $share): array => ['category' => $share['category'], 'cents' => $share['cents']], array_values($shares));
    }

    /**
     * Ecrit les paiements du ticket et leurs operations, et libere les operations des anciens paiements
     * qui ne sont plus utilisees.
     *
     * @param list<array{kind:string, amount:float, account:?\App\Entity\BankAccount, operation:?BankTransaction, isNew:bool}> $payments
     * @param list<array{category: BankCategory, cents: int}>                                                              $totals
     */
    private function writePayments(User $user, CourseReceipt $receipt, array $payments, array $totals, float $totalToPay, CourseStore $store): void
    {
        $previous = [];
        foreach ($receipt->getPayments()->toArray() as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction !== null) {
                $previous[$transaction->getPublicId()] = ['attached' => $payment->isAttachedExisting(), 'state' => $payment->getPreviousState(), 'payment' => $payment];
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
                $this->releasePayment($user, $receipt, $payment, $transaction);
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
            } elseif (isset($previous[$transaction->getPublicId()])) {
                // Operation que le ticket portait deja: elle garde son origine (creee ou rattachee).
                $payment->setAttachedExisting($previous[$transaction->getPublicId()]['attached']);
                $payment->setPreviousState($previous[$transaction->getPublicId()]['state']);
                if (!$payment->isAttachedExisting() && !$this->bankBridge->isFrozen($transaction)) {
                    $this->bankBridge->updateCreated($transaction, $data['account'], $data['amount'], $date, $store);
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
                $this->applyCategoriesOf($user, $transaction, $receipt, true);
            }
        }
    }

    /**
     * Ecrit sur une operation la repartition par categorie de tous les tickets qui la portent: chaque
     * paiement y apporte les categories de son ticket, au prorata; ce qu'aucun ticket ne porte encore
     * (operation partagee dont un ticket n'est pas confirme) garde la categorie que l'operation avait.
     *
     * @param bool $withReceipt faux quand ce ticket quitte l'operation: seuls les autres comptent
     * @return int nombre de paiements pris en compte
     */
    private function applyCategoriesOf(User $user, BankTransaction $transaction, CourseReceipt $receipt, bool $withReceipt): int
    {
        $payments = $this->paymentRepository->findForTransaction($user, $transaction, $receipt);
        if ($withReceipt) {
            foreach ($receipt->getPayments() as $payment) {
                if ($payment->getBankTransaction() === $transaction) {
                    $payments[] = $payment;
                }
            }
        }
        if ($payments === []) {
            return 0;
        }

        $operationCents = (int) round($transaction->getAbsoluteAmount() * 100);
        $fallback = $this->bankCategoryRepository->findOneByName($user, 'Alimentation');
        $byCategory = [];
        $add = static function (?BankCategory $category, int $cents) use (&$byCategory): void {
            if ($category === null || $cents <= 0) {
                return;
            }
            $byCategory[$category->getPublicId()] ??= ['category' => $category, 'cents' => 0];
            $byCategory[$category->getPublicId()]['cents'] += $cents;
        };
        $covered = 0;
        $state = null;
        foreach ($payments as $payment) {
            $owner = $payment->getReceipt();
            if ($owner === null) {
                continue;
            }
            $state ??= $payment->isAttachedExisting() ? $payment->getPreviousState() : null;
            // Un ticket seul sur son operation la couvre en entier, comme avant; sinon chacun sa part.
            $cents = count($payments) === 1 && $payment->getAmount() >= $transaction->getAbsoluteAmount() - 0.005
                ? $operationCents
                : min((int) round($payment->getAmount() * 100), $operationCents - $covered);
            $lines = [];
            foreach ($owner->getLines() as $line) {
                $lines[] = ['kind' => $line->getKind(), 'category' => $line->getCategory(), 'paid' => $line->getPaidAmount()];
            }
            $shares = $this->allocate($this->categoryTotals($lines, $owner->getTotalAmount()), $cents);
            if ($shares === []) {
                $add($fallback, $cents);
            }
            foreach ($shares as $share) {
                $add($share['category'], $share['cents']);
            }
            $covered += $cents;
        }
        // Le reste, que personne ne porte encore, garde la categorie d'avant le premier rattachement.
        if ($covered < $operationCents) {
            $before = is_string($state['category'] ?? null) ? $this->bankCategoryRepository->findOneForUserByPublicId($user, $state['category']) : null;
            $add($before ?? $transaction->getCategory() ?? $fallback, $operationCents - $covered);
        }
        $this->bankBridge->applyCategories($user, $transaction, array_map(static fn (array $entry): array => ['category' => $entry['category'], 'amount' => $entry['cents'] / 100], array_values($byCategory)));

        return count($payments);
    }

    /**
     * Retire a une operation le paiement d'un ticket. Si d'autres tickets la portent encore, sa
     * repartition est refaite avec eux; sinon elle retrouve son etat d'avant (ou disparait si le ticket
     * l'avait creee).
     */
    private function releasePayment(User $user, CourseReceipt $receipt, \App\Entity\CourseReceiptPayment $payment, BankTransaction $transaction, bool $archiveCreated = false): void
    {
        $others = $payment->isAttachedExisting() ? count($this->paymentRepository->findForTransaction($user, $transaction, $receipt)) : 0;
        $outcome = $this->bankBridge->release($user, $payment, $archiveCreated);
        if ($others > 0 && $outcome === CourseBankBridge::RELEASE_DETACHED) {
            $this->applyCategoriesOf($user, $transaction, $receipt, false);
            $this->notices[] = sprintf('L\'opération du %s (%s €) est détachée de ce ticket ; elle reste portée par %d autre(s) ticket(s), et sa répartition a été refaite.', $transaction->getDate()->format('d/m/Y'), $this->euros($transaction->getAbsoluteAmount()), $others);

            return;
        }
        $this->noteRelease($outcome, $transaction);
    }

    /** @param bool $archiveCreated le ticket est archive: l'operation qu'il a creee est archivee, pas supprimee */
    private function releaseAll(User $user, CourseReceipt $receipt, bool $archiveCreated = false): void
    {
        foreach ($receipt->getPayments() as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction !== null) {
                $this->releasePayment($user, $receipt, $payment, $transaction, $archiveCreated);
            }
        }
    }

    private function noteRelease(?string $outcome, BankTransaction $transaction): void
    {
        $what = sprintf('du %s (%s €)', $transaction->getDate()->format('d/m/Y'), $this->euros($transaction->getAbsoluteAmount()));
        if ($outcome === CourseBankBridge::RELEASE_KEPT) {
            $this->notices[] = sprintf('L\'opération %s est restée dans la Banque : elle est vérifiée ou reconnue dans un relevé. Elle n\'est plus liée au ticket.', $what);
        } elseif ($outcome === CourseBankBridge::RELEASE_DETACHED) {
            $this->notices[] = sprintf('L\'opération %s est détachée du ticket et a retrouvé sa catégorie d\'avant.', $what);
        } elseif ($outcome === CourseBankBridge::RELEASE_ARCHIVED) {
            $this->notices[] = sprintf('L\'opération %s, créée par le ticket, est archivée dans la Banque : elle ne compte plus dans le solde et reste consultable dans les Archives.', $what);
        } elseif ($outcome === CourseBankBridge::RELEASE_REMOVED) {
            $this->notices[] = sprintf('L\'opération %s, créée par le ticket, est retirée de la Banque.', $what);
        }
    }

    private function resolveProduct(User $user, string $productPublicId, string $newProductName, CourseCategory $category): ?CourseProduct
    {
        if ($productPublicId !== '') {
            $product = $this->productRepository->findOneForUserByPublicId($user, $productPublicId);
            if ($product !== null) {
                return $product;
            }
        }

        $newProductName = trim($newProductName);
        if ($newProductName === '') {
            return null;
        }

        // Un produit du meme nom existe deja (ou vient d'etre cree par une autre ligne): on le reprend.
        $key = CourseStoreAlias::normalize($newProductName);
        if (isset($this->createdProducts[$key])) {
            return $this->createdProducts[$key];
        }
        foreach ($this->productMatcher->buildCatalog($user) as $entry) {
            if ($entry['normalizedName'] === $key) {
                return $entry['product'];
            }
        }

        $product = (new CourseProduct())
            ->setUser($user)
            ->setEncryptedName($this->encryption->encrypt($newProductName) ?? '')
            ->setCategory($category);

        $this->entityManager->persist($product);
        $this->createdProducts[$key] = $product;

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

        // Un magasin du meme nom existe deja: on le reprend au lieu d'en creer un second.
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
        return number_format($amount, 2, ',', ' ');
    }

    private function toFloat(string $value): float
    {
        $value = trim(str_replace(["\xc2\xa0", ' '], '', $value));
        if (str_contains($value, ',') && str_contains($value, '.')) {
            $value = str_replace('.', '', $value);
        }

        return (float) str_replace(',', '.', $value);
    }
}
