<?php

namespace App\Service;

/**
 * Tri alphabetique "naturel" pour les listes de l'interface: accents ignores
 * ("Téléphone" avant "Transport"), casse ignoree, nombres compares par valeur ("Prêt 2" avant "Prêt 10").
 */
final class BankNaturalSorter
{
    private ?\Collator $collator = null;
    private bool $collatorResolved = false;

    public function compare(string $left, string $right): int
    {
        $collator = $this->collator();
        if ($collator !== null) {
            $result = $collator->compare($left, $right);
            if ($result !== false) {
                return $result;
            }
        }

        return strnatcasecmp($this->fold($left), $this->fold($right));
    }

    /**
     * @template T
     *
     * @param array<array-key, T> $items
     * @param callable(T): string $name
     *
     * @return list<T>
     */
    public function sort(array $items, callable $name): array
    {
        $items = array_values($items);
        usort($items, fn (mixed $left, mixed $right): int => $this->compare($name($left), $name($right)));

        return $items;
    }

    private function collator(): ?\Collator
    {
        if (!$this->collatorResolved) {
            $this->collatorResolved = true;
            if (class_exists(\Collator::class)) {
                $collator = new \Collator('fr_FR');
                $collator->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
                $collator->setStrength(\Collator::SECONDARY);
                $this->collator = $collator;
            }
        }

        return $this->collator;
    }

    /** Repli sans l'extension intl: retire les accents avant comparaison. */
    private function fold(string $value): string
    {
        $map = [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a', 'ç' => 'c',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ñ' => 'n', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae',
        ];

        return strtr(mb_strtolower($value), $map);
    }
}
