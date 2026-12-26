<?php

namespace App\Service\Course;

use App\Service\FrenchNumber;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Arrete la lecture d'un classeur des qu'il porte trop de cases.
 *
 * Chaque case lue occupe environ un kilo-octet de memoire: quelques mega-octets de fichier suffiraient sinon a depasser
 * celle permise a PHP (erreur fatale, qui arrete la file).
 */
final class CourseCellLimit implements IReadFilter
{
    private int $read = 0;

    /** Les cases au-dela de la derniere ligne ou de la derniere colonne demandee sont ignorees, et ne comptent pas. */
    public function __construct(private readonly int $cells, private readonly ?int $lines = null, private readonly ?int $columns = null)
    {
    }

    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
    {
        if (($this->lines !== null && $row > $this->lines) || ($this->columns !== null && Coordinate::columnIndexFromString($columnAddress) > $this->columns)) {
            return false;
        }
        if (++$this->read > $this->cells) {
            throw self::exceeded($this->cells);
        }

        return true;
    }

    public static function exceeded(int $cells): CourseReadingException
    {
        return new CourseReadingException(sprintf('Ce tableau est trop grand pour être lu (limite : %s cases). Gardez seulement les lignes utiles, puis réessayez.', FrenchNumber::decimal($cells, 0)));
    }
}
