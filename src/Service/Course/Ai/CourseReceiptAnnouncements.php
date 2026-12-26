<?php

namespace App\Service\Course\Ai;

/**
 * Annonces d'une adresse, d'un nom ou d'un caissier que les motifs de CourseReceiptRedactor ne couvrent pas.
 *
 * Une adresse est un numero et un nom de rue, ou un code postal et une commune. Elle est personnelle apres un mot de
 * livraison, de facturation ou de client. Apres le seul mot « Adresse », elle ne l'est que si une autre adresse la
 * precede: la premiere adresse d'un ticket est celle du magasin.
 *
 * Les mots qui peuvent ouvrir une phrase ou un libelle d'article (« Bienvenue », « Votre commande », « Fidélité ») ne
 * comptent que suivis d'un nom entier: deux ou trois mots a majuscule jusqu'au bout de la ligne, dont aucun n'est un mot
 * courant de ticket ou une enseigne.
 */
final class CourseReceiptAnnouncements
{
    private const WORD = '\p{Lu}[\p{L}\'’.\-]*';
    /** Numero et rue, ou code postal et commune. */
    private const PLACE = '(?:\d{1,4}\s*(?:bis|ter|[a-dA-D])?\s*,?\s*)?(?i:rue|avenue|av\.?|boulevard|bd|chemin|impasse|all[ée]e|place|route|quai|cours|lotissement|r[ée]sidence|square|sentier|ruelle|faubourg|passage|hameau|lieu-?\s?dit)(?!\p{L})\s*\S|(?i:(?:D|F|L|CH)\s?-\s?)?\d{5}\s+(?!(?i:du|de|le|vom|am|et|und)\s)\p{Lu}|\d{1,4}\s?[a-zA-Z]?\s*,?\s+\p{L}[\p{L}\-]*(?i:str(?:\.|a(?:ss|ß)e)?|weg|platz|allee|gasse|ring|damm|(?<!k[äa])(?<!kae)ufer)(?!\p{L})';
    /** « Lindenstr. 4 », « Am Alten Weg 12a »: le numero suit le nom de la rue. Un jour de la semaine n'en est pas un. */
    private const GERMAN_PLACE = '(?!(?i:am\s+(?:mo|di|mi|do|fr|sa|so)\p{L}*[\s,]))(?i:\p{L}[\p{L}\s.\-]*(?:str(?:\.|a(?:ss|ß)e)?|weg|platz|allee|gasse|ring|damm|(?<!k[äa])(?<!kae)ufer)|(?:am|im|in|zum|zur|auf)\s\p{L}[\p{L}\s.\-]*)\s*\d{1,4}\s?[a-zA-Z]?(?![\p{L}\d.,])';
    private const OWNER = '(?:(?:votre|ihre?)\s+)?(?:adresse\s+(?:(?:de|du)\s+)?(?:la\s+|l[\'’]\s?)?(?:livraison|facturation|exp[ée]dition|client|destinataire|domicile)|(?:liefer|rechnungs|versand|kunden)-?\s?(?:adresse|anschrift)|livraison|facturation|exp[ée]dition|(?:livr|factur|exp[ée]di)[ée]e?s?(?=\s+(?:[àa]|au|aux|chez|pour)(?!\p{L}))|destinataire|domicile|c[l1|]iente?|kunde|kundin|lieferung|rechnung(?=\s+an(?!\p{L}))|empf(?:ä|ae?)nger(?:in)?)';
    private const ADDRESS = '/^\W{0,3}(?i:' . self::OWNER . '(?:\s+(?:[àa]|au|aux|chez|pour|an|nach))?)(?!\p{L})\s*[:,\-–]?\s*(?<rest>(?:' . self::PLACE . '|' . self::GERMAN_PLACE . ').*)$/u';
    private const BARE_ADDRESS = '/^\W{0,3}(?i:adresse|anschrift)\s*[:,\-–]?\s*(?<rest>(?:' . self::PLACE . '|' . self::GERMAN_PLACE . ').*)$/u';
    private const LABEL_ALONE = '/^\W{0,3}(?i:' . self::OWNER . '(?:\s+(?:[àa]|au|aux|chez|pour|an|nach))?)(?!\p{L})\s*(?<colon>:?)\s*$/u';
    private const BARE_LABEL_ALONE = '/^\W{0,3}(?i:adresse|anschrift)\s*:?\s*$/u';
    /** Une etiquette d'adresse seule sur sa ligne, qui ne peut pas etre le titre du ticket (« CLIENT », « RECHNUNG »). */
    private const ADDRESS_WORD = '/adresse|anschrift/iu';
    /** Ce qui complete une adresse, sur sa propre ligne. */
    private const COMPLEMENT = '/^\W{0,3}(?:appartement|appt\.?|apt\.?|b[âa]t(?:iment|\.)?|[ée]tage|\d{1,2}\s?(?:er|[eè]me|e)?\s+[ée]tage|escalier|porte|digicode|interphone|chez|c\/o|b\.?p\.?\s?\d|wohnung|whg\.?|hinterhaus|\d{1,2}\.\s?(?:etage|stock|og))(?!\p{L})/iu';
    /** Une commune apres son code: la derniere ligne d'une adresse. */
    private const TOWN = '/(?<!\d)\d{5}\s+\p{L}/u';
    private const TOWN_BESIDE_PRICE = '/^\W{0,3}(?:(?:D|F|L|CH)\s?-\s?)?(?<rest>\d{5}\s+\p{L}[\p{L}\s\'’\-]*?)\s+-?\d{1,4}[.,]\d{2}\s*(?:€|EUR)?\s*$/iu';

    /** Annonces suivies de deux-points, puis d'au moins un mot de nom. */
    private const WITH_COLON = '/^\W{0,3}(?i:acheteu(?:r|se)|utilisat(?:eur|rice)|assur[ée]e?|retrait|compte(?:\s+client)?|(?:votre\s+)?commande|pour|identit[ée]|an|k(?:ä|ae?)ufer(?:in)?|besteller(?:in)?|rechnungsempf(?:ä|ae?)nger(?:in)?|abholer(?:in)?|familie)\s*:\s*(?<rest>\p{L}.*)$/u';
    /** Annonces qui se passent de deux-points. */
    private const PLAIN = '/^\W{0,3}(?i:[àa]\s+l\s?[\'’]?\s?attention\s+d(?:e\s+|[\'’]\s?)|z\.?\s?hd\.?\s*(?:von\s+)?:?|(?:command(?:e\s+pass)?|pass|retir|achet)[ée]e?s?\s+par\s*:?|abhol(?:ung|er|t)\s+(?:durch|von)\s*:?|nom\s+(?=\S+(?:\s+pr[ée]nom\s+\S+)?\W*(?:\d{1,4}[.,]\d{2}\W*)?$))\s*(?<rest>\p{L}.*)$/u';
    /** Mots d'une phrase ou d'un article: seul un nom entier les suit. */
    private const BEFORE_FULL_NAME = '/^\W{0,3}(?i:acheteu(?:r|se)|utilisat(?:eur|rice)|assur[ée]e?|k(?:ä|ae?)ufer(?:in)?|besteller(?:in)?|rechnungsempf(?:ä|ae?)nger(?:in)?|abholer(?:in)?|(?:votre\s+)?commande(?:\s+de)?|compte\s+client|(?:(?:carte|compte)\s+(?:de\s+)?)?fid[ée]lit[ée]|bienvenue|willkommen|[àa]\s+(?:tr[eè]s\s+)?bient[oô]t|au\s+revoir|ch(?:er|[eè]re)|bis\s+bald|auf\s+wiedersehen|lieber?|merci|danke|vielen\s+dank|familie|M(?=\s))\s*,?\s+(?<rest>.*)$/u';
    /** « Familie MUELLER »: la casse distingue le nom d'un libelle ecrit tout en capitales. */
    private const FAMILY = '/^\W{0,3}(?:Familie\s+(?<rest>\p{Lu}{3,}(?!\p{L}).*)|FAMILIE\s+(?<caps>\p{Lu}{3,})\W*)$/u';
    /** « Merci Jean ! », « Bonjour Jean, »: la ponctuation distingue un prenom d'un libelle. */
    private const GREETED = '/^\W{0,3}(?i:merci|danke|bonjour|bonsoir|hallo)\s+(?<rest>' . self::WORD . '\s*[,!])/u';
    /** Une personne nommee avant ce que la ligne en dit. */
    private const NAME_FIRST = '/^\W{0,3}(?<name>' . self::WORD . '(?:\s+' . self::WORD . '){0,2})(?:\s*,\s*(?i:vous\s+(?:avez|gagnez|cumulez|b[ée]n[ée]ficiez)|sie\s+haben)|\s+(?i:[àa]\s+votre\s+service|vous\s+a\s+(?:accueilli|servi|conseill[ée]|encaiss[ée])|hat\s+sie\s+bedient))/u';
    private const NAME_THEN_POINTS = '/^\W{0,3}(?<name>' . self::WORD . '(?:\s+' . self::WORD . '){1,2})\s+\d+\s*(?i:points?|pts|punkte?)(?!\p{L})/u';

    /** Date de naissance et plaque d'un vehicule. */
    private const PRIVATE_FACT = '/^\W{0,3}(?:n[ée]e?\s+le\s+\d|date\s+de\s+naissance|geburtsdatum|geboren\s+am|(?:plaque\s+d\s?[\'’]?\s?)?immatriculation|(?:kfz-?\s?)?kennzeichen\s*:)/iu';

    private const JOB = '(?:caissi(?:er|[eè]re)|vendeu(?:r|se)|h[oôö]te(?:sse)?(?:\s+de\s+caisse)?|op[ée]rat(?:eur|rice)|employ[ée]e?|kassierer|bediener|mitarbeiter|verk(?:ä|ae?)ufer)(?:\s?\(\s?\p{L}{1,4}\s?\)|\s?[\/*]\s?\p{L}{1,4}|in)?';
    private const CASHIER = '/(?<!\p{L})' . self::JOB . '\s*:|(?<!\p{L})encaiss[ée]e?s?\s+par(?!\p{L})|^\W{0,3}bed\.\s*:?\s*[\p{L}\d]|^\W{0,3}(?:votre|ihre?)\s+' . self::JOB . '\s+\p{L}|^\W{0,3}' . self::JOB . '\s*(?:n\s?[°ºo]\s*)?\d/iu';

    /** Mots courants d'un ticket, d'une phrase ou d'un article: une suite qui en porte un n'est pas un nom. */
    private const COMMON = '/^(?:a|[àa]|au|aux|en|et|ou|de|du|des|d|la|le|les|l|un|une|par|pour|sur|dans|chez|avec|sans|plus|tr[eè]s|bien|tout\p{L}*|vous|nous|votre|vos|notre|nos|est|sont|sera|ont|avez|merci|bonjour|bonsoir|bienvenue|bient[oô]t|revoir|visite|achats?|confiance|commandes?|livraisons?|retraits?|drive|web|internet|t[ée]l[ée]phone|mail|e-?mail|application|appli|site|client\p{L}*|ch(?:er|[eè]re)s?|magasins?|march[ée]s?|super\p{L}*|hyper\p{L}*|market|city|express|proxi\p{L}*|contact|local|drugstore|markt|filiale|cartes?|card|karten?|comptes?|konto|points?|pts|punkte?|solde|total|sous-?total|montant|cumul\p{L}*|remises?|avantages?|cagnott\p{L}*|bonus|extra|nouve\p{L}*|ancien\p{L}*|actuel\p{L}*|acquis\p{L}*|gagn\p{L}*|utilis\p{L}*|disponib\p{L}*|imm[ée]diat\p{L}*|num[ée]ro|num|nr|no|code|articles?|produits?|promo\p{L}*|offres?|prix|prime|gratuit\p{L}*|base|club|fid\p{L}*|programme|num[ée]rique|[ée]lectronique|pr[êe]t\p{L}*|pr[ée]par\p{L}*|pay[ée]\p{L}*|valid\p{L}*|service|accueil|caisse|ticket|re[cç]u|facture|domicile|standard|beaucoup|grand\p{L}*|petit\p{L}*|journ[ée]e|semaine|soir[ée]e|jour|f[eê]tes?|no[eë]l|paque|p[âa]ques|anniversaire|bei|im|in|zu|zum|zur|der|die|das|und|f(?:ü|ue)r|ihr\p{L}*|uns\p{L}*|wir|sie|einkauf\p{L}*|besuch\p{L}*|vielen|dank|danke|kunden?|kundin|wieder\p{L}*|bald|morgen|packung|pack|paket|box|gr(?:ö|oe)(?:ß|ss)e|preis|rabatt|pizza|eis|chocolat\p{L}*|schokolade|finest|selection|s[eé]lection|noire?|lait|auchan|carrefour|leclerc|lidl|aldi|intermarch[ée]|monoprix|franprix|casino|cora|match|norma|netto|penny|rewe|edeka|kaufland|rossmann|dm|m(?:ü|ue)ller-?markt|action|cr[ée]dit|cuisines?|conserver|servir|boulangers|bouchers|nos|centrale|veau|hach[ée]e?|p[âa]tissier|kit|blanchiment|cao|ch[èe]ques?|virement|esp[èe]ces|t[ée]l[ée]phone|quantit[ée]|unit[ée]s?|kilos?|kg|litres?|pi[èe]ces?|achat|mois|ans?|passage|semaines?|tranche|lots?|retour|cb|d[ée]bit|paiement|bancaire|bleue|visa|mastercard|maestro|lot|lots|personnes?|b[ée]b[ée]s?|enfants?|boulangerie|boucherie|p[âa]tisserie|pharmacie|restaurant|caf[ée]|garage|brasserie|librairie|b[äa]ckerei|metzgerei|apotheke|gmbh|sarl|sas|soins?|emporter|livrer|colruyt|grand-?frais|picard|biocoop|spar|vival|u|waaoh|payback)[,;:!.]*$/iu';

    private const PARTICLE = '/^(?:de|du|des|la|le|van|von|der|el|ben|m|mme|mlle|mr)$/iu';
    /** Mots qui suivent « de », « pour » ou « par » dans une phrase ou un titre. */
    private const PHRASE = '/^(?:conserver|r[ée]duction|cadeaux?|garantie|table|parking|stationnement|caution|consigne|commander|partir|tous|toutes|depuis|avant|apr[eè]s|hause|web|t[ée]l[ée]\p{L}*|courrier|courriel|internet|revenir|profite[rz]|d[ée]couvr\p{L}*|b[ée]n[ée]ficie[rz]|retrouve[rz]|venir|vente|vos|sa|ses|leur|chaque|toute|cet?t?e?|rester|donner|garder|pr[ée]senter|rapporter|trier|recycler|assistance|information\p{L}*|renseignement\p{L}*|r[ée]clamation\p{L}*|[ée]change\p{L}*|rembours\p{L}*|\p{L}+ement|\p{L}+ation)$/iu';
    /** La forme d'une societe, devant son nom. */
    private const LEGAL_FORM = '/^\W{0,3}(?:sarl|sas|sasu|eurl|earl|sci|scp|gmbh)(?!\p{L})\s*/iu';
    /** Titres de colonne et mentions d'un document. */
    private const COLUMN_TITLE = '/^\W{0,3}(?:d[ée]signations?|libell[ée]s?|descriptions?|r[ée]f(?:[ée]rences?)?|qt[ée]|quantit[ée]s?|bezeichnung|menge|einzelpreis|exemplaire|original|duplicata|copie|kopie|siret|siren|rcs|ape|naf|capital|horaires?|ouvert\p{L}*|(?:öffnungszeiten))(?!\p{L})/iu';
    private const SHOP = '/(?<!\p{L})(?:magasins?|filiale|markt|boutique|drive|super\p{L}*|hyper\p{L}*|market|express|auchan|carrefour|leclerc|lidl|aldi|intermarch[ée]|monoprix|franprix|casino|cora|match|norma|netto|penny|rewe|edeka|kaufland|rossmann|dm|action|gifi|kik|stokomani|picard|colruyt|biocoop)(?!\p{L})/iu';

    /**
     * Place, en octets, de l'adresse personnelle qu'une ligne annonce; null quand elle n'en porte pas.
     *
     * @param bool $below vrai quand une adresse a deja ete lue plus haut: celle du magasin
     */
    public static function address(string $line, bool $below): ?int
    {
        return preg_match(self::ADDRESS, $line, $found, \PREG_OFFSET_CAPTURE) === 1 || ($below && preg_match(self::BARE_ADDRESS, $line, $found, \PREG_OFFSET_CAPTURE) === 1) ? $found['rest'][1] : null;
    }

    /** Vrai quand la ligne est une etiquette seule, l'adresse etant sur les suivantes. */
    public static function opensAddress(string $line, bool $below): bool
    {
        if (preg_match(self::LABEL_ALONE, $line, $found) === 1) {
            return $below || $found['colon'] !== '' || preg_match(self::ADDRESS_WORD, $line) === 1;
        }

        return $below && preg_match(self::BARE_LABEL_ALONE, $line) === 1;
    }

    /** Vrai pour une ligne qui commence par une adresse, quelle qu'elle soit. */
    public static function isPlace(string $line): bool
    {
        return preg_match('/^\W{0,3}(?:' . self::PLACE . '|' . self::GERMAN_PLACE . ')/u', $line) === 1;
    }

    public static function isComplement(string $line): bool
    {
        return preg_match(self::COMPLEMENT, $line) === 1;
    }

    /** Vrai quand l'adresse finit sur cette ligne. */
    public static function hasTown(string $line): bool
    {
        return preg_match(self::TOWN, $line) === 1;
    }

    /** Place, en octets, de la commune d'une ligne qui finit par un prix, sous la rue d'une adresse; null sans commune. */
    public static function townBesidePrice(string $line): ?int
    {
        return preg_match(self::TOWN_BESIDE_PRICE, $line, $found, \PREG_OFFSET_CAPTURE) === 1 ? $found['rest'][1] : null;
    }

    /**
     * Place, en octets, du nom qu'une ligne annonce ou par lequel elle commence; null quand elle n'en porte pas.
     *
     * @param bool $priced vrai pour une ligne qui finit par un prix
     */
    public static function name(string $line, bool $priced): ?int
    {
        foreach ([self::WITH_COLON, self::PLAIN] as $pattern) {
            if (preg_match($pattern, $line, $found, \PREG_OFFSET_CAPTURE) === 1 && self::isPersonWord(self::words($found['rest'][0])[0] ?? '')) {
                return $found['rest'][1];
            }
        }
        if (preg_match(self::FAMILY, $line, $found, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) === 1) {
            $rest = $found['rest'][0] !== null ? $found['rest'] : $found['caps'];
            if (self::isPersonWord(self::words((string) $rest[0])[0] ?? '')) {
                return $rest[1];
            }
        }
        if (preg_match(self::GREETED, $line, $found, \PREG_OFFSET_CAPTURE) === 1 && self::isPersonWord($found['rest'][0])) {
            return $found['rest'][1];
        }
        foreach ([self::NAME_FIRST, self::NAME_THEN_POINTS] as $pattern) {
            if (preg_match($pattern, $line, $found, \PREG_OFFSET_CAPTURE) === 1 && self::isFullName($found['name'][0], 1)) {
                return $found['name'][1];
            }
        }
        if (preg_match(self::BEFORE_FULL_NAME, $line, $found, \PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $rest = $priced ? (string) preg_replace('/\s+-?\d[\d.,]*\s*(?:€|EUR)?\s*\p{L}?\s*$/u', '', $found['rest'][0]) : $found['rest'][0];
        // Deux mots en capitales devant un prix peuvent etre ceux d'un article: il y faut « Prenom NOM ».
        if ($priced && preg_match('/\p{Ll}/u', $rest) !== 1) {
            return null;
        }

        return self::isFullName($rest, 2) ? $found['rest'][1] : null;
    }

    public static function isPrivateFact(string $line): bool
    {
        return preg_match(self::PRIVATE_FACT, $line) === 1;
    }

    public static function namesCashier(string $line): bool
    {
        return preg_match(self::CASHIER, $line) === 1;
    }

    /** Vrai pour un seul mot qui peut etre un nom de famille, sous « Client : ». */
    public static function isSurname(string $line): bool
    {
        $words = self::words($line);

        return count($words) === 1 && preg_match('/^' . self::WORD . '$/u', $words[0]) === 1 && self::isPersonWord($words[0]);
    }

    /** Vrai pour un mot de lettres qui n'est ni un mot courant de ticket, ni une enseigne. */
    public static function isPersonWord(string $word): bool
    {
        return preg_match('/^\p{L}[\p{L}\'’.\-]*\s*[,;:!.]*$/u', $word) === 1 && preg_match('/\p{L}{2}/u', $word) === 1 && preg_match(self::COMMON, $word) !== 1;
    }

    /**
     * Vrai quand le premier mot d'une suite peut etre un prenom ou un nom, quoi qui le precede (« 12 Anne », « (Anne », « A. »)
     * et quoi qui le suive. Un mot courant ou un mot d'annonce n'en est pas un, sauf s'il est aussi un nom de famille; un mot
     * en minuscules en est un quand un autre mot le suit (« anne exemple »).
     */
    public static function startsLikeAName(string $text): bool
    {
        preg_match_all('/\p{L}[\p{L}\'’\-]*/u', (string) preg_replace(self::LEGAL_FORM, '', $text), $found);
        $words = array_values(array_filter($found[0], static fn (string $word): bool => mb_strlen($word) > 1 && preg_match(self::PARTICLE, $word) !== 1));
        if ($words === []) {
            return false;
        }
        if (CourseReceiptLabels::isSurname($words[0]) && (CourseReceiptLabels::knows($words[0]) || (isset($words[1]) && self::mayBeAName($words[1])))) {
            return preg_match('/^\p{Lu}/u', $words[0]) === 1;
        }

        return self::mayBeAName($words[0]) && (preg_match('/^\p{Lu}/u', $words[0]) === 1 || (isset($words[1]) && (self::mayBeAName($words[1]) || CourseReceiptLabels::isSurname($words[1]))));
    }

    /**
     * Vrai pour une ligne sans prix, sous une annonce seule, qui commence par un nom: « ANNE EXEMPLE pret », « Anne (2 colis) ».
     * Une phrase (« Conservez ce ticket ») et un titre de colonne n'en sont pas.
     */
    public static function opensWithAName(string $line): bool
    {
        if (preg_match(self::COLUMN_TITLE, $line) === 1 || !self::startsLikeAName($line)) {
            return false;
        }
        // Une adresse e-mail et « n° » ne sont pas des mots d'une phrase.
        preg_match_all('/\p{L}[\p{L}\'’\-]*|\d+|[^\s\p{L}\d]/u', (string) preg_replace(['/\S+@\S+/u', '/(?<!\p{L})(?:n\s?[°º]|n[or]\.?(?=\s*\d))/iu'], ' - ', $line), $found);
        $words = array_values(array_filter($found[0], static fn (string $word): bool => preg_match(self::PARTICLE, $word) !== 1));
        // Le mot qui dirait une phrase: le deuxieme, ou le troisieme quand le nom est en minuscules.
        $next = $words[preg_match('/^\p{Ll}/u', $words[0]) === 1 ? 2 : 1] ?? '';

        return preg_match('/^\p{Ll}/u', $next) !== 1 || preg_match(self::COMMON, $next) === 1;
    }

    private static function mayBeAName(string $word): bool
    {
        return preg_match(self::COMMON, $word) !== 1 && preg_match(self::PHRASE, $word) !== 1 && !CourseReceiptLabels::knows($word);
    }

    /** Vrai pour un a six mots dont aucun n'est un mot courant ou un mot d'annonce (« Anne et Paul NOM », « 12 A. NOM »). */
    public static function hasOnlyNames(string $text): bool
    {
        preg_match_all('/\p{L}[\p{L}\'’\-]*/u', $text, $found);
        $words = array_filter($found[0], static fn (string $word): bool => preg_match('/^(?:et|und|\p{L})$/iu', $word) !== 1 && preg_match(self::PARTICLE, $word) !== 1);

        return count($found[0]) <= 6 && $words !== [] && array_filter($words, static fn (string $word): bool => preg_match('/^\p{Lu}/u', $word) !== 1 || preg_match(self::COMMON, $word) === 1 || CourseReceiptLabels::knows($word)) === [];
    }

    /** Vrai pour d'autres annonces vides (« Votre facture : Id : »). */
    public static function isOnlyLabels(string $text): bool
    {
        preg_match_all('/\p{L}[\p{L}\'’\-]*/u', $text, $found);

        return preg_match('/:\s*$/', $text) === 1 && array_filter($found[0], static fn (string $word): bool => preg_match(self::COMMON, $word) !== 1 && !CourseReceiptLabels::knows($word)) === [];
    }

    /** Vrai quand un texte cite un magasin ou une enseigne. */
    public static function namesShop(string $text): bool
    {
        // « Anne EXEMPLE Drive »: « Drive » apres un nom est un mode de retrait, et non le nom du magasin.
        $text = preg_match('/^\W{0,3}drive(?!\p{L})/iu', $text) === 1 ? $text : (string) preg_replace('/(?<!\p{L})drive(?!\p{L})/iu', ' ', $text);
        return preg_match(self::SHOP, $text) === 1;
    }

    /** Vrai quand le texte n'est fait que d'un a trois mots de nom, chacun commencant par une majuscule. */
    private static function isFullName(string $text, int $min): bool
    {
        $words = self::words($text);
        $words = array_values(array_filter($words, static fn (string $word): bool => preg_match('/^[,;:!.]+$/', $word) !== 1));
        foreach ($words as $word) {
            if (preg_match('/^\p{Lu}/u', $word) !== 1 || !self::isPersonWord($word)) {
                return false;
            }
        }

        return count($words) >= $min && count($words) <= 3;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return preg_split('/\s+/u', trim($text), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
