<?php

namespace App\Service\Course;

use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\BankTransactionManager;
use App\Service\FrenchCount;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ce qui suit un changement de classement: quand un produit change de famille, ses lignes des tickets
 * confirmes suivent et la repartition de leurs operations dans la Banque est refaite; quand le
 * rattachement d'une famille a une categorie de la Banque change par une commande, celle de ses tickets l'est
 * (reapplyFamilies). Pour une seule famille (familyReceipts, redoFamily), la repartition n'est refaite qu'a la demande.
 */
final class CourseProductCategoryFollower
{
    /** @var list<string> tickets que la Banque a refuse de repartir, ou que la commande laisse, a montrer apres reapplyFamilies() ou redoFamily() */
    private array $notices = [];

    public function __construct(
        private readonly CourseBankDistribution $distribution,
        private readonly CourseReceiptLineRepository $lineRepository,
        private readonly CourseReceiptRepository $receiptRepository,
        private readonly CourseAuditLogger $auditLogger,
        private readonly BankTransactionManager $transactionManager,
        private readonly CourseQueue $queue,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return list<string> */
    public function notices(): array
    {
        return $this->notices;
    }

    /**
     * Un produit a change de categorie: ses lignes des tickets confirmes suivent (celles qui portaient
     * encore l'ancienne categorie; une ligne classee autrement a la main est gardee), et la repartition
     * des operations de ces tickets est refaite. Sans cela, une depense rangee dans « À classer » y
     * resterait dans la Banque meme une fois le produit classe.
     * Une repartition retouchee dans la Banque est gardee, et celle d'une operation verifiee aussi sauf reponse
     * contraire: les lignes du ticket suivent, et sa page dit la difference.
     *
     * @param list<array{product: CourseProduct, from: ?CourseCategory}> $changes      produits deja reclasses, avec leur categorie d'avant
     * @param bool                                                       $redoVerified refaire aussi la repartition des operations verifiees: seulement sur confirmation explicite (verifiedReceipts())
     *
     * @return array{lines: int, receipts: int, kept: int, verified: int, failed: int, reason: ?string} lignes reclassees, tickets dont la repartition a ete refaite, tickets dont la repartition retouchee dans la Banque est gardee, operations verifiees dont la repartition est gardee alors que celle du ticket a change, tickets que la Banque a refuse de repartir (laisses comme avant) et la raison du premier refus
     */
    public function followProductCategories(User $user, array $changes, bool $redoVerified = false): array
    {
        return $this->locked($user, fn (): array => $this->follow($user, $changes, $redoVerified));
    }

    /**
     * Ce que followProductCategories() a laisse tel quel dans la Banque, en phrases a montrer: repartitions modifiees
     * dans la Banque, operations verifiees, repartitions que la Banque a refusees.
     *
     * @param array{kept: int, verified: int, failed: int, reason: ?string} $followed
     *
     * @return list<array{level: string, text: string}> level: « info » ou « warning »
     */
    public static function unfollowed(array $followed): array
    {
        $notices = [];
        if ($followed['kept'] > 0) {
            $notices[] = ['level' => 'info', 'text' => FrenchCount::format('%d ticket(s) : la répartition par catégorie de {son|leur} opération avait été modifiée dans la Banque, elle y est gardée telle quelle. La page du ticket montre la différence et permet de la refaire d\'après le ticket.', $followed['kept'])];
        }
        if ($followed['verified'] > 0) {
            $notices[] = ['level' => 'info', 'text' => FrenchCount::format('%d opération(s) vérifiée(s) {garde|gardent} {sa|leur} répartition par catégorie dans la Banque. La page du ticket montre la différence et permet de la refaire d\'après le ticket.', $followed['verified'])];
        }
        if ($followed['failed'] > 0) {
            $notices[] = ['level' => 'warning', 'text' => FrenchCount::format('%d ticket(s) confirmé(s) {n\'a|n\'ont} pas suivi : la Banque a refusé de refaire la répartition de {son|leur} opération (%s). {Ses|Leurs} lignes gardent leur catégorie d\'avant.', $followed['failed'], rtrim((string) $followed['reason'], '.'))];
        }

        return $notices;
    }

    /**
     * Ce qu'un changement de famille ferait aux tickets confirmes, avant de l'enregistrer: rien n'est ecrit.
     *
     * @param list<array{product: CourseProduct, from: ?CourseCategory, to: ?CourseCategory}> $changes
     *
     * @return array{receipts: int, verified: list<CourseReceipt>, operations: int} receipts: tickets confirmes dont une ligne changerait de famille; verified: ceux dont une operation verifiee serait repartie autrement; operations: nombre de ces operations
     */
    public function verifiedReceipts(User $user, array $changes): array
    {
        $moves = $this->moves($user, $changes);
        $receipts = [];
        foreach ($moves as [$line]) {
            $receipts[spl_object_id($line->getReceipt())] = $line->getReceipt();
        }
        $receipts = array_values(array_filter($receipts));
        $before = $this->verifiedShares($user, $receipts);
        try {
            foreach ($moves as [$line, , $to]) {
                $line->setCategory($to);
            }
            $changed = array_diff_key($this->changedShares($before, $this->verifiedShares($user, $receipts)), $this->distribution->retouched($receipts));
        } finally {
            foreach ($moves as [$line, $from]) {
                $line->setCategory($from);
            }
        }

        return ['receipts' => count($receipts), 'verified' => $this->carrying($receipts, $changed), 'operations' => count($changed)];
    }

    /**
     * @param list<array{product: CourseProduct, from: ?CourseCategory}> $changes
     *
     * @return array{lines: int, receipts: int, kept: int, verified: int, failed: int, reason: ?string}
     */
    private function follow(User $user, array $changes, bool $redoVerified): array
    {
        // Les lignes et les operations chargees avant l'attente du verrou peuvent avoir change.
        $this->receiptRepository->reloadWithOperations($this->lineRepository->confirmedReceiptIdsForProducts($user, array_column($changes, 'product')));
        $moves = $this->moves($user, array_map(static fn (array $change): array => $change + ['to' => $change['product']->getCategory()], $changes));
        if ($moves === []) {
            return ['lines' => 0, 'receipts' => 0, 'kept' => 0, 'verified' => 0, 'failed' => 0, 'reason' => null];
        }

        /** @var array<int, array{receipt: CourseReceipt, lines: list<array{0: CourseReceiptLine, 1: ?CourseCategory}>}> $touched */
        $touched = [];
        foreach ($moves as [$line, $from]) {
            $receipt = $line->getReceipt();
            if ($receipt !== null) {
                $touched[spl_object_id($receipt)] ??= ['receipt' => $receipt, 'lines' => []];
                $touched[spl_object_id($receipt)]['lines'][] = [$line, $from];
            }
        }
        $all = array_values(array_map(static fn (array $entry): CourseReceipt => $entry['receipt'], $touched));
        $retouched = $this->distribution->retouched($all);
        $verified = $redoVerified ? [] : array_diff_key($this->verifiedShares($user, $all), $retouched);
        foreach ($moves as [$line, , $to]) {
            $line->setCategory($to);
        }
        $lines = 0;
        $receipts = 0;
        $keptReceipts = 0;
        $failed = 0;
        $reason = null;
        $kept = $retouched + array_fill_keys(array_keys($verified), true);
        foreach ($touched as $entry) {
            try {
                $count = $this->distribution->reapplyCategories($user, $entry['receipt'], $kept);
                $lines += count($entry['lines']);
                $receipts += $count['done'] > 0 || $count['kept'] === 0 ? 1 : 0;
                $keptReceipts += $this->carrying([$entry['receipt']], $retouched) !== [] ? 1 : 0;
            } catch (\InvalidArgumentException|\DomainException $exception) {
                // La Banque refuse cette repartition (categorie archivee, operation archivee): les lignes de ce
                // ticket gardent leur famille d'avant, pour que le ticket et son operation disent la meme chose.
                foreach ($entry['lines'] as [$line, $previous]) {
                    $line->setCategory($previous);
                }
                try {
                    $this->distribution->reapplyCategories($user, $entry['receipt'], $kept);
                } catch (\InvalidArgumentException|\DomainException) {
                    // Deja refusee avant ce changement: rien de plus a rendre.
                }
                ++$failed;
                $reason ??= $exception->getMessage();
            }
        }
        $left = count($verified !== [] ? $this->changedShares($verified, $this->verifiedShares($user, $all)) : []);
        if ($lines > 0) {
            $this->auditLogger->record($user, 'courses.product.recategorize', 'course_product', $changes[0]['product']->getPublicId(), ['products' => count($changes), 'lines' => $lines, 'receipts' => $receipts] + ($left > 0 ? ['verified_kept' => $left] : []));
        }

        return ['lines' => $lines, 'receipts' => $receipts, 'kept' => $keptReceipts, 'verified' => $left, 'failed' => $failed, 'reason' => $reason];
    }

    /**
     * Lignes des tickets confirmes qui suivent un changement de famille: celles qui portent encore la famille d'avant.
     *
     * @param list<array{product: CourseProduct, from: ?CourseCategory, to: ?CourseCategory}> $changes
     *
     * @return list<array{0: CourseReceiptLine, 1: ?CourseCategory, 2: CourseCategory}> ligne, famille d'avant, famille d'apres
     */
    private function moves(User $user, array $changes): array
    {
        $byProduct = [];
        $products = [];
        foreach ($changes as $change) {
            if ($change['product']->getId() !== null && $change['to'] !== null && $change['to'] !== $change['from']) {
                $byProduct[$change['product']->getId()] = $change;
                $products[] = $change['product'];
            }
        }
        $moves = [];
        foreach ($products === [] ? [] : $this->lineRepository->findConfirmedForProducts($user, $products) as $line) {
            $change = $byProduct[$line->getProduct()?->getId()] ?? null;
            if ($change !== null && $change['to'] !== null && $line->getReceipt() !== null && $line->getCategory() === $change['from']) {
                $moves[] = [$line, $change['from'], $change['to']];
            }
        }

        return $moves;
    }

    /**
     * Repartition que donnent les tickets a chacune de leurs operations verifiees, avec leurs lignes telles qu'elles
     * sont en memoire.
     *
     * @param list<CourseReceipt> $receipts
     *
     * @return array<int, array<string, float>> par identifiant d'operation; vide quand elle est celle de la Banque ou indeterminee
     */
    private function verifiedShares(User $user, array $receipts): array
    {
        $shares = [];
        foreach ($receipts as $receipt) {
            foreach ($receipt->getPayments() as $payment) {
                $transaction = $payment->getBankTransaction();
                if ($transaction !== null && !$transaction->isArchived() && !$transaction->isTransfer() && $this->transactionManager->isLocked($transaction)) {
                    $shares[(int) $transaction->getId()] ??= $this->distribution->difference($user, $transaction, $receipt)['receipt'] ?? [];
                }
            }
        }

        return $shares;
    }

    /**
     * Operations dont la repartition donnee par les tickets change et n'est plus celle de la Banque.
     *
     * @param array<int, array<string, float>> $before
     * @param array<int, array<string, float>> $after
     *
     * @return array<int, true>
     */
    private function changedShares(array $before, array $after): array
    {
        $changed = [];
        foreach ($after as $id => $shares) {
            if ($shares !== [] && array_key_exists($id, $before) && $shares != $before[$id]) {
                $changed[$id] = true;
            }
        }

        return $changed;
    }

    /**
     * @param list<CourseReceipt> $receipts
     * @param array<int, true>    $operations par identifiant
     *
     * @return list<CourseReceipt> ceux qui portent une de ces operations
     */
    private function carrying(array $receipts, array $operations): array
    {
        return array_values(array_filter($receipts, static function (CourseReceipt $receipt) use ($operations): bool {
            foreach ($receipt->getPayments() as $payment) {
                if (isset($operations[(int) $payment->getBankTransaction()?->getId()])) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Ecrit et enregistre sous le verrou des ecritures de tickets du compte: une confirmation ou une correction faite
     * au meme moment n'ecrit pas la meme repartition. Un verrou reste pris n'annule pas un changement de famille deja
     * enregistre: apres l'attente, le travail est fait quand meme.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function locked(User $user, callable $work): mixed
    {
        $lock = $this->queue->receiptsWriteLock($user);
        CourseQueue::waitFor($lock, 10.0);
        try {
            // Ecrit d'abord ce qui est en attente: la relecture faite par ce travail le perdrait.
            $this->entityManager->flush();
            $result = $work();
            $this->entityManager->flush();

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Tickets confirmes d'une famille dont une operation n'a pas, dans la Banque, la repartition que donnent leurs
     * lignes: le rattachement de la famille a change depuis qu'elle a ete ecrite. Lecture seule; le rattachement lu est
     * celui de l'entite, meme pas encore enregistre.
     *
     * @return array{redo: list<CourseReceipt>, byHand: list<CourseReceipt>, verified: list<CourseReceipt>} redo: repartition qui peut etre refaite; byHand: modifiee dans la Banque; verified: operation verifiee (ces deux-la ne sont jamais refaites par redoFamily())
     */
    public function familyReceipts(User $user, CourseCategory $family): array
    {
        $found = ['redo' => [], 'byHand' => [], 'verified' => []];
        foreach ($this->receiptRepository->findConfirmedForFamily($user, $family) as $receipt) {
            $kinds = [];
            foreach ($receipt->getPayments() as $payment) {
                $transaction = $payment->getBankTransaction();
                $difference = $transaction === null || $transaction->isArchived() ? null : $this->distribution->difference($user, $transaction, $receipt);
                if ($transaction !== null && $difference !== null) {
                    $kinds[$this->transactionManager->isLocked($transaction) ? 'verified' : ($difference['retouched'] ? 'byHand' : 'redo')] = true;
                }
            }
            foreach (['redo', 'byHand', 'verified'] as $kind) {
                if (isset($kinds[$kind])) {
                    $found[$kind][] = $receipt;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * Refait, a la demande, la repartition des tickets « redo » de familyReceipts(). Une repartition modifiee dans la
     * Banque et une operation verifiee sont laissees telles quelles. Le rattachement de la famille est deja enregistre.
     *
     * @return int nombre de tickets dont la repartition a ete refaite; ceux que la Banque a refuses sont dans notices()
     */
    public function redoFamily(User $user, CourseCategory $family): int
    {
        return $this->locked($user, fn (): int => $this->redo($user, $family));
    }

    private function redo(User $user, CourseCategory $family): int
    {
        $this->notices = [];
        $count = 0;
        $this->entityManager->refresh($family);
        $this->reloadFamily($user, $family);
        $receipts = $this->familyReceipts($user, $family)['redo'];
        $kept = $this->distribution->retouched($receipts);
        foreach ($receipts as $receipt) {
            foreach ($receipt->getPayments() as $payment) {
                $transaction = $payment->getBankTransaction();
                if ($transaction !== null && $this->transactionManager->isLocked($transaction)) {
                    $kept[(int) $transaction->getId()] = true;
                }
            }
        }
        foreach ($receipts as $receipt) {
            try {
                $count += $this->distribution->reapplyCategories($user, $receipt, $kept)['done'] > 0 ? 1 : 0;
            } catch (\InvalidArgumentException|\DomainException $exception) {
                $this->notices[] = $this->refused($receipt, $exception->getMessage());
            }
        }
        if ($count > 0) {
            $this->auditLogger->record($user, 'courses.category.redo_splits', 'course_category', $family->getPublicId(), ['receipts' => $count]);
        }

        return $count;
    }

    /** Relit les tickets confirmes de cette famille et leurs operations, charges peut-etre avant l'attente du verrou. */
    private function reloadFamily(User $user, CourseCategory $family): void
    {
        $this->receiptRepository->reloadWithOperations(array_map(static fn (CourseReceipt $receipt): int => (int) $receipt->getId(), $this->receiptRepository->findConfirmedForFamily($user, $family)));
    }

    private function refused(CourseReceipt $receipt, string $reason): string
    {
        return sprintf('Ticket du %s (%s) : répartition laissée telle quelle dans la Banque. %s', $receipt->getPurchaseDate()?->format('d/m/Y') ?? '?', FrenchNumber::money($receipt->getTotalAmount()), $reason);
    }

    /**
     * Refait la repartition des tickets confirmes des familles qui viennent d'etre rattachees a une autre categorie de
     * la Banque sans confirmation interactive (app:courses:remap-categories): sans cela, les operations deja ecrites
     * garderaient l'ancienne categorie. Trois repartitions sont laissees telles quelles et annoncees dans notices():
     * celle modifiee dans la Banque, celle d'une operation verifiee, et celle qui ne suivait deja plus le rattachement
     * precedent (gardee lors d'un changement anterieur, ou categorie choisie pour le ticket).
     *
     * @param list<array{family: CourseCategory, previous: ?BankCategory}> $changes familles deja rattachees, avec leur categorie d'avant
     *
     * @return int nombre de tickets dont la repartition a ete refaite; ceux que la Banque a refuses sont dans notices()
     */
    public function reapplyFamilies(User $user, array $changes): int
    {
        return $this->locked($user, fn (): int => $this->reapply($user, $changes));
    }

    /** @param list<array{family: CourseCategory, previous: ?BankCategory}> $changes */
    private function reapply(User $user, array $changes): int
    {
        $this->notices = [];
        $receipts = [];
        foreach ($changes as $change) {
            $this->reloadFamily($user, $change['family']);
            foreach ($this->receiptRepository->findConfirmedForFamily($user, $change['family']) as $receipt) {
                $receipts[(int) $receipt->getId()] = $receipt;
            }
        }
        $retouched = $this->distribution->retouched($receipts);
        $verified = [];
        $behind = [];
        $now = array_map(static fn (array $change): ?BankCategory => $change['family']->getParentCategory(), $changes);
        try {
            foreach ($changes as $change) {
                $change['family']->setParentCategory($change['previous']);
            }
            foreach ($receipts as $receipt) {
                foreach ($receipt->getPayments() as $payment) {
                    $transaction = $payment->getBankTransaction();
                    if ($transaction === null || $transaction->isArchived()) {
                        continue;
                    }
                    if ($this->transactionManager->isLocked($transaction)) {
                        $verified[(int) $transaction->getId()] = true;
                    } elseif ($this->distribution->differs($user, $transaction, $receipt)) {
                        $behind[(int) $transaction->getId()] = true;
                    }
                }
            }
        } finally {
            foreach ($changes as $index => $change) {
                $change['family']->setParentCategory($now[$index]);
            }
        }
        $kept = $retouched + $verified + $behind;
        $count = 0;
        foreach ($receipts as $receipt) {
            try {
                $count += $this->distribution->reapplyCategories($user, $receipt, $kept)['done'] > 0 ? 1 : 0;
            } catch (\InvalidArgumentException|\DomainException $exception) {
                // Un ticket que la Banque refuse de repartir n'arrete pas les autres: il est signale.
                $this->notices[] = $this->refused($receipt, $exception->getMessage());
            }
            foreach ($receipt->getPayments() as $payment) {
                $transaction = $payment->getBankTransaction();
                $id = (int) $transaction?->getId();
                if ($transaction !== null && isset($kept[$id]) && $this->distribution->difference($user, $transaction, $receipt) !== null) {
                    $this->notices[] = sprintf(
                        'Ticket du %s (%s) : %s. La page du ticket permet de la refaire.',
                        $receipt->getPurchaseDate()?->format('d/m/Y') ?? '?',
                        FrenchNumber::money($receipt->getTotalAmount()),
                        match (true) {
                            isset($retouched[$id]) => 'la répartition de son opération a été modifiée dans la Banque, elle est gardée telle quelle',
                            isset($verified[$id]) => 'son opération est vérifiée dans la Banque, sa répartition est gardée telle quelle',
                            default => 'la répartition de son opération ne suivait déjà plus cette famille, elle est gardée telle quelle',
                        },
                    );
                    break;
                }
            }
        }

        return $count;
    }
}
