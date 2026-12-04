<?php

namespace App\Service\Course;

use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Model\CourseParsedPayment;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Confirme sans relecture un ticket "sûr". Un ticket est sûr quand tout ceci est vrai:
 *  - sa date et son total ont ete lus, et ses lignes tombent juste avec ce total;
 *  - les paiements lus font le total;
 *  - chaque paiement par carte retrouve UNE SEULE operation reelle de la Banque, du meme montant, autour
 *    de la date, tous comptes confondus: c'est elle qui prouve le ticket, et il lui est rattache;
 *    a defaut d'operation de ce montant, une seule operation qui regle en une fois ce ticket et un ou
 *    plusieurs autres tickets a relire de la meme enseigne, a un jour d'ecart au plus (deux commandes
 *    retirees ensemble): les tickets se partagent alors l'operation;
 *  - aucun autre ticket deja confirme ne lui ressemble (meme enseigne, meme total, a trois jours pres);
 *  - son magasin est reconnu a coup sûr (en-tete deja associe, ou meme nom): un nom lu mais inconnu
 *    (« L1DL ») ne cree plus de magasin sans relecture;
 *  - aucun prix lu ne declenche l'alerte de la relecture (prix au moins double ou au plus moitie du
 *    dernier prix connu du produit, App\Service\Course\CourseReceiptPriceCheck).
 * Un ticket date d'avant la premiere operation de la Banque (ou une Banque vide, ou une annee mal lue)
 * n'a rien pour le prouver: il reste a relire, sauf s'il est regle en entier par des moyens qui ne
 * passent par aucun compte (especes, titres-restaurant, bon d'achat, cagnotte); celui-la est confirme
 * "hors Banque" (le catalogue et les prix sont remplis, rien n'est ecrit dans la Banque).
 * Ces trois dernieres regles datent du 04/12/2026 (docs/audit-courses.md, section 16).
 *
 * Les lignes sont confirmees telles qu'elles ont ete lues: chaque ligne sans produit reconnu cree un
 * produit qui porte le libelle du ticket; une ligne sans categorie proposee va dans "Autres".
 * Tout autre ticket reste "a relire", avec la raison.
 */
final class CourseReceiptAutoConfirmer
{
    /** Debut de la remarque laissee sur un ticket qui reste a relire. */
    public const NOTE_PREFIX = 'Non confirmé sans relecture';

    /** @var list<CourseReceipt> tickets qui partagent l'operation choisie par la tentative en cours */
    private array $partners = [];

    /** Moyens de paiement qui ne passent par aucun compte: toujours "hors Banque". */
    private const OUTSIDE_KINDS = [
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
    ) {
    }

    /**
     * Tente la confirmation. Ne leve rien: un ticket qui n'est pas sûr reste a relire.
     *
     * @param bool $outsideWithoutCard confirmer aussi un ticket regle sans aucune carte (especes, bon d'achat)
     *
     * @return array{confirmed: bool, reason: string} la raison est une phrase a montrer telle quelle
     */
    public function attempt(User $user, CourseReceipt $receipt, bool $outsideWithoutCard = false): array
    {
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
            return $this->no(sprintf('ses lignes font %s € pour un total lu de %s €', $this->euros($paid), $this->euros($total)));
        }
        // Le magasin: celui que l'en-tete designe a coup sûr. Une ressemblance ("Auchan" et "Auchan Drive")
        // ne suffit pas, et un nom inconnu ne cree plus de magasin sans relecture (voir plus bas).
        $storeGuess = trim($this->encryption->decrypt($receipt->getEncryptedStoreNameGuess()));
        if ($storeGuess === '') {
            return $this->no('le magasin n\'a pas été reconnu');
        }
        $store = $this->storeMatcher->matchExact($user, $storeGuess);
        $duplicate = $this->receipts->findPossibleDuplicates($user, $receipt, true)[0] ?? null;
        if ($duplicate !== null) {
            return $this->no(sprintf('il ressemble à un ticket déjà confirmé (même enseigne, %s € le %s) : doublon possible', $this->euros($duplicate->getTotalAmount()), $duplicate->getPurchaseDate()?->format('d/m/Y') ?? '?'));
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
            $this->reviewService->confirm($user, $receipt, $store?->getPublicId(), $storeGuess, $date, $rows, $payments, $total);
        } catch (\InvalidArgumentException|\DomainException $exception) {
            return $this->no(lcfirst(rtrim($exception->getMessage(), '.')));
        }
        $receipt->setAutoConfirmedAt(new \DateTime());
        $attached = count(array_filter($payments, static fn (array $row): bool => $row['account'] !== CourseReceiptReviewService::ACCOUNT_OUTSIDE));
        $partners = $this->partners;
        $this->auditLogger->record($user, 'courses.receipt.auto_confirm', 'course_receipt', $receipt->getPublicId(), ['attached' => $attached, 'shared' => count($partners)]);

        // Operation partagee: les autres tickets de la combinaison y trouvent maintenant exactement leur
        // montant; ils sont confirmes dans la foulee.
        if ($partners !== []) {
            $this->entityManager->flush();
            foreach ($partners as $partner) {
                if ($partner->isPendingReview()) {
                    $this->attemptAndNote($user, $partner, $outsideWithoutCard);
                    $this->entityManager->flush();
                }
            }

            return ['confirmed' => true, 'reason' => sprintf('lignes justes, opération de la Banque partagée avec %d autre(s) ticket(s)', count($partners))];
        }

        return ['confirmed' => true, 'reason' => $attached > 0 ? 'lignes justes, opération de la Banque retrouvée' : 'lignes justes, hors Banque'];
    }

    /**
     * Tente la confirmation et, si le ticket reste a relire, y note pourquoi (la remarque d'une
     * tentative precedente est remplacee).
     *
     * @return array{confirmed: bool, reason: string}
     */
    public function attemptAndNote(User $user, CourseReceipt $receipt, bool $outsideWithoutCard = false): array
    {
        $outcome = $this->attempt($user, $receipt, $outsideWithoutCard);
        $notes = array_values(array_filter($receipt->getReadingNotes(), static fn (string $note): bool => !str_starts_with($note, self::NOTE_PREFIX)));
        if (!$outcome['confirmed']) {
            $notes[] = self::NOTE_PREFIX . ' : ' . $outcome['reason'] . '.';
        }
        $receipt->setReadingNotes($notes);

        return $outcome;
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
            return sprintf('les paiements lus font %s € pour un total de %s €', $this->euros($sum), $this->euros($total));
        }

        $first = $this->bankMatcher->firstOperationDate($user);
        $beforeBank = $first === null || \DateTimeImmutable::createFromInterface($date)->setTime(0, 0) < $first;
        if ($beforeBank && array_filter($parts, static fn (array $part): bool => !in_array($part['kind'], self::OUTSIDE_KINDS, true)) !== []) {
            // Rien dans la Banque ne peut prouver ce ticket (ou son annee est mal lue): il n'est plus confirme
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
                        'doublon probable du ticket du %s%s, qui porte déjà l\'opération de %s € du %s',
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
                    $used[$shared[0]['transaction']->getPublicId()] = true;
                    ++$attached;
                    $this->partners = [...$this->partners, ...$shared[0]['partners']];
                    $rows[] = ['kind' => $part['read'] ? $part['kind'] : CourseParsedPayment::KIND_CARD, 'amount' => (string) $part['amount'], 'account' => (string) $shared[0]['transaction']->getAccount()?->getPublicId(), 'operation' => $shared[0]['transaction']->getPublicId()];
                    continue;
                }

                return sprintf('aucune opération de %s € n\'a été trouvée dans la Banque autour du %s', $this->euros($part['amount']), $date->format('d/m/Y'));
            }
            if (count($found) > 1) {
                return sprintf('%d opérations de %s € sont possibles autour du %s : à vous de choisir', count($found), $this->euros($part['amount']), $date->format('d/m/Y'));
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
            // Sans relecture, seule une correspondance sûre est gardee (code-barres, libelle deja associe
            // dans ce magasin, nom identique): une ressemblance ne suffit pas a meler deux produits.
            $matched[$index] = $line->isProduct() ? $this->productMatcher->matchExact($user, $labels[$index], $catalog, $store, $line->getBarcode()) : null;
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
            // La categorie: celle du produit reconnu a coup sûr, sinon celle que les mots du libelle proposent.
            $category = $product?->getCategory() ?? $this->categorySuggester->suggest($user, $label, $line->getKind());
            if ($category === null && $line->getKind() !== CourseReceiptLine::KIND_ADJUSTMENT) {
                $fallback ??= $this->fallbackCategory($user);
                if ($fallback === null) {
                    return 'une ligne n\'a pas de catégorie et la catégorie « Autres » n\'existe plus';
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

    /** La raison de laisser le ticket a relire quand le prix lu d'une ligne declenche l'alerte de la relecture, sinon null. */
    private function priceAlert(User $user, CourseReceiptLine $line, CourseProduct $product, string $label): ?string
    {
        $price = CoursePriceObservationWriter::ticketPrice($line->getQuantity(), $line->getUnitPrice(), $line->getLineTotal(), $line->getDiscountAmount());
        if ($price === null) {
            return null;
        }
        $check = $this->priceCheck->check($user, $product, (float) $price['unitPrice'], (string) $line->getUnit(), $label);
        if (!$check['alert']) {
            return null;
        }

        return sprintf(
            'le prix lu pour « %s » (%s €) vaut %s fois le dernier prix connu (%s €%s, le %s) : à vérifier',
            $label,
            $this->euros((float) $price['unitPrice']),
            rtrim(rtrim(number_format((float) ($check['ratio'] ?? 0), 2, ',', ' '), '0'), ','),
            $this->euros((float) ($check['last'] ?? 0)),
            in_array($check['unit'] ?? '', ['kg', 'l'], true) ? ' le ' . ($check['unit'] === 'kg' ? 'kilo' : 'litre') : '',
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

    /** @return array{confirmed: false, reason: string} */
    private function no(string $reason): array
    {
        return ['confirmed' => false, 'reason' => $reason];
    }

    private function euros(float $amount): string
    {
        return number_format($amount, 2, ',', ' ');
    }
}
