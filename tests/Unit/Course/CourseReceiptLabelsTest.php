<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\Ai\CourseReceiptRedactor;
use PHPUnit\Framework\TestCase;

/**
 * Chaque annonce d'une personne, d'un caissier, d'une adresse ou d'un renseignement masque ce qu'elle annonce, quelle que
 * soit la disposition du ticket. Tout est invente.
 *
 * Limites admises: « CLIENT ROI CAMEMBERT 2,10 », « MEMBRE ACTIF YAOURT 1,20 » et « TITULAIRE LESSIVE 6,99 » sont masques (un
 * mot du client devant deux mots en capitales a la forme d'un nom), leur montant reste. Partent: un nom qu'aucun mot n'annonce,
 * « DOSSIER : PRENOM NOM » tout en capitales derriere un mot inconnu, « Réparation pour Prenom NOM », « Famille NOM ».
 */
final class CourseReceiptLabelsTest extends TestCase
{
    private const HEADER = "SUPER U\n12 RUE DU COMMERCE\n67500 HAGUENAU\nSIRET 123 456 789 00012\n";
    private const ITEMS = "LAIT DEMI ECREME 1,15 A\nPAIN COMPLET 1,80 A\nTOTAL 2,95";

    /** Annonce, et ce qu'elle annonce (vide quand l'annonce le porte deja). */
    private const FORMS = [
        ['Livraison chez', 'Bertrand KESTELOOT'],
        ['Livré chez', 'Mme KESTELOOT'],
        ['Livraison au nom de', 'Bertrand KESTELOOT'],
        ['Commande au nom de', 'Bertrand KESTELOOT'],
        ['Réservation au nom de', 'KESTELOOT'],
        ['Au nom de', 'Bertrand KESTELOOT'],
        ['Commande passée par', 'Bertrand KESTELOOT'],
        ['Commande de', 'Bertrand KESTELOOT'],
        ['Acheteur :', 'Bertrand KESTELOOT'],
        ['Vendu à', 'Bertrand KESTELOOT'],
        ['Facture pour', 'Bertrand KESTELOOT'],
        ['Destiné à', 'Bertrand KESTELOOT'],
        ['A l\'attention de', 'Bertrand KESTELOOT'],
        ['À l\'attention de :', 'Mme KESTELOOT'],
        ['Attn :', 'Bertrand KESTELOOT'],
        ['c/o', 'Bertrand KESTELOOT'],
        ['Chez', 'M. KESTELOOT'],
        ['Contact :', 'Bertrand KESTELOOT'],
        ['Contact livraison :', 'Bertrand KESTELOOT'],
        ['Interlocuteur :', 'Bertrand KESTELOOT'],
        ['Réceptionnaire :', 'Bertrand KESTELOOT'],
        ['Reçu par', 'Bertrand KESTELOOT'],
        ['Remis à', 'Bertrand KESTELOOT'],
        ['Signataire :', 'Bertrand KESTELOOT'],
        ['Utilisateur :', 'Bertrand KESTELOOT'],
        ['Identité :', 'Bertrand KESTELOOT'],
        ['Bénéficiaire de la carte :', 'Bertrand KESTELOOT'],
        ['Porteur de la carte :', 'Bertrand KESTELOOT'],
        ['Détenteur :', 'Bertrand KESTELOOT'],
        ['Propriétaire :', 'Bertrand KESTELOOT'],
        ['Assuré :', 'Bertrand KESTELOOT'],
        ['Abonné :', 'Bertrand KESTELOOT'],
        ['Sociétaire :', 'Bertrand KESTELOOT'],
        ['Adhérent n° 45871 :', 'Bertrand KESTELOOT'],
        ['Client n° 45871 -', 'Bertrand KESTELOOT'],
        ['Client 45871', 'Bertrand KESTELOOT'],
        ['Mon compte :', 'Bertrand KESTELOOT'],
        ['Compte client :', 'Bertrand KESTELOOT'],
        ['Compte fidélité :', 'Bertrand KESTELOOT'],
        ['Ma carte :', 'Bertrand KESTELOOT'],
        ['Votre compte :', 'Bertrand KESTELOOT'],
        ['Carte U de', 'Bertrand KESTELOOT'],
        ['Carte au nom de', 'Bertrand KESTELOOT'],
        ['Fidélité :', 'KESTELOOT B.'],
        ['Client fidèle :', 'Bertrand KESTELOOT'],
        ['Cher Monsieur', 'KESTELOOT'],
        ['Chère Madame', 'KESTELOOT'],
        ['Bonjour', 'Bertrand'],
        ['Bonjour Monsieur', 'KESTELOOT'],
        ['Bonsoir', 'Bertrand'],
        ['Merci', 'Bertrand'],
        ['Merci Monsieur', 'KESTELOOT'],
        ['Merci à vous', 'Bertrand'],
        ['Merci pour votre fidélité', 'Bertrand'],
        ['Merci de votre fidélité M.', 'KESTELOOT'],
        ['Merci de votre passage', 'Bertrand KESTELOOT'],
        ['A bientôt', 'Bertrand'],
        ['Au revoir', 'Bertrand KESTELOOT'],
        ['Joyeux anniversaire', 'Bertrand'],
        ['Bon anniversaire Mme', 'KESTELOOT'],
        ['Bienvenue', 'Bertrand'],
        ['Heureux de vous revoir', 'Bertrand'],
        ['Salarié :', 'Bertrand KESTELOOT'],
        ['Vous avez été servi par', 'Sandrine'],
        ['Votre caissière :', 'Sandrine'],
        ['Votre hôte :', 'Sandrine'],
        ['Votre hôtesse', 'Sandrine'],
        ['Caisse tenue par', 'Sandrine'],
        ['En caisse :', 'Sandrine'],
        ['Hôte de caisse', 'Sandrine'],
        ['Caissier(e) :', 'Sandrine'],
        ['Caissier 12', 'Sandrine'],
        ['Caisse 4 -', 'Sandrine V.'],
        ['Equipier :', 'Sandrine'],
        ['Collaborateur :', 'Sandrine'],
        ['Agent :', 'Sandrine'],
        ['Préparé par', 'Sandrine'],
        ['Préparateur :', 'Sandrine'],
        ['Votre préparateur', 'Sandrine'],
        ['Encaissé par', 'Sandrine'],
        ['Vendeur :', 'Sandrine VOGELWEITH'],
        ['Votre vendeuse', 'Sandrine'],
        ['Conseiller :', 'Sandrine'],
        ['Votre conseillère beauté', 'Sandrine'],
        ['Livreur :', 'Sandrine'],
        ['Chauffeur :', 'Sandrine'],
        ['Responsable :', 'Sandrine VOGELWEITH'],
        ['Directeur :', 'Sandrine VOGELWEITH'],
        ['Gérant :', 'Sandrine VOGELWEITH'],
        ['Boucher :', 'Sandrine'],
        ['Coiffeur :', 'Sandrine'],
        ['Serveur :', 'Sandrine'],
        ['Serveuse', 'Sandrine'],
        ['Op.', 'Sandrine'],
        ['Opérateur', 'Sandrine'],
        ['Login :', 'svogelweith'],
        ['Sandrine vous a servi', ''],
        ['Sandrine à votre service', ''],
        ['Date de naissance :', '14/03/1981'],
        ['Né le', '14/03/1981'],
        ['Née le', '14/03/1981'],
        ['Anniversaire :', '14/03'],
        ['Âge :', '45 ans'],
        ['N° sécurité sociale :', '1810367482041'],
        ['N° permis :', '14AB34571'],
        ['Immatriculation :', 'GH-482-KL'],
        ['Plaque :', 'GH-482-KL'],
        ['Véhicule :', 'GH-482-KL'],
        ['Digicode :', 'A4872'],
        ['Code porte :', '4872B'],
        ['Interphone :', 'KESTELOOT'],
        ['Mot de passe :', 'kest4821'],
        ['Code pin :', '4821'],
        ['N° de carte U :', '29874511'],
        ['N° cagnotte :', '29874511'],
        ['Identifiant client :', 'bkesteloot'],
        ['Pseudo :', 'bkesteloot67'],
        ['Instagram :', '@bkesteloot'],
        ['Adresse de livraison :', '14 rue des Cigognes 67350 PFAFFENHOFFEN'],
        ['Adresse client :', '14 rue des Cigognes 67350 PFAFFENHOFFEN'],
        ['Livraison au', '14 rue des Cigognes 67350 PFAFFENHOFFEN'],
        ['Lieu de livraison :', '14 rue des Cigognes 67350 PFAFFENHOFFEN'],
        ['Livré à l\'adresse', '14 rue des Cigognes 67350 PFAFFENHOFFEN'],
        ['Domicile :', '14 rue des Cigognes 67350 PFAFFENHOFFEN'],
        ['Demeurant', '14 rue des Cigognes 67350 PFAFFENHOFFEN'],
        ['Expédié à :', '14 rue des Cigognes 67350 PFAFFENHOFFEN'],
        ['Votre adresse :', '14 rue des Cigognes 67350 PFAFFENHOFFEN'],
        ['Adresse du foyer :', '14 rue des Cigognes 67350 PFAFFENHOFFEN'],
        ['Point de livraison :', '14 rue des Cigognes 67350 PFAFFENHOFFEN'],
        ['Ville du client :', 'PFAFFENHOFFEN'],
        ['Commune :', 'PFAFFENHOFFEN'],
        ['Code postal client :', '67350'],
        ['Lieferadresse :', 'Lerchenweg 14 77694 KEHL-SUNDHEIM'],
        ['Rechnungsadresse :', 'Lerchenweg 14 77694 KEHL-SUNDHEIM'],
        ['Lieferung an', 'Lerchenweg 14 77694 KEHL-SUNDHEIM'],
        ['Wohnhaft', 'Lerchenweg 14 77694 KEHL-SUNDHEIM'],
        ['Zustelladresse :', 'Lerchenweg 14 77694 KEHL-SUNDHEIM'],
        ['Käufer :', 'Jürgen WETZSTEIN'],
        ['Besteller :', 'Jürgen WETZSTEIN'],
        ['Auftraggeber :', 'Jürgen WETZSTEIN'],
        ['Kunde Nr. 4587', 'Jürgen WETZSTEIN'],
        ['Auf den Namen', 'Jürgen WETZSTEIN'],
        ['Abgeholt von', 'Jürgen WETZSTEIN'],
        ['Abholer :', 'Jürgen WETZSTEIN'],
        ['Zu Händen', 'Jürgen WETZSTEIN'],
        ['z.Hd.', 'Jürgen WETZSTEIN'],
        ['Karteninhaber :', 'Jürgen WETZSTEIN'],
        ['Unterschrift :', 'Jürgen WETZSTEIN'],
        ['Hallo', 'Jürgen'],
        ['Liebe Frau', 'WETZSTEIN'],
        ['Vielen Dank', 'Jürgen WETZSTEIN'],
        ['Vielen Dank für Ihren Einkauf', 'Jürgen WETZSTEIN'],
        ['Alles Gute zum Geburtstag', 'Jürgen'],
        ['Es bediente Sie', 'Sabrina'],
        ['Es bediente Sie:', 'Frau VOGELWEITH'],
        ['Sie wurden bedient von', 'Sabrina'],
        ['Ihre Kassiererin', 'Sabrina'],
        ['Kasse 4 bediente', 'Sabrina'],
        ['Verkäuferin :', 'Sabrina'],
        ['Ihr Berater :', 'Sabrina'],
        ['Filialleiter :', 'Sabrina VOGELWEITH'],
        ['Geburtsdatum :', '14.03.1981'],
        ['Kennzeichen :', 'OG-WT 482'],
        ['Ausweis-Nr. :', 'L82HK4571'],
        ['PAYBACK Nr. :', '3083424571'],
        ['Colis pour', 'Marius TREMOLAT'],
        ['Colis destiné à', 'Marius TREMOLAT'],
        ['Commande effectuée par :', 'Marius TREMOLAT'],
        ['Nom du destinataire :', 'Marius TREMOLAT'],
        ['Personne à contacter :', 'Marius TREMOLAT'],
        ['Contact sur place :', 'Marius TREMOLAT'],
        ['Livrer à', 'Marius TREMOLAT'],
        ['A livrer chez', 'Marius TREMOLAT'],
        ['Nom de famille :', 'TREMOLAT'],
        ['Nom sur la commande :', 'Marius TREMOLAT'],
        ['Référent :', 'Marius TREMOLAT'],
        ['Voisin :', 'Marius TREMOLAT'],
        ['Facture établie au nom de', 'Marius TREMOLAT'],
        ['Facturé au nom de :', 'TREMOLAT'],
        ['Reçu établi pour', 'Marius TREMOLAT'],
        ['Achat effectué par', 'Marius TREMOLAT'],
        ['Ticket de', 'Marius TREMOLAT'],
        ['Ticket au nom de', 'TREMOLAT'],
        ['Payé par', 'Marius TREMOLAT'],
        ['Réglé par', 'Marius TREMOLAT'],
        ['Chèque de', 'Marius TREMOLAT'],
        ['Bon d\'achat au nom de', 'Marius TREMOLAT'],
        ['Avantages de', 'Marius TREMOLAT'],
        ['Cagnotte de', 'Marius TREMOLAT'],
        ['Solde de', 'Marius TREMOLAT'],
        ['Carte de', 'Marius TREMOLAT'],
        ['Bravo', 'Marius'],
        ['Félicitations', 'Marius'],
        ['Au plaisir de vous revoir', 'Marius'],
        ['Bonne journée', 'Marius'],
        ['Bon appétit', 'Marius'],
        ['Bonne fête', 'Marius'],
        ['Heureux anniversaire', 'Marius'],
        ['Votre magasinier :', 'Lucette'],
        ['Votre interlocutrice :', 'Lucette VERDOIN'],
        ['Votre pharmacienne', 'Lucette'],
        ['Caissière principale :', 'Lucette'],
        ['Hôtesse 7 :', 'Lucette'],
        ['Vous avez rencontré', 'Lucette'],
        ['Votre styliste :', 'Lucette'],
        ['Encaissement par', 'Lucette'],
        ['Vente réalisée par', 'Lucette'],
        ['Service assuré par', 'Lucette'],
        ['Emballé par', 'Lucette'],
        ['Contrôlé par', 'Lucette'],
        ['Adresse du client livré :', '9 allée des Tamaris 24200 SARLAMONT'],
        ['Adresse postale :', '9 allée des Tamaris 24200 SARLAMONT'],
        ['Votre domicile :', '9 allée des Tamaris 24200 SARLAMONT'],
        ['Livraison prévue au', '9 allée des Tamaris 24200 SARLAMONT'],
        ['A livrer :', '9 allée des Tamaris 24200 SARLAMONT'],
        ['Habitant au', '9 allée des Tamaris 24200 SARLAMONT'],
        ['Lieferort :', 'Ahornweg 9 77652 OFFENTHAL'],
        ['Lieferung nach', 'Ahornweg 9 77652 OFFENTHAL'],
        ['Kundenanschrift :', 'Ahornweg 9 77652 OFFENTHAL'],
        ['Bestellt von', 'Uwe GRABOWEN'],
        ['Bestellung für', 'Uwe GRABOWEN'],
        ['Rechnung für', 'Uwe GRABOWEN'],
        ['Reserviert für', 'Uwe GRABOWEN'],
        ['Ansprechpartner :', 'Uwe GRABOWEN'],
        ['Name des Kunden :', 'Uwe GRABOWEN'],
        ['Bezahlt von', 'Uwe GRABOWEN'],
        ['Schönen Tag', 'Uwe'],
        ['Ihr Verkaufsberater :', 'Uwe'],
        ['Gescannt von', 'Uwe'],
        ['Geboren am', '14.03.1981'],
        ['Téléphone fixe :', '03 88 55 44 33'],
        ['Numéro de sécurité sociale :', '1810367482041'],
        ['Carte d\'identité :', 'AB47821'],
        ['Code d\'accès :', 'A4872'],
        ['Livraison express pour', 'Odile FAUCHEROT'],
        ['Enlèvement par', 'Odile FAUCHEROT'],
        ['Procuration :', 'Odile FAUCHEROT'],
        ['Réservé à', 'Odile FAUCHEROT'],
        ['Compte joint de', 'Odile FAUCHEROT'],
        ['Notre fidèle client', 'Odile FAUCHEROT'],
        ['Commande passée par', 'Odile FAUCHEROT'],
        ['Accompagnant :', 'Odile FAUCHEROT'],
        ['Points gagnés par', 'Odile FAUCHEROT'],
        ['Destinataire final :', 'Odile FAUCHEROT'],
        ['Conseiller de vente :', 'Ghislaine'],
        ['Vous avez été conseillé par', 'Ghislaine'],
        ['Ouvert par', 'Ghislaine'],
        ['Clôturé par', 'Ghislaine'],
        ['Rendez-vous avec', 'Ghislaine'],
        ['Résidence du client :', '3 impasse des Ormes 24200 SARLAMONT'],
        ['Livré au domicile :', '3 impasse des Ormes 24200 SARLAMONT'],
        ['Expédié vers', '3 impasse des Ormes 24200 SARLAMONT'],
        ['Versandanschrift :', 'Buchenweg 3 77652 OFFENTHAL'],
        ['Abgeholt von', 'Uwe GRABOWEN'],
        ['Ihr Kassierer :', 'Uwe'],
        ['Name Vorname :', 'GRABOWEN Uwe'],
        ['N° de permis de conduire :', '14AB34571'],
        ['Numéro d\'abonné :', '7741258'],
        ['Passeport n° :', '14CV88231'],
        ['Dépôt effectué pour le compte de', 'Solange BRICHETAUD'],
        ['Cadeau offert par', 'Solange BRICHETAUD'],
        ['Table réservée au nom de', 'BRICHETAUD'],
        ['Hôtesse d\'accueil :', 'Maëlle'],
        ['Validé par :', 'Maëlle'],
        ['Votre contact en magasin :', 'Maëlle'],
        ['Chez vous :', '7 sentier des Aulnes 24200 SARLAMONT'],
        ['Lieu d\'intervention :', '7 sentier des Aulnes 24200 SARLAMONT'],
        ['Unterschrift des Kunden :', 'Uwe GRABOWEN'],
        ['Ihre Bedienung :', 'Uwe'],
    ];

    /** Lignes d'article qui commencent ou finissent comme une annonce, un nom ou une adresse. */
    private const ARTICLES = [
        'LIVRAISON GRATUITE 0,00',
        'LIVRAISON EXPRESS 4,90',
        'LIVRAISON A DOMICILE 5,99',
        'FRAIS DE LIVRAISON 3,99',
        'CARTE CADEAU 20,00',
        'CARTE POSTALE STRASBOURG 0,80',
        'CARTE ANNIVERSAIRE 2,50',
        '12 RUE DES VIGNES ROSE 75CL 6,90',
        'RUE DES VIGNES ROSE 75CL 6,90',
        'ADRESSE CAFE 250G 3,20',
        'KASSE 4',
        'CAISSE 4',
        'CAISSE A OUTILS 19,90',
        'CAISSETTE BOIS 4,50',
        'AVENUE DU THE VERT 2,99',
        'PLACE DU MARCHE SOUPE 1,99',
        'ROUTE DU RHUM 70CL 14,90',
        'CHEMIN DES CHEVRES BUCHE 2,35',
        'COURS MOYEN CAHIER 3,10',
        'ALLEE CENTRALE BISCUIT 1,49',
        'SENTIER BIO MIEL 5,40',
        'MR PROPRE CITRON 1L 2,49',
        'MR.PROPRE 1L 2,49',
        'MME LOIK CREPES 2,79',
        'MADAME LOIK FROMAGE 2,15',
        'MADAME COCO BOUGIE 3,99',
        'M. SIFFLET DEBOUCHEUR 4,20',
        'MONSIEUR PROPRE 2,49',
        'MONSIEUR CUISINE FARINE 1,29',
        'MR FREEZE X20 2,99',
        'MR BROWN CAFE 1,19',
        'FRAU HOLLE WASCHMITTEL 3,95',
        'MERCI CHOCOLAT 250G 3,49',
        'MERCI FINEST SELECTION 3,99',
        'MERCI PETITS 125G 2,29',
        'BONJOUR TISANE 2,10',
        'BONNE MAMAN FRAISE 2,35',
        'CHER AMI GATEAU 2,20',
        'PATIENT NAIL VERNIS 3,00',
        'SIGNATURE GIN 70CL 19,90',
        'SIGNATURE AFTER EIGHT 3,20',
        'PORTEUR EAU 5L 1,89',
        'FAMILIE KNUSPER MUSLI 2,49',
        'KUNDENKARTE RABATT -0,50',
        'KUNDE KAFFEE 500G 4,99',
        'NOM DE NOM BIERE 33CL 1,99',
        'POUR BEBE LINGETTES 1,99',
        'POUR : 2 PERSONNES 3,50',
        'RETRAIT EAU 6X1,5L 2,10',
        'COMMANDE DRIVE PREPAREE 0,00',
        'FAMILLE NOMBREUSE PATES 1,85',
        'BIENVENUE BIERE BLONDE 2,30',
        'LIEBE BUTTER 250G 2,19',
        'LIEBER LANDKAESE 1,99',
        'PRENOM MUG PAUL 4,99',
        'PASTIS HENRI BARDOUIN 21,90',
        'PAUL PAIN COMPLET 1,95',
        'LEGUMES SAINT PAUL 2,40',
        'CAROLIN SAVON NOIR 2,55',
        'MARIE LASAGNES 3,85',
        'MARIE TARTE FINE 3,30',
        'JULES DESTROOPER 2,60',
        'CHARLES ET ALICE POMME 2,15',
        'MICHEL ET AUGUSTIN SABLES 2,55',
        'JACQUES VABRE 250G 3,99',
        'JEAN HERVE CREME 6,20',
        'UNCLE BEN\'S RIZ 2,99',
        'SOPHIE LA GIRAFE 14,90',
        'MONTANT TOTAL TTC 45,90',
        'TVA 5,50 12,30 0,64',
        'A 5,50% 12,30 0,68 12,98',
        'REMISE FIDELITE -1,20',
        'REMISE CARTE U -0,80',
        'BON DE REDUCTION -1,00',
        'CONSIGNE VERRE 0,25',
        'PFAND 0,25 M 0,25 B',
        'LEERGUT -3,00',
        '12345 MIEL TOUTES FLEURS 5,10',
        '67000 STRASBOURG BIERE 1,99',
        '75 CL CHAMPAGNE BRUT 18,90',
        '0612345678901 LAIT 1,10',
        'GARE DE LYON SAUCISSE 3,30',
        'AM RING KEKS 1,49',
        'SCHWARZWALDWEG SCHINKEN 100G 2,79',
        'SPIELPLATZ SAND 25KG 3,99',
        'ZUM GRILLEN 4 STEAKS 5,99',
        'AUF BROT 200G 1,79',
        'AVOINE FLOCON 500G 1,15',
        'DE CECCO PENNE 1,89',
        'CLIENT FIDELE -0,30',
        'FIDELITE POINTS 120',
        'MOBILE HOUSSE 9,90',
        'TEL AVIV HOUMOUS 2,45',
        'FAX PAPIER 500F 4,99',
        'GSM CHARGEUR 12,90',
        'VISA GOLD CAFE 3,60',
        'ANNIVERSAIRE BOUGIES 1,50',
        'JOYEUX ANNIVERSAIRE GUIRLANDE 2,99',
        'BENEFICIAIRE CARTE -2,00',
        'VOTRE CONSEILLER VIN 7,20',
    ];

    /** @return iterable<string, array{string}> */
    public static function layouts(): iterable
    {
        foreach (['meme ligne', 'ligne suivante', 'apres une ligne vide', 'capitales', 'annonce en capitales, seule', 'lecture optique', 'lecture optique, ligne suivante', 'accents a part', 'signes invisibles'] as $layout) {
            yield $layout => [$layout];
        }
    }

    /** @dataProvider layouts */
    public function testNothingAnnouncedLeaves(string $layout): void
    {
        $redactor = new CourseReceiptRedactor();
        $leaks = $lost = [];
        foreach (self::FORMS as $rank => [$label, $content]) {
            $below = $content === '' ? '' : "\n" . $content;
            $form = match ($layout) {
                'meme ligne' => trim($label . ' ' . $content),
                'ligne suivante' => $label . $below,
                'apres une ligne vide' => $label . ($below === '' ? '' : "\n" . $below),
                'capitales' => mb_strtoupper(trim($label . ' ' . $content)),
                'annonce en capitales, seule' => mb_strtoupper($label) . $below,
                'lecture optique' => trim(self::misread($label, $rank) . ' ' . $content),
                'lecture optique, ligne suivante' => self::misread($label, $rank) . $below,
                'accents a part' => (string) \Normalizer::normalize($label . $below, \Normalizer::FORM_D),
                default => (string) preg_replace('/(?<=\p{L}\p{L})(?=\p{L}\p{L})/u', "\u{AD}", trim($label . ' ' . $content)),
            };
            foreach ([self::HEADER . $form . "\n\n" . self::ITEMS, self::HEADER . self::ITEMS . "\n" . $form] as $receipt) {
                $sent = $redactor->clean($receipt);
                foreach (self::personal($content !== '' ? $content : $label) as $word) {
                    if (mb_stripos((string) \Normalizer::normalize($sent, \Normalizer::FORM_C), $word) !== false) {
                        $leaks[$form] = $word;
                    }
                }
                foreach (explode("\n", trim(self::HEADER) . "\n" . self::ITEMS) as $line) {
                    if (!str_contains($sent, $line)) {
                        $lost[$form] = $line;
                    }
                }
            }
        }
        self::assertSame([], $leaks);
        self::assertSame([], $lost, 'Une ligne du magasin ou d\'un article a disparu.');
    }

    /** Le nom d'un article, d'un type ou d'une marque qui a la forme d'une annonce ne part vers aucun service. */
    public function testALabelMadeOfAnAnnouncementIsHidden(): void
    {
        $redactor = new CourseReceiptRedactor();
        $kept = [];
        foreach (self::FORMS as [$label, $content]) {
            if (!$redactor->hidesLabel(trim($label . ' ' . $content))) {
                $kept[] = trim($label . ' ' . $content);
            }
        }
        self::assertSame([], $kept);
    }

    /** Un article garde son libelle: prix sur la ligne, avec sa lettre de TVA, ou seul sur la ligne suivante. */
    public function testArticlesStay(): void
    {
        $redactor = new CourseReceiptRedactor();
        $lost = [];
        foreach (self::ARTICLES as $line) {
            $label = (string) preg_replace('/ -?\d+,\d\d$/', '', $line);
            $price = $label === $line ? '1,00' : trim(substr($line, strlen($label)));
            foreach ([$line, $line . ' A', $label . "\n" . $price, $label . "\n\n" . $price, "Livraison à :\n\n" . $line] as $form) {
                $sent = $redactor->clean(self::HEADER . "PAIN 1,00\n" . $form . "\n" . self::ITEMS);
                foreach (explode("\n", $form) as $part) {
                    if (!str_contains($sent, $part) && !str_starts_with($part, 'Livraison à')) {
                        $lost[$form] = $sent;
                    }
                }
            }
        }
        self::assertSame([], $lost);
    }

    /** Lu dans une colonne sans son prix, un article reste reconnu a son contenu. */
    public function testAnArticleWithoutItsPriceStaysByItsContent(): void
    {
        self::assertSame("SUPER U\nMR PROPRE CITRON 1L\nMERCI PETITS 125G", (new CourseReceiptRedactor())->clean("SUPER U\nMR PROPRE CITRON 1L\nMERCI PETITS 125G"));
    }

    /** @return list<string> mots qui ne doivent pas partir */
    private static function personal(string $content): array
    {
        $words = preg_split('/[\s:@]+/u', $content) ?: [];
        if (preg_match('/ à votre | vous a /u', $content) === 1) {
            return [$words[0]];
        }

        return array_values(array_filter($words, static fn (string $word): bool => mb_strlen(trim($word, '.,')) >= 3 && preg_match('/^(?:rue|des|Mme|Mlle|Frau|Herr|ans|route|avenue|M\.|von|van)$/iu', $word) !== 1));
    }

    /** Confusions courantes de la lecture optique dans l'annonce, l'une apres l'autre. */
    private static function misread(string $label, int $rank): string
    {
        return match ($rank % 4) {
            0 => strtr($label, ['O' => '0', 'o' => '0']),
            1 => strtr($label, ['l' => 'I', 'L' => 'I']),
            2 => strtr($label, ['é' => 'e', 'è' => 'e', 'à' => 'a', 'É' => 'E', 'ä' => 'a', 'ü' => 'u', 'ô' => 'o', '°' => '']),
            default => (string) preg_replace('/^(\S{4})(\S{3,})/u', '$1 $2', $label),
        };
    }
}
