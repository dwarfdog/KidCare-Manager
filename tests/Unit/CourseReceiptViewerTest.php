<?php

namespace App\Tests\Unit;

use App\Service\Course\CourseReceiptViewer;
use PHPUnit\Framework\TestCase;

/**
 * Rapprochement des lignes d'un ticket avec les lignes lues sur son image (relecture avec le ticket sous les yeux).
 */
final class CourseReceiptViewerTest extends TestCase
{
    public function testEachLabelTakesItsOwnLineInOrderAndASummaryFurtherDownDoesNotPullTheRest(): void
    {
        $line = static fn (string $text, float $y): array => ['text' => $text, 'page' => 1, 'x' => 0.1, 'y' => $y, 'w' => 0.8, 'h' => 0.01];
        $lines = [
            $line('SUPERMARCHE EXEMPLE', 0.05),
            $line('*PITCH BRIOCHE GOUT.. 2,92', 0.20),
            $line('*PITCH BRIOCHE DUO .. 3,11', 0.22),
            $line('*PUR JU5 P0M.. 1,09', 0.24),
            $line('*PUR JUS POM.. 1,09', 0.26),
            $line('CAFE MOULU DOUX', 0.28),
            $line('250G 3,45', 0.29),
            $line('Articles avec remise', 0.60),
            $line('PUR JUS POM -0,57', 0.62),
            $line('TOTAL 11,09', 0.70),
        ];
        $boxes = CourseReceiptViewer::match(['PITCH BRIOCHE GOUT..', 'PITCH BRIOCHE DUO ..', 'PUR JUS POM..', 'PUR JUS POM..', 'CAFE MOULU DOUX 250G', 'SAC DE CAISSE'], $lines);

        // Deux libelles voisins, deux lignes differentes; une ligne mal lue (« JU5 P0M ») est tout de meme retrouvee.
        self::assertSame([0.20, 0.22, 0.24, 0.26], array_column(array_slice($boxes, 0, 4), 'y'));
        // Un libelle ecrit sur deux lignes est place sur la premiere.
        self::assertSame(0.28, $boxes[4]['y']);
        // Une ligne absente de l'image n'a pas de position: pas de surbrillance, sans erreur.
        self::assertNull($boxes[5]);
        self::assertSame([null], CourseReceiptViewer::match(['AB'], $lines));
        self::assertSame([], CourseReceiptViewer::match([], $lines));
    }
}
