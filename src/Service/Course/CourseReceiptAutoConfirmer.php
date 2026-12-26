<?php

namespace App\Service\Course;

use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Model\CourseParsedPayment;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\BankEncryptionService;
use App\Service\FrenchCount;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Confirme sans relecture un ticket juge sur.
 *
 * Un ticket est sur quand tout ceci est vrai:
 *  - sa date et son total ont ete lus, et ses lignes tombent juste avec ce total;
 *  - la quantite et le prix lus de chaque ligne d'article redonnent son montant: exactement pour une seule
 *    piece, a deux centimes pres au-dela;
 *  - aucune de ses lignes n'est marquee « lecture incertaine » (CourseReceiptLine::isUncertain());
 *  - les paiements lus font le total;
 *  - chaque paiement par carte retrouve une seule operation reelle de la Banque, du meme montant, autour de la date,
 *    tous comptes confondus: c'est elle qui prouve le ticket, et il lui est rattache; a defaut d'operation de ce
 *    montant, une seule operation qui regle en une fois ce ticket et un ou plusieurs autres tickets a relire de la meme
 *    enseigne, a un jour d'ecart au plus (deux commandes retirees ensemble): les tickets se partagent alors
 *    l'operation;
 *  - aucun autre ticket deja confirme ne lui ressemble (meme enseigne, meme total, a trois jours pres);
 *  - son magasin est reconnu a coup sur (en-tete deja associe, ou meme nom): un nom lu mais inconnu (« L1DL ») ne cree
 *    pas de magasin sans relecture;
 *  - aucun prix lu ne declenche l'alerte de la relecture (prix au moins double ou au plus moitie du
 *    dernier prix connu du produit, App\Service\Course\CourseReceiptPriceCheck).
 * Un ticket date d'avant la premiere operation de la Banque (ou une Banque vide, ou une annee mal lue)
 * n'a rien pour le prouver: il reste a relire, sauf s'il est regle en entier par des moyens qui ne
 * passent par aucun compte (especes, titres-restaurant, bon d'achat, cagnotte); celui-la est confirme
 * "hors Banque" (le catalogue et les prix sont remplis, rien n'est ecrit dans la Banque).
 *
 * Les lignes sont confirmees telles qu'elles ont ete lues: chaque ligne sans produit reconnu cree un
 * produit qui porte le libelle du ticket; une ligne sans categorie proposee va dans "Autres".
 * Tout autre ticket reste "a relire", avec la raison.
 */
final class CourseReceiptAutoConfirmer implements ResetInterface
{
    /** Debut de la remarque laissee sur un ticket qui reste a relire. */
    public const NOTE_PREFIX = 'Non confirmé sans relecture';
    /** Raison d'un ticket envoye avec un compte dont l'operation est ailleurs: aucun des deux comptes n'est surement le bon. */
    private const OTHER_ACCOUNT = 'l\'opération trouvée est sur un autre compte que celui choisi';

    /** @var list<CourseReceipt> tickets qui partagent l'operation choisie par la tentative en cours */
    private array $partners = [];

    /** Moyens de paiement qui ne passent par aucun compte: toujours "hors Banque". */
    public const OUTSIDE_KINDS = [
        CourseParsedPayment::KIND_CASH,
        CourseParsedPayment::KIND_VOUCHER,
        CourseParsedPayment::KIND_LOYALTY,
        CourseParsedPayment::KIND_MEAL_VOUCHER,
    ];

    public function __construct(
        private readonly CourseReceiptReviewService $reviewService,
        private readonly CourseBankMatcher $bankMatcher,
        private readonly CourseReceiptRepository $receipts,
        private readonly CourseCategoryRepository $categories,
        private readonly CourseProductMatcher $productMatcher,
        private readonly CourseStoreMatcher $storeMatcher,
        private readonly CourseCategorySuggester $categorySuggester,
        private readonly BankEncryptionService $encryption,
        private readonly CourseAuditLogger $auditLogger,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseReceiptPriceCheck $priceCheck,
        private readonly CourseQueue $queue,
    ) {
    }

    /**
     * L'ouvrier de la file garde les services d'un travail a l'autre, mais pas les entites: rien de lu pendant un
     * travail ne sert au suivant.
     */
    public function reset(): void
    {
        $this->partners = [];
    }

    /**
     * Tente la confirmation.
     *
     * Ne leve rien: un ticket qui n'est pas sur reste a relire.
     *
     * L'appelant tient le verrou d'ecriture des tickets du compte (CourseQueue::receiptsWriteLock) jusqu'a
     * l'enregistrement.
     *
     * @param bool         $outsideWithoutCard confirmer aussi un ticket regle sans aucune carte (especes, bon d'achat)
     * @param list<string> $held               tickets (identifiants publics) dont l'appelant tient deja le verrou
     *
     * @return array{confirmed: bool, reason: string} la raison est une phrase a montrer telle quelle
     */
    public function attempt(User $user, CourseReceipt $receipt, bool $outsideWithoutCard = false, array $held = []): array
    {
        $held[] = $receipt->getPublicId();
        $this->partners = [];
        if (!$receipt->isPendingReview() || $receipt->isArchived()) {
            return $this->no('le ticket n\'est pas en attente de relecture');
        }
        $date = $receipt->getPurchaseDate();
        if ($date === null) {
            return $this->no('sa date n\'a pas été lue');
        }
        $total = $receipt->getDetectedTotal();
        if ($total === null || $total < 0.005) {
            return $this->no('son total n\'a pas été lu');
        }
        if ($receipt->getLines()->count() === 0) {
            return $this->no('aucune ligne n\'a été lue');
        }
        $paid = $receipt->getLinesPaidSum();
        if (abs($paid - $total) >= 0.005) {
            return $this->no(sprintf('ses lignes font %s pour un total lu de %s', $this->euros($paid), $this->euros($total)));
        }
        if (array_filter($receipt->getReadingNotes(), CourseReceiptParser::isPageNote(...)) !== []) {
            return $this->no('une page du fichier porte peut-être un autre ticket, ou la suite de celui-ci');
        }
        $mismatch = $this->mismatchedLine($receipt);
        if ($mismatch !== null) {
            return $this->no($mismatch);
        }
        $uncertain = array_values($receipt->getLines()->filter(static fn (CourseReceiptLine $line): bool => $line->isUncertain())->toArray());
        if ($uncertain !== []) {
            $label = trim($this->encryption->decrypt($uncertain[0]->getEncryptedRawLabel()));

            return $this->no(count($uncertain) === 1
                ? sprintf('la lecture de la ligne « %s » est incertaine : à comparer au ticket', $label)
                : sprintf('la lecture de %d lignes est incertaine, dont « %s » : à comparer au ticket', count($uncertain), $label));
        }
        // Le magasin: celui que l'en-tete designe a coup sur. Une ressemblance ("Auchan" et "Auchan Drive") ne suffit
        // pas, et un nom inconnu ne cree pas de magasin sans relecture (voir plus bas).
        $storeGuess = trim($this->encryption->decrypt($receipt->getEncryptedStoreNameGuess()));
        if ($storeGuess === '') {
            return $this->no('le magasin n\'a pas été reconnu');
        }
        $store = $this->storeMatcher->matchExact($user, $storeGuess);
        $duplicate = $this->receipts->findPossibleDuplicates($user, $receipt, true)[0] ?? null;
        if ($duplicate !== null) {
            return $this->no(sprintf('il ressemble à un ticket déjà confirmé (même enseigne, %s le %s) : doublon possible', $this->euros($duplicate->getTotalAmount()), $duplicate->getPurchaseDate()?->format('d/m/Y') ?? '?'));
        }

        if ($store === null) {
            return $this->no(sprintf('le magasin « %s » n\'est pas reconnu à coup sûr : à vous de le choisir ou de le créer', $storeGuess));
        }

        $payments = $this->paymentRows($user, $receipt, $date, $total, $outsideWithoutCard);
        if (is_string($payments)) {
            return $this->no($payments);
        }
        $rows = $this->lineRows($user, $receipt, $store);
        if (is_string($rows)) {
            return $this->no($rows);
        }

        try {
            $this->reviewService->confirm($user, $receipt, $store?->getPublicId(), $storeGuess, $date, $rows, $payments, $total, null);
        } catch (\InvalidArgumentException|\DomainException $exception) {
            return $this->no(lcfirst(rtrim($exception->getMessage(), '.')));
        }
        $receipt->setAutoConfirmedAt(new \DateTime());
        $attached = count(array_filter($payments, static fn (array $row): bool => $row['account'] !== CourseReceiptReviewService::ACCOUNT_OUTSIDE));
        $partners = $this->partners;
        $this->auditLogger->record($user, 'courses.receipt.auto_confirm', 'course_receipt', $receipt->getPublicId(), ['attached' => $attached, 'shared' => count($partners)]);

        // Operation partagee: les autres tickets de la combinaison y trouvent exactement leur montant; ils sont
        // confirmes a la suite.
        if ($partners !== []) {
            $this->entityManager->flush();
            foreach ($partners as $partner) {
                $lock = in_array($partner->getPublicId(), $held, true) ? null : $this->queue->receiptLock($partner->getPublicId());
                if ($lock !== null && !$lock->acquire()) {
                    // Lu ou enregistre ailleurs en ce moment: il reste a relire.
                    continue;
                }
                try {
                    // L'etat du ticket est relu: il a pu etre confirme ou archive depuis son chargement.
                    $this->entityManager->refresh($partner);
                    if ($partner->isPendingReview() && !$partner->isArchived()) {
                        $this->attemptAndNote($user, $partner, $outsideWithoutCard, $held);
                        $this->entityManager->flush();
                    }
                } finally {
                    $lock?->release();
                }
            }

            return ['confirmed' => true, 'reason' => FrenchCount::format('lignes justes, opération de la Banque partagée avec %d autre(s) ticket(s)', count($partners))];
        }

        return ['confirmed' => true, 'reason' => $attached > 0 ? 'lignes justes, opération de la Banque retrouvée' : 'lignes justes, hors Banque'];
    }

    /**
     * Tente la confirmation et, si le ticket reste a relire, y note pourquoi (la remarque d'une
     * tentative precedente est remplacee).
     *
     * @param list<string> $held tickets (identifiants publics) dont l'appelant tient deja le verrou
     *
     * @return array{confirmed: bool, reason: string}
     */
    public function attemptAndNote(User $user, CourseReceipt $receipt, bool $outsideWithoutCard = false, array $held = []): array
    {
        $outcome = $this->attempt($user, $receipt, $outsideWithoutCard, $held);
        $notes = array_values(array_filter($receipt->getReadingNotes(), static fn (string $note): bool => !str_starts_with($note, self::NOTE_PREFIX)));
        if (!$outcome['confirmed']) {
            $notes[] = self::NOTE_PREFIX . ' : ' . $outcome['reason'] . '.';
        }
        $receipt->setReadingNotes($notes);

        return $outcome;
    }

    /**
     * Reprend un ticket charge plus tot (verification de tous les tickets a relire): il est verrouille et relu dans la
     * base avant la tentative, puis enregistre.
     *
     * Un ticket confirme, archive ou en cours de lecture entre-temps est laisse.
     *
     * @return array{confirmed: bool, reason: string}|null null quand le ticket n'est plus a relire ou qu'il est pris ailleurs
     */
    public function recheck(User $user, CourseReceipt $receipt): ?array
    {
        $lock = $this->queue->receiptLock($receipt->getPublicId());
        if (!$lock->acquire()) {
            return null;
        }
        $writes = $this->queue->receiptsWriteLock($user);
        try {
            if (!CourseQueue::waitFor($writes, 10.0)) {
                return null;
            }
            $this->entityManager->refresh($receipt);
            if (!$receipt->isPendingReview() || $receipt->isArchived()) {
                return null;
            }
            $outcome = $this->attemptAndNote($user, $receipt);
            $this->entityManager->flush();

            return $outcome;
        } finally {
            $writes->release();
            $lock->release();
        }
    }

    /**
     * @return list<array{kind:string, amount:string, account:string, operation:string}>|string les parties du paiement, ou la raison du refus
     */
    private function paymentRows(User $user, CourseReceipt $receipt, \DateTimeInterface $date, float $total, bool $outsideWithoutCard): array|string
    {
        $parts = [];
        foreach ($receipt->getDetectedPayments() as $payment) {
            if ((float) $payment['amount'] >= 0.005) {
                $parts[] = ['kind' => (string) $payment['kind'], 'amount' => round((float) $payment['amount'], 2), 'read' => true];
            }
        }
        if ($parts === []) {
            // Aucun moyen de paiement lu: une operation unique du montant du ticket le prouve tout autant.
            $parts[] = ['kind' => CourseParsedPayment::KIND_OTHER, 'amount' => $total, 'read' => false];
        }
        $sum = round(array_sum(array_map(static fn (array $part): float => $part['amount'], $parts)), 2);
        if (abs($sum - $total) >= 0.005) {
            return sprintf('les paiements lus font %s pour un total de %s', $this->euros($sum), $this->euros($total));
        }

        $first = $this->bankMatcher->firstOperationDate($user);
        $beforeBank = $first === null || \DateTimeImmutable::createFromInterface($date)->setTime(0, 0) < $first;
        if ($beforeBank && array_filter($parts, static fn (array $part): bool => !in_array($part['kind'], self::OUTSIDE_KINDS, true)) !== []) {
            // Rien dans la Banque ne peut prouver ce ticket (ou son annee est mal lue): il n'est pas confirme
            // d'office « hors Banque ». Regle en entier sans carte, il n'a rien a y chercher et passe plus bas.
            return $first === null
                ? 'la Banque ne contient encore aucune opération : rien ne peut le prouver'
                : sprintf('il est daté du %s, avant la première opération de la Banque (%s) : rien ne peut le prouver', $date->format('d/m/Y'), $first->format('d/m/Y'));
        }
        $rows = [];
        $used = [];
        $attached = 0;
        foreach ($parts as $part) {
            $outside = ['kind' => $part['kind'], 'amount' => (string) $part['amount'], 'account' => CourseReceiptReviewService::ACCOUNT_OUTSIDE, 'operation' => ''];
            if (in_array($part['kind'], self::OUTSIDE_KINDS, true)) {
                $rows[] = $outside;
                continue;
            }
            $found = [];
            foreach ($this->bankMatcher->candidates($user, null, $part['amount'], $date, $receipt) as $candidate) {
                $transaction = $candidate['transaction'];
                if ($candidate['proposed'] && $transaction->isReal() && $transaction->getAccount() !== null && !isset($used[$transaction->getPublicId()])) {
                    $found[] = $transaction;
                }
            }
            if ($found === []) {
                // L'operation existe mais un autre ticket la porte deja en entier: doublon probable.
                $taken = $this->bankMatcher->takenBy($user, $part['amount'], $date, $receipt)[0] ?? null;
                if ($taken !== null && $taken['receipts'] !== []) {
                    $other = $taken['receipts'][0];

                    return sprintf(
                        'doublon probable du ticket du %s%s, qui porte déjà l\'opération de %s du %s',
                        $other->getPurchaseDate()?->format('d/m/Y') ?? '?',
                        $other->getStore() !== null ? ' (' . $this->encryption->decrypt($other->getStore()->getEncryptedName()) . ')' : '',
                        $this->euros($part['amount']),
                        $taken['transaction']->getDate()->format('d/m/Y'),
                    );
                }
                // Seconde possibilite: une operation qui regle en une fois ce ticket et d'autres.
                $shared = array_values(array_filter(
                    $this->bankMatcher->sharedCandidates($user, $part['amount'], $date, $receipt, $this->bankMatcher->sharingPartners($user, $receipt)),
                    static fn (array $option): bool => $option['transaction']->isReal() && $option['transaction']->getAccount() !== null && !isset($used[$option['transaction']->getPublicId()]),
                ));
                if (count($shared) > 1) {
                    return sprintf('plusieurs rapprochements sont possibles entre ce ticket, d\'autres tickets à relire et les opérations de la Banque autour du %s : à vous de choisir', $date->format('d/m/Y'));
                }
                if (count($shared) === 1) {
                    if ($this->isOnAnotherAccount($receipt, $shared[0]['transaction'])) {
                        return self::OTHER_ACCOUNT;
                    }
                    $used[$shared[0]['transaction']->getPublicId()] = true;
                    ++$attached;
                    $this->partners = [...$this->partners, ...$shared[0]['partners']];
                    $rows[] = ['kind' => $part['read'] ? $part['kind'] : CourseParsedPayment::KIND_CARD, 'amount' => (string) $part['amount'], 'account' => (string) $shared[0]['transaction']->getAccount()?->getPublicId(), 'operation' => $shared[0]['transaction']->getPublicId()];
                    continue;
                }

                return sprintf('aucune opération de %s n\'a été trouvée dans la Banque autour du %s', $this->euros($part['amount']), $date->format('d/m/Y'));
            }
            if (count($found) > 1) {
                return sprintf('%d opérations de %s sont possibles autour du %s : à vous de choisir', count($found), $this->euros($part['amount']), $date->format('d/m/Y'));
            }
            if ($this->isOnAnotherAccount($receipt, $found[0])) {
                return self::OTHER_ACCOUNT;
            }
            $used[$found[0]->getPublicId()] = true;
            ++$attached;
            $rows[] = ['kind' => $part['read'] ? $part['kind'] : CourseParsedPayment::KIND_CARD, 'amount' => (string) $part['amount'], 'account' => (string) $found[0]->getAccount()?->getPublicId(), 'operation' => $found[0]->getPublicId()];
        }
        if ($attached === 0 && !$beforeBank && !$outsideWithoutCard) {
            return 'il est réglé sans carte : aucune opération de la Banque ne le prouve';
        }

        return $rows;
    }

    /** Vrai quand un compte a ete choisi a l'envoi du ticket et que l'operation est sur un autre. */
    private function isOnAnotherAccount(CourseReceipt $receipt, BankTransaction $transaction): bool
    {
        return $receipt->getAccount() !== null && $transaction->getAccount() !== $receipt->getAccount();
    }

    /**
     * @return list<array<string, string>>|string les lignes telles que l'ecran de relecture les enverrait, ou la raison du refus
     */
    private function lineRows(User $user, CourseReceipt $receipt, ?CourseStore $store): array|string
    {
        $fallback = null;
        $rows = [];
        $catalog = $this->productMatcher->buildCatalog($user);
        $labels = [];
        $matched = [];
        foreach ($receipt->getLines() as $index => $line) {
            $labels[$index] = trim($this->encryption->decrypt($line->getEncryptedRawLabel()));
            // Sans relecture, seule une correspondance sure est gardee (code-barres, libelle deja associe dans ce
            // magasin, nom identique): une ressemblance ne suffit pas a meler deux produits.
            $matched[$index] = $line->isProduct() ? $this->productMatcher->matchExact($user, $labels[$index], $catalog, $store, $line->getBarcode()) : null;
            // Un libelle que plusieurs articles se partagent (la bouteille et le pack): l'article ne peut pas etre
            // determine sans relecture.
            if ($line->isProduct() && $matched[$index] === null && $this->productMatcher->ambiguous($user, $labels[$index], $catalog, $store)) {
                return sprintf('plusieurs articles du catalogue portent le libellé « %s » : à vous de dire lequel a été acheté', $labels[$index]);
            }
        }
        // Les derniers prix des produits reconnus, lus en une fois (et relus a chaque ticket: le ticket
        // confirme juste avant a pu en ecrire).
        $this->priceCheck->prime($user, $matched);
        foreach ($receipt->getLines() as $index => $line) {
            $label = $labels[$index];
            $product = $matched[$index];
            $alert = $product !== null ? $this->priceAlert($user, $line, $product, $label) : null;
            if ($alert !== null) {
                return $alert;
            }
            // La categorie: celle du produit reconnu a coup sur, sinon celle que les mots du libelle proposent.
            $category = $product?->getCategory() ?? $this->categorySuggester->suggest($user, $label, $line->getKind());
            if ($category === null && $line->getKind() !== CourseReceiptLine::KIND_ADJUSTMENT) {
                $fallback ??= $this->fallbackCategory($user);
                if ($fallback === null) {
                    return 'une ligne n\'a pas de famille et la famille « Autres » n\'existe plus';
                }
                $category = $fallback;
            }
            $rows[] = [
                'rawLabel' => $label,
                'kind' => $line->getKind(),
                'category' => $category?->getPublicId() ?? '',
                'product' => $product?->getPublicId() ?? '',
                // Sans produit reconnu, le libelle du ticket devient le nom du produit.
                'newProductName' => $product === null ? $label : '',
                'quantity' => (string) $line->getQuantity(),
                'unit' => $line->getUnit(),
                'unitPrice' => $line->getUnitPrice() !== null ? (string) $line->getUnitPrice() : '',
                'lineTotal' => number_format($line->getLineTotal(), 2, '.', ''),
                'discount' => number_format($line->getDiscountAmount(), 2, '.', ''),
                'barcode' => (string) $line->getBarcode(),
            ];
        }

        return $rows;
    }

    /**
     * La raison de laisser le ticket a relire quand le prix lu d'une ligne declenche l'alerte de la relecture, sinon
     * null.
     */
    private function priceAlert(User $user, CourseReceiptLine $line, CourseProduct $product, string $label): ?string
    {
        $price = CoursePriceObservationWriter::ticketPrice($line->getQuantity(), $line->getUnitPrice(), $line->getLineTotal(), $line->getDiscountAmount());
        if ($price === null) {
            return null;
        }
        $check = $this->priceCheck->check($user, $product, (float) $price['unitPrice'], (string) $line->getUnit(), $label, CourseReceiptPriceCheck::own($line->getContentQuantity(), $line->getContentUnit(), $line->getUnitCount(), $line->getKeptQuantity(), $line->getKeptUnit()));
        if (!$check['alert']) {
            return null;
        }

        return sprintf(
            'le prix lu pour « %s » (%s) vaut %s fois le dernier prix connu (%s%s, le %s) : à vérifier',
            $label,
            $this->euros((float) $price['unitPrice']),
            rtrim(rtrim(FrenchNumber::decimal((float) ($check['ratio'] ?? 0)), '0'), ','),
            $this->euros((float) ($check['last'] ?? 0)),
            match ($check['unit'] ?? CourseProduct::UNIT_PIECE) {
                'kg' => ' le kilo',
                'l' => ' le litre',
                CourseProduct::UNIT_PIECE => '',
                default => ' ' . CourseUnits::per((string) $check['unit']),
            },
            (new \DateTimeImmutable((string) ($check['lastDate'] ?? 'today')))->format('d/m/Y'),
        );
    }

    private function fallbackCategory(User $user): ?CourseCategory
    {
        foreach ($this->categories->findActiveForUser($user) as $category) {
            if ($category->isCatchAll()) {
                return $category;
            }
        }

        return null;
    }

    /**
     * Raison d'une ligne d'article ou de consigne dont la quantite et le prix lus ne redonnent pas le montant; null quand toutes
     * tombent juste (CourseParsedLine::multiplies()). Au poids, le prix au kilo peut etre arrondi au centime: l'ecart admis suit la quantite.
     */
    private function mismatchedLine(CourseReceipt $receipt): ?string
    {
        foreach ($receipt->getLines() as $line) {
            $price = $line->getUnitPrice();
            if ($line->getKind() === CourseReceiptLine::KIND_ADJUSTMENT || $price === null) {
                continue;
            }
            $quantity = $line->getQuantity();
            $computed = round($quantity * $price, 2);
            $weighed = $line->getUnit() === CourseProduct::UNIT_KG;
            $gap = abs($computed - $line->getLineTotal());
            if ($weighed ? $gap <= max(0.02, $quantity * 0.005) + 0.0001 : ($quantity === 1.0 && $line->getUnit() === CourseProduct::UNIT_PIECE ? $gap < 0.005 : $gap <= 0.0201)) {
                continue;
            }

            return sprintf(
                'la ligne « %s » porte %s%s × %s, soit %s, pour un montant lu de %s%s',
                trim($this->encryption->decrypt($line->getEncryptedRawLabel())),
                rtrim(rtrim(FrenchNumber::decimal($quantity, 3), '0'), ','),
                $line->getUnit() === CourseProduct::UNIT_PIECE ? '' : ' ' . $line->getUnit(),
                $this->euros($price),
                $this->euros($computed),
                $this->euros($line->getLineTotal()),
                $line->getDiscountAmount() >= 0.005 ? ' avant remise' : '',
            );
        }

        return null;
    }

    /** @return array{confirmed: false, reason: string} */
    private function no(string $reason): array
    {
        return ['confirmed' => false, 'reason' => $reason];
    }

    private function euros(float $amount): string
    {
        return FrenchNumber::money($amount);
    }
}
