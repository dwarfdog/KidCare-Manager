<?php

namespace App\Service\Course\Ai;

/**
 * Repere et retire les lignes personnelles d'un ticket avant qu'il ne soit envoye a un service
 * exterieur. Familles de lignes retirees:
 *  - nom et adresse du client (factures de drive, tickets nominatifs);
 *  - bloc de la carte bancaire (fin du numero de carte, terminal, autorisation, banque);
 *  - prenom ou numero du caissier;
 *  - « Client », « Kunde », « Nom : », « Titulaire » ou « Karteninhaber » suivi d'un nom, avec ou sans deux-points et civilite, sur la meme ligne ou la suivante (et
 *    l'adresse qui suit); « Merci Prenom NOM »; toute ligne portant un IBAN;
 *  - civilite et nom apres une formule de politesse (« Bonjour Mme NOM », « Guten Tag Frau NOM »), ou nom seul (« Bonjour
 *    Prenom »);
 *  - nom apres « Adhérent », « Membre », « Porteur », « Bénéficiaire », « Compte de », « Carte de fidélité de »,
 *    « Livraison à », « Facturé à », « Retrait par » et leurs equivalents allemands, « Merci de votre visite »,
 *    « Commande n° … - », « Votre conseiller », « Patient », « Joyeux anniversaire », « Signature », et l'adresse qui suit;
 *  - adresse annoncee par un mot de livraison, de facturation ou de client, sur la meme ligne ou les suivantes, jusqu'a sa
 *    commune; nom apres les autres annonces, caissier et date de naissance (CourseReceiptAnnouncements);
 *  - civilite et nom devant une cagnotte (« Mme NOM cagnotte 3,20 »): le nom seul est retire;
 *  - nom annonce par un mot du client, de la fidelite ou de politesse sur une ligne qui finit par un prix: seuls ses mots
 *    sont retires, le montant est garde;
 *  - numero de carte bancaire en clair (13 a 19 chiffres): seul le numero est retire;
 *  - adresses e-mail et numeros de telephone francais et allemands, celui du magasin compris: seuls leurs mots sont
 *    retires, le reste de la ligne est garde. Un numero de ticket ou de transaction annonce est garde;
 *  - numero de carte ou de compte de fidelite. Aucun calcul ne s'en sert. Une ligne qui porte aussi un montant
 *    (cagnotte utilisee, remise de la carte) est gardee: seul le numero en est retire. Points, soldes et remises
 *    restent. Le numero est cherche a cote des mots de la carte, puis seul sur l'une des deux lignes qui les suivent.
 *
 * Le reperage se fait a des mots et a des formes connues. Une ligne personnelle d'une forme inconnue,
 * ou que la lecture optique n'a pas su lire, n'est pas reperee: c'est une limite connue.
 */
final class CourseReceiptRedactor
{
    /** Civilites, et lectures abimees de « Mme ». */
    private const TITLE_WORD = '(?:M\.?\s+(?:et|ou|&)\s+Mme|Mme|Mrne|Mne|Mime|Mlle|Mr\.?|M\.|Monsieur|Madame|Herrn?|Hr\.|Frau)';
    /**
     * Une civilite et le debut du nom: une espace, ou un point ou une virgule avec ou sans espace (« M.NOM », « Mme. NOM »,
     * « Madame, NOM »). Sans espace, le nom a au moins deux lettres: « M.I.N. » est un sigle.
     */
    private const TITLED = '(?:' . self::TITLE_WORD . '(?:\s+\p{L}|\s*[.,]\s+\p{L}|\s*[.,]\p{L}{2})|(?:M|Mr|Hr)\.\p{L}{2})';
    private const CUSTOMER_NAME = '/^(?:\W{1,3}me\s+\p{L}|\W{0,3}' . self::TITLED . ')/iu';
    /**
     * « Mme » lu « Mine », devant un mot qui commence par une capitale. La casse compte: « MINE » et « mine » sont des mots
     * d'article.
     */
    private const MISREAD_TITLE = '/^\W{0,3}Mine\s+\p{Lu}[\p{L}\'’\-]+/u';
    private const TITLE_INSIDE = '/(?<!\p{L})' . self::TITLED . '/iu';
    /** Formules de politesse suivies, sur la meme ligne, d'une civilite et d'un nom. */
    private const GREETING = '/^\W{0,3}(?:bonjour|bonsoir|ch(?:er|[eè]re)|[aà]\s+bient[oô]t|au\s+revoir|merci|danke|vielen\s+dank|guten\s+(?:tag|morgen|abend)|hallo|lieber?|sehr\s+geehrter?|auf\s+wiedersehen|bis\s+bald)(?!\p{L}).{0,40}?(?<!\p{L})' . self::TITLED . '/iu';
    /** Mots qui annoncent un numero: ils ne font pas partie du nom qui les entoure. */
    private const NUMBER_WORD = '/^\W*(?:n\s?[°ºo]?|nr|num[ée]ro|nummer|code|id|identifiant|r[ée]f|eur|euros?)\W*$/iu';
    /** Mots qui, apres une civilite et un nom, ouvrent la mention d'une carte, d'un compte ou d'un numero. */
    private const AFTER_NAME = '/^\W*(?:n\s?[°ºo]|nr|num[ée]ro|cartes?|karten?|card|comptes?|konto|clients?|kund\p{L}*|fid\p{L}*|cagnott\p{L}*|waaoh|payback|lidl|kaufland)(?!\p{L})/iu';
    /** Une ligne qui finit par un prix est une ligne d'article (« MR PROPRE 2,49 »), pas le nom du client. */
    private const ENDS_WITH_PRICE = '/(?<![\d.,])(?:\d{1,3}[.,]\d{3}|\d{1,4})[.,]\d{2}\s*(?:€|EUR)?\s*[A-Z]?\s*$/u';
    /**
     * Un nombre en forme de prix en fin de ligne, meme mal lu: « 2,49 B » se lit parfois « 2,498 », et « 2,10 A »,
     * « 2,10 À ».
     */
    private const ENDS_LIKE_PRICE = '/(?<![\d.,])\d{1,4}[.,]\d{2,3}\s*(?:€|EUR)?\s*\p{L}?\s*$/u';
    /** « Client 123456 », « Kunde : 123456 », ou le mot seul, son numero etant alors sur l'une des lignes suivantes. */
    private const CUSTOMER_THEN_NUMBER = '/^\W{0,3}(?:c[l1|]iente?|kunde|kundin)\s*[:.]?\s*(?=(?:[a-z]{1,3}[.\-]?)?\d|[x*#•]{2}|$)/u';
    /**
     * « N° client », « No client », « Numéro de client », « Client N° », « Code client », « Kundennummer »,
     * « Kunden-Nr. », « Kd-Nr »…: le mot n'annonce que ce numero.
     */
    private const CUSTOMER_NUMBER_LABEL = '/(?<![\p{L}\d])(?:(?:n\s?[°ºo*\'’]?|nr|num[ée]ro|r[ée]f(?:[ée]rence)?|code|id|identifiant)\.?\s*(?:de\s+|du\s+)?c[l1|]iente?|(?<!ticket\s)c[l1|]iente?\s*(?:n\s?[°ºo]?|nr|num[ée]ro|id)|(?:kunden?|kd)\.?\s?-?\s?(?:nr|nummer|n[°ºo]?|id))(?!\p{L})/iu';
    private const CUSTOMER_NUMBER_MIN = 4;
    /**
     * « Client », « Nom du client », « Kunde », « Titulaire », « Karteninhaber »… et ce qui les suit. « Nom », « Prénom » et
     * « Name » n'annoncent un nom que devant deux-points.
     */
    private const CUSTOMER_LABEL = '/^\W{0,3}(?:nom\s+(?:du\s+)?client|c[l1|]iente?|kundenname|kunde|kundin|(?:nom(?:\s+(?:et|,|\/|&)\s+pr[ée]noms?|\s+du\s+titulaire)?|pr[ée]noms?(?:\s+et\s+nom)?|(?:vor|nach|familien)?name)(?=\s*:)|titulaire(?:\s+(?:du\s+compte|de\s+la\s+carte|carte))?|(?:karten|konto)?inhaber(?:in)?)(?!\p{L})\s*(?<colon>:?)\s*(?<rest>.*)$/iu';
    /**
     * Mots d'un adherent, d'un compte, d'une livraison ou d'une facture, suivis du nom de la personne: « Adhérent : »,
     * « Compte de », « Carte de fidélité de », « Livraison à »…
     */
    private const NAME_ANNOUNCED = '/^\W{0,3}(?:adh[ée]rente?|membre|mitglied|porteur|b[ée]n[ée]ficiaire|noms?\s+pr[ée]noms?|compte\s+de|(?:carte\s+)?(?:de\s+)?fid[ée]lit[ée]\s+de|(?:livr(?:aison|[ée]e?s?)|factur(?:ation|[ée]e?s?)|exp[ée]di[ée]e?s?)\s+(?:[àa]|pour)|(?:retrait|retir[ée]e?s?|command[ée]e?s?)\s+par|(?:adresse\s+de\s+)(?:livraison|facturation)|(?:liefer|rechnungs)(?:adresse|anschrift)|(?:lieferung|rechnung)\s+an)(?!\p{L})\s*(?<colon>:?)\s*(?<rest>.*)$/iu';
    /**
     * Autres annonces d'un nom. « Signature », « Patient » ou « Anniversaire » peuvent aussi ouvrir un libelle d'article:
     * devant un prix, il y faut deux-points ou « Prenom NOM » (announcedName()).
     */
    private const NAME_ANNOUNCED_TOO = '/^\W{0,3}(?:merci\s+(?:de|pour)\s+votre\s+(?:visite|achat|confiance)|(?:votre\s+)?conseill(?:er|[eè]re)|patiente?|(?:joyeux|bon)\s+anniversaire|signature(?:\s+(?:du\s+)?(?:client|titulaire|porteur))?)(?!\p{L})\s*(?<colon>:?)\s*(?<rest>.*)$/iu';
    /**
     * Annonces d'un nom qui sont aussi des mots de ticket ou d'article: deux-points les distinguent (« Livraison : »,
     * « Fidélité : »), sauf « Destinataire ». Devant un prix, il y faut « Prenom NOM » (announcedName()).
     */
    private const NAME_AFTER_COLON = '/^\W{0,3}(?:(?:destinataire|empf(?:ä|ae?)nger(?:in)?)(?!\p{L})\s*(?<colon>:?)|(?:livraison|facturation|exp[ée]dition|lieferung|(?:(?:carte|compte)\s+(?:de\s+)?)?fid[ée]lit[ée])\s*(?<mark>:))\s*(?<rest>.*)$/iu';
    /** « Carte fidélité NOM Prénom », sans deux-points: seul un nom ecrit comme celui d'une personne est reconnu. */
    private const LOYALTY_THEN_NAME = '/^\W{0,3}(?i:(?:carte|compte)\s+(?:de\s+)?fid[ée]lit[ée])\s+(?<rest>(?:\p{Lu}\p{Ll}+(?:-\p{Lu}\p{Ll}+)*\s+\p{Lu}{2,}|\p{Lu}{2,}\s+\p{Lu}\p{Ll}+)(?!\p{L}).*)$/u';
    /** « Commande 88123 », « N° de commande : 88123 », « Bestellnummer 88123 ». */
    private const ORDER_NUMBER_LABEL = '/^\W{0,3}(?:(?:n\s?[°ºo]|num[ée]ro|r[ée]f(?:[ée]rence)?)\.?\s*(?:de\s+)?)?(?:votre\s+)?(?:commande|bestell(?:ung|-?\s?(?:nr|nummer))|auftrag(?:s-?\s?(?:nr|nummer))?)(?!\p{L})/iu';
    private const ORDER_NUMBER_MIN = 5;
    /** « Commande n° 88123 - NOM »: un tiret, une barre ou deux-points separent le numero du nom. */
    private const ORDER_THEN_NAME = '/^\W{0,3}(?:(?:n\s?[°ºo]|num[ée]ro|r[ée]f(?:[ée]rence)?)\.?\s*(?:de\s+)?)?commande\s*(?:(?:n\s?[°ºo]|nr|num[ée]ro)\.?)?\s*[:#]?\s*(?=[\p{L}\-]*\d)[\p{L}\d]+(?:-[\p{L}\d]+)*\s*(?<colon>[\-–—\/:,|])\s*(?<rest>\p{L}.*)$/iu';
    /** Civilite et nom, puis la cagnotte de la personne. */
    private const TITLE_THEN_PURSE = '/^\W{0,3}' . self::TITLED . '.*(?<!\p{L})cagnott\p{L}*/iu';
    /** Ce qui annonce un nom et peut etre seul sur sa ligne: le nom est alors sur la suivante. */
    private const NAME_BELOW = '/(?::|(?<!\p{L})(?:[àa]|par|an)|adresse|anschrift)\s*$/iu';
    /** Une formule de politesse suivie, sans civilite, d'un prenom ou d'un nom. */
    private const GREETED_NAME = '/^\W{0,3}(?:bonjour|bonsoir|hallo|guten\s+(?:tag|morgen|abend)|ch(?:er|[eè]re)s?\s+(?:cliente?|adh[ée]rente?|membre)s?|(?:lieber?|sehr\s+geehrter?)\s+kund(?:e|in))(?!\p{L})\s*[,:]?\s*(?<rest>.*)$/iu';
    /** « Prenom NOM » ou « NOM Prenom ». */
    private const FIRST_AND_LAST_NAME = '/^(?:\p{Lu}\p{Ll}+(?:-\p{Lu}\p{Ll}+)*\s+\p{Lu}{2,}|\p{Lu}{2,}\s+\p{Lu}\p{Ll}+)(?!\p{L})/u';
    private const POSTCODE_AND_TOWN = '/(?<!\d)\d{5}\s+(?<town>\p{Lu}[\p{L}\'’\- ]+?)\s*$/u';
    private const NAME_AT_END = '/(?<!\p{L})(?:\p{Lu}\p{Ll}+(?:-\p{Lu}\p{Ll}+)*\s+\p{Lu}{2,}|\p{Lu}{2,}\s+\p{Lu}\p{Ll}+)\W*$/u';
    /** Mots courants apres ces annonces, qui ne sont pas un nom. */
    private const NOT_ANNOUNCED = '/^(?:domicile|partir|club|base|tous|toutes|bienvenue|willkommen|monde|chers?|ch[eè]res?|liebe[rs]?|welt|jour|nuit|depuis|avant|apr[eè]s|zusammen|nach|hause|magasin|retrait|livraison|gratuite?|chez|dans|tr[eè]s|bient[oô]t|revenez|drive|internet|web|pr[ée]par[ée]e?|pay[ée]e?|valid[ée]e?|livr[ée]e?|retir[ée]e?|[ée]lectronique|num[ée]rique|obligatoire|non|requise|merci|profitez|d[ée]couvrez|b[ée]n[ée]ficiez|retrouvez|vielen|danke|offerte?|express|standard|bougies?|ballons?|client[eè]le|vente|beaut[ée])[,;:!.]*$/iu';
    /** « N° adhérent », « Carte de membre », « Mitgliedsnummer »: le numero est celui de la personne. */
    private const MEMBER = '/^\W{0,3}(?:(?:n\s?[°ºo]|nr|num[ée]ro|code|id|identifiant)\.?\s*)?(?:d[\'’]\s?|de\s+)?(?:(?:carte|compte)\s+(?:d[\'’]\s?|de\s+)?)?(?:adh[ée]rente?|membre|mitglied(?:s?\s?-?\s?(?:nr|nummer|karte))?)(?!\p{L})/iu';
    private const THANKS = '/^\W{0,3}(?:merci|danke|vielen\s+dank)(?!\p{L})\s*[,:]?\s*(?<rest>.*)$/iu';
    private const TITLE = '/^(?:' . self::TITLED . '|M\s+\p{L})/iu';
    private const NAME_WORD = '/^\p{L}[\p{L}\'’.\-]*[,;:!.]*$/u';
    private const NAME_PARTICLE = '/^(?:de|du|des|la|le|van|von|der|el|ben)$/iu';
    /**
     * Mots courants apres « Client » ou « Merci » qui ne sont pas un prenom ou un nom, et mots des chocolats de la
     * marque Merci.
     */
    private const NOT_A_NAME = '/^(?:de|du|des|pour|et|[aà]|au|aux|en|le|la|les|votre|vos|notre|nos|vous|nous|beaucoup|bien|bonne|fid[eéèê]l.*|tickets?|re[cç]u|copie|exemplaire|conserver|cartes?|num.*|no|nr|code|sans|contact|web|internet|divers|comptoir|passage|vip|privil.*|professionnel|pro|particulier|clients?|kund.*|beleg|f(?:u|ü|ue)rs?|ihr.*|sch(?:o|ö|oe)n|sehr|und|bis|service|total|eur|euros?|visa|mastercard|paiement|magasin|caisse|compte|solde|points?|finest|selection|s[eé]lection|choco.*|schoko.*|storck|assort.*|petits?|tafel|gro(?:ss|ß)e|riegel|crocant|mini|tablette|lait|noire?|amandes?|noisettes?|pralin.*|vielfalt)[,;:!.]*$/iu';
    /**
     * La forme d'un IBAN: deux lettres, deux chiffres, puis 12 a 31 caracteres par groupes de quatre. Un
     * libelle d'article peut avoir cette forme (« LR06 PILE ALCALINE »): hasIban() exige donc aussi dix chiffres.
     */
    private const IBAN_SHAPE = '/\b[A-Z]{2}\d{2}(?:\s?[A-Z0-9]{4}){3,7}(?:\s?[A-Z0-9]{1,3})?\b/u';
    private const ADDRESS = '/^\W{0,3}(?:(?:\d{1,4}\s*(?:bis|ter|[a-d])?\s*,?\s*)?(?:rue|avenue|av\.?|boulevard|bd|chemin|impasse|all[ée]e|place|route|quai|cours|lotissement|r[ée]sidence|square|sentier|ruelle|faubourg|passage|hameau|lieu-?\s?dit)\b|(?:(?:D|F|L|CH)\s?-\s?)?\d{5,6}\s+\p{L})/iu';
    /** « Lindenstr. 4 », « Am Alten Weg 12a », « Hauptstraße 7 »: le numero suit le nom de la rue. */
    private const GERMAN_STREET = '/^\W{0,3}(?:\p{L}[\p{L}\s.\-]*(?:str(?:\.|a(?:ss|ß)e)?|weg|platz|allee|gasse|ring|damm|ufer)|(?:am|an|im|in|zum|zur|auf)\s\p{L}[\p{L}\s.\-]*)\s*\d{1,4}\s?[a-z]?(?![\p{L}\d.,])/iu';
    /**
     * Le debut d'une ligne de code postal et de commune dont la lecture optique a abime le code: cinq ou six signes, au
     * moins quatre chiffres, ou « 67/71/70 ». Une heure et une date courte n'en sont pas. Sert seulement sous le nom du client.
     */
    private const MISREAD_POSTCODE = '/^\W{0,3}(?:(?:D|F|L|CH)\s?-\s?)?(?!\d{1,2}[:hH\/.\-]\d{2}\s)(?=(?:\D?\d){4})(?<code>[\dOoIl|\/\\\\.,\'’:;\-]{5,6}|(?!(?:0?[1-9]|[12]\d|3[01])[\/|](?:0?[1-9]|1[0-2])[\/|])\d{1,2}(?:[\/|\\\\]\d{1,2}){2})\s+\p{L}/u';
    private const ADDRESS_LINES = 3;
    /** Une adresse e-mail; le « @ » est parfois lu « © » ou « ® », ou detache de ce qui l'entoure. */
    private const EMAIL = '/[\p{L}\d._%+\-]+\s?[@©®]\s?[\p{L}\d\-]+(?:\s?\.\s?[\p{L}\d\-]+)*\.\s?\p{L}{2,}/u';
    private const EMAIL_LABEL = '/^\W{0,3}(?:e-?\s?mail|mail|courriel)(?:\s+(?:du\s+)?(?:client|kunde))?(?!\p{L})\s*:?\s*/iu';
    private const PHONE_WORD = '/(?<!\p{L})(?:t[eéè]l(?:[eéè]phone|efon)?|phone|fon|fax|telefax|mobile?|portable|handy|gsm|hotline|rufnummer)(?!\p{L})/iu';
    /**
     * Numeros reconnus sans mot qui les annonce: francais (« 06 12 34 56 78 », « +33 6 12… »), puis allemands
     * (« +4930… », « 030/1234567 », « 0171 1234567 »).
     */
    private const PHONES = [
        '/(?<!\d)\(0\)\s?[1-9](?:[\s.\-]?\d{2}){4}(?!\d)/u',
        '/(?<![\d.,\/\-])0[1-9]([\s.\-\/]?)\d{2}(?:\1\d{2}){3}(?!\d|\1\d{2}(?!\d))/u',
        '/(?<!\d)(?:\+\s?|00)33[\s.]?(?:\(0\))?[\s.]?[1-9](?:[\s.\-]?\d{2}){4}(?!\d)/u',
        '/(?<!\d)(?:\+\s?|00)49[\s.\/\-]?(?:\(0\))?(?:[\s.\/\-]{0,2}\d){6,12}(?!\d)/u',
        '/(?<![\d.,\/\-])\(?0[1-9]\d{1,4}\)?\s?\/\s?\d(?:[\s\-]?\d){3,8}(?!\d)/u',
        '/(?<![\d.,\/\-])01[5-7]\d[\s\-]?\d(?:\s?\d){5,7}(?!\d)/u',
    ];
    /**
     * Ce qui precede un numero de ticket ou de transaction (« Bon-Nr. », « Beleg », « Ticket n° », « N° de ticket : »,
     * « Transaction »), avec les groupes de quatre chiffres qui le commencent.
     */
    private const BEFORE_RECEIPT_NUMBER = '/(?<!\p{L})(?:(?:kassen)?bon|(?:kassen)?beleg|ticket|transaction|transaktions?)(?:\s?-?\s?(?:nr|nummer|n\s?[°ºo]|num[ée]ro|id))?[\s.:#°º\-]*(?<groups>(?:\d{4}[\s\-])*)$/iu';
    private const GROUPS_OF_FOUR = '/^\d{4}(?:[\s\-]\d{4})+$/';
    /** Apres un mot qui annonce un telephone, tout numero d'au moins six chiffres. */
    private const ANNOUNCED_PHONE = '/^[^\d+(]{0,12}([+(]?\d(?:[\s.\-\/()]{0,2}\d){5,14})(?!\d)/u';
    /** Un numero seul sur sa ligne, avec son indicatif allemand: « 030 1234567 ». */
    private const LONE_PHONE = '/^\W*0[1-9]\d{1,4}[\s\-]?\d(?:[\s\-]?\d){4,8}\W*$/u';
    /** Dates a annee entiere et heures: elles ne font pas partie d'un numero de telephone voisin. */
    private const DATE_OR_TIME = '/(?<!\d)\d{1,2}[\/.\-]\d{1,2}[\/.\-]20\d{2}(?!\d)|(?<!\d)\d{1,2}\/(?:0?[1-9]|1[0-2])\/\d{2}(?!\d|\/\d)|(?<!\d)\d{1,2}[:hH]\d{2}(?::\d{2})?(?!\d)/u';
    private const CASHIER = '/accueilli(?:\(?e\)?)?\s+par|servi(?:\(?e\)?)?\s+par|h[oôö]te\s?\(?(?:sse)?\)?(?:\s+de\s+caisse)?\s*:|caissi[eè]re?\s*:|vendeu(?:r|se)\s*:|op[ée]rat(?:eur|rice)\s*:|bediente?\s+(?:Sie|von)(?!\p{L})|(?:Kassierer|Bediener|Mitarbeiter|Verk(?:ä|ae?)ufer)(?:in)?\s*:/iu';
    /** Les memes mots sans deux-points, en debut de ligne, suivis d'un nom ou d'un numero. */
    private const CASHIER_FIRST = '/^\W{0,3}(?:caissi[eè]re?|vendeu(?:r|se)|h[oôö]te(?:sse|\s?\(sse\))?(?:\s+de\s+caisse)?|(?:Kassierer|Bediener|Mitarbeiter|Verk(?:ä|ae?)ufer)(?:in)?)\s+(?:n\s?[°ºo]\s*)?[\p{L}\d]/iu';
    /** Un numero de 13 a 19 chiffres que le nom d'une carte de paiement annonce. */
    private const ANNOUNCED_CARD = '/(?<!\p{L})(?:cartes?|cb|card|karten?|kreditkarte|girocard|visa|master\s?card|maestro|amex|american\s+express)(?!\p{L})(?:[\s:.°º#\-]|(?<!\p{L})(?:n|no|nr|num[ée]ro|nummer|bancaire|bleue|bleu|de|cr[ée]dit|d[ée]bit|paiement|visa|master\s?card|cb|ec)(?!\p{L}))*(?<number>\d(?:[\s\-]?\d){12,18})(?![\d]|[.,]\d)/iu';
    /** Un numero de carte ecrit par groupes (4-4-4-4, 4-4-4-4-3 ou 4-6-5), sans mot qui l'annonce. */
    private const GROUPED_CARD = '/(?<![\d.,\-])(?<number>[2-6]\d{3}([\s\-])\d{4}\2\d{4}\2\d{4}(?:\2\d{3})?|3[47]\d{2}([\s\-])\d{6}\3\d{5})(?![\d]|[.,]\d)/u';
    /** Un numero de 15, 16 ou 19 chiffres d'un seul tenant, seul sur sa ligne: une carte s'il a sa cle de controle. */
    private const LONE_CARD = '/^\W*(?<number>(?:3[47]|4\d|5[1-5]|2[2-7]|6\d)(?:\d{13,14}|\d{17}))\W*$/u';
    /** Un numero groupe que ces mots annoncent est celui du ticket, de la transaction ou de l'entreprise. */
    private const OTHER_NUMBER = '/(?<!\p{L})(?:tickets?|trans\p{L}*|bon|beleg\p{L}*|factures?|rechnung\p{L}*|commandes?|bestell\p{L}*|auftrag\p{L}*|sire[tn]|tse|signatur\p{L}*|s[ée]rie\p{L}*|caisses?|kassen?|op[ée]rations?|autorisation)(?!\p{L})/iu';
    private const CARD_LINE = '/\bPAN\b(?=\s*[:#*X•\d])|Karten-?Nr|[#*X•]{4,}\s?\d{2,4}\b|\*{2,}\S{0,3}\d{3,4}\b|\bA0{5,}\d+|\bAID\b|No\s*AUTO|Auth\.?\s*code|Genehmigung|Terminal-?\s?ID|\bTA-Nr|\bVU-Nr|\bEMV\b|EMV-|\bBNr\b|Soumission|Type de carte|Mode de saisie|PAN se[gq]|Nom d\'usage|\bTID\b|\bMID\b|Trace-Nr|Pos-Info|AS-Zeit|AS-Proc/iu';
    private const CARD_BLOCK_START = '/^\W{0,4}(?:CARTE BANCAIRE|-?K-U-N-D-E-N-B-E-L-E-G-?|Kundenbeleg\s*:?)\W{0,4}$/iu';
    private const CARD_BLOCK_END = '/TICKET CLIENT|A CONSERVER|GEPRUEFT|BITTE BELEG|Beleg aufbewahren|Autorisierung erfolgt/iu';
    private const CARD_BLOCK_MAX_LINES = 26;
    /** Une ligne en forme d'article: des mots, puis un montant et un eventuel code de TVA. */
    private const ITEM_LINE = '/\p{L}{3}.*\s-?\d{1,4}[.,]\d{2}\s*(?:€|EUR)?\s*(?:\(?\p{L}{0,2}\d{0,2}\)?|\d{1,2}(?:[.,]\d{1,2})?\s?%)\s*$/iu';
    /** Quantite et prix a l'unite, sur leur propre ligne, entre deux articles. */
    private const QUANTITY_LINE = '/^\W*\d+(?:[.,]\d+)?\s*(?:kg|gr?|l|cl|ml|st|stk)?\s*[x*×]\s*\d/iu';
    /** Mots d'un recu de carte: leur ligne n'est pas un article, meme avec un montant. */
    private const CARD_SLIP_WORD = '/(?<!\p{L})(?:montant|betrag|summe|total|cartes?|cb|cards?|karten?|kartenzahlung|girocard|visa|master\s?card|maestro|amex|d[ée]bit|cr[ée]dit|credit|lastschrift|banque|bank|bancaire|paiement|payment|zahlung|zahlen|bezahlt|pay[ée]|cash\s?back|pourboire|trinkgeld|service(?:\s+(?:compris|inclus))?(?=\W*\d)|solde|saldo|transaction|autorisation|terminal|commer[cç]ant|h[äa]ndler|eur|euros?)(?!\p{L})/iu';
    /**
     * Les mots d'une carte ou d'un compte de fidelite, a cote desquels un long numero est celui du client; et leurs
     * lectures abimees (« Lid] Plus », « Kundenkart® », « FIDEL TE »).
     */
    private const LOYALTY = '/waaoh|fid[eéèê]l|\bcarte\s+(?:U|auchan|client)\b|unde[nr]ka[rn]|payback|\b(?:li|\p{L}{1,2}d)\S{0,2}\s?plus\b|kaufland\s?card|\bdm-?konto/iu';
    /**
     * « Numéro compte WAAOH », « N° de carte », « No CARTE », et leurs lectures abimees (« Nuuiro comptz », « kumero de
     * carte »): la ligne ne sert qu'a ce numero.
     */
    private const LOYALTY_NUMBER_LABEL = '/(?:^|[^\p{L}\d])(?:\p{L}{1,3}u\p{L}{1,4}o|n[°ºoa]|[°º])\.?\s*(?:de\s+)?(?:compt\p{L}|carte)(?!\p{L})/iu';
    /** « … Id Waaoh : » en fin de ligne (factures de drive): le numero est sur la ligne suivante. */
    private const LOYALTY_LABEL_END = '/(?:waaoh|fid[eéè]li[tl][eéè])\W{0,4}:\s*$/iu';
    /**
     * Ce qui peut accompagner un numero de fidelite ecrit sous le nom de la carte: tout autre mot fait de la ligne une
     * ligne d'article ou de texte.
     */
    private const LOYALTY_NUMBER_COMPANION = '/^\W*(?:\p{L}{0,2}|adh[ée]rente?|membre|mitglied|num|num[eé]ro|carte|card|compte|konto|client|kunde|(?:kunden|kd)\.?-?(?:nr|nummer)|karten-?(?:nr|nummer)|identifiant|solde|cagnotte|points?|pts|eur|euros?)\W*$/iu';
    /** Nombre de lignes lues sous le nom de la carte pour y trouver son numero. */
    private const LOYALTY_LINES_BELOW = 2;
    private const PRICE = '/(?<![\d.,])\d{1,4}\s?[.,]\s?\d{2}(?![\d.,])/u';
    private const LOYALTY_NUMBER_MIN = 6;
    public const HIDDEN_NUMBER = '[numéro masqué]';
    public const HIDDEN_EMAIL = '[adresse masquée]';
    public const HIDDEN_NAME = '[nom masqué]';
    public const KIND_ADDRESS = 'address';
    public const KIND_CASHIER = 'cashier';
    public const KIND_NAME = 'name';
    /** Carte, IBAN, numero de fidelite ou de client, telephone, adresse electronique, date de naissance. */
    public const KIND_OTHER = 'other';
    private const DATE = '/\d{1,2}\s?[\/.\-]\s?\d{1,2}\s?[\/.\-]\s?(?:\d{4}|\d{2})(?:\D{1,8}\d{1,2}\s?[:hH]\s?\d{2})?/u';

    /**
     * Vrai quand des articles commencent a cette ligne d'un recu de carte: elle a la forme d'un article, et la suivante
     * aussi (une ligne de quantite entre les deux ne compte pas).
     *
     * Une seule ligne de cette forme ne suffit pas: le nom du porteur, suivi d'un montant, l'a aussi. Une ligne dont les mots
     * reviennent seuls plus bas dans le recu (le nom du porteur, imprime de nouveau) n'est pas un article.
     *
     * @param list<string> $lines
     */
    private static function opensItems(array $lines, int $index): bool
    {
        if (!self::isItemLine($lines[$index]) || self::wordsComeBack($lines, $index)) {
            return false;
        }
        for ($next = $index + 1, $count = count($lines); $next < $count; ++$next) {
            if ($lines[$next] !== '' && preg_match(self::QUANTITY_LINE, $lines[$next]) !== 1) {
                return self::isItemLine($lines[$next]) && !self::wordsComeBack($lines, $next);
            }
        }

        return false;
    }

    /**
     * Vrai quand une ligne plus basse du recu de carte porte les mots de celle-ci, dans un ordre ou un autre, sans montant.
     *
     * @param list<string> $lines
     */
    private static function wordsComeBack(array $lines, int $index): bool
    {
        $words = self::slipWords((string) preg_replace('/\s-?\d{1,4}[.,]\d{2}\b.*$/u', '', $lines[$index]));
        for ($next = $index + 1, $last = min(count($lines) - 1, $index + self::CARD_BLOCK_MAX_LINES); $words !== [] && $next <= $last; ++$next) {
            if (preg_match('/\d/', $lines[$next]) !== 1 && self::slipWords($lines[$next]) === $words) {
                return true;
            }
            if (preg_match(self::CARD_BLOCK_END, $lines[$next]) === 1) {
                return false;
            }
        }

        return false;
    }

    /** @return list<string> les mots d'une ligne, sans civilite, en minuscules et tries */
    private static function slipWords(string $line): array
    {
        preg_match_all('/\p{L}+/u', mb_strtolower($line), $found);
        $words = array_values(array_diff($found[0], ['m', 'mr', 'mme', 'mlle', 'monsieur', 'madame', 'mademoiselle', 'herr', 'frau']));
        sort($words);

        return $words;
    }

    private static function isItemLine(string $line): bool
    {
        return preg_match(self::ITEM_LINE, $line) === 1 && preg_match(self::CARD_SLIP_WORD, (string) preg_replace('/\s*(?:€|EUR)\s*\S{0,4}\s*$/iu', '', $line)) !== 1
            && preg_match(self::CARD_LINE, $line) !== 1 && !self::isAddressLine($line);
    }

    /**
     * Pour chaque ligne, vrai si elle est personnelle.
     *
     * @param string[] $lines
     * @return list<bool>
     */
    public function personalFlags(array $lines): array
    {
        return array_map(static fn (?string $kind): bool => $kind !== null, $this->flagKinds($lines));
    }

    /**
     * Pour chaque ligne masquee, entierement ou en partie, une des constantes KIND_*; null pour les autres.
     *
     * @param string[] $lines
     * @return list<?string>
     */
    public function maskedKinds(array $lines): array
    {
        $kinds = $this->flagKinds($lines);
        $answers = CourseReceiptAnswers::of(CourseReceiptText::lines($lines));
        foreach ($this->hiddenWords($lines) as $index => $words) {
            if ($words !== [] && $kinds[$index] === null) {
                $line = self::afterLead(CourseReceiptText::plain(array_values($lines)[$index]));
                $kinds[$index] = match (true) {
                    isset($answers[$index]) => self::kindOfAnswer($answers[$index]['kind']),
                    CourseReceiptAnnouncements::address($line, true) !== null, CourseReceiptLabels::address($line, true) !== null, CourseReceiptAnnouncements::townBesidePrice($line) !== null => self::KIND_ADDRESS,
                    (CourseReceiptLabels::named($line, true)['kind'] ?? null) === CourseReceiptLabels::CASHIER => self::KIND_CASHIER,
                    CourseReceiptLabels::named($line, true) !== null,
                    self::announcedName($line, true) !== null, preg_match(self::CUSTOMER_LABEL, $line) === 1, preg_match(self::CUSTOMER_NAME, $line) === 1 => self::KIND_NAME,
                    default => self::KIND_OTHER,
                };
            }
        }

        return $kinds;
    }

    /**
     * @param string[] $lines
     * @return list<?string>
     */
    private function flagKinds(array $lines): array
    {
        $flags = array_map(static fn (string $line): ?string => CourseReceiptText::isTooLong($line) ? self::KIND_OTHER : null, array_values($lines));
        $lines = array_map(trim(...), CourseReceiptText::lines($lines));
        $addressLeft = 0;
        $blockLeft = 0;
        $numberExpected = false;
        $nameExpected = false;
        $namesBeside = self::namesBesidePrices($lines);
        // La premiere adresse du ticket est celle du magasin.
        $placeSeen = false;
        $labelHasColon = false;
        $opened = null;
        $townExpected = false;
        $towns = [];
        $answers = CourseReceiptAnswers::of($lines);
        // Les regles qui suivent lisent chaque ligne depuis son annonce.
        $lines = array_map(self::afterLead(...), $lines);
        $numbersBelow = self::numbersBelow($lines);
        foreach ($lines as $index => $line) {
            $below = $placeSeen;
            $placeSeen = $placeSeen || CourseReceiptAnnouncements::isPlace($line);
            $numberBelow = $numberExpected;
            $numberExpected = preg_match(self::LOYALTY_LABEL_END, $line) === 1 || ($numberExpected && $line === '');
            // Les articles imprimes sous « Carte bancaire » ferment le bloc et passent dans les regles suivantes.
            $blockLeft = $blockLeft > 0 && self::opensItems($lines, $index) ? 0 : $blockLeft;
            if ($blockLeft > 0) {
                $flags[$index] = self::KIND_OTHER;
                $blockLeft = preg_match(self::CARD_BLOCK_END, $line) === 1 ? 0 : $blockLeft - 1;
                continue;
            }
            if (preg_match(self::CARD_BLOCK_START, $line) === 1) {
                $flags[$index] = self::KIND_OTHER;
                $blockLeft = self::CARD_BLOCK_MAX_LINES;
                continue;
            }
            // Ce qui repond a une annonce est retire quelle que soit sa forme; devant un montant, par hiddenWords().
            if (isset($answers[$index]) && !$answers[$index]['priced']) {
                $flags[$index] = self::kindOfAnswer($answers[$index]['kind']);
                $addressLeft = CourseReceiptAnnouncements::hasTown($line) ? 0 : self::ADDRESS_LINES;
                $nameExpected = $labelHasColon = $townExpected = false;
                $opened = null;
                continue;
            }
            // Les tickets ecrivent souvent tout en capitales (« MME MARTIN »): la civilite est reconnue sans egard a la
            // casse. Une civilite suivie d'un nombre en forme de prix est un article, sauf si un mot du client ou d'une
            // carte l'accompagne.
            $introduced = $nameExpected || preg_match(self::TITLE_THEN_PURSE, $line) === 1 || self::namesLoyalty($line) || self::namesCustomerNumber($line);
            $article = !$nameExpected && !($introduced && preg_match(self::TITLE_INSIDE, $line) === 1) && self::isArticleLabel($lines, $index);
            $named = !$article && preg_match(self::CUSTOMER_NAME, $line) === 1 && preg_match(self::ENDS_WITH_PRICE, $line) !== 1 && ($introduced || preg_match(self::ENDS_LIKE_PRICE, $line) !== 1);
            $labelled = (!$article && (self::namesCustomer($line) || self::announcedName($line) !== null)) || ($nameExpected && self::startsWithName($line, 2) && preg_match(self::ENDS_WITH_PRICE, $line) !== 1);
            // Un seul mot sous l'annonce est un nom apres deux-points, ou devant une adresse.
            $labelled = $labelled || ($nameExpected && CourseReceiptAnnouncements::isSurname($line) && !self::isPriceOf($lines, $index) && ($labelHasColon || self::isAddressLine(self::nextLine($lines, $index))));
            $located = preg_match(self::PRICE, $line) !== 1 && (CourseReceiptAnnouncements::address($line, $below) ?? CourseReceiptLabels::address($line, $below)) !== null;
            $located = $located || ($townExpected && !self::isPriceOf($lines, $index) && CourseReceiptLabels::isTown($line));
            // Ce que la ligne porte apres une annonce, ou ce que l'annonce de la ligne du dessus attend.
            $looksPriced = preg_match(self::ENDS_LIKE_PRICE, $line) === 1;
            $found = $located || $looksPriced ? null : CourseReceiptLabels::named($line, self::isPriceOf($lines, $index))['kind'] ?? null;
            $found ??= !$located && $opened !== null && $line !== '' && !$looksPriced && !self::isPriceOf($lines, $index) && CourseReceiptLabels::answers($line, $opened) ? $opened['kind'] : null;
            // « Bonne journée », puis la commune lue dans l'adresse du magasin.
            $found = $found !== null && in_array(mb_strtolower($line), $towns, true) ? null : $found;
            if (preg_match(self::POSTCODE_AND_TOWN, $line, $town) === 1) {
                $towns[] = mb_strtolower($town['town']);
            }
            $opened = $line === '' ? $opened : CourseReceiptLabels::opens($line, $below);
            $townExpected = $line === '' ? $townExpected : CourseReceiptLabels::opensTown($line, $below);
            // « Client : » seul sur sa ligne: le nom est sur la suivante.
            $nameExpected = ($nameExpected && $line === '') || (preg_match(self::CUSTOMER_LABEL, $line, $label) === 1 && trim($label['rest']) === '') || self::announcesNameBelow($line);
            $labelHasColon = $line === '' ? $labelHasColon : str_ends_with($line, ':');
            // Avec un montant sur la ligne, seul le numero est masque (hiddenWords).
            $numbered = self::namesCustomerNumber($line) && preg_match(self::PRICE, $line) !== 1 && self::announcedNumber($line) !== [];
            $misread = preg_match(self::MISREAD_TITLE, $line) === 1 && preg_match(self::PRICE, $line) !== 1 && preg_match(self::ENDS_LIKE_PRICE, $line) !== 1;
            if ($found === CourseReceiptLabels::CASHIER) {
                $flags[$index] = self::KIND_CASHIER;
                continue;
            }
            $labelled = $labelled || $found === CourseReceiptLabels::PERSON;
            if ($named || $labelled || $numbered || $misread || $located || $found !== null || CourseReceiptAnnouncements::isPrivateFact($line)) {
                $flags[$index] = $named || $labelled || $misread ? self::KIND_NAME : ($located ? self::KIND_ADDRESS : self::KIND_OTHER);
                // L'adresse du client suit son nom, sur quelques lignes au plus; une ligne vide ne compte pas. Elle finit
                // avec sa commune.
                $addressLeft = $located && CourseReceiptAnnouncements::hasTown($line) ? 0 : self::ADDRESS_LINES;
                continue;
            }
            if (CourseReceiptAnnouncements::opensAddress($line, $below) || CourseReceiptLabels::opensAddress($line, $below)) {
                $addressLeft = self::ADDRESS_LINES;
                continue;
            }
            if (isset($namesBeside[$index])) {
                // Le nom seul est masque, par hiddenWords(); l'adresse peut suivre.
                $addressLeft = self::ADDRESS_LINES;
                continue;
            }
            if ($addressLeft > 0 && $line !== '') {
                --$addressLeft;
                // La commune finit l'adresse, meme quand un prix ou une quantite est seul en dessous.
                $isTown = preg_match(self::POSTCODE_AND_TOWN, $line) === 1 && preg_match('/^\W{0,3}(?:(?:D|F|L|CH)\s?-\s?)?\d{5}\s/iu', $line) === 1;
                if (preg_match(self::PRICE, $line) !== 1 && ($isTown || !self::isPriceOf($lines, $index)) && self::isAddressLine($line)) {
                    $flags[$index] = self::KIND_ADDRESS;
                    $addressLeft = preg_match(self::MISREAD_POSTCODE, $line) === 1 || CourseReceiptAnnouncements::hasTown($line) ? 0 : max(1, $addressLeft);
                    continue;
                }
            }
            if (!$article && preg_match(self::THANKS, $line, $thanks) === 1 && preg_match(self::ENDS_WITH_PRICE, $line) !== 1 && (preg_match(self::TITLE, $thanks['rest']) === 1 || self::startsWithName($thanks['rest'], 2))) {
                $flags[$index] = self::KIND_NAME;
                continue;
            }
            if (preg_match(self::PRICE, $line) !== 1 && (preg_match(self::LOYALTY_NUMBER_LABEL, $line) === 1 || isset($numbersBelow[$index]) || (($numberBelow || preg_match(self::LOYALTY, $line) === 1 || preg_match(self::MEMBER, $line) === 1) && self::longNumber($line, self::LOYALTY_NUMBER_MIN) !== []))) {
                $flags[$index] = self::KIND_OTHER;
                continue;
            }
            if (!$article && preg_match(self::GREETING, $line) === 1 && preg_match(self::ENDS_WITH_PRICE, $line) !== 1) {
                $flags[$index] = self::KIND_NAME;
                continue;
            }
            if (preg_match(self::CASHIER_FIRST, $line) === 1 && preg_match(self::PRICE, $line) !== 1) {
                $flags[$index] = self::KIND_CASHIER;
                continue;
            }
            if (preg_match(self::CASHIER, $line) === 1 || CourseReceiptAnnouncements::namesCashier($line) || preg_match(self::CARD_LINE, $line) === 1 || $this->hasIban($line)) {
                $flags[$index] = preg_match(self::CASHIER, $line) === 1 || CourseReceiptAnnouncements::namesCashier($line) ? self::KIND_CASHIER : self::KIND_OTHER;
            }
        }

        return $flags;
    }

    private static function kindOfAnswer(string $kind): string
    {
        return match ($kind) {
            CourseReceiptLabels::CASHIER => self::KIND_CASHIER,
            CourseReceiptLabels::PLACE => self::KIND_ADDRESS,
            CourseReceiptLabels::FACT => self::KIND_OTHER,
            default => self::KIND_NAME,
        };
    }

    /** La ligne sans ce qui precede son annonce (CourseReceiptLabels::lead()), ni ses espaces de bord. */
    private static function afterLead(string $line): string
    {
        $line = trim($line);

        return substr($line, CourseReceiptLabels::lead($line));
    }

    /** Nombre de mots devant l'annonce de la ligne: les places des mots se comptent depuis le debut de la ligne. */
    private static function wordsBefore(string $line): int
    {
        $line = trim($line);
        $lead = substr($line, 0, CourseReceiptLabels::lead($line));

        return $lead === '' ? 0 : count(self::words($lead)) - (preg_match('/\s$/u', $lead) === 1 ? 0 : 1);
    }

    /**
     * @param list<int> $places
     *
     * @return list<int>
     */
    private static function shifted(array $places, int $by): array
    {
        return $by === 0 ? $places : array_map(static fn (int $place): int => $place + $by, $places);
    }

    /** Vrai pour une ligne qui a la forme d'une rue, d'une commune apres son code, ou d'un complement d'adresse. */
    private static function isAddressLine(string $line): bool
    {
        return preg_match(self::ADDRESS, $line) === 1 || preg_match(self::GERMAN_STREET, $line) === 1 || preg_match(self::MISREAD_POSTCODE, $line) === 1 || CourseReceiptAnnouncements::isComplement($line);
    }

    /** @param list<string> $lines */
    private static function nextLine(array $lines, int $index): string
    {
        for ($next = $index + 1; isset($lines[$next]); ++$next) {
            if (trim($lines[$next]) !== '') {
                return trim($lines[$next]);
            }
        }

        return '';
    }

    /**
     * Vrai quand la ligne suivante n'est qu'un prix ou une quantite: la ligne est alors un libelle d'article.
     *
     * @param list<string> $lines
     */
    private static function isPriceOf(array $lines, int $index): bool
    {
        return CourseReceiptAnswers::isPriceOrQuantity(self::nextLine($lines, $index));
    }

    /**
     * Vrai quand une ligne qu'aucune annonce n'introduit est un libelle d'article: son prix est seul sur la ligne suivante, ou
     * elle porte un contenu (« MR PROPRE 1L »). Deux-points, une civilite apres une annonce ou « Prenom NOM » restent ceux
     * d'une personne.
     *
     * @param list<string> $lines
     */
    private static function isArticleLabel(array $lines, int $index): bool
    {
        $line = $lines[$index];
        if (str_contains($line, ':') || preg_match(self::GREETING, $line) === 1 || preg_match(self::NAME_AT_END, $line) === 1 || (preg_match(self::CUSTOMER_LABEL, $line, $label) === 1 && preg_match(self::TITLE, $label['rest']) === 1)) {
            return false;
        }

        return self::isPriceOf($lines, $index) || CourseReceiptLabels::hasContent($line);
    }

    /** Vrai quand la ligne est « Client », « Kunde », « Nom : », « Titulaire »… suivi d'un nom, avec ou sans deux-points et civilite. */
    private static function namesCustomer(string $line): bool
    {
        if (preg_match(self::CUSTOMER_LABEL, $line, $label) !== 1 || preg_match(self::ENDS_WITH_PRICE, $line) === 1) {
            return false;
        }

        return $label['colon'] !== '' ? preg_match('/^\p{L}/u', $label['rest']) === 1 : (preg_match(self::TITLE, $label['rest']) === 1 || self::startsWithName($label['rest'], 1));
    }

    /**
     * Place, en octets, du nom qu'une ligne annonce par un mot d'adherent, de compte, de livraison, de facture ou de
     * commande, ou par une formule de politesse; null quand elle n'en porte pas. Devant un prix, une annonce qui peut
     * aussi ouvrir un libelle d'article n'en est une que suivie de deux-points, ou d'un nom ecrit comme celui d'une
     * personne (« Prenom NOM »): deux mots de meme casse peuvent etre ceux d'un article.
     */
    private static function announcedName(string $line, bool $priced = false): ?int
    {
        if (!$priced && preg_match(self::ENDS_LIKE_PRICE, $line) === 1) {
            return null;
        }
        if ($priced && !str_contains($line, ':') && CourseReceiptLabels::hasContent($line)) {
            return null;
        }

        return self::labelledName($line, $priced) ?? CourseReceiptAnnouncements::name($line, $priced);
    }

    private static function labelledName(string $line, bool $priced): ?int
    {
        if (preg_match(self::NAME_ANNOUNCED, $line, $found, \PREG_OFFSET_CAPTURE) !== 1 && preg_match(self::ORDER_THEN_NAME, $line, $found, \PREG_OFFSET_CAPTURE) !== 1) {
            $colonCounts = preg_match(self::NAME_ANNOUNCED_TOO, $line, $found, \PREG_OFFSET_CAPTURE) === 1;
            if (!$colonCounts && preg_match(self::GREETED_NAME, $line, $found, \PREG_OFFSET_CAPTURE) !== 1 && preg_match(self::NAME_AFTER_COLON, $line, $found, \PREG_OFFSET_CAPTURE) !== 1 && preg_match(self::LOYALTY_THEN_NAME, $line, $found, \PREG_OFFSET_CAPTURE) !== 1) {
                return null;
            }
            if ($priced && (!$colonCounts || ($found['colon'][0] ?? '') === '') && preg_match(self::FIRST_AND_LAST_NAME, $found['rest'][0]) !== 1) {
                return null;
            }
        }
        [$rest, $from] = $found['rest'];
        if (preg_match(self::NOT_ANNOUNCED, self::words($rest)[0] ?? '') === 1) {
            return null;
        }

        return preg_match(self::TITLE, $rest) === 1 || self::startsWithName($rest, 1) ? $from : null;
    }

    /** Vrai quand la ligne n'est que l'annonce d'un nom (« Livraison à : »). */
    private static function announcesNameBelow(string $line): bool
    {
        return (preg_match(self::NAME_ANNOUNCED, $line, $found) === 1 || preg_match(self::NAME_ANNOUNCED_TOO, $line, $found) === 1 || preg_match(self::NAME_AFTER_COLON, $line, $found) === 1) && trim($found['rest']) === '' && preg_match(self::NAME_BELOW, $line) === 1;
    }

    /**
     * Vrai quand un libelle porte quelque chose de personnel: il est juge avec un montant a sa suite, comme la ligne du
     * ticket d'ou il vient, car la forme d'une ligne d'article en depend (« MR PROPRE 2,49 »).
     *
     * Regle de tout texte qui part vers un service exterieur sans etre un ticket entier (clean()): un libelle ainsi repere
     * n'est pas envoye.
     *
     * @param float|null $amount montant ecrit sur la ligne; un montant quelconque quand il n'est pas connu
     */
    public function hidesLabel(string $label, ?float $amount = null): bool
    {
        $label = implode(' ', self::words(CourseReceiptText::plain($label)));
        if ($label === '' || CourseReceiptText::isTooLong($label)) {
            return $label !== '';
        }
        $lines = [$label . ' ' . number_format(min(9999.99, abs($amount ?? 1.0)), 2, ',', '')];
        // Sans prix, « Bonjour Prenom » est une personne; tout en capitales, un libelle peut etre celui d'un article.
        $named = CourseReceiptLabels::named($label, false);
        if (CourseReceiptLabels::address($label, true) !== null || ($named !== null && (str_contains(substr($label, 0, $named['at']), ':') || preg_match('/\p{Ll}/u', substr($label, $named['at'])) === 1))) {
            return true;
        }

        return $this->personalFlags($lines)[0] || $this->hiddenWords($lines)[0] !== [];
    }

    /**
     * Lignes d'un ticket retirees ou masquees en partie par clean(), telles qu'elles y sont ecrites.
     *
     * @return list<string>
     */
    public function hiddenLines(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $flags = $this->personalFlags($lines);
        $words = $this->hiddenWords($lines);

        return array_values(array_filter($lines, static fn (string $line, int $index): bool => trim($line) !== '' && ($flags[$index] || $words[$index] !== []), \ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Vrai quand le texte commence par au moins ce nombre de mots qui peuvent etre un prenom ou un nom (« Jean de la
     * TOUR »: deux).
     */
    private static function startsWithName(string $text, int $count): bool
    {
        $found = 0;
        foreach (self::words($text) as $word) {
            if ($found > 0 && preg_match(self::NAME_PARTICLE, $word) === 1) {
                continue;
            }
            if (preg_match(self::NAME_WORD, $word) !== 1 || preg_match(self::NOT_A_NAME, $word) === 1) {
                return false;
            }
            if (++$found >= $count) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mots a masquer dans les lignes gardees: une adresse e-mail, un numero de telephone ou de carte bancaire, le nom, le
     * numero de client ou de fidelite d'une ligne qui porte aussi un montant.
     *
     * @param string[] $lines toutes les lignes, dans l'ordre: ce qui annonce le numero peut etre au-dessus de son numero
     *
     * @return list<list<int>> pour chaque ligne, places des mots, la ligne etant coupee aux espaces
     */
    public function hiddenWords(array $lines): array
    {
        $lines = CourseReceiptText::lines($lines);
        $read = array_map(self::afterLead(...), $lines);
        $numbersBelow = self::numbersBelow($read);
        $namesBeside = self::namesBesidePrices($lines);
        $hidden = [];
        foreach ($lines as $index => $line) {
            $announced = self::shifted([...($numbersBelow[$index] ?? (self::announcedNumber($read[$index]) ?? [])), ...self::orderWords($read[$index])], self::wordsBefore($line));
            $places = array_unique([...$announced, ...self::contactWords($line), ...self::cardWords($line), ...($namesBeside[$index] ?? [])]);
            sort($places);
            $hidden[] = $places;
        }

        return $hidden;
    }

    /**
     * Places des mots d'un numero de commande, sur une ligne sans montant.
     *
     * @return list<int>
     */
    private static function orderWords(string $line): array
    {
        return preg_match(self::ORDER_NUMBER_LABEL, trim($line)) === 1 && preg_match(self::PRICE, $line) !== 1 ? self::longNumber($line, self::ORDER_NUMBER_MIN) : [];
    }

    /**
     * Places des mots d'une adresse e-mail ou d'un numero de telephone.
     *
     * @return list<int>
     */
    private static function contactWords(string $line): array
    {
        $line = trim($line);
        preg_match_all(self::EMAIL, $line, $found, \PREG_OFFSET_CAPTURE);
        $spans = array_map(static fn (array $one): array => [$one[1], $one[1] + strlen($one[0])], $found[0]);
        // La lecture optique detache parfois le debut de l'adresse: tout ce qui suit « E-mail » en fait partie.
        if ($spans !== [] && preg_match(self::EMAIL_LABEL, $line, $label) === 1 && strlen($label[0]) < $spans[0][0]) {
            $spans[0][0] = strlen($label[0]);
        }
        // Meme longueur: les places trouvees restent celles de la ligne.
        $digits = (string) preg_replace_callback(self::DATE_OR_TIME, static fn (array $one): string => str_repeat('x', strlen($one[0])), $line);
        $announced = preg_match(self::PHONE_WORD, $digits, $word, \PREG_OFFSET_CAPTURE) === 1;
        $before = count($spans);
        foreach (self::PHONES as $pattern) {
            preg_match_all($pattern, $digits, $found, \PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [$number, $start]) {
                if (self::isReceiptNumber(substr($digits, 0, $start), $number)) {
                    continue;
                }
                // D'un seul tenant devant un prix, sans mot qui l'annonce: le code d'un article.
                if ($announced || !ctype_digit($number) || preg_match(self::PRICE, $line) !== 1) {
                    $spans[] = [$start, $start + strlen($number)];
                }
            }
        }
        if (count($spans) === $before) {
            if ($announced) {
                $from = $word[0][1] + strlen($word[0][0]);
                if (preg_match(self::ANNOUNCED_PHONE, substr($digits, $from), $found, \PREG_OFFSET_CAPTURE) === 1) {
                    $spans[] = [$from + $found[1][1], $from + $found[1][1] + strlen($found[1][0])];
                }
            } elseif (preg_match(self::LONE_PHONE, $digits) === 1) {
                $spans[] = [0, strlen($line)];
            }
        }

        return self::placesOf($line, $spans);
    }

    /** Vrai quand ce qui precede le numero l'annonce comme celui d'un ticket ou d'une transaction: ce n'est pas un telephone. */
    private static function isReceiptNumber(string $before, string $number): bool
    {
        return preg_match('/^\d/', $number) === 1 && preg_match(self::BEFORE_RECEIPT_NUMBER, $before, $found) === 1
            && ($found['groups'] === '' || preg_match(self::GROUPS_OF_FOUR, $number) === 1);
    }

    /**
     * Places des mots d'un numero de carte bancaire en clair: annonce par le nom d'une carte, ecrit par groupes, ou seul
     * sur sa ligne avec une cle de controle juste.
     *
     * Un code-barres d'article (13 ou 14 chiffres d'un seul tenant, suivis d'un libelle et d'un prix), un numero de ticket,
     * de transaction ou d'entreprise n'en est pas un.
     *
     * @return list<int>
     */
    private static function cardWords(string $line): array
    {
        $line = trim($line);
        if (preg_match(self::ANNOUNCED_CARD, $line, $found, \PREG_OFFSET_CAPTURE) === 1) {
            [$number, $start] = $found['number'];
            $isBarcode = preg_match('/^\d{13,14}$/', $number) === 1 && preg_match(self::PRICE, $line) === 1 && preg_match('/^\s*\p{L}/u', substr($line, $start + strlen($number))) === 1;

            return $isBarcode ? [] : self::placesOf($line, [[$start, $start + strlen($number)]]);
        }
        if (preg_match(self::GROUPED_CARD, $line, $found, \PREG_OFFSET_CAPTURE) === 1 && preg_match(self::OTHER_NUMBER, $line) !== 1) {
            return self::placesOf($line, [[$found['number'][1], $found['number'][1] + strlen($found['number'][0])]]);
        }
        if (preg_match(self::LONE_CARD, $line, $found, \PREG_OFFSET_CAPTURE) === 1 && self::hasCheckDigit($found['number'][0])) {
            return self::placesOf($line, [[$found['number'][1], $found['number'][1] + strlen($found['number'][0])]]);
        }

        return [];
    }

    /** Vrai quand le dernier chiffre est la cle de controle des cartes de paiement (somme de Luhn). */
    private static function hasCheckDigit(string $number): bool
    {
        $sum = 0;
        foreach (array_reverse(str_split($number)) as $rank => $digit) {
            $value = (int) $digit * ($rank % 2 === 1 ? 2 : 1);
            $sum += $value > 9 ? $value - 9 : $value;
        }

        return $sum % 10 === 0;
    }

    /**
     * Places des mots d'un nom ecrit sur une ligne qui finit par un prix, quand un mot du client, de la fidelite ou de
     * politesse l'annonce, sur cette ligne ou sur la precedente (« Client : »).
     *
     * Apres « Client », « Kunde », « Nom : », « Titulaire »…, tous les mots jusqu'au montant; ailleurs, la civilite et les mots qui la suivent. Une
     * civilite que rien n'annonce, devant un prix, est un article (« MR PROPRE 2,49 »).
     *
     * @param list<string> $lines
     *
     * @return array<int, list<int>> places des mots, par ligne; une ligne sans nom n'y est pas
     */
    private static function namesBesidePrices(array $lines): array
    {
        $found = [];
        $expected = $afterBlank = false;
        $placeSeen = false;
        // Vrai sous une rue personnelle dont la commune n'a pas encore ete lue.
        $inAddress = $underStreet = false;
        $answers = CourseReceiptAnswers::of($lines);
        foreach ($lines as $index => $line) {
            $printed = trim($line);
            $before = self::wordsBefore($printed);
            $line = self::afterLead($printed);
            $below = $placeSeen;
            $isPlace = CourseReceiptAnnouncements::isPlace($line);
            $placeSeen = $placeSeen || $isPlace;
            $located = CourseReceiptAnnouncements::address($line, $below) ?? CourseReceiptLabels::address($line, $below);
            $town = $underStreet ? CourseReceiptAnnouncements::townBesidePrice($line) : null;
            if ($line !== '') {
                $inAddress = $located !== null || CourseReceiptAnnouncements::opensAddress($line, $below) || CourseReceiptLabels::opensAddress($line, $below) || self::announcesNameBelow($line) || preg_match(self::CUSTOMER_LABEL, $line) === 1
                    || ($inAddress && preg_match(self::PRICE, $line) !== 1 && (self::isAddressLine($line) || self::startsWithName($line, 1)));
                $inAddress = $inAddress && !CourseReceiptAnnouncements::hasTown($line);
                $underStreet = $inAddress && ($isPlace || $located !== null || ($underStreet && CourseReceiptAnnouncements::isComplement($line)));
            }
            // Une ligne vide, puis un prix: des articles, et non la suite de l'annonce.
            $announced = $expected && !$afterBlank;
            $afterBlank = $line === '';
            $labelled = preg_match(self::CUSTOMER_LABEL, $line, $label, \PREG_OFFSET_CAPTURE) === 1;
            $expected = ($expected && $line === '') || ($labelled && trim($label['rest'][0]) === '') || self::announcesNameBelow($line);
            if (isset($answers[$index])) {
                if ($answers[$index]['priced']) {
                    preg_match_all('/\S+/u', $printed, $words, \PREG_OFFSET_CAPTURE);
                    $found[$index] = array_keys(array_filter($words[0], static fn (array $word): bool => $word[1] + strlen($word[0]) > $answers[$index]['from'] && $word[1] < $answers[$index]['to']));
                }
                continue;
            }
            if (preg_match(self::ENDS_WITH_PRICE, $line, $price, \PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            // « Permis : 14AB34571 0,00 »: tout ce qui est entre l'annonce et le prix.
            $fact = CourseReceiptLabels::named($line, true);
            if (($fact['kind'] ?? null) === CourseReceiptLabels::FACT) {
                preg_match_all('/\S+/u', $line, $words, \PREG_OFFSET_CAPTURE);
                $found[$index] = self::shifted(array_keys(array_filter($words[0], static fn (array $word): bool => $word[1] >= $fact['at'] && $word[1] + strlen($word[0]) <= $price[0][1])), $before);
                continue;
            }
            // Un contenu (« KUNDE KAFFEE 500G 4,99 ») ou un mot courant (« CLIENT FIDELE -0,30 ») est celui d'un article ou d'une remise.
            $labelled = $labelled && ($label['colon'][0] !== '' || (!CourseReceiptLabels::hasContent($line) && preg_match(self::NOT_A_NAME, self::words($label['rest'][0])[0] ?? '') !== 1));
            $whole = $labelled || $located !== null || $town !== null;
            if ($located !== null || $town !== null) {
                $start = $located ?? $town;
            } elseif ($labelled) {
                $start = $label['rest'][1];
            } elseif (($announced || preg_match(self::GREETING, $line) === 1 || preg_match(self::TITLE_THEN_PURSE, $line) === 1 || self::namesLoyalty($line) || self::namesCustomerNumber($line)) && preg_match(self::TITLE_INSIDE, $line, $title, \PREG_OFFSET_CAPTURE) === 1) {
                $start = $title[0][1];
            } elseif (($named = self::announcedName($line, true) ?? CourseReceiptLabels::named($line, true)['at'] ?? null) !== null) {
                $start = $named;
            } else {
                continue;
            }
            preg_match_all('/\S+/u', $line, $words, \PREG_OFFSET_CAPTURE);
            $places = [];
            $named = false;
            foreach ($words[0] as $place => [$word, $from]) {
                if ($from < $start) {
                    continue;
                }
                if ($from + strlen($word) > $price[0][1] || (!$whole && preg_match(self::AFTER_NAME, $word) === 1)) {
                    break;
                }
                if (preg_match(self::NUMBER_WORD, $word) === 1 || preg_match('/[\p{L}\d]/u', $word) !== 1 || preg_match(self::PRICE, $word) === 1 || preg_match(self::DATE, $word) === 1) {
                    continue;
                }
                $places[] = $place;
                $named = $named || (preg_match('/\p{L}{2}/u', $word) === 1 && preg_match('/\d/', $word) !== 1);
            }
            if ($named) {
                $found[$index] = self::shifted($places, $before);
            }
        }

        return $found;
    }

    /**
     * @param list<array{int, int}> $spans debut et fin, en octets, de ce qui est a masquer
     *
     * @return list<int> places des mots touches, la ligne etant coupee aux espaces
     */
    private static function placesOf(string $line, array $spans): array
    {
        if ($spans === []) {
            return [];
        }
        preg_match_all('/\S+/u', $line, $words, \PREG_OFFSET_CAPTURE);
        $places = [];
        foreach ($words[0] as $place => [$text, $start]) {
            foreach ($spans as [$from, $to]) {
                if ($start < $to && $start + strlen($text) > $from) {
                    $places[] = $place;
                    break;
                }
            }
        }

        return $places;
    }

    private static function namesLoyalty(string $line): bool
    {
        return preg_match(self::LOYALTY, $line) === 1 || preg_match(self::LOYALTY_NUMBER_LABEL, $line) === 1 || preg_match(self::MEMBER, $line) === 1;
    }

    private static function namesCustomerNumber(string $line): bool
    {
        return preg_match(self::CUSTOMER_THEN_NUMBER, mb_strtolower(trim($line))) === 1 || preg_match(self::CUSTOMER_NUMBER_LABEL, $line) === 1;
    }

    /**
     * Places des mots du numero de fidelite ou de client d'une ligne qui l'annonce; vide quand il n'y est pas.
     *
     * @return list<int>|null null: la ligne n'annonce aucun de ces numeros
     */
    private static function announcedNumber(string $line): ?array
    {
        return self::namesLoyalty($line) || self::namesCustomerNumber($line) ? self::longNumber($line, self::numberMin($line)) : null;
    }

    /**
     * Un numero de client peut etre court; apres le seul mot « Client », ou le nom d'une carte, il doit etre plus long.
     */
    private static function numberMin(string $line): int
    {
        return preg_match(self::CUSTOMER_NUMBER_LABEL, $line) === 1 ? self::CUSTOMER_NUMBER_MIN : self::LOYALTY_NUMBER_MIN;
    }

    /**
     * Numeros de fidelite ou de client ecrits sous ce qui les annonce (« CARTE DE FIDELITE », puis « N° 2990 0012
     * 3456 »). La ligne ne porte alors que ce numero, au plus avec un montant ou un mot qui l'annonce: un code-barres
     * suivi d'un libelle est un article.
     *
     * @param list<string> $lines
     *
     * @return array<int, list<int>> places des mots du numero, par ligne
     */
    private static function numbersBelow(array $lines): array
    {
        $found = [];
        $left = 0;
        $min = self::LOYALTY_NUMBER_MIN;
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $number = self::announcedNumber($line);
            if ($number !== null) {
                $min = self::numberMin($line);
                // Une ligne qui porte deja le numero, ou un montant (« Remise fidélité -0,50 »), n'en annonce pas un
                // autre.
                $left = $number === [] && preg_match(self::PRICE, $line) !== 1 ? self::LOYALTY_LINES_BELOW : 0;
                continue;
            }
            if ($left === 0) {
                continue;
            }
            --$left;
            $number = self::longNumber($line, $min);
            $others = array_diff_key(self::words($line), array_flip($number));
            $foreign = array_filter($others, static fn (string $word): bool => preg_match(self::LOYALTY_NUMBER_COMPANION, $word) !== 1 && preg_match(self::PRICE, $word) !== 1);
            if ($number !== [] && $foreign === []) {
                $found[$index] = $number;
                $left = 0;
            }
        }

        return $found;
    }

    /**
     * Places des mots qui forment un numero d'au moins $min chiffres (ou signes de masquage), ecrit d'un bloc ou en
     * groupes. Un prix, une date, une heure ou un nombre de points n'en est pas un.
     *
     * @return list<int>
     */
    private static function longNumber(string $line, int $min): array
    {
        $found = $group = [];
        $length = 0;
        foreach ([...self::words($line), ''] as $place => $word) {
            $signs = preg_match('/^[^\p{L}\d]*(?:[\p{L}°º.\-]*[:.]?)[A-Z\d*#•.\-]*\d[A-Z\d*#•.\-]*[^\p{L}\d]*$/iu', $word) === 1 && preg_match(self::PRICE, $word) !== 1 && preg_match(self::DATE, $word) !== 1
                ? (int) preg_match_all('/[\dX*#•]/iu', $word) : 0;
            if ($signs > 0) {
                $group[] = $place;
                $length += $signs;
                continue;
            }
            if ($length >= $min) {
                $found = [...$found, ...$group];
            }
            [$group, $length] = [[], 0];
        }

        return $found;
    }

    /** @return list<string> */
    private static function words(string $line): array
    {
        return preg_split('/\s+/u', trim($line), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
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
        return implode("\n", array_filter($this->cleanLines(preg_split('/\r\n|\r|\n/', $text) ?: []), static fn (?string $line): bool => $line !== null));
    }

    /**
     * Ce que clean() garde de chaque ligne, null pour une ligne retiree.
     *
     * @param list<string> $lines toutes les lignes du ticket, dans l'ordre: ce qui rend une ligne personnelle peut etre au-dessus
     *
     * @return list<?string>
     */
    public function cleanLines(array $lines): array
    {
        // Les lignes d'origine: une ligne trop longue, vide une fois normalisee, y est retiree.
        $flags = $this->personalFlags($lines);
        $lines = CourseReceiptText::lines($lines);
        $hiddenWords = $this->hiddenWords($lines);
        $names = self::namesBesidePrices($lines);
        $kept = [];
        $opened = null;
        $answers = CourseReceiptAnswers::of($lines);
        foreach ($lines as $index => $line) {
            // Une date de naissance ne revient pas comme la date du ticket.
            $read = self::afterLead($line);
            $isFact = ($answers[$index]['kind'] ?? null) === CourseReceiptLabels::FACT || CourseReceiptAnnouncements::isPrivateFact($read) || (CourseReceiptLabels::named($read, false)['kind'] ?? null) === CourseReceiptLabels::FACT || ($opened['kind'] ?? null) === CourseReceiptLabels::FACT;
            $opened = trim($line) === '' ? $opened : CourseReceiptLabels::opens($read, true);
            $hidden = $hiddenWords[$index];
            if ($hidden !== []) {
                $words = self::words($line);
                foreach ($hidden as $rank => $place) {
                    // Un seul repere par suite de mots masques.
                    $words[$place] = $rank > 0 && $hidden[$rank - 1] === $place - 1 ? '' : (in_array($place, $names[$index] ?? [], true) ? self::HIDDEN_NAME : (preg_match('/[@©®]/u', $words[$place] . ($words[$place + 1] ?? '')) === 1 ? self::HIDDEN_EMAIL : self::HIDDEN_NUMBER));
                }
                $line = implode(' ', array_filter($words, static fn (string $word): bool => $word !== ''));
            }
            if (!$flags[$index]) {
                $kept[] = $line;
            } else {
                $kept[] = preg_match(self::DATE, $line, $m) === 1 && !$isFact && !(preg_match(self::MISREAD_POSTCODE, $line, $code) === 1 && str_contains($code['code'], trim($m[0]))) ? '[date] ' . trim($m[0]) : null;
            }
        }

        return $kept;
    }
}
