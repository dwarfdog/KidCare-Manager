<?php

namespace App\Service\Course\Ai;

/**
 * Lit l'annonce qui ouvre une ligne (« Lieu de livraison : », « Commande au nom de », « Votre caissière : ») d'apres les
 * mots qui la composent, et non d'apres une liste d'annonces entieres.
 *
 * Une annonce est une suite de mots connus: au moins un mot qui en donne le genre (KINDS), et des mots de liaison
 * (LINKS). Elle finit a deux-points, au premier mot inconnu ou au bout de la ligne. Les mots sont compares sans accent, sans
 * casse, avec les confusions courantes de la lecture optique, et un mot coupe par une espace est recolle (« Adre sse »).
 *
 * Ce qu'elle annonce est cherche de la meme facon sur la ligne et sous la ligne, une ligne vide ne comptant pas. Plus
 * l'annonce est nette, moins il en faut: apres « Livraison chez » ou deux-points, un seul mot de nom suffit; apres
 * « Merci », il faut que le reste de la ligne ne soit qu'un nom.
 */
final class CourseReceiptLabels
{
    public const PERSON = 'person';
    public const CASHIER = 'cashier';
    public const FACT = 'fact';
    public const PLACE = 'place';
    /** Une personne ou une adresse. */
    private const ACTION = 'action';
    /** Le magasin peut etre nomme apres ces mots. */
    private const PICKUP = 'pickup';
    /** Mots de ticket: une annonce seulement devant deux-points, ou suivis de « de ». */
    private const WEAK = 'weak';
    private const GREETING = 'greeting';
    /** Une formule qui s'adresse a la personne: son nom peut etre seul sur la ligne suivante. */
    private const SALUTATION = 'salutation';

    private const KINDS = [
        self::PERSON => 'client cliente contact destinataire acheteur acheteuse bénéficiaire titulaire porteur porteuse abonné abonnée adhérent adhérente sociétaire membre utilisateur utilisatrice assuré assurée patient patiente propriétaire détenteur détentrice signataire interlocuteur interlocutrice réceptionnaire salarié salariée personne attention attn locataire occupant occupante participant participante référent référente voisin voisine inscrit inscrite commanditaire souscripteur procuration accompagnant accompagnante rendez rdv rendezvous nom prénom prénoms name vorname nachname familienname kundenname namen signature unterschrift kunde kundin käufer käuferin besteller bestellerin empfänger empfängerin rechnungsempfänger abholer abholerin auftraggeber auftraggeberin inhaber inhaberin karteninhaber karteninhaberin kontoinhaber mitglied ansprechpartner ansprechpartnerin händen benutzer nutzer versicherter teilnehmer unterzeichner',
        self::ACTION => 'livraison livré livrée livrer commande commandée réservation réservé réservée facturation facture facturée expédition expédié expédiée vendu vendue remis reçu destiné destinée colis lieferung geliefert bestellt bestellung rechnung reservierung reserviert auftrag versand verkauft',
        self::PICKUP => 'retrait retiré retirée abholung abgeholt',
        self::PLACE => 'habitant habite lieferort adresse lieu point domicile demeurant foyer ville commune postal codepostal anschrift lieferadresse lieferanschrift rechnungsadresse rechnungsanschrift zustelladresse zustellanschrift versandadresse kundenadresse kundenanschrift hausanschrift wohnhaft wohnort',
        self::CASHIER => 'caissier caissière vendeur vendeuse hôte hôtesse opérateur opératrice op équipier équipière collaborateur collaboratrice agent agente préparateur préparatrice préparé préparée livreur livreuse chauffeur responsable directeur directrice gérant gérante boucher bouchère boulanger boulangère poissonnier poissonnière fromager fromagère pharmacien pharmacienne coiffeur coiffeuse esthéticienne serveur serveuse magasinier magasinière styliste rencontré conseiller conseillère employé employée servi servie accueilli accueillie encaissé encaissée conseillé conseillée tenue manager technicien technicienne monteur kassierer kassiererin bediener bedienerin bedient bediente mitarbeiter mitarbeiterin verkäufer verkäuferin berater beraterin filialleiter filialleiterin marktleiter marktleiterin fahrer fahrerin',
        self::FACT => 'né née geboren accès identité login pseudo identifiant instagram facebook digicode interphone passe pin porte passwort kennwort permis plaque véhicule immatriculation naissance âge sécurité sociale geburtsdatum kennzeichen ausweis ausweisnummer führerschein passeport',
        self::WEAK => 'ticket payé payée réglé réglée chèque avantage avantages cagnotte solde bon encaissement gescannt bezahlt carte compte caisse kasse karte konto fidélité',
        self::GREETING => 'merci bienvenue bientôt revoir danke dank willkommen wiedersehen anniversaire geburtstag bravo félicitations appétit fête journée soirée plaisir schönen heureux heureuse ravi ravis',
        self::SALUTATION => 'bonjour bonsoir cher chère hallo lieber liebe geehrte geehrter geehrten',
    ];
    /** Un mot d'une annonce de plusieurs mots s'affiche dans cette annonce; null: il est deja dans une autre. */
    private const SHOWN = [
        'attn' => 'attn.', 'rendez' => 'rendez-vous', 'rendezvous' => null, 'händen' => 'zu Händen', 'namen' => 'auf den Namen',
        'op' => 'op.', 'tenue' => 'caisse tenue par', 'rencontré' => 'vous avez rencontré',
        'accès' => 'code d\'accès', 'identité' => 'carte d\'identité', 'passe' => 'mot de passe', 'pin' => 'code pin', 'porte' => 'code porte', 'né' => 'né le', 'née' => 'née le', 'geboren' => 'geboren am',
        'naissance' => 'date de naissance', 'sécurité' => 'numéro de sécurité sociale', 'sociale' => null,
        'postal' => 'code postal', 'codepostal' => null, 'lieu' => 'lieu de livraison', 'point' => 'point de livraison',
        'bon' => 'bon d\'achat', 'bientôt' => 'à bientôt', 'revoir' => 'au revoir', 'wiedersehen' => 'auf Wiedersehen', 'appétit' => 'bon appétit', 'fête' => 'bonne fête',
        'journée' => 'bonne journée', 'soirée' => 'bonne soirée', 'plaisir' => 'au plaisir de vous revoir', 'schönen' => 'schönen Tag', 'geburtstag' => 'alles Gute zum Geburtstag',
    ];
    private const LINKS = 'a au aux avec vers d date am nach postale famille prevue prevu etabli etablie effectue realise realisee de sur du des l la le les un une en et ou par pour chez n no nr nummer num numero ref reference id code mot votre vos notre nos mon ma mes vous nous avez ete etes e ee ere sse r fidele fideles passee effectuee faite tres visite achat achats confiance passage service beaute joyeux bonne bonnes in der die das den dem ihr ihre ihren ihrem für von durch an auf zu zum zur im sie es wurden wurde haben hat und vielen alles gute gutes guten tag morgen abend sehr einkauf besuch treue bis bald';
    /** Un mot recolle a au moins autant de lettres. */
    private const JOINED_MIN = 5;

    private const TOKENS = '/[\p{L}\p{N}|]+|[^\s\p{L}\p{N}|]/u';
    /** Deux abreviations ecrites avec des signes: « c/o », « z.Hd. ». */
    private const SIGNED = '/\G(?:(?<co>c\s?\/\s?o)|z\s?\.?\s?hd)(?!\p{L})/iu';
    private const TITLE = '(?:M\.?\s+(?:et|ou|&)\s+Mme|Mme|Mlle|Mr\.?|M\.|Monsieur|Madame|Mademoiselle|Herrn?|Hr\.|Frau)';
    private const TITLED = '/^\W{0,3}' . self::TITLE . '(?!\p{L})\s*[.,]?\s*(?<name>\p{L}?)/iu';
    /** Civilites ecrites en entier, que la lecture optique peut abimer (« M0nsieur »). */
    private const TITLES = ['mme', 'mlle', 'monsieur', 'madame', 'mademoiselle', 'herr', 'herrn', 'frau'];
    /** « Prenom NOM » ou « NOM Prenom »: la casse distingue un nom d'un libelle. */
    private const MIXED = '(?:\p{Lu}[\p{Ll}\'’]+(?:[\s-]\p{Lu}\p{Ll}+)*\s+(?:(?:de|du|la|van|von)\s+)*\p{Lu}{2}[\p{Lu}\'’\-]*|\p{Lu}{2}[\p{Lu}\'’\-]*\s+\p{Lu}[\p{Ll}\'’]+(?:-\p{Lu}\p{Ll}+)*)';
    /** Un mot a majuscule (« Anne », « N'Guessan », « McDonald »), et un mot en capitales (« D'ARTAGNAN »). */
    private const TITLECASE = '\p{Lu}(?:[\'’]\p{Lu}|\p{Ll}{1,2}\p{Lu})?[\p{Ll}\'’]+';
    private const CAPITALS = '\p{Lu}[\'’]?\p{Lu}[\p{Lu}\'’\-]*';
    /** « Prenom NOM » ou « NOM Prenom » au debut d'un texte, quoi qui le suive. */
    private const FULL_NAME = '/^\W{0,3}(?:(?<first>' . self::TITLECASE . ')(?:[\s\-]' . self::TITLECASE . ')*\s+(?:(?:de|du|des|la|le|van|von|der|el|ben)\s+)*(?<last>' . self::CAPITALS . ')|(?<caps>' . self::CAPITALS . ')(?:\s+' . self::CAPITALS . ')*\s+(?<given>' . self::TITLECASE . '))(?!\p{L})/u';
    /** Prenoms qui sont aussi un mot courant ou une enseigne. */
    private const FIRST_NAMES = '/^(?:no[eë]l|cora|norma|prime)$/iu';
    /** Mots d'annonce et mots courants qui sont aussi des noms de famille. */
    private const SURNAMES = '/^(?:boucher|boulanger|fromager|poissonnier|chauffeur|serveur|voisin|lieber|porteur|petit|grand|bon|no[eë]l)$/iu';
    /** Mots de liaison dont la suite est un nom. */
    private const BEFORE_NAME = ['de', 'd', 'pour', 'par', 'chez', 'von', 'für', 'durch'];
    /** Une date, une heure ou un nombre ecrit avant l'annonce, avec le mot court ou la ponctuation qui l'accompagne. */
    private const LEAD = '/^[^\p{L}\p{N}]*+(?:(?:(?:lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche|montag|dienstag|mittwoch|donnerstag|freitag|samstag|sonntag|le|du|am|vom|um|[àa]|date|datum|heure|uhrzeit|n[°ºo]?|nr)\s*[.,:°º]*\s*){0,2}+\d[\d.,:\/\-hH]*+(?:\s?(?:uhr|h|x)(?!\p{L}))?(?:\s+(?:janv|f[ée]vr?|mars|avr|mai|juin|juil|ao[uû]t|sept|oct|nov|d[ée]c|jan|feb|m[äa]rz|apr|jun|jul|aug|sep|okt|dez)\p{L}*\.?(?=\s+\d{4}(?!\d)))?[^\p{L}\p{N}]*+)+/iu';
    private const PARTICLE = '/^(?:de|du|des|la|le|van|von|der|el|ben)$/iu';
    /** Un numero de client ou d'abonne; un code-barres est plus long. */
    private const NUMBER = '/^\W{0,3}\d{5,11}\W*$/u';
    /** « A. NOM », « J.-P. NOM ». */
    private const INITIALS_AND_NAME = '/^\W{0,3}(?:\p{Lu}\.[\s\-]?){1,3}\p{Lu}[\p{L}\'’\-]+\W*$/u';
    /** « A4581 »: au moins trois chiffres et une lettre. */
    private const MEMBER_NUMBER = '/^\W*(?:n[°ºo]?\W*)?(?=[A-Z\d\-]*\d{3})(?=[\d\-]*[A-Z])[A-Z\d\-]{4,}\W*$/u';
    private const MEMBERSHIP = '/^\W*(?:n[°ºo]\s*)?(?:carte|compte|fid|kunden|karte|konto)/iu';
    private const INITIAL = '/^\p{Lu}\.?$/u';
    private const PRICE_END = '/\s+-?\d[\d.,]*\s*(?:€|EUR)?\s*\p{L}?\s*$/u';
    /** « 250G », « 5 L », « X20 »: le contenu d'un article. */
    private const CONTENT = '/(?<![\p{L}\d])(?:\d+(?:[.,]\d+)?\s?(?:g|gr|kg|mg|l|cl|ml|dl|cm|mm|x|pcs|stk?)|x\s?\d+)(?![\p{L}\d])/iu';
    private const DONE_BY = '/^\W{0,3}(?:[\p{L}0|]+\s+){1,4}par\s*:?\s*$/iu';
    private const DONE_BY_NAME = '/^\W{0,3}(?i:(?:[\p{L}0|]+\s+){1,4}par)\s*:?\s*(?<rest>\p{Lu}.*)$/u';
    /** Ces mots annoncent une personne, quoi qui les precede: « Table réservée au nom de ». */
    private const ON_BEHALF = '/(?<=\s)(?:au n[o0]m d|p[o0]ur le c[o0]mpte d|[àa] l.attention d|(?:auf den|im) namen )/iu';
    /** Le dernier mot qui introduit un nom ou une adresse, apres quelques mots quelconques: « Livraison express pour ». */
    private const INTRODUCES = '/^(?<label>\W{0,3}\p{L}[^:]{1,45}\s)(?:par|p[o0]ur|chez|avec|vers|[àa]|au|de|v[o0]n|f(?:ü|ue)r|an|nach)(?:\s*$|\s+(?=[\p{Lu}\d]))/iu';
    /** Mots de ce que le magasin dit de lui-meme, ou d'un article: ce qui suit deux-points n'est pas au client. */
    private const OF_THE_SHOP = '/(?<!\p{L})(?:magasins?|si[eè]ge|soci[ée]t[ée]|filiale|markt|boutique|enseigne|agence|restaurant|site|web|rcs|siret|tva|gesch[äa]ft|station|origine?|herkunft|marque|marke|produit|article|artikel|rayon|vente|retrait|drive|service|promotion|offre|cat[ée]gorie|famille)(?!\p{L})/iu';

    /** Les mots sont compares entre eux sans leur accent francais. */
    private const PLAIN = ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'â' => 'a', 'ô' => 'o', 'ç' => 'c'];

    /** @var array<string, array{string, string}>|null */
    private static ?array $words = null;
    /** Nombre de lignes dont la lecture est gardee: la meme ligne est lue par plusieurs regles. */
    private const KEPT_MAX = 500;
    /** @var array<string, ?array<string, mixed>> par ligne */
    private static array $read = [];
    /** @var array<string, int> par ligne */
    private static array $leads = [];

    /**
     * Toutes les annonces connues, par genre: la page de confidentialite les affiche.
     *
     * @return array<string, list<string>>
     */
    public static function listed(): array
    {
        return array_map(static fn (string $list): array => array_values(array_filter(array_map(static fn (string $word): ?string => array_key_exists($word, self::SHOWN) ? self::SHOWN[$word] : $word, explode(' ', $list)))), self::KINDS);
    }

    /**
     * Longueur, en octets, de ce qui precede l'annonce d'une ligne (« 02/12/2026 14:32 Client : … », « 4 Client : … »); 0
     * quand rien ne la precede, ou quand la ligne n'annonce rien.
     *
     * Sans deux-points, un nombre devant un libelle et un prix est une quantite ou un code d'article: il y faut un nom entier.
     */
    public static function lead(string $line): int
    {
        if (count(self::$leads) >= self::KEPT_MAX) {
            self::$leads = [];
        }

        return self::$leads[$line] ??= self::leadOf($line);
    }

    private static function leadOf(string $line): int
    {
        if (preg_match(self::LEAD, $line, $found) === 1 && ($rest = substr($line, strlen($found[0]))) !== '') {
            $label = self::read($rest);
            if (($label['mark'] ?? false) || ($label !== null && $label['rest'] !== null && self::isFullName(substr($rest, $label['rest'])))) {
                return strlen($found[0]);
            }
            $dated = preg_match('/\d\s?[:hH]\s?\d{2}|\d[\/.\-]\d{1,2}[\/.\-]\d{2}|\p{L}{3}/u', $found[0]) === 1;
            $priced = CourseReceiptAnswers::priceStart($rest) !== null;
            // « 4512 Encaissé par Anne Exemple 12,50 »: le mot de liaison et les minuscules disent un nom, et non un article.
            if ($label !== null && $label['rest'] !== null && preg_match('/(?<!\p{L})(?:de|d|pour|par|chez|von|f[üu]r|durch)[\s\'’:]*$/iu', substr($rest, 0, $label['rest'])) === 1 && preg_match('/\p{Ll}/u', $name = substr($rest, $label['rest'])) === 1 && CourseReceiptAnnouncements::startsLikeAName($name)) {
                return strlen($found[0]);
            }
            if (!CourseReceiptAnnouncements::isPlace($line) && ($dated || !$priced)
                && ($label !== null || self::title($rest) === true || self::named($rest, $priced) !== null || self::opens($rest, true) !== null || CourseReceiptAnnouncements::name($rest, $priced) !== null || (preg_match('/(?<!\p{L})cagnott/iu', $rest) === 1 && self::isFullName($rest)) || CourseReceiptAnnouncements::isPrivateFact($rest))) {
                return strlen($found[0]);
            }
        }
        // « Drive Client : … », « TVA 5,5% Client : … »: d'autres mots devant une annonce a deux-points.
        if (preg_match('/^[^:]{1,60}?(?:(?<=\d):(?=\d{2})[^:]{0,60}?)*:(?!\d{2})/u', $line, $before) !== 1 || (self::read($line)['mark'] ?? false) || preg_match('/(?<!\p{L})(?:drive|tva|mwst|ust|ttc|ht)(?!\p{L})|\d/iu', $before[0]) !== 1) {
            return 0;
        }
        preg_match_all('/(?<![\p{L}\p{N}])\p{L}/u', $before[0], $starts, \PREG_OFFSET_CAPTURE);
        foreach ($starts[0] as [, $at]) {
            $label = $at > 0 ? self::read(substr($line, $at)) : null;
            if (($label['mark'] ?? false) && !$label['weak']) {
                $skipped = substr($line, 0, $at);

                return preg_match(self::OF_THE_SHOP, (string) preg_replace('/(?<!\p{L})(?:drive|tva)(?!\p{L})/iu', '', $skipped)) === 1 ? 0 : $at;
            }
        }

        return 0;
    }

    /** Vrai quand un texte commence par « Prenom NOM » ou « NOM Prenom », quoi qui le suive et meme si le nom est aussi un mot d'annonce. */
    public static function isFullName(string $text): bool
    {
        // « Mme NOM » vaut un nom entier; tout en capitales devant un prix, c'est un article (« MR PROPRE 2,49 »).
        if (self::title($text) === true && (preg_match(self::PRICE_END, $text) !== 1 || preg_match('/\p{L}*\p{Ll}/u', $text) === 1)) {
            preg_match_all('/\p{L}[\p{L}\'’\-]+/u', $text, $words);
            $names = array_values(array_filter($words[0], static fn (string $word): bool => !in_array(CourseReceiptText::key($word), array_map(CourseReceiptText::key(...), self::TITLES), true) && preg_match(self::PARTICLE, $word) !== 1));

            return $names !== [] && CourseReceiptAnnouncements::startsLikeAName($names[0]);
        }
        if (preg_match(self::FULL_NAME, $text, $found, \PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $given = $found['first'] ?? (string) $found['given'];
        if ($found['caps'] !== null && preg_match(self::SURNAMES, $found['caps']) !== 1 && (self::knows($found['caps']) || CourseReceiptAnswers::isTicketWord($found['caps']))) {
            return false;
        }

        return preg_match(self::FIRST_NAMES, $given) === 1 || (!self::knows($given) && CourseReceiptAnnouncements::isPersonWord($given) && CourseReceiptAnnouncements::startsLikeAName($given));
    }

    public static function isSurname(string $word): bool
    {
        return preg_match(self::SURNAMES, $word) === 1;
    }

    /**
     * Ce que la ligne annonce et porte elle-meme, ou null.
     *
     * @param bool $priced vrai quand la ligne finit par un prix, ou que la suivante n'est qu'un prix: elle peut alors etre
     *                     celle d'un article
     *
     * @return array{at: int, kind: string}|null place, en octets, du nom ou du renseignement, et son genre (PERSON, CASHIER, FACT)
     */
    public static function named(string $line, bool $priced): ?array
    {
        $label = self::read($line, !$priced);
        if ($label === null) {
            if (preg_match(self::ON_BEHALF, $line, $marker, \PREG_OFFSET_CAPTURE) === 1 && ($later = self::named(substr($line, $marker[0][1]), $priced)) !== null) {
                return ['at' => $marker[0][1] + $later['at'], 'kind' => $later['kind']];
            }

            return self::afterUnknownLabel($line, $priced) ?? self::doneBy($line, $priced) ?? self::beforeCashier($line, $priced);
        }
        if ($label['rest'] === null) {
            return null;
        }
        $rest = substr($line, $label['rest']);
        if ($label['fact'] && $label['mark']) {
            // Devant un prix, le renseignement doit porter un numero.
            if (self::isFact($priced ? (string) preg_replace(self::PRICE_END, '', $rest) : $rest, $priced || $label['digits'])) {
                return ['at' => $label['rest'], 'kind' => self::FACT];
            }
        }
        if (!$label['person']) {
            return null;
        }
        if (!$priced && $label['mark'] && $label['customer'] && preg_match(self::NUMBER, $rest) === 1) {
            return ['at' => $label['rest'], 'kind' => self::FACT];
        }
        $found = ['at' => $label['rest'], 'kind' => $label['cashier'] ? self::CASHIER : self::PERSON];
        if (self::title($rest) === true) {
            return $found;
        }
        // Une annonce peut en suivre une autre: « Livraison : Contact : … ».
        if ($label['mark'] && str_contains($rest, ':')) {
            $nested = (self::read($rest)['mark'] ?? false) ? self::named($rest, $priced) : null;

            return $nested !== null ? ['at' => $label['rest'] + $nested['at'], 'kind' => $nested['kind']] : null;
        }
        if (!$label['mark'] && preg_match(self::CONTENT, $rest) === 1) {
            return null;
        }
        $rest = $priced ? (string) preg_replace(self::PRICE_END, '', $rest) : $rest;
        if ($label['strong'] || ($label['mark'] && !$label['greeting'])) {
            $first = preg_split('/\s+/u', trim($rest))[0] ?? '';

            return preg_match('/^\p{Lu}/u', $first) === 1 && CourseReceiptAnnouncements::isPersonWord($first) ? $found : null;
        }
        if ($priced) {
            return self::isFullName($rest) ? $found : null;
        }

        return self::isFullName($rest) || self::isName($rest, ($label['prep'] && !$label['doubtful']) || $label['cashier'] || $label['greeting'] ? 1 : 2) ? $found : null;
    }

    /**
     * L'annonce qui ouvre la ligne, ou qu'elle porte au milieu (« Table réservée au nom de »), sans regarder ce qui la suit:
     * CourseReceiptAnswers juge la reponse.
     *
     * @param bool $below vrai quand l'adresse du magasin a deja ete lue plus haut
     *
     * @return array{at: ?int, kind: string, firm: bool, link: bool, direct: bool, full: bool, strict: bool, weak: bool, pickup: bool}|null at: place, en
     *         octets, de ce qui suit, null quand c'est sur la ligne suivante; firm: deux-points; link: « de », « pour »,
     *         « chez »…; direct: « Prenom NOM » ou un numero d'adherent suit le mot; full: « Prenom NOM » le suit; strict: seul
     *         un nom entier y repond, le reste etant l'en-tete du magasin; weak: mot de ticket ou de politesse
     */
    public static function announces(string $line, bool $below): ?array
    {
        // « Retrait le 12/12 à 10:30 »: ces deux-points sont ceux d'une heure.
        $label = self::read((string) preg_replace('/(?<=\d):(?=\d{2})/', '.', $line));
        if ($label === null) {
            if (preg_match(self::ON_BEHALF, $line, $marker, \PREG_OFFSET_CAPTURE) !== 1 || ($later = self::announces(substr($line, $marker[0][1]), $below)) === null) {
                return null;
            }

            return ['at' => $later['at'] !== null ? $marker[0][1] + $later['at'] : null] + $later;
        }
        $weak = !$label['customer'] && !$label['staff'] && !$label['place'] && !$label['fact'] && !$label['action'] && !$label['pickup'];
        $rest = $label['rest'] !== null ? substr($line, $label['rest']) : '';
        // « Adresse Prénom NOM », « Adhérent n° A4581 »
        $full = (!$label['weak'] || $label['greeting'] || $label['strong'] || $label['prep'] || $label['mark']) && self::isFullName($rest);
        $strict = $label['place'] && $label['bare'] && !$below;
        if ($strict && !$full && $rest !== '') {
            return null;
        }
        $direct = $full || (($label['customer'] || preg_match(self::MEMBERSHIP, $line) === 1) && preg_match(self::MEMBER_NUMBER, $rest) === 1);
        $link = $label['strong'] || $label['prep'] || ($label['place'] && $label['linked']) || $direct;
        // « Votre … : » d'un mot inconnu: sa suite n'est un nom que si elle en a l'air.
        $firm = ($label['mark'] && !$label['guessed']) || $label['titled'];
        $alone = $label['rest'] === null && !$weak;
        if (!$firm && !$link && !$alone && !$label['guessed']) {
            return null;
        }

        return [
            'at' => $label['rest'],
            'kind' => match (true) {
                $label['fact'] => self::FACT,
                $label['cashier'] => self::CASHIER,
                $label['customer'] || $label['action'] || $label['pickup'] || !$label['place'] => self::PERSON,
                default => self::PLACE,
            },
            'firm' => $firm,
            'link' => $link || $label['guessed'],
            'direct' => $direct,
            'full' => $full,
            'strict' => $strict,
            'weak' => $weak,
            'pickup' => $label['pickup'],
        ];
    }

    /** Vrai pour une civilite et un nom, pour « Prenom NOM » ou « A. NOM ». */
    public static function isPerson(string $text): bool
    {
        return self::title($text) === true || self::isFullName($text) || preg_match(self::INITIALS_AND_NAME, trim($text)) === 1;
    }

    /** Vrai pour un mot d'annonce ou de liaison. */
    public static function knows(string $word): bool
    {
        return isset(self::vocabulary()[CourseReceiptText::key($word)]);
    }

    /** Vrai quand la ligne porte le contenu d'un article (« 250G », « 5 L »). */
    public static function hasContent(string $line): bool
    {
        return preg_match(self::CONTENT, $line) === 1;
    }

    /**
     * Ce que la ligne annonce pour la suivante, ou null. « sure »: un seul mot de nom suffit; sinon il faut une civilite ou
     * « Prenom NOM ».
     *
     * @param bool $below vrai quand l'adresse du magasin a deja ete lue plus haut: ce qui suit « Merci » n'est plus son nom
     *
     * @return array{kind: string, sure: bool, digits: bool, number: bool, named?: bool}|null
     */
    public static function opens(string $line, bool $below): ?array
    {
        $label = self::read($line);
        if ($label === null) {
            if (preg_match(self::ON_BEHALF, $line, $marker, \PREG_OFFSET_CAPTURE) === 1) {
                return self::opens(substr($line, $marker[0][1]), $below);
            }

            return match (true) {
                preg_match(self::DONE_BY, $line) === 1 => ['kind' => self::CASHIER, 'sure' => true, 'digits' => false, 'number' => false],
                self::labelEnd($line) > 0 && preg_match('/:\s*$/', $line) === 1 => ['kind' => self::PERSON, 'sure' => false, 'digits' => false, 'number' => false],
                default => null,
            };
        }
        if ($label['rest'] !== null) {
            return null;
        }
        if ($label['fact'] && $label['mark']) {
            return ['kind' => self::FACT, 'sure' => true, 'digits' => $label['digits'], 'number' => false, 'named' => $label['person']];
        }
        if (!$label['person']) {
            return null;
        }
        $sure = ($label['mark'] && !$label['greeting']) || $label['strong'] || ($label['prep'] && !$label['doubtful']) || $label['cashier'] || $label['salutation'] || $label['titled'] || ($label['greeting'] && $below);

        return ['kind' => $label['cashier'] ? self::CASHIER : self::PERSON, 'sure' => $sure, 'digits' => false, 'number' => $label['mark'] && $label['customer']];
    }

    /**
     * Vrai quand la ligne est ce que celle du dessus annoncait.
     *
     * @param array{kind: string, sure: bool, digits: bool, number: bool, named?: bool} $opened reponse de opens() pour la ligne du dessus
     */
    public static function answers(string $line, array $opened): bool
    {
        if ($opened['kind'] === self::FACT) {
            if (self::isFact($line, $opened['digits']) && count(preg_split('/\s+/u', trim($line)) ?: []) <= 4 && self::read($line) === null) {
                return true;
            }
            // « Cagnotte : », « Anniversaire : »: un numero, une date ou un nom.
            if (!($opened['named'] ?? false)) {
                return false;
            }
        }

        if (self::title($line) === true || ($opened['number'] && preg_match(self::NUMBER, $line) === 1)) {
            return true;
        }
        // « Bonjour », puis « Guten Tag »: une autre annonce n'est pas un nom.
        $label = self::read($line);
        if (($label !== null && $label['rest'] === null) || self::isAllLinks($line)) {
            return false;
        }

        return self::isFullName($line) || ($opened['sure'] && self::isName($line, 1));
    }

    /**
     * Place, en octets, de l'adresse que la ligne annonce et porte; null sans adresse.
     *
     * @param bool $below vrai quand l'adresse du magasin a deja ete lue plus haut
     */
    public static function address(string $line, bool $below): ?int
    {
        $label = self::read($line);
        if ($label === null) {
            return $below && preg_match('/^\W{0,3}(?<label>\p{L}[^:]{1,40}):\s*(?<rest>\S.*)$/u', $line, $found, \PREG_OFFSET_CAPTURE) === 1
                && preg_match(self::OF_THE_SHOP, $found['label'][0]) !== 1 && CourseReceiptAnnouncements::isPlace($found['rest'][0]) ? $found['rest'][1] : null;
        }
        if ($label['rest'] === null || !self::takesPlace($label, $below)) {
            return null;
        }
        $rest = substr($line, $label['rest']);

        return CourseReceiptAnnouncements::isPlace($rest) || ($label['town'] && $label['mark'] && $below && self::isTown($rest)) ? $label['rest'] : null;
    }

    /** Vrai quand l'adresse est sur les lignes suivantes. */
    public static function opensAddress(string $line, bool $below): bool
    {
        $label = self::read($line);

        return $label !== null && $label['rest'] === null && self::takesPlace($label, $below) && ($label['place'] || $label['mark'] || $label['prep'] || $label['strong'] || $label['towards']);
    }

    /** Vrai quand la commune, ou son code, est seule sur la ligne suivante. */
    public static function opensTown(string $line, bool $below): bool
    {
        $label = self::read($line);

        return $label !== null && $label['rest'] === null && $label['town'] && $label['mark'] && $below;
    }

    public static function isTown(string $line): bool
    {
        return preg_match('/^\W{0,3}(?:\d{5}|\p{Lu}[\p{L}\'’\- ]{1,40})\W*$/u', $line) === 1;
    }

    /** Vrai pour un nom d'un a quatre mots, a majuscule, dont aucun n'est un mot courant de ticket. */
    private static function isName(string $text, int $min): bool
    {
        $words = preg_split('/\s+/u', trim((string) preg_replace('/^[^\p{L}\d]+|[^\p{L}\d.]+$/u', '', $text)), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $names = 0;
        foreach ($words as $rank => $word) {
            if ($rank > 0 && (preg_match(self::INITIAL, $word) === 1 || preg_match(self::PARTICLE, $word) === 1)) {
                continue;
            }
            if (preg_match('/^\p{Lu}/u', $word) !== 1 || !CourseReceiptAnnouncements::isPersonWord($word)) {
                return false;
            }
            ++$names;
        }

        return $names >= $min && count($words) <= 4;
    }

    /** Vrai pour une civilite suivie d'un nom, faux pour une civilite seule, null sans civilite. */
    private static function title(string $text): ?bool
    {
        if (preg_match(self::TITLED, $text, $found) === 1) {
            return $found['name'] !== '' ? true : (trim((string) preg_replace('/^\W{0,3}' . self::TITLE . '/iu', '', $text), ' .,:!') === '' ? false : null);
        }
        $words = preg_split('/[^\p{L}\p{N}|]+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return $words !== [] && in_array(CourseReceiptText::key($words[0]), array_map(CourseReceiptText::key(...), self::TITLES), true) ? count($words) > 1 : null;
    }

    /** Vrai quand la ligne n'a que des mots de liaison (« Guten Tag »). */
    private static function isAllLinks(string $line): bool
    {
        $words = preg_split('/[^\p{L}]+/u', $line, -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return $words !== [] && array_filter($words, static fn (string $word): bool => (self::vocabulary()[CourseReceiptText::key($word)][1] ?? null) !== '') === [];
    }

    /**
     * Vrai quand un nom commence ici, apres au moins un mot d'annonce.
     *
     * @param list<string> $keys mots deja lus
     */
    private static function isNameHere(string $text, array $keys): bool
    {
        if (self::isFullName($text)) {
            return true;
        }
        if (preg_match('/^\p{Lu}[\'’](?<name>\p{Lu}[\p{L}\-]*)/u', $text, $found) === 1) {
            return !self::knows($found['name']) && CourseReceiptAnnouncements::isPersonWord($found['name']);
        }

        return in_array(end($keys), self::BEFORE_NAME, true) && preg_match('/^\p{Lu}[\p{L}\'’\-]*/u', $text, $found) === 1 && self::isSurname($found[0]) && self::knows($found[0]);
    }

    private static function isMixedName(string $text): bool
    {
        return preg_match('/^\W{0,3}' . self::MIXED . '\W*$/u', $text) === 1 && self::isName($text, 2);
    }

    private static function isFact(string $text, bool $digits): bool
    {
        return preg_match('/[\p{L}\d]{2}/u', $text) === 1 && preg_match('/(?<![\d.,])\d{1,4}[.,]\d{2}(?![\d.,])/u', $text) !== 1
            && (!$digits || preg_match_all('/\d/', $text) >= 4);
    }

    /**
     * « Un mot inconnu : Prenom NOM »: la forme du nom suffit, quel que soit ce qui l'annonce.
     *
     * @return array{at: int, kind: string}|null
     */
    private static function afterUnknownLabel(string $line, bool $priced): ?array
    {
        if ($priced || preg_match('/^\W{0,3}(?<label>\p{L}[^:]{1,40}):\s*(?<rest>\p{Lu}.*)$/u', $line, $found, \PREG_OFFSET_CAPTURE) !== 1
            || preg_match(self::OF_THE_SHOP, $found['label'][0]) === 1 || !self::isMixedName($found['rest'][0])) {
            return null;
        }

        return ['at' => $found['rest'][1], 'kind' => self::PERSON];
    }

    /**
     * « Emballé par Prenom »: le mot devant « par » dit une action, quelle qu'elle soit.
     *
     * @return array{at: int, kind: string}|null
     */
    private static function doneBy(string $line, bool $priced): ?array
    {
        return !$priced && preg_match(self::DONE_BY_NAME, $line, $found, \PREG_OFFSET_CAPTURE) === 1 && self::isName($found['rest'][0], 1) ? ['at' => $found['rest'][1], 'kind' => self::CASHIER] : null;
    }

    /**
     * « Prenom vous a servi », « Prenom à votre service ».
     *
     * @return array{at: int, kind: string}|null
     */
    private static function beforeCashier(string $line, bool $priced): ?array
    {
        if ($priced || preg_match('/^\W{0,3}(?<name>\p{Lu}[\p{L}\'’\-]+)\s+(?<rest>.+)$/u', $line, $found, \PREG_OFFSET_CAPTURE) !== 1 || !CourseReceiptAnnouncements::isPersonWord($found['name'][0])) {
            return null;
        }
        $words = array_map(CourseReceiptText::key(...), preg_split('/[^\p{L}\p{N}|]+/u', $found['rest'][0], -1, \PREG_SPLIT_NO_EMPTY) ?: []);
        $label = self::read($found['rest'][0]);
        $served = $label !== null && $label['rest'] === null && $label['cashier'] && in_array($words[0], array_map(CourseReceiptText::key(...), ['vous', 'hat']), true);

        return $served || $words === array_map(CourseReceiptText::key(...), ['à', 'votre', 'service']) ? ['at' => $found['name'][1], 'kind' => self::CASHIER] : null;
    }

    /** « Conseiller de vente », « Contact en magasin »: le metier l'emporte sur le mot du magasin. */
    private static function namesJob(string $label): bool
    {
        foreach (preg_split('/[^\p{L}\p{N}|]+/u', $label, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if ((self::vocabulary()[CourseReceiptText::key($word)][1] ?? null) === self::CASHIER || CourseReceiptText::key($word) === CourseReceiptText::key('contact')) {
                return true;
            }
        }

        return false;
    }

    /** Place, en octets, des deux-points qui finissent une annonce courte, ou 0: sans deux-points, ou quand elle parle du magasin ou nomme deja quelqu'un. */
    private static function labelEnd(string $line): int
    {
        return preg_match('/^\W{0,3}(?<label>\p{L}[^:]{1,45}):/u', $line, $found) === 1 && (preg_match(self::OF_THE_SHOP, $found['label']) !== 1 || self::namesJob($found['label']))
            && preg_match('/(?<!\p{L})' . self::MIXED . '\s*$/u', $found['label']) !== 1 ? strlen($found[0]) - 1 : 0;
    }

    /** @param array<string, mixed> $label */
    private static function takesPlace(array $label, bool $below): bool
    {
        // « Adresse », sans autre mot, est celle du magasin quand c'est la premiere du ticket.
        return !$label['pickup'] && ($label['place'] || $label['action'] || $label['customer']) && (!$label['bare'] || $below);
    }

    /**
     * L'annonce qui ouvre la ligne, ou null quand la ligne commence par autre chose.
     *
     * rest: place, en octets, de ce qui suit l'annonce; mark: deux-points, ou un tiret apres un numero; strong: « chez »,
     * « au nom de »; prep: « à », « par », « pour »; titled: rien d'autre qu'une civilite la suit; bare: « Adresse » seul.
     *
     * @param bool $loose vrai quand des mots inconnus peuvent separer l'annonce de ce qui l'introduit (« Livraison express
     *                    pour »): jamais sur la ligne d'un prix
     *
     * @return array{rest: ?int, mark: bool, strong: bool, prep: bool, person: bool, customer: bool, cashier: bool, staff: bool, guessed: bool, linked: bool, action: bool, pickup: bool, place: bool, town: bool, bare: bool, fact: bool, digits: bool, weak: bool, greeting: bool, salutation: bool, titled: bool, towards: bool, doubtful: bool}|null
     */
    private static function read(string $line, bool $loose = true): ?array
    {
        $key = ($loose ? '+' : '-') . $line;
        if (!array_key_exists($key, self::$read)) {
            self::$read = count(self::$read) >= self::KEPT_MAX ? [] : self::$read;
            self::$read[$key] = self::readLabel($line, $loose);
        }

        return self::$read[$key];
    }

    /** @return array<string, mixed>|null */
    private static function readLabel(string $line, bool $loose): ?array
    {
        preg_match_all(self::TOKENS, $line, $matches, \PREG_OFFSET_CAPTURE);
        $tokens = $matches[0];
        $kinds = $keys = [];
        $mark = $numbered = false;
        $rest = null;
        $unknown = 0;
        $colon = self::labelEnd($line);
        $introduced = $loose && $colon === 0 && preg_match(self::INTRODUCES, $line, $before) === 1 ? strlen($before['label']) : 0;
        for ($index = 0, $count = count($tokens); $index < $count; ++$index) {
            [$text, $at] = $tokens[$index];
            if (preg_match('/^[\p{L}\p{N}|]/u', $text) !== 1) {
                if ($keys !== [] && ($text === ':' || ($numbered && preg_match('/^[\-–—\/]$/u', $text) === 1))) {
                    $mark = true;
                    $rest = $tokens[$index + 1][1] ?? null;
                    break;
                }
                if ($keys === [] && $index > 2) {
                    return null;
                }
                if (preg_match('/^[@€%+=]$/u', $text) === 1) {
                    $rest = $at;
                    break;
                }
                continue;
            }
            // « Passage » ouvre une rue, sauf dans « Merci de votre passage ».
            if ($kinds !== [] && $at > $colon && !isset($kinds[self::GREETING]) && CourseReceiptAnnouncements::isPlace(substr($line, $at))) {
                $rest = $at;
                break;
            }
            if (preg_match(self::SIGNED, $line, $signed, 0, $at) === 1) {
                $keys[] = ($signed['co'] ?? '') !== '' ? 'co' : 'zhd';
                $kinds[self::PERSON] = true;
                while (isset($tokens[$index + 1]) && $tokens[$index + 1][1] < $at + strlen($signed[0])) {
                    ++$index;
                }
                continue;
            }
            if (ctype_digit($text)) {
                if ($kinds === []) {
                    return null;
                }
                $counts = isset($kinds[self::PERSON]) || isset($kinds[self::CASHIER]) || isset($kinds[self::WEAK]) || in_array(end($keys), ['n', 'no', 'nr', 'commande', 'bestellung'], true);
                if (!$counts || preg_match('/^[.,]\d/', substr($line, $at + strlen($text))) === 1) {
                    $rest = $at;
                    break;
                }
                $numbered = true;
                continue;
            }
            // « Carte U »: le nom de l'enseigne fait partie de l'annonce.
            if (in_array('carte', $keys, true) && preg_match('/^u$/i', $text) === 1) {
                continue;
            }
            // « Merci de A. NOM »: une initiale, et non « à ».
            if ($kinds !== [] && $at > $colon && preg_match('/^\p{Lu}\.[\s\-]?\p{Lu}/u', substr($line, $at)) === 1) {
                $rest = $at;
                break;
            }
            // « Livraison Anne BOUCHER », « Livraison pour Boucher », « Carte de N'Guessan »: un nom, meme fait de mots connus.
            if ($kinds !== [] && $at > $colon && self::isNameHere(substr($line, $at), $keys)) {
                $rest = $at;
                break;
            }
            [$key, $kind, $used] = self::word($tokens, $index, $line);
            // Devant deux-points, un mot inconnu fait partie de l'annonce (« Contact sur place : »).
            $introducing = $kinds !== [] && $at < $introduced && !(in_array(end($keys), self::BEFORE_NAME, true) && CourseReceiptAnnouncements::startsLikeAName(substr($line, $at)));
            if ($kind === null && ($at < $colon || $introducing) && ++$unknown <= 4) {
                $keys[] = '?';
                continue;
            }
            if ($kind === null) {
                $rest = $at;
                break;
            }
            $numbered = false;
            $keys[] = $key;
            if ($kind !== '') {
                $kinds[$kind] = true;
            }
            $index += $used - 1;
        }
        $guessed = false;
        // « Votre … : »: un metier que KINDS ne connait pas.
        if ($kinds === [] && $mark && $unknown > 0 && in_array($keys[0], ['votre', 'ihr', 'ihre'], true)) {
            $kinds[self::CASHIER] = $guessed = true;
        }
        // « Chez vous : »
        if ($kinds === [] && $mark && $keys === ['chez', 'vous']) {
            $kinds[self::PLACE] = true;
            $keys = ['domicile'];
        }
        // « Pour : », « An: »
        if ($kinds === [] && $mark && count($keys) === 1 && in_array($keys[0], ['pour', 'an', 'für', 'von', 'a'], true)) {
            $kinds[self::PERSON] = true;
        }
        // « Né le », « Geboren am »
        $mark = $mark || (count($keys) === 2 && in_array($keys[0], ['ne', 'nee', 'geboren'], true) && in_array($keys[1], ['le', 'am'], true));
        $title = $rest !== null ? self::title(substr($line, $rest)) : null;
        $titled = $title === false;
        // « Chez » seul ouvre aussi le nom d'un magasin: il y faut une civilite.
        if ($kinds === [] && $keys === ['chez'] && $title !== null) {
            $kinds[self::PERSON] = true;
        }
        if ($kinds === []) {
            return null;
        }
        $welcome = isset($kinds[self::GREETING]) || isset($kinds[self::SALUTATION]);
        // « Bienvenue chez », « Willkommen bei », « Bienvenue à »: le magasin ou sa commune.
        if ($welcome && in_array(end($keys), ['chez', 'a', 'au', 'zu', 'im', 'in', 'zum'], true)) {
            return null;
        }
        $tail = implode(' ', array_slice($keys, -3));
        $strong = preg_match('/(?:^| )(?:au nom(?: du?| de)?|(?:den|im) namen(?: von)?|chez|co|attention(?: de?)?|attn|händen(?: von)?|zhd(?: von)?)$/u', $tail) === 1;
        $prep = count($keys) > 1 && preg_match('/(?:^| )(?:a|par|pour|avec|de|d|von|durch|an|für)$/u', $tail) === 1;
        $customer = isset($kinds[self::PERSON]);
        $cashier = isset($kinds[self::CASHIER]) || array_intersect(['caisse', 'kasse'], $keys) !== [];
        $weakOnly = $kinds !== [] && array_diff(array_keys($kinds), [self::WEAK]) === [];
        $core = $customer || isset($kinds[self::ACTION]) || isset($kinds[self::PICKUP]) || isset($kinds[self::CASHIER]);
        $weak = isset($kinds[self::WEAK]) && ($mark || $strong || $prep);
        $place = isset($kinds[self::PLACE]);
        // « Facture », « Livraison », seuls, titrent un ticket.
        $isTitle = !$mark && !$strong && !$prep && !$titled && !$customer && !isset($kinds[self::CASHIER]) && !$welcome && count($keys) < 2
            && ($rest === null || !self::isFullName(substr($line, $rest)));

        return [
            'rest' => $titled ? null : $rest,
            'mark' => $mark,
            'strong' => $strong,
            'prep' => $prep,
            'person' => ($core || $weak || $welcome) && !$isTitle,
            'customer' => $customer,
            'cashier' => $cashier,
            'staff' => isset($kinds[self::CASHIER]),
            'guessed' => $guessed,
            'linked' => preg_match('/(?:^| )(?:a|par|pour|avec|de|d|von|durch|an|für)$/u', $tail) === 1,
            'action' => isset($kinds[self::ACTION]),
            'pickup' => isset($kinds[self::PICKUP]),
            'place' => $place,
            'town' => array_intersect(['ville', 'commune', 'postal', 'codepostal', 'wohnort'], $keys) !== [],
            'bare' => $place && !$customer && !isset($kinds[self::ACTION]) && array_intersect(['votre', 'ihre', 'mon', 'ma', 'domicile', 'demeurant', 'foyer', 'wohnhaft', 'wohnort'], $keys) === []
                && preg_match('/(?:^| )(?:liefer|rechnungs|zustell|versand|kunden|haus)/', implode(' ', $keys)) !== 1,
            'fact' => isset($kinds[self::FACT]) || ($mark && array_intersect(['anniversaire', 'cagnotte'], $keys) !== []),
            'digits' => array_intersect(['cagnotte', 'anniversaire', 'porte', 'naissance', 'ne', 'nee', 'geboren', 'geburtsdatum'], $keys) !== [],
            'weak' => $weakOnly,
            'greeting' => $welcome,
            'salutation' => isset($kinds[self::SALUTATION]),
            'titled' => $titled,
            'towards' => $kinds !== [] && count($keys) > 1 && in_array(end($keys), ['au', 'aux', 'nach', 'vers'], true),
            // « Carte de », « Ticket de » ouvrent aussi un libelle: il y faut « Prenom NOM ».
            'doubtful' => $weakOnly && !$mark && !$strong && preg_match('/(?:^| )(?:a|pour|de|d|an|für)$/u', $tail) === 1,
        ];
    }

    /**
     * Le mot connu qui commence a cette place, recolle quand une espace le coupe.
     *
     * @param list<array{string, int}> $tokens
     *
     * @return array{string, ?string, int} le mot tel que LINKS ou KINDS l'ecrit, son genre (null: inconnu), et le nombre de morceaux lus
     */
    private static function word(array $tokens, int $index, string $line): array
    {
        $words = self::vocabulary();
        $key = '';
        for ($used = 1; $used <= 3 && isset($tokens[$index + $used - 1]); ++$used) {
            [$text, $at] = $tokens[$index + $used - 1];
            if ($used > 1) {
                [$before, $from] = $tokens[$index + $used - 2];
                $between = substr($line, $from + strlen($before), $at - $from - strlen($before));
                if (trim($between) !== '' || preg_match('/^\p{L}/u', $text) !== 1) {
                    break;
                }
            }
            $key .= CourseReceiptText::key($text);
            if (isset($words[$key]) && ($used === 1 || strlen($key) >= self::JOINED_MIN)) {
                return [$words[$key][0], $words[$key][1], $used];
            }
        }

        return ['', null, 1];
    }

    /** @return array<string, array{string, string}> par CourseReceiptText::key(): le mot, et son genre (vide pour un mot de liaison) */
    private static function vocabulary(): array
    {
        if (self::$words !== null) {
            return self::$words;
        }
        $words = [];
        foreach (['' => self::LINKS] + self::KINDS as $kind => $list) {
            foreach (explode(' ', $list) as $word) {
                // « Käufer » s'ecrit aussi « Kaeufer ».
                foreach ([$word, strtr($word, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue'])] as $written) {
                    $words[CourseReceiptText::key($written)] ??= [strtr($word, self::PLAIN), (string) $kind];
                }
            }
        }

        return self::$words = $words;
    }
}
