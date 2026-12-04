<?php

namespace App\Service\Course\Ai;

/**
 * Repere et retire les lignes personnelles d'un ticket avant qu'il ne soit envoye a un service
 * exterieur. Trois familles, choisies par l'utilisateur:
 *  - nom et adresse du client (factures de drive, tickets nominatifs);
 *  - bloc de la carte bancaire (fin du numero de carte, terminal, autorisation, banque);
 *  - prenom ou numero du caissier;
 *  - depuis le 04/12/2026: « Client : nom » (et l'adresse qui suit), et toute ligne portant un IBAN.
 * Les numeros de carte de fidelite ne sont PAS retires: l'utilisateur ne l'a pas demande.
 *
 * Le reperage se fait a des mots et a des formes connues. Une ligne personnelle d'une forme inconnue,
 * ou que la lecture optique n'a pas su lire, n'est pas reperee: c'est une limite assumee.
 */
final class CourseReceiptRedactor
{
    private const CUSTOMER_NAME = '/^\W{0,3}(?:Mme|Mlle|Mr|M\.|Monsieur|Madame|Herr|Frau)\s+\p{L}/iu';
    /** Une ligne qui finit par un prix est une ligne d'article (« MR PROPRE 2,49 »), pas le nom du client. */
    private const ENDS_WITH_PRICE = '/\d[.,]\d{2}\s*(?:€|EUR)?\s*[A-Z]?\s*$/u';
    private const CUSTOMER_NUMBER = '/^\W{0,3}Client\s*:?\s*\d{6,}/iu';
    /** « Client : Jean Dupont »: le nom suit le mot, apres les deux-points (decision du 04/12/2026). */
    private const CUSTOMER_LABEL = '/^\W{0,3}Client(?:e)?\s*:\s*\p{L}/iu';
    /**
     * La forme d'un IBAN: deux lettres, deux chiffres, puis 12 a 31 caracteres par groupes de quatre. Un
     * libelle d'article peut avoir cette forme (« LR06 PILE ALCALINE »): hasIban() exige donc aussi dix chiffres.
     */
    private const IBAN_SHAPE = '/\b[A-Z]{2}\d{2}(?:\s?[A-Z0-9]{4}){3,7}(?:\s?[A-Z0-9]{1,3})?\b/u';
    private const ADDRESS = '/^\W{0,3}(?:\d{1,4}\s*(?:bis|ter)?\s*,?\s*(?:rue|avenue|av\.?|boulevard|bd|chemin|impasse|all[ée]e|place|route|quai|cours|lotissement|r[ée]sidence|square|sentier)\b|\d{5}\s+\p{L})/iu';
    private const CASHIER = '/accueilli\s+par|servi\s+par|h[oô]te\s?\(?(?:sse)?\)?\s*:|h[oö]tesse\s*:|caissi[eè]re?\s*:|vendeu(?:r|se)\s*:|Es bediente Sie|Kassierer(?:in)?\s*:|Bediener\s*:/iu';
    private const CARD_LINE = '/\bPAN\b(?=\s*[:#*X•\d])|Karten-?Nr|[#*X•]{4,}\s?\d{2,4}\b|\*{2,}\S{0,3}\d{3,4}\b|\bA0{5,}\d+|\bAID\b|No\s*AUTO|Auth\.?\s*code|Genehmigung|Terminal-?\s?ID|\bTA-Nr|\bVU-Nr|\bEMV\b|EMV-|\bBNr\b|Soumission|Type de carte|Mode de saisie|PAN se[gq]|Nom d\'usage|\bTID\b|\bMID\b|Trace-Nr|Pos-Info|AS-Zeit|AS-Proc/iu';
    private const CARD_BLOCK_START = '/^\W{0,4}(?:CARTE BANCAIRE|-?K-U-N-D-E-N-B-E-L-E-G-?|Kundenbeleg\s*:?)\W{0,4}$/iu';
    private const CARD_BLOCK_END = '/TICKET CLIENT|A CONSERVER|GEPRUEFT|BITTE BELEG|Beleg aufbewahren|Autorisierung erfolgt/iu';
    private const CARD_BLOCK_MAX_LINES = 26;
    private const DATE = '/\d{1,2}\s?[\/.\-]\s?\d{1,2}\s?[\/.\-]\s?(?:\d{4}|\d{2})(?:\D{1,8}\d{1,2}\s?[:hH]\s?\d{2})?/u';

    /**
     * Pour chaque ligne, vrai si elle est personnelle.
     *
     * @param string[] $lines
     * @return list<bool>
     */
    public function personalFlags(array $lines): array
    {
        $lines = array_map(static fn (string $line): string => trim($line), array_values($lines));
        $flags = array_fill(0, count($lines), false);
        $addressLeft = 0;
        $blockLeft = 0;
        foreach ($lines as $index => $line) {
            if ($blockLeft > 0) {
                $flags[$index] = true;
                $blockLeft = preg_match(self::CARD_BLOCK_END, $line) === 1 ? 0 : $blockLeft - 1;
                continue;
            }
            if (preg_match(self::CARD_BLOCK_START, $line) === 1) {
                $flags[$index] = true;
                $blockLeft = self::CARD_BLOCK_MAX_LINES;
                continue;
            }
            // Les tickets ecrivent souvent tout en capitales (« MME MARTIN »): la civilite est reconnue sans egard a la casse.
            $named = preg_match(self::CUSTOMER_NAME, $line) === 1 && preg_match(self::ENDS_WITH_PRICE, $line) !== 1;
            $labelled = preg_match(self::CUSTOMER_LABEL, $line) === 1 && preg_match(self::ENDS_WITH_PRICE, $line) !== 1;
            if ($named || $labelled || preg_match(self::CUSTOMER_NUMBER, $line) === 1) {
                $flags[$index] = true;
                // L'adresse du client suit son nom, sur trois lignes au plus.
                $addressLeft = 3;
                continue;
            }
            if ($addressLeft > 0) {
                --$addressLeft;
                if (preg_match(self::ADDRESS, $line) === 1) {
                    $flags[$index] = true;
                    continue;
                }
            }
            if (preg_match(self::CASHIER, $line) === 1 || preg_match(self::CARD_LINE, $line) === 1 || $this->hasIban($line)) {
                $flags[$index] = true;
            }
        }

        return $flags;
    }

    /** Vrai quand la ligne nomme un IBAN ou en porte un (sa forme, avec au moins dix chiffres). */
    private function hasIban(string $line): bool
    {
        if (preg_match('/\bIBAN\b/iu', $line) === 1) {
            return true;
        }
        preg_match_all(self::IBAN_SHAPE, $line, $found);
        foreach ($found[0] as $candidate) {
            if (preg_match_all('/\d/', $candidate) >= 10) {
                return true;
            }
        }

        return false;
    }

    /**
     * Texte du ticket sans ses lignes personnelles. Une ligne retiree qui portait une date (date de
     * commande a cote de l'adresse, horodatage du terminal de carte) laisse cette date seule.
     */
    public function clean(string $text): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $flags = $this->personalFlags($lines);
        $kept = [];
        foreach ($lines as $index => $line) {
            if (!$flags[$index]) {
                $kept[] = $line;
            } elseif (preg_match(self::DATE, $line, $m) === 1) {
                $kept[] = '[date] ' . trim($m[0]);
            }
        }

        return implode("\n", $kept);
    }
}
