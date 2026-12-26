<?php

namespace App\Service\Course;

use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\Ai\CourseReceiptParts;
use App\Service\FrenchCount;
use App\Service\FrenchNumber;

/**
 * Reunit la lecture de Claude et celle qui etait deja la.
 *
 * Un long ticket est lu par Claude en plusieurs parties. Une partie qu'il n'a pas lue garde, a sa place, les lignes de
 * la lecture precedente; une ligne a montant retiree du texte et de l'image envoyes garde aussi la sienne. Un total, une date, des paiements ou un magasin que Claude n'a pas lus n'effacent jamais ceux
 * deja connus.
 */
final class CourseReceiptAssembler
{
    /** Part des lignes precedentes a retrouver dans le texte des parties, pour savoir a quelle partie chacune appartient. */
    private const PLACED = 0.6;
    /** Ressemblance (en pourcentage) entre un libelle et une ligne du texte. */
    private const ALIKE = 70.0;

    /**
     * @param list<array{text: string, lines: list<CourseParsedLine>|null, why: string|null}> $parts parties demandees, dans l'ordre (vide: ticket lu en une demande); lines null: partie non lue
     * @param list<string> $unsent lignes du texte que Claude n'a pas recues
     *
     * @return CourseParsedReceipt|null null quand une partie n'a pas ete lue et que les lignes precedentes ne se rattachent pas aux parties
     */
    public function assemble(CourseParsedReceipt $claude, array $parts, CourseParsedReceipt $known, array $unsent = []): ?CourseParsedReceipt
    {
        $failed = array_keys(array_filter($parts, static fn (array $part): bool => $part['lines'] === null));
        $lines = $claude->lines;
        $notes = $claude->warnings;
        $unseen = [];
        if ($failed !== []) {
            $kept = $this->place($known->lines, $parts);
            if ($kept === null) {
                return null;
            }
            $lines = [];
            $ranges = [];
            foreach ($parts as $index => $part) {
                $added = $part['lines'] !== null ? self::withUnsent($part['lines'], $kept[$index] ?? [], $unsent, $unseen) : $kept[$index] ?? [];
                $ranges[$index] = [count($lines) + 1, count($lines) + count($added)];
                array_push($lines, ...$added);
            }
            $notes = [...array_filter($notes, static fn (string $note): bool => !CourseAiReader::isPartNote($note)), ...self::notes($parts, $failed, $ranges, $lines)];
        }
        if ($failed === []) {
            $completed = self::withUnsent($lines, array_values($known->lines), $unsent, $unseen);
            // Une lecture qui tombe juste sans ces lignes n'en a pas besoin.
            $lines = $claude->balanced() ? $lines : $completed;
        }
        if ($unseen !== []) {
            $notes[] = self::unseenNote($unseen, $failed === [] && $claude->balanced());
        }
        [$total, $payments, $date] = [$claude->total ?? $known->total, $claude->payments !== [] ? $claude->payments : $known->payments, $claude->date ?? $known->date];
        $before = array_values(array_filter([
            $claude->total === null && $total !== null ? sprintf('le total (%s)', FrenchNumber::money($total)) : null,
            $claude->payments === [] && $payments !== [] ? 'les paiements' : null,
            $claude->date === null && $date !== null ? sprintf('la date (%s)', $date->format('d/m/Y')) : null,
        ]));
        if ($before !== []) {
            $last = array_pop($before);
            $notes[] = sprintf('Claude n\'a pas lu %s : la lecture précédente est gardée pour cela.', $before === [] ? $last : implode(', ', $before) . ' et ' . $last);
        }

        return CourseDepositRule::mark(new CourseParsedReceipt(
            $claude->storeNameGuess ?? $known->storeNameGuess,
            $date,
            $total,
            $lines,
            $payments,
            $claude->chain ?? $known->chain,
            $claude->country ?? $known->country,
            $claude->format,
            array_values($notes),
        ));
    }

    /**
     * Les lignes lues par Claude, avec a leur place les lignes a montant de la lecture precedente qu'il n'a pas recues.
     *
     * @param list<CourseParsedLine> $lines
     * @param list<CourseParsedLine> $known  lecture precedente
     * @param list<string>           $unsent lignes du texte non envoyees; celles qui sont retrouvees en sont retirees
     * @param list<CourseParsedLine> $unseen recoit les lignes ajoutees
     *
     * @return list<CourseParsedLine>
     */
    private static function withUnsent(array $lines, array $known, array &$unsent, array &$unseen): array
    {
        $place = 0;
        foreach ($known as $line) {
            $rank = self::rankOf($line, $lines, $place);
            if ($rank !== null) {
                $place = $rank + 1;
                continue;
            }
            foreach (abs($line->lineTotal) >= 0.005 ? $unsent : [] as $index => $text) {
                $label = self::letters($line->rawLabel);
                if ($label !== '' && str_contains(self::letters($text), $label) && str_contains(str_replace([' ', '.'], ['', ','], $text), number_format(abs($line->lineTotal), 2, ',', ''))) {
                    array_splice($lines, $place++, 0, [$line]);
                    $unseen[] = $line;
                    unset($unsent[$index]);
                    break;
                }
            }
        }

        return $lines;
    }

    /**
     * Rang de cette ligne dans la lecture de Claude, a partir d'un rang donne: meme montant et libelle ressemblant.
     *
     * @param list<CourseParsedLine> $lines
     */
    private static function rankOf(CourseParsedLine $line, array $lines, int $from): ?int
    {
        for ($rank = $from, $count = count($lines); $rank < $count; ++$rank) {
            if (abs($lines[$rank]->lineTotal - $line->lineTotal) < 0.005 && self::likeness(self::letters($line->rawLabel), self::letters($lines[$rank]->rawLabel)) > 0) {
                return $rank;
            }
        }

        return null;
    }

    /** @param non-empty-list<CourseParsedLine> $unseen */
    private static function unseenNote(array $unseen, bool $balanced): string
    {
        $several = count($unseen) > 1;
        $named = implode(', ', array_map(static fn (CourseParsedLine $line): string => sprintf('« %s » %s', mb_substr($line->rawLabel, 0, 60), FrenchNumber::money($line->lineTotal)), $unseen));

        return FrenchCount::format('%d ligne(s) à montant', count($unseen)) . ($several ? ' n\'ont pas été montrées' : ' n\'a pas été montrée') . ' à Claude (' . $named . ') : l\'application '
            . ($several ? 'les' : 'l\'') . ($several ? ' a' : 'a') . ' prise' . ($several ? 's' : '') . ' pour ' . ($several ? 'des lignes personnelles ou de carte bancaire' : 'une ligne personnelle ou de carte bancaire') . '. '
            . ($balanced
                ? ($several ? 'Elles ne sont pas gardées' : 'Elle n\'est pas gardée') . ', car la lecture de Claude tombe juste avec le total sans ' . ($several ? 'elles' : 'elle') . '.'
                : ($several ? 'Elles sont gardées' : 'Elle est gardée') . ' comme dans la lecture précédente : comparez-' . ($several ? 'les' : 'la') . ' au ticket.');
    }

    /**
     * Range les lignes precedentes par partie du ticket.
     *
     * @param CourseParsedLine[]          $known
     * @param list<array{text: string, lines: list<CourseParsedLine>|null, why: string|null}> $parts
     *
     * @return array<int, list<CourseParsedLine>>|null null quand trop peu de lignes se retrouvent dans le texte
     */
    private function place(array $known, array $parts): ?array
    {
        $known = array_values($known);
        if ($known === []) {
            return [];
        }
        $rows = [];
        foreach ($parts as $index => $part) {
            foreach (CourseReceiptParts::lines($part['text']) as $line) {
                if (trim($line) !== '') {
                    $rows[] = ['part' => $index, 'text' => self::letters($line), 'amounts' => str_replace([' ', '.'], ['', ','], $line)];
                }
            }
        }
        $found = self::align($known, $rows);
        if (count(array_filter($found, static fn (?int $row): bool => $row !== null)) < self::PLACED * count($known)) {
            return null;
        }
        $places = array_map(static fn (?int $row): ?int => $row !== null ? $rows[$row]['part'] : null, $found);
        $byPart = [];
        foreach ($known as $rank => $line) {
            $part = $places[$rank] ?? self::between($places, $rank, $parts);
            $byPart[$part][] = $line;
        }

        return $byPart;
    }

    /**
     * Partie d'une ligne introuvable dans le texte: celle de ses voisines. Entre deux parties, une partie non lue la
     * recoit: une ligne en trop se voit a la relecture, une ligne perdue non.
     *
     * @param array<int, ?int> $places
     * @param list<array{text: string, lines: list<CourseParsedLine>|null, why: string|null}> $parts
     */
    private static function between(array $places, int $rank, array $parts): int
    {
        $from = 0;
        for ($index = $rank - 1; $index >= 0; --$index) {
            if ($places[$index] !== null) {
                $from = $places[$index];
                break;
            }
        }
        $to = count($parts) - 1;
        for ($index = $rank + 1, $count = count($places); $index < $count; ++$index) {
            if ($places[$index] !== null) {
                $to = $places[$index];
                break;
            }
        }
        for ($part = $from; $part <= $to; ++$part) {
            if ($parts[$part]['lines'] === null) {
                return $part;
            }
        }

        return $from;
    }

    /**
     * Rang, dans le texte, de chaque ligne precedente. Les deux listes sont dans l'ordre du ticket: la meilleure suite de
     * correspondances croissantes est gardee, ce qui departage les articles achetes plusieurs fois.
     *
     * @param list<CourseParsedLine>                                   $known
     * @param list<array{part: int, text: string, amounts: string}>    $rows
     *
     * @return array<int, ?int>
     */
    private static function align(array $known, array $rows): array
    {
        [$height, $width] = [count($known), count($rows)];
        $scores = [];
        $best = array_fill(0, $height + 1, array_fill(0, $width + 1, 0.0));
        $alike = [];
        for ($i = $height - 1; $i >= 0; --$i) {
            $label = self::letters($known[$i]->rawLabel);
            $amounts = array_map(static fn (float $amount): string => number_format(abs($amount), 2, ',', ''), [$known[$i]->lineTotal, $known[$i]->paid()]);
            for ($j = $width - 1; $j >= 0; --$j) {
                $score = $alike[$label][$rows[$j]['text']] ??= self::likeness($label, $rows[$j]['text']);
                if ($score > 0 && (str_contains($rows[$j]['amounts'], $amounts[0]) || str_contains($rows[$j]['amounts'], $amounts[1]))) {
                    $score += 1.0;
                }
                $scores[$i][$j] = $score;
                $best[$i][$j] = max($best[$i + 1][$j], $best[$i][$j + 1], $score > 0 ? $score + $best[$i + 1][$j + 1] : 0.0);
            }
        }
        $found = [];
        for ($i = 0, $j = 0; $i < $height; ++$i) {
            $found[$i] = null;
            while ($j < $width && $best[$i][$j] === $best[$i][$j + 1]) {
                ++$j;
            }
            if ($j < $width && $best[$i][$j] !== $best[$i + 1][$j] && $scores[$i][$j] > 0) {
                $found[$i] = $j++;
            }
        }

        return $found;
    }

    private static function likeness(string $label, string $text): float
    {
        if ($label === '' || $text === '') {
            return 0.0;
        }
        if (str_contains($text, $label)) {
            return 2.0;
        }
        similar_text($label, mb_strcut($text, 0, strlen($label) + 2), $percent);

        return $percent >= self::ALIKE ? $percent / 100 : 0.0;
    }

    private static function letters(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtoupper($text));
    }

    /**
     * @param list<array{text: string, lines: list<CourseParsedLine>|null, why: string|null}> $parts
     * @param list<int>                      $failed
     * @param array<int, array{int, int}>    $ranges premiere et derniere ligne de chaque partie, dans le ticket reuni
     * @param list<CourseParsedLine>         $lines
     *
     * @return list<string>
     */
    private static function notes(array $parts, array $failed, array $ranges, array $lines): array
    {
        $notes = [];
        foreach ($failed as $index) {
            [$first, $last] = $ranges[$index];
            $read = array_values(array_filter(array_map('trim', CourseReceiptParts::lines($parts[$index]['text'])), static fn (string $line): bool => $line !== ''));
            $printed = $read !== [] ? sprintf(' (sur le ticket, de « %s » à « %s »)', mb_substr($read[0], 0, 60), mb_substr($read[count($read) - 1], 0, 60)) : '';
            $notes[] = CourseAiReader::PART_NOT_READ . sprintf('la partie %d sur %d du ticket n\'a pas été lue (%s). ', $index + 1, count($parts), rtrim((string) $parts[$index]['why'], '. '))
                . ($last < $first
                    ? sprintf('La lecture précédente n\'y avait aucune ligne%s : ajoutez-les à la main.', $printed)
                    : sprintf('%s y %s : %s%s. Comparez-les au ticket.',
                        FrenchCount::format('%d ligne(s) de la lecture précédente', $last - $first + 1),
                        $last > $first ? 'sont gardées' : 'est gardée',
                        $last > $first ? sprintf('de la ligne %d (« %s ») à la ligne %d (« %s »)', $first, $lines[$first - 1]->rawLabel, $last, $lines[$last - 1]->rawLabel) : sprintf('la ligne %d (« %s »)', $first, $lines[$first - 1]->rawLabel),
                        $printed));
        }
        $notes[] = CourseAiReader::PART_NOT_READ . 'les autres lignes viennent de Claude. « Relire avec Claude » lui enverrait de nouveau le ticket entier, et les parties déjà lues seraient payées une seconde fois.';

        return $notes;
    }
}
