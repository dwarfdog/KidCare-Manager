<?php

namespace App\Service;

use App\Entity\BankTransaction;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Model\BankIncomingLine;
use App\Repository\CourseStoreRepository;
use App\Service\Course\CourseChains;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Repartit les operations connues entre les lignes d'un releve: l'enseigne d'abord, puis la date la plus proche.
 *
 * La repartition porte sur tout le releve, et ne depend pas de l'ordre du fichier. Une operation n'est donnee qu'a une
 * ligne. Entre deux repartitions possibles, celle retenue a, dans cet ordre:
 *  1. le plus de lignes dont le libelle nomme le magasin de leur operation;
 *  2. le plus de lignes rapprochees;
 *  3. le plus de lignes sans ecart de date, puis d'un jour, puis de deux jours, etc.
 */
final class BankStatementMatcher
{
    /** Abreviations des enseignes dans les libelles des banques. */
    private const ABBREVIATIONS = ['itm' => 'intermarche', 'crf' => 'carrefour', 'mpx' => 'monoprix'];
    /** Mots communs a plusieurs enseignes: a eux seuls, ils n'en nomment aucune. */
    private const COMMON = ['super', 'hyper', 'marche', 'market', 'supermarche', 'hypermarche', 'express', 'drive', 'halle', 'halles', 'grand', 'grande', 'maison', 'magasin', 'magasins',
        'boulangerie', 'boucherie', 'pharmacie', 'epicerie', 'fromagerie', 'librairie', 'courses', 'systeme', 'primeur', 'station'];
    /** Longueur a partir de laquelle un debut de mot (« CARREF ») suffit a reconnaitre une enseigne. */
    private const CUT_LENGTH = 5;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseStoreRepository $stores,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /**
     * Noms de magasin de chaque operation: ceux de ses tickets, et ceux des magasins connus que son propre libelle
     * nomme. "label" est ce libelle, qui compte aussi en entier (« EDF » dans « PRLV EDF »).
     *
     * @param list<BankTransaction> $operations
     *
     * @return array<int, array{shops: list<array{chain: string, name: string}>, label: string}> par spl_object_id
     */
    public function names(User $user, array $operations): array
    {
        if ($operations === []) {
            return [];
        }
        $names = [];
        foreach ($operations as $operation) {
            $names[spl_object_id($operation)] = ['shops' => [], 'label' => $this->encryption->decrypt($operation->getEncryptedLabel())];
        }
        $payments = $this->entityManager->createQuery(sprintf('SELECT p, r, s FROM %s p JOIN p.receipt r JOIN r.store s WHERE p.bankTransaction IN (:operations)', CourseReceiptPayment::class))
            ->setParameter('operations', $operations)
            ->getResult();
        foreach ($payments as $payment) {
            $operation = $payment->getBankTransaction();
            $store = $payment->getReceipt()?->getStore();
            if ($operation !== null && $store !== null && isset($names[spl_object_id($operation)])) {
                $names[spl_object_id($operation)]['shops'][] = $this->shop($store);
            }
        }
        $known = array_map($this->shop(...), $this->stores->findActiveForUser($user));
        foreach ($names as &$name) {
            foreach ($known as $shop) {
                if (self::namesShop($name['label'], $shop)) {
                    $name['shops'][] = $shop;
                }
            }
        }

        return $names;
    }

    /** @param array{shops: list<array{chain: string, name: string}>, label: string} $names */
    public static function isNamed(string $statementLabel, array $names): bool
    {
        foreach ($names['shops'] as $shop) {
            if (self::namesShop($statementLabel, $shop)) {
                return true;
            }
        }
        $label = CourseChains::fold($names['label']);

        return strlen($label) >= 3 && !in_array($label, self::COMMON, true) && self::contains(self::words($statementLabel), $label);
    }

    /**
     * Vrai quand un libelle de banque nomme ce magasin, accents, majuscules et ponctuation mis a part: l'enseigne en
     * entier (« E.LECLERC », « LECLERC », « SUPER U », « LIDL1234 »), abregee (« ITM ») ou coupee (« CARREF »), ou le nom
     * du magasin en entier.
     *
     * @param array{chain: string, name: string} $shop
     */
    public static function namesShop(string $label, array $shop): bool
    {
        $words = self::words($label);
        $name = CourseChains::fold($shop['name']);
        if (strlen($name) >= 3 && !in_array($name, self::COMMON, true) && self::contains($words, $name)) {
            return true;
        }
        $chainWords = self::words(CourseChains::canonical($shop['chain']));
        $chain = implode('', $chainWords);
        if ($chain === '' || in_array($chain, self::COMMON, true)) {
            return false;
        }
        $keys = in_array($chain, ['u', 'systemeu', 'magasinsu'], true) ? ['superu', 'hyperu', 'uexpress', 'marcheu', 'systemeu'] : [$chain];
        // « E.Leclerc » s'ecrit aussi « LECLERC ».
        if (count($chainWords) > 1 && strlen($chainWords[0]) === 1 && strlen($chain) > 4) {
            $keys[] = substr($chain, 1);
        }
        foreach ($keys as $key) {
            if (strlen($key) >= 2 && self::contains($words, $key)) {
                return true;
            }
            foreach ($words as $word) {
                $word = self::ABBREVIATIONS[$word] ?? $word;
                if (strlen($word) >= self::CUT_LENGTH && !in_array($word, self::COMMON, true) && str_starts_with($key, $word)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Ecart en jours entre une ligne et une operation. */
    public static function gap(BankIncomingLine $line, BankTransaction $operation): int
    {
        return abs((int) $line->date->setTime(0, 0)->diff(\DateTimeImmutable::createFromInterface($operation->getDate())->setTime(0, 0))->format('%r%a'));
    }

    /**
     * Operations possibles d'une ligne, dans l'ordre de preference.
     *
     * @param list<BankTransaction>                                                                 $operations
     * @param array<int, array{shops: list<array{chain: string, name: string}>, label: string}> $names
     *
     * @return list<array{operation: BankTransaction, gap: int, named: bool}>
     */
    public static function options(BankIncomingLine $line, array $operations, array $names): array
    {
        $options = [];
        foreach ($operations as $operation) {
            $options[] = ['operation' => $operation, 'gap' => self::gap($line, $operation), 'named' => self::isNamed($line->label, $names[spl_object_id($operation)] ?? ['shops' => [], 'label' => ''])];
        }
        usort($options, static fn (array $a, array $b): int => [$b['named'], $a['gap'], $a['operation']->getDate()->format('Y-m-d'), $a['operation']->getId()] <=> [$a['named'], $b['gap'], $b['operation']->getDate()->format('Y-m-d'), $b['operation']->getId()]);

        return $options;
    }

    /**
     * Operation donnee a chaque ligne.
     *
     * @param array<int, list<array{operation: BankTransaction, gap: int, named: bool}>> $options operations possibles de chaque ligne
     * @param array<int, BankIncomingLine>                                                $lines
     *
     * @return array<int, BankTransaction> lignes servies seulement
     */
    public static function assign(array $options, array $lines): array
    {
        $options = array_filter($options);
        // L'ordre du fichier ne departage pas deux repartitions egales.
        uksort($options, static fn (int $a, int $b): int => [$lines[$a]->date, BankTransactionFinder::normalize($lines[$a]->label), $a] <=> [$lines[$b]->date, BankTransactionFinder::normalize($lines[$b]->label), $b]);
        $result = [];
        foreach (self::groups($options) as $group) {
            $result += self::best(array_intersect_key($options, $group));
        }

        return $result;
    }

    /**
     * Lignes reliees entre elles par une operation possible commune: chaque groupe se repartit a part.
     *
     * @param array<int, list<array{operation: BankTransaction, gap: int, named: bool}>> $options
     *
     * @return list<array<int, true>>
     */
    private static function groups(array $options): array
    {
        $byOperation = [];
        foreach ($options as $line => $list) {
            foreach ($list as $option) {
                $byOperation[spl_object_id($option['operation'])][] = $line;
            }
        }
        $groups = $seen = [];
        foreach (array_keys($options) as $first) {
            if (isset($seen[$first])) {
                continue;
            }
            $group = [];
            $queue = [$first];
            $seen[$first] = true;
            while ($queue !== []) {
                $line = array_pop($queue);
                $group[$line] = true;
                foreach ($options[$line] as $option) {
                    foreach ($byOperation[spl_object_id($option['operation'])] as $other) {
                        if (!isset($seen[$other])) {
                            $seen[$other] = true;
                            $queue[] = $other;
                        }
                    }
                }
            }
            $groups[] = $group;
        }

        return $groups;
    }

    /**
     * Meilleure repartition d'un groupe: le meilleur echange est applique tant qu'il en existe un. Le poids d'une
     * repartition est une suite de nombres comparee dans l'ordre (lignes nommees, lignes servies, lignes a 0 jour, a 1
     * jour, etc.).
     *
     * @param array<int, list<array{operation: BankTransaction, gap: int, named: bool}>> $options
     *
     * @return array<int, BankTransaction>
     */
    private static function best(array $options): array
    {
        $operations = $weights = [];
        $longest = max(array_map(static fn (array $list): int => max(array_column($list, 'gap')), $options));
        $zero = array_fill(0, $longest + 3, 0);
        foreach ($options as $line => $list) {
            foreach ($list as $option) {
                $id = spl_object_id($option['operation']);
                $operations[$id] = $option['operation'];
                $weight = $zero;
                $weight[0] = (int) $option['named'];
                $weight[1] = $weight[$option['gap'] + 2] = 1;
                $weights[$line][$id] = $weight;
            }
        }
        $lineOf = $operationOf = [];
        while (true) {
            // Meilleur gain pour atteindre chaque operation depuis une ligne sans operation.
            $gain = $from = [];
            $sources = [];
            foreach ($weights as $line => $list) {
                if (!isset($operationOf[$line])) {
                    $sources[$line] = $zero;
                }
            }
            while ($sources !== []) {
                $next = [];
                foreach ($sources as $line => $base) {
                    foreach ($weights[$line] as $id => $weight) {
                        if (($operationOf[$line] ?? null) === $id) {
                            continue;
                        }
                        $value = self::sum($base, $weight, 1);
                        if (isset($gain[$id]) && ($value <=> $gain[$id]) <= 0) {
                            continue;
                        }
                        $gain[$id] = $value;
                        $from[$id] = $line;
                        if (isset($lineOf[$id])) {
                            // La ligne deja servie peut prendre une autre operation.
                            $next[$lineOf[$id]] = self::sum($value, $weights[$lineOf[$id]][$id], -1);
                        }
                    }
                }
                $sources = $next;
            }
            $end = null;
            foreach ($gain as $id => $value) {
                if (!isset($lineOf[$id]) && ($value <=> $zero) > 0 && ($end === null || ($value <=> $gain[$end]) > 0)) {
                    $end = $id;
                }
            }
            if ($end === null) {
                break;
            }
            while ($end !== null) {
                $line = $from[$end];
                $previous = $operationOf[$line] ?? null;
                $operationOf[$line] = $end;
                $lineOf[$end] = $line;
                $end = $previous;
            }
        }

        return array_map(static fn (int $id): BankTransaction => $operations[$id], $operationOf);
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     *
     * @return list<int>
     */
    private static function sum(array $a, array $b, int $sign): array
    {
        foreach ($b as $rank => $value) {
            $a[$rank] += $sign * $value;
        }

        return $a;
    }

    /** @return array{chain: string, name: string} */
    private function shop(CourseStore $store): array
    {
        return ['chain' => trim((string) $store->getChain()), 'name' => $this->encryption->decrypt($store->getEncryptedName())];
    }

    /** @return list<string> mots sans accent ni majuscule */
    private static function words(string $text): array
    {
        return array_values(array_filter(array_map(CourseChains::fold(...), preg_split('/[^\p{L}\p{N}]+/u', $text) ?: []), static fn (string $word): bool => $word !== ''));
    }

    /**
     * Vrai quand des mots qui se suivent forment ce nom, avec ou sans espace, le dernier pouvant porter un numero.
     *
     * @param list<string> $words
     */
    private static function contains(array $words, string $key): bool
    {
        foreach (array_keys($words) as $start) {
            $joined = '';
            for ($end = $start; $end < count($words) && strlen($joined) < strlen($key); ++$end) {
                $joined .= $words[$end];
            }
            if ($joined === $key || (strlen($key) >= 4 && str_starts_with($joined, $key) && ctype_digit(substr($joined, strlen($key))))) {
                return true;
            }
        }

        return false;
    }
}
