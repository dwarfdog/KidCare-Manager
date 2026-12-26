<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\Ai\CourseReceiptImageMasker;
use PHPUnit\Framework\TestCase;

/** Un texte est celui d'un ticket quand il porte 4 mots differents propres aux tickets. Tous les documents sont inventes. */
final class CourseReceiptWordsTest extends TestCase
{
    /** @return iterable<string, array{bool, list<string>, string}> */
    public static function documents(): iterable
    {
        yield 'restaurant' => [true, ['total', 'ttc', 'eur', 'tva'], "RESTAURANT EXEMPLE\nTable 12\n2 MENU DU JOUR 31,00\nTOTAL TTC 44,50 EUR\nDont TVA 10% 3,20\nMerci de votre visite"];
        yield 'carburant' => [true, ['ticket', 'carte', 'bancaire', 'eur', 'montant', 'tva'], "STATION EXEMPLE\nTICKET CARTE BANCAIRE\nPompe 3\nPrix/L 1,799 EUR\nMONTANT 58,47 EUR\nTVA 20% 9,74"];
        yield 'pharmacie' => [true, ['facture', 'total', 'ttc', 'tva'], "PHARMACIE EXEMPLE\nFacture 45120\nSERUM PHYSIO 3,90\nTotal TTC 3,90\nTVA 2,10% 0,08"];
        yield 'un seul article' => [true, ['total', 'article', 'eur', 'carte', 'bancaire', 'tva'], "SUPERMARCHE EXEMPLE\nPAIN 1,20\nTOTAL 1 ARTICLE 1,20 EUR\nCARTE BANCAIRE 1,20\nTVA 5,5% 0,06"];
        yield 'ticket allemand' => [true, ['summe', 'eur', 'mwst', 'netto', 'steuer', 'einkauf'], "MARKT BEISPIEL\nBROT 1,99 B\nSUMME EUR 1,99\nMwSt 7% Netto 1,86 Steuer 0,13\nVielen Dank für Ihren Einkauf"];
        yield 'lettre' => [false, [], "Madame, Monsieur,\nJe vous remercie pour votre courrier. Merci de nous dire si vous venez avec les enfants.\nNous attendons votre visite avec impatience."];
        yield 'lettre allemande' => [false, ['datum'], "Sehr geehrte Damen und Herren,\nvielen Dank für Ihre Nachricht. Wir freuen uns auf Ihren Besuch.\nBitte teilen Sie uns das Datum mit."];
        yield 'lettre de la banque' => [false, ['montant', 'eur'], "Nous vous informons que votre compte est clos. Merci de nous rendre visite avec une pièce pour toute question.\nLe montant des frais est de 8,00 euros."];
        yield 'ordonnance' => [false, [], "Docteur EXEMPLE\nParacétamol : 1 comprimé 3 fois par jour pendant 5 jours\nSérum physiologique : 1 boîte"];
        yield 'releve de compte' => [false, ['carte', 'eur', 'total'], "Relevé de compte\n02/11 PAIEMENT CARTE 45,20\n04/11 PAIEMENT CARTE 12,00\n05/11 PAIEMENT CARTE 8,10 EUR\nSolde 54,80 EUR\nTotal 65,30"];
        yield 'mot repete' => [false, ['total'], "TOTAL 1,00\nTOTAL 2,00\nTotal 3,00\ntotal : 4,00\n(TOTAL) 5,00"];
        yield 'singulier et pluriel' => [false, ['article', 'eur', 'payer'], "1 ARTICLE\n2 ARTICLES\n3 EUR\n3 euros\npayé\npayer"];
        // Un document qui porte 4 de ces mots reste pris pour un ticket: la page de confidentialite le dit.
        yield 'bon de livraison' => [true, ['commande', 'client', 'article', 'quantité'], "BON DE LIVRAISON\nCommande du 28/11/2026\nClient : EXEMPLE\nArticle Désignation Quantité\n4512 Etagère bois 2"];
    }

    /**
     * @dataProvider documents
     *
     * @param list<string> $words
     */
    public function testFourDifferentWordsMakeAReceipt(bool $receipt, array $words, string $text): void
    {
        self::assertSame($words, CourseReceiptImageMasker::receiptWords($text));
        self::assertSame($receipt, CourseReceiptImageMasker::isReceiptText($text));
    }

    /** Une remarque enregistree avec un texte precedent garde son sens. */
    public function testEveryWordingOfTheRemarksIsRecognised(): void
    {
        $whole = 'Rien n\'a été envoyé à Claude, ni image ni texte : ce document ne ressemble pas à un ticket de caisse. Le serveur n\'y a pas reconnu assez de mots habituels d\'un ticket (total, TVA, merci…). Si c\'est bien un ticket, photographiez-le en entier.';
        foreach ([$whole, CourseAiReader::NOT_A_RECEIPT] as $note) {
            self::assertTrue(CourseAiReader::saysNotAReceipt($note));
            self::assertFalse(CourseAiReader::saysPartRefused($note));
        }
        foreach (['Une partie de ce document n\'a pas été envoyée à Claude : le serveur n\'y a pas reconnu assez de mots habituels d\'un ticket (total, TVA, merci…).',
            'Une partie de l\'image de ce ticket n\'a pas été envoyée à Claude : le serveur n\'y a pas reconnu assez de mots habituels d\'un ticket (total, TVA, merci…) pour y masquer les lignes personnelles. Le texte lu sur cette partie n\'a pas été envoyé non plus.',
            CourseAiReader::PART_NOT_A_RECEIPT] as $note) {
            self::assertTrue(CourseAiReader::saysPartRefused($note), $note);
            self::assertFalse(CourseAiReader::saysNotAReceipt($note), $note);
        }
        self::assertTrue(CourseAiReader::isImageNote('Une partie de ce document n\'a pas été envoyée à Claude : le serveur n\'y a pas reconnu assez de mots habituels d\'un ticket (total, TVA, merci…).'));
        foreach ([CourseAiReader::IMAGE_NOT_SENT, CourseAiReader::IMAGE_PARTLY_SENT, 'Lignes à vérifier.'] as $note) {
            self::assertFalse(CourseAiReader::saysPartRefused($note), $note);
            self::assertFalse(CourseAiReader::saysNotAReceipt($note), $note);
        }
    }
}
