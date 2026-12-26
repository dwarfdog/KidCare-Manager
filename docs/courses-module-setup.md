# Module Courses — dépendances externes à installer

Le module Courses lit les tickets de caisse (photo, PDF, DOCX, TXT, CSV, XLSX) **d'abord en local**
(lecture optique, lecteurs par enseigne). Des services extérieurs peuvent s'y ajouter,
réglables dans Courses > Réglages > Réglages : la relecture d'un ticket par Claude (Anthropic) quand la
lecture locale ne tombe pas juste avec le total, la recherche des articles et le rangement du catalogue
par Claude, les prix du jour, et des services ouverts (Open Food Facts, Open Prices, OpenStreetMap, logos
de Wikimedia). Sans la ligne `CLAUDE_API_KEY=…` dans `.env.local`, rien ne part chez Anthropic. Pour la lecture d'un
ticket, ce qui part est l'image du ticket (en bandes) et le texte lu localement, sans les lignes personnelles repérées :
nom, adresse et numéro du client, bloc du paiement par carte, numéro de carte bancaire, prénom ou numéro du caissier, numéro de carte ou de
compte de fidélité, ligne portant un IBAN, « Merci » suivi d'un prénom et d'un nom, adresses e-mail et numéros de téléphone
français et allemands (celui du magasin compris). Le nom du client est repéré après « Client », « Kunde », « Titulaire », « Inhaber » ou « Karteninhaber », avec ou sans
deux-points et civilité, après « Nom : », « Prénom : » ou « Name: », ou après une civilité en début de ligne ; les lignes d'adresse sous un nom repéré sont masquées avec lui. Une ligne qui
commence par une civilité et finit par un nombre en forme de prix, même mal lu (« MR PROPRE 2,108 »), est gardée comme un
article, sauf si « Client », « Kunde », « Merci », « Danke », une formule de politesse (« Bonjour », « Guten Tag »…) ou un mot
de fidélité l'accompagne : sans ce mot, un nom suivi d'un tel nombre, et l'adresse en dessous, peuvent donc être envoyés. Avec
ce mot, le nom est masqué et le montant de la ligne reste ; après « Client » ou « Kunde », ce sont tous les mots jusqu'au montant.
Un numéro de carte bancaire en clair (13 à 19 chiffres) est masqué quand le nom d'une carte l'annonce (« Carte n° », « CB »,
« Visa »…), quand il est écrit par groupes (4-4-4-4, 4-4-4-4-3 ou 4-6-5), ou quand il est seul sur sa ligne avec une clé de
contrôle juste. Un code-barres d'article et un numéro que « ticket », « transaction », « Beleg », « SIRET »… annoncent restent.
Un nom, et l'adresse qui le suit, sont aussi repérés après « Adhérent », « Membre », « Porteur », « Bénéficiaire », « Compte de », « Carte de fidélité de »,
« Livraison à », « Facturé à », « Retrait par », « Nom Prénom », « Mitglied », « Lieferadresse » et « Rechnungsadresse », et un prénom ou un nom après « Bonjour » ou « Hallo » : devant un montant,
seul le nom est masqué ; après « Bonjour » ou « Hallo », il l'est alors seulement écrit « Prénom NOM » ou « NOM Prénom », le reste pouvant être un article.
Mêmes règles après « Merci de votre visite », « Commande n° … - », « Votre conseiller », « Patient », « Joyeux anniversaire » et « Signature » (devant un montant, sans deux-points, le nom doit aussi être écrit « Prénom NOM », sauf après « Commande »), et pour « Mme NOM cagnotte 3,20 ». La civilité peut être collée au nom ou suivie d'un point ou d'une virgule (« M.NOM », « Mme. NOM », « Madame, NOM ») ; un nom est aussi repéré après « Livraison : », « Facturation : », « Destinataire », « Fidélité : », « Carte fidélité » et « Cher client ». Le numéro d'au moins 5 chiffres qui suit « Commande », « N° de commande » ou « Bestellnummer » est masqué. Le numéro qui suit « N° adhérent » ou « Mitgliedsnummer » est masqué comme un numéro de fidélité.
Ces annonces sont lues mot à mot (`App\Service\Course\Ai\CourseReceiptLabels`) et non d'après une liste de phrases : « Contact sur place : », « Commande au nom de » ou « Emballé par » sont reconnus parce qu'un de leurs mots l'est.
Après deux-points, tout ce qui suit est masqué quelle que soit sa forme (« A. NOM », « Prénom et Prénom NOM », « 12 Prénom NOM », « (Prénom NOM) »), sur la ligne ou sur la suivante, avec l'adresse en dessous : seuls restent une date, un montant, un mot de total ou de paiement, un numéro de ticket et le nom du magasin de retrait (`App\Service\Course\Ai\CourseReceiptAnswers`). Sans deux-points, un nom est masqué après « de », « pour », « par », « chez » ou « au nom de » ; sur la ligne sous une annonce seule sur la sienne, sauf les mots de carte et de politesse ; et quand « Prénom NOM » suit directement le mot, sauf les mots de carte. Sous une annonce, une ligne qui porte un prix, ou dont le prix est seul sur la ligne d'après, est un article, sauf si elle a la forme d'une personne (« Prénom NOM », « A. NOM », civilité) ; « RIZ 1KG 1,90 » ou « CB 12,00 » sous un nom n'en font pas un article. Après deux-points, la première ligne en dessous est masquée même quand un prix est seul sous elle.
Une date, une heure, un nombre ou une ponctuation peut précéder l'annonce (« 02/12/2026 14:32 Client : … », « 4512 Livraison Prénom NOM ») ; sans deux-points, un simple nombre devant un libellé et un prix reste une quantité (« 2 CLIENT ROI 2,49 »), sauf devant « Prénom NOM » ou un nom en minuscules après un mot de liaison. « Prénom NOM » est reconnu quoi qui le suive (date, heure, numéro, « Drive », crochets, rue, prix) et même si le nom est un mot de la liste (« Prénom BOUCHER ») : le masque va au bout de la ligne ou jusqu'au prix. Sous une adresse ouverte, le code postal et la commune partent toujours, même avec un prix ou une quantité seule en dessous.
Une ligne de plus de 1 000 caractères est masquée en entier, sans être analysée : le temps de lecture reste proportionnel à la taille du fichier (`CourseReceiptText::isTooLong()`).
Une image n'est coupée en deux tickets côte à côte que si la bande blanche qui les sépare est plus large que deux grandes lettres : plus étroite, elle peut n'être que l'espace entre deux mots d'une ligne, et couper « Client : | Prénom NOM » laisserait partir le nom (`CourseReceiptColumnSplitter`).
Ce qu'elles annoncent est masqué de la même façon sur la même ligne, sur la ligne suivante ou après une ligne vide, en capitales ou non, avec un accent mal lu ou un mot coupé (« Adre sse client »). Deux-points après une annonce inconnue
masquent aussi un nom écrit « Prénom NOM », et une adresse si celle du magasin a déjà été lue. Une date de naissance, une plaque, un identifiant, un mot de passe, un code d'accès, un numéro de sécurité sociale, de permis ou de pièce d'identité suivis de deux-points le sont également.
Cette liste de mots est la seule protection : l'application ne demande rien avant l'envoi, et une ligne personnelle que la liste n'annonce pas part (« Réparation pour Prénom NOM », « Famille NOM », « DOSSIER : PRENOM NOM » tout en capitales, « LIVRAISON PRENOM NOM » sans deux-points, « PRENOM NOM 12,50 » sous « Client : », « Signature de Nom 12,50 », « CB 12,00 Client Prénom NOM » où le mot est au milieu de la ligne). La page de confidentialité affiche la liste entière, tirée du code (`CourseReceiptLabels::listed()`), et ces limites ; `PrivacyPageTest` vérifie que chaque mot affiché masque bien ce qu'il annonce.
Limites : un nom qu'aucun mot n'annonce part ; « CLIENT ROI CAMEMBERT 2,10 », où un mot du client précède deux mots en capitales, est masqué comme un nom, montant gardé. Un libellé avec un contenu (« MR PROPRE 1L ») ou, sans deux-points au-dessus, dont le prix est seul sur la ligne suivante est un article.
Le numéro de client est repéré après « Client », « N° client », « Client N° », « Code client », « Kunde », « Kundennummer »,
« Kunden-Nr. » ou « Kd-Nr », sur la même ligne ou sous ce mot
(`App\Service\Course\Ai\CourseReceiptRedactor` pour le texte, `App\Service\Course\Ai\CourseReceiptImageMasker` pour
l'image, où ces lignes sont recouvertes d'un bandeau blanc). Le bloc du paiement par carte s'arrête dès que deux lignes
d'article (un libellé et un prix, sans mot de carte ni « service ») se suivent, sauf une ligne dont les mots reviennent seuls plus bas dans le reçu (le nom du porteur) : les articles imprimés sous le moyen de paiement partent donc. Quand Claude a lu le ticket sans qu'une ligne à
montant lui ait été montrée, cette ligne est gardée comme dans la lecture précédente, et une remarque la nomme, avec son montant ; si les lignes lues par Claude tombent
déjà juste sans elle, elle n'est pas ajoutée, et la remarque le dit. Une ligne de fidélité qui porte aussi un montant est gardée,
son numéro seul est masqué ; points, soldes et remises partent. Le repérage porte sur des mots et des formes connus : une ligne personnelle d'une forme inconnue, ou mal lue, peut partir. La lisibilité est jugée sur l'image entière : une partie que Tesseract n'a pas lue (un second ticket sur la même photo, un en-tête flou) part telle quelle, et une mention écrite à la main n'est pas repérée ; il faut photographier un seul ticket à la fois. Une image dont un bandeau ne peut pas être dessiné n'est pas envoyée. L'image n'est envoyée que si Tesseract y a vraiment lu un ticket :
au moins 4 mots différents propres aux tickets (total, TVA, ticket, caisse… : `CourseReceiptImageMasker::OWN_WORDS`, français et allemand ; un singulier et son pluriel comptent une fois, les mots de politesse ne comptent pas) et au moins la moitié des mots lus avec une confiance de 60 sur 100 ;
quand la photo montre deux morceaux côte à côte, les mots de ticket sont comptés sur la photo entière : un morceau qui n'a que des articles
part avec l'autre s'il est bien lu et si au moins 3 de ses lignes, et un tiers d'entre elles, finissent par un prix (une lettre posée à côté du ticket ne part pas ; un relevé de compte ou une facture, qui alignent des montants, peuvent partir) ;
une partie de la photo ou une page de PDF écartée ne part ni en image ni en texte : seul le texte des parties envoyées en image est envoyé ;
une image penchée est redressée, une image couchée ou à l'envers est tournée. Un PDF qui contient du texte est jugé page par page : seules partent les pages qui portent au moins 4 de ces mots, chacun compté une fois.
Un fichier texte, Word ou un tableau (CSV, XLS, XLSX) est jugé en entier de la même façon. Un relevé de carte, un devis, un bon de livraison ou une lettre de banque qui contient 4 de ces mots est donc pris pour un ticket,
et un vrai ticket trop mal lu pour en montrer 4 ne part pas : la remarque du ticket le dit, et les lignes lues par le serveur se corrigent à l'écran. Dans un fichier jugé en entier, comme sur une page de PDF,
ce qui est écrit avant ou après le ticket part avec lui, sans les lignes personnelles repérées.
Le document est jugé à l'import, que Claude soit appelé ou non, et la réponse est gardée dans les remarques du ticket ; un ticket sans remarque est jugé sur son texte enregistré à chaque demande suivante
(un tableau dont les colonnes ont été reconnues n'a pas de texte enregistré : sans remarque, il n'est pas retenu). Une image bien lue ou un autre document où
manquent les mots d'un ticket ne laisse rien partir, ni image ni texte, à la demande comme d'office, et ses lignes ne sont pas non plus
demandées à Claude (« Rien n'a été envoyé à Claude, ni image ni texte : ce document ne ressemble pas à un ticket de caisse. »).
Quand une partie seulement du document n'est pas un ticket et que les lignes affichées sont celles lues par le serveur, rien ne dit de quelle partie vient une ligne :
aucune n'est demandée à Claude, et une remarque sur le ticket le dit. Les lignes ainsi retenues ne partent pas non plus après la confirmation (recherche des articles, rangement du catalogue, prix du jour),
ni le nom d'un article qui reprend leur libellé, sauf si un autre ticket porte le même libellé.
Dans les autres cas où l'image ne part pas, seul le texte lu est envoyé (s'il porte les mots d'un ticket, sauf pour une image pas assez lisible, dont le texte part sans être jugé),
et une remarque sur le ticket en donne la raison : image pas assez lisible, format que le
serveur n'ouvre pas, image trop grande, fichier incomplet, ticket trop long (seul son début part en image), ou échec de la préparation. Une photo trop grande pour la
mémoire de PHP est d'abord réduite à 6 millions de points, puis jugée par la même règle ; avec `memory_limit = 256M`, un JPEG
d'environ 40 millions de points passe. Une image TIFF est refusée à l'envoi : ses lignes personnelles ne pourraient pas être masquées. Ni le nom
de l'utilisateur, ni ses comptes, ni ses autres tickets ne sont envoyés. La recherche des articles, le rangement du
catalogue et les prix du jour n'envoient que des informations de catalogue (nom de l'article, libellés de ticket avec enseigne et pays,
type de produit, son unité de comparaison et s'il a été réglé à la main, précision, marque, contenu et nombre d'unités, vente à la pièce, au poids ou au volume,
code-barres et fiche Open Food Facts de ce code, dernier prix, liste des familles, des sous-catégories et des types de produit du catalogue ;
pour les prix du jour, aussi l'article choisi ou la marque voulue sur la ligne, la commune du magasin, la date du jour et si un prix y est déjà connu). Le nom d'un magasin ne part jamais : sans enseigne
renseignée, elle est dite « unknown » et la commune n'est pas envoyée ; son logo n'est pas cherché.

Un code de TVA imprimé après le prix (« 1,99 A », « 1,99 B1 », « 1,99 5,5% », « 1,99 * ») n'empêche pas de lire un article ou une remise, quel que soit le lecteur
(`AbstractReceiptReader::VAT_CODE`) ; une unité de mesure (« kg », « L ») n'en est pas un.

**Long ticket** (`CourseReceiptParts`) : au-delà de 95 lignes portant un montant, Claude lit le ticket en plusieurs demandes d'environ
70 de ces lignes, l'une après l'autre. La coupure passe entre deux articles, jamais avant une remise, une quantité, un poids ou une
consigne reconnus ; sur l'image, elle passe dans le blanc entre deux lignes, et deux parties ne se chevauchent pas. Le repérage des lignes
personnelles se fait sur le ticket entier, avant la coupure. Les lignes sont remises bout à bout dans l'ordre ; le magasin et la date viennent de la
première partie qui les porte, le total et les paiements de la dernière.
- Le coût maximal est réservé puis réglé demande par demande. Si le budget du mois ne suffit plus, la lecture s'arrête là.
- Une partie qui échoue ne perd pas les autres (`CourseReceiptAssembler`) : les parties lues par Claude sont reprises, et les lignes de la
  lecture précédente restent à leur place pour la partie non lue. Une remarque sur le ticket donne le numéro de la partie, la raison, et la
  première et la dernière ligne gardées. Un total, une date, un magasin ou des paiements que Claude n'a pas lus gardent la valeur déjà connue, et
  une remarque le dit. Quand les lignes précédentes ne se replacent pas sûrement dans le texte du ticket, rien ne change. Deux envois de suite
  sans réponse arrêtent la lecture. Les parties lues ne sont pas gardées à part : « Relire avec Claude » relit le ticket entier et le paie de nouveau ; la remarque le dit.
- « Relire avec Claude » confie un long ticket à la file (section 3 ter) : la page dit que Claude le lit en arrière-plan.
- Un fichier qui porte plusieurs tickets n'est pas coupé : si l'un d'eux est trop long, la page demande de l'envoyer seul.
- Quand la lecture optique lit mal une ligne de quantité, la coupure peut la séparer de son article : comparez au ticket comme d'habitude.

Tout texte tiré d'un ticket ou du catalogue passe par le même repérage avant de partir vers Claude ou Open Food Facts
(`CourseReceiptRedactor::hidesLabel()`, qui juge un libellé avec son montant) : un libellé, un nom d'article ou de type, une marque ou
des mots cherchés où un nom de personne ou un numéro personnel est repéré ne sont pas envoyés. Pour les lignes d'un ticket, une ligne que le masquage du
ticket entier retire ou cache ne part pas non plus. Les noms de familles et de sous-catégories, écrits par l'utilisateur, partent tels quels.
`tests/Functional/CourseOutgoingTextTest.php` vérifie chaque demande, et refuse une nouvelle classe qui parlerait à un service extérieur sans ce repérage.

Une photo que l'appareil a enregistrée couchée ou à l'envers, avec son sens indiqué à part (orientation EXIF), est remise à l'endroit
avant d'être gardée, lue et montrée, y compris avec « Sans retouche » (`CourseReceiptFilePreparer::uprightCopy()`), qui garde sinon le fichier envoyé tel quel. Trop grande pour la
mémoire de PHP, elle est d'abord réduite à 8 puis à 4 millions de points ; plus grande encore, elle reste dans son sens. La place libre est
mesurée avant chaque rotation, ici comme dans le masquage : une image qui n'y tient pas est réduite ou laissée, jamais tournée au risque
d'arrêter PHP. Avec `memory_limit = 128M`, une photo couchée d'environ 10 millions de points ou moins est remise à l'endroit ; à 12 millions,
elle ne l'est plus. Une photo enregistrée en miroir (orientations 2, 4, 5 et 7) est remise à l'endroit de la même façon. Une remarque sur le ticket le dit
(`photoNote()`) : photo restée couchée, à l'envers ou en miroir, avec la façon de la renvoyer, ou photo envoyée « Sans retouche » et réduite, avec les deux tailles.
Une nouvelle lecture garde cette remarque.

**Taille des images d'un ticket.** Aucune réduction ne porte sur le grand côté : un ticket très haut garde sa largeur, donc ses lettres.
L'appareil et le serveur ramènent le petit côté à 1 500 points et l'image entière à 16 millions de points au plus. Une image si haute que cette seconde
limite lui ferait perdre plus de 10 % de cette largeur part telle quelle de l'appareil, et la copie gardée n'est ramenée qu'à 1 500 points de largeur. Au recadrage, le cadre s'ouvre sur les bords de l'image et n'envoie jamais plus qu'elle ; la page écrit la taille exacte de ce qui part. Une image de plus de 32 767 points de côté est refusée sur la page avant l'envoi (et par le serveur), avec le conseil d'envoyer un PDF : la
lecture optique s'arrête là (un ticket de 300 lignes fait environ 29 000 points). Une image trop grande pour la mémoire de PHP est lue directement
par Tesseract, gardée sans version légère et montrée telle quelle. La mémoire libérée par une première ouverture est rendue avant de juger si l'image
tient, et un ticket lu en deux morceaux est toujours relu d'un trait quand ses lignes ne font pas le total. Le découpage en morceaux sépare des morceaux posés côte à côte, pas un ticket trop haut.

Les librairies PHP de la lecture locale (`thiagoalessio/tesseract_ocr`,
`smalot/pdfparser`, `phpoffice/phpword`, `league/csv`, `phpoffice/phpspreadsheet`) sont déjà déclarées dans
`composer.json` et s'installent avec `composer install` — rien à faire de ce côté.

Ce guide couvre uniquement ce qui est **externe à l'application** (binaires système) et qui n'est donc pas
installé automatiquement par Composer/npm.

## Vue d'ensemble

| Composant | Sert à | Obligatoire ? |
|---|---|---|
| Binaire **Tesseract OCR** (+ paquet de langue français) | Lire le texte d'une photo de ticket, ou d'une page de PDF scanné rasterisée par Ghostscript | **Oui** pour lire des photos et des PDF scannés ; sans lui, les PDF texte, DOCX, TXT, CSV et XLSX restent lisibles |
| Binaire **Ghostscript** | Convertir les pages d'un PDF scanné (image, sans texte natif) en image PNG avant OCR | Optionnel, seulement pour importer des PDF *images* (tickets photographiés puis enregistrés en PDF) |

Sans Ghostscript, tout le reste du module fonctionne normalement : photos, PDF **texte** (factures
numériques), DOCX, TXT, CSV, XLSX. Seul le cas particulier "PDF contenant une image scannée, sans texte
extractible directement" échoue proprement avec un message explicite invitant à réexporter le ticket en
photo, plutôt que de faire planter l'application.

Limites de taille, au-delà desquelles le fichier est refusé avec un message : 60 000 cases et 500 colonnes pour un tableau
(CSV, XLSX), 2 Mo pour un TXT, 80 000 balises pour un DOCX, 150 000 cases pour un relevé de prix rempli.

Un PDF est lu page par page. Le texte d'une page sert de lecture s'il porte au moins un mot propre aux tickets ou un montant ; une
page qui porte une image assez grande pour un ticket (250 000 points, un logo en a moins) et dont le texte ne donne aucune ligne
(le tampon d'une application de numérisation, un titre au-dessus d'un ticket scanné) est lue sur son image, avec Ghostscript et
Tesseract. Pour une demande à Claude, un PDF qui porte une telle page est préparé en images, comme un PDF scanné. Quand plusieurs pages portent chacune un ticket dont les lignes tombent juste avec
son propre total, chacune devient un ticket. Sinon, une page dont des lignes ou le total manquent à la lecture, une page sans aucun
montant, ou un second ticket à la suite dans le même texte laisse la remarque « Page à vérifier : … » et le ticket n'est pas confirmé
sans relecture.
Dans un DOCX, les cellules d'une même rangée de tableau font une seule ligne, et un retour à la ligne en commence une autre.

Les formats CSV/XLSX/TXT/DOCX n'ont besoin d'aucune de ces dépendances : ils sont lus par les librairies
Composer déjà installées.

**Aucune extension PHP en plus de celles de `composer.json` n'est requise pour ce module** (ni Imagick) : la conversion PDF → image est
effectuée en appelant directement le binaire Ghostscript en ligne de commande (`App\Service\Course\PdfTextExtractor`),
sans passer par l'extension PHP Imagick, dont le coder
PDF n'est pas fiable sur certains builds Windows (voir la section 5). Imagick n'est pas nécessaire à ce module.

---

## 1. Windows (poste de développement)

### 1.1. Tesseract OCR

1. Télécharger l'installeur officiel (build UB-Mannheim, la référence pour Windows) :
   https://github.com/UB-Mannheim/tesseract/wiki
2. Lancer l'installeur. À l'étape de sélection des composants, cocher **"Additional language data"** puis
   **French** (`fra`) et **German** (`deu`, étiquettes des magasins allemands) pour installer les paquets de
   langue en même temps que le binaire.
3. Noter le dossier d'installation (par défaut `C:\Program Files\Tesseract-OCR`).
4. Ajouter ce dossier au `PATH` système (Paramètres → Système → Informations système → Paramètres système
   avancés → Variables d'environnement → `Path` → Ajouter `C:\Program Files\Tesseract-OCR`), **ou** laisser
   tel quel et renseigner le chemin complet dans `TESSERACT_BINARY_PATH` (voir §1.3).
5. Vérifier dans un terminal (redémarré après la modification du `PATH`) :
   ```powershell
   tesseract --version
   tesseract --list-langs
   ```
   `fra` et `deu` doivent apparaître dans la liste des langues.

Si le paquet de langue français n'a pas été installé à l'étape 2, télécharger `fra.traineddata` depuis
https://github.com/tesseract-ocr/tessdata (ou `tessdata_fast` pour une version plus légère/rapide) et le
placer dans `C:\Program Files\Tesseract-OCR\tessdata`.

### 1.2. Ghostscript (optionnel — PDF scannés)

1. Télécharger et installer Ghostscript (version 64 bits) depuis https://ghostscript.com/releases/gsdnld.html
2. L'installeur ajoute généralement `gswin64c.exe` dans `C:\Program Files\gs\gs<version>\bin`.
3. Vérifier :
   ```powershell
   & "C:\Program Files\gs\gs<version>\bin\gswin64c.exe" --version
   ```
4. Renseigner le **chemin complet** de l'exécutable dans `GHOSTSCRIPT_BINARY_PATH` (voir §1.3) : sous
   Windows, le binaire s'appelle `gswin64c.exe`, pas `gs` (valeur par défaut de `.env`, qui vise Linux) — un
   chemin complet évite aussi toute dépendance au `PATH` du processus qui exécute PHP (Apache, service...),
   qui peut différer de celui d'un terminal interactif.

### 1.3. Configuration `.env.local`

Les valeurs par défaut dans `.env` conviennent pour Tesseract si le binaire est dans le `PATH` :

```
TESSERACT_BINARY_PATH=tesseract
TESSERACT_LANGUAGES=fra
```

`TESSERACT_LANGUAGES` est une liste de langues séparées par une virgule, par exemple `TESSERACT_LANGUAGES=fra,deu`
pour des tickets français et allemands. **La ligne fait foi** : aucune langue n'est ajoutée d'office. Avant de
lire, l'application demande à Tesseract ses langues installées (`tesseract --list-langs`) et n'utilise que
celles de la ligne qui le sont réellement. Ajouter `deu` améliore la lecture des tickets allemands.
Les tests PHPUnit lisent toujours avec `fra` (`phpunit.xml.dist`), quelle que soit la ligne du poste.

Si le binaire n'est pas dans le `PATH`, surchargez dans `.env.local` avec le chemin complet (attention aux
antislashs à doubler ou à utiliser des slashs simples, les deux fonctionnent en PHP) :

```
TESSERACT_BINARY_PATH=C:/Program Files/Tesseract-OCR/tesseract.exe
```

Pour Ghostscript, la valeur par défaut de `.env` (`GHOSTSCRIPT_BINARY_PATH=gs`) vise Linux et **ne
fonctionne pas telle quelle sous Windows** : surcharger systématiquement dans `.env.local` avec le chemin
complet vers `gswin64c.exe` :

```
GHOSTSCRIPT_BINARY_PATH="C:/Program Files/gs/gs10.07.1/bin/gswin64c.exe"
```

(adapter le numéro de version au dossier réellement installé). Après toute modification de `.env.local`,
vider le cache (`php bin/console cache:clear`) et redémarrer le serveur web.

---

## 2. Linux Debian (production, ex: déploiement `/var/www/html`)

### 2.1. Tesseract OCR

```bash
sudo apt update
sudo apt install -y tesseract-ocr tesseract-ocr-fra tesseract-ocr-deu
```

Vérifier :

```bash
tesseract --version
tesseract --list-langs   # "fra" et "deu" doivent apparaitre
```

Le binaire s'installe dans `/usr/bin/tesseract`, déjà dans le `PATH` par défaut : la valeur par défaut
`TESSERACT_BINARY_PATH=tesseract` fonctionne telle quelle.

### 2.2. Ghostscript (optionnel — PDF scannés)

```bash
sudo apt install -y ghostscript
```

Vérifier :

```bash
gs --version
```

Le binaire s'installe dans `/usr/bin/gs`, déjà dans le `PATH` par défaut : la valeur par défaut
`GHOSTSCRIPT_BINARY_PATH=gs` (déjà dans `.env`) fonctionne telle quelle, aucune surcharge nécessaire dans
`.env.local`.

### 2.3. Configuration `.env.local` / secrets de production

Les valeurs par défaut de `.env` conviennent telles quelles en production Debian :

```
TESSERACT_BINARY_PATH=tesseract
TESSERACT_LANGUAGES=fra
GHOSTSCRIPT_BINARY_PATH=gs
```

Sur le Raspberry Pi, `deploy/pi/preparer-pi.sh` installe `tesseract-ocr-fra` et `tesseract-ocr-deu` et écrit
`TESSERACT_LANGUAGES=fra,deu` : les tickets y sont lus en français et en allemand.

Ne pas oublier, lors du déploiement (voir `docs/installation-raspberry-pi.md`, section 4), que ces variables suivent le même
mécanisme que le reste de la configuration Symfony (`.env.local` non versionné, ou variables d'environnement
serveur) — pas de manipulation spécifique au module Courses au-delà de ça.

---

## 3. Vérification de bout en bout

Une fois les paquets installés (Tesseract obligatoire, Ghostscript si besoin des PDF scannés), vérifier que
PHP peut réellement piloter Tesseract avant de tester depuis l'application :

```bash
php -r '
require __DIR__ . "/vendor/autoload.php";
$ocr = new \thiagoalessio\TesseractOCR\TesseractOCR();
echo "Langues disponibles : " . implode(", ", $ocr->availableLanguages()) . PHP_EOL;
'
```

`fra` doit apparaitre dans la sortie. Ensuite, dans l'application : *Courses → Tickets → Importer un ticket*, envoyer
une photo de ticket lisible, et vérifier que l'écran de relecture affiche des lignes cohérentes (voir
`docs/installation-raspberry-pi.md` pour le reste du cycle de déploiement standard, sans particularité pour ce module).

Si Ghostscript a été installé (PDF scannés), vérifier qu'il est bien appelable avec le chemin/valeur
renseigné dans `GHOSTSCRIPT_BINARY_PATH` — par exemple sous Windows :

```powershell
& "C:\Program Files\gs\gs10.07.1\bin\gswin64c.exe" --version
```

puis tester depuis l'application avec un vrai PDF scanné (image sans texte natif) : *Courses → Tickets → Importer
un ticket*, envoyer le PDF, et vérifier que le ticket affiche des lignes cohérentes, sans le badge « Échec de l'analyse »
de la liste des tickets.

---

## 3 bis. Commandes de contrôle

Aucune n'appelle Claude. Seules `app:courses:prices --rebuild` et `app:courses:normalise-types` (sans
`--dry-run`) écrivent dans la base ; `--update` écrit `docs/tickets/reference.json`, et `--report` le fichier demandé.

| Commande | Ce qu'elle fait |
|---|---|
| `php bin/console app:courses:corpus` | Relit les tickets de `docs/tickets` (dossier hors de Git) par l'application seule et compare chaque lecture à la lecture attendue, gardée dans `docs/tickets/reference.json`. Code de retour 1 dès qu'un ticket est lu autrement, ou s'il n'y a pas de lecture attendue (`reference.json` absent : rien n'est alors comparé). Compter environ quatre secondes par fichier |
| `php bin/console app:courses:corpus --update` | Enregistre la lecture actuelle comme lecture attendue, une fois vérifiée |
| `php bin/console app:courses:corpus --languages=deu+fra` | Essaie d'autres langues de lecture optique, sans toucher à la configuration ; `--only=Lidl` ne relit que les fichiers dont le chemin contient ce texte ; `--report=fichier.json` écrit la lecture complète |
| `php bin/console app:courses:prices` | Vérifie que le relevé des prix (`course_price_observation`) concorde avec les tickets confirmés et les offres. Code de retour 1 s'il y a un écart |
| `php bin/console app:courses:prices --rebuild` | Refait les prix des tickets et des offres dans le relevé (après une restauration ou une intervention à la main dans la base). L'application tient ce relevé à jour seule : cette commande n'est pas à lancer en temps normal |
| `php bin/console app:courses:normalise-types --dry-run` | Montre, type de produit par type de produit, les articles dont la famille ou la sous-catégorie diffère de celle de la majorité des articles du type (à égalité : celle de l'article le plus acheté). N'écrit rien |
| `php bin/console app:courses:normalise-types` | Aligne ces articles sur la famille et la sous-catégorie de leur type. Les tickets déjà confirmés et la Banque ne sont pas réécrits. Sans effet la seconde fois ; `--user=identifiant` pour un seul compte |

### Catalogue : type de produit, article, unités

- **Type de produit** (« Mimolette », « Œufs ») : le niveau entre la sous-catégorie et l'article. Il porte la
  famille et la sous-catégorie de tous ses articles, et le réglage « Prix et unités » de sa fiche (volet « Réglages de ce type ») : prix comparés
  au kilo, au litre ou à l'unité (avec le nom de l'unité : œuf, rouleau… ; « pièce » par défaut). Ce réglage
  n'existe nulle part ailleurs ; un article sans type garde le sien, sur sa propre fiche.
- **Article** : ce qui est acheté. Il se nomme partout « Marque · précision · contenu » (la précision est un
  texte libre : « demi-sel », « bio »…). Son contenu se saisit partout de la même façon : nombre d'unités dans
  le paquet × contenu d'une unité (g, kg, ml ou l) ; sont enregistrés le nombre et le contenu TOTAL
  (6 × 1,15 l = 6,9 l).
- **À l'unité** : le prix du paquet divisé par son nombre d'unités. Sans nom d'unité (« pièce »), un paquet sans
  nombre compte pour 1 pièce sur tous les écrans ; avec un nom d'unité, le nombre manquant met l'article dans « Articles à compléter ».
  Le nombre écrit devant ou derrière une taille dans le libellé (« 12X33CL », « 33CL X6 ») passe devant celui de l'article ;
  « X3 900G » ne donne que le poids ; un lot suivi ou précédé d'un autre total (« 1L 6X1L ») ne donne rien, l'article fait foi. Un type comparé à l'unité l'est partout : fiche, « ailleurs » d'un magasin, « Moins
  cher ailleurs », « Prix à vérifier », alerte de la relecture ; au kilo ou au litre seulement si le nombre d'une unité nommée manque
  (œuf, rouleau…), ou si l'un des prix est lui-même au poids ou au volume (`CoursePackPrices::common()`).
- **Sans unité choisie** (réglage automatique) : au kilo ou au litre quand le contenu est connu, sinon au prix du paquet. Des
  paquets sans poids ni volume dont les nombres d'unités sont connus et différents (un seul, un lot de 3) se comparent à l'unité ;
  un paquet au nombre inconnu est alors montré sans être comparé (`CourseUnits::severalCounts()`).
- **Contenu d'une ligne de ticket** : poids, volume ou nombre de pièces saisi à la relecture, ou sur la page
  d'un ticket confirmé. Il ne vaut que pour cet achat et passe devant le contenu lu dans le libellé, lui-même
  devant celui de l'article. Il ne change ni l'article, ni les montants, ni la Banque.
- **Proposition de Claude** : jamais mise dans une case. Elle est écrite à côté (« Proposé par Claude : 250 g »)
  avec un bouton « Reprendre » ; rien n'est enregistré sans ce geste ou sans saisie.
- **Supprimer un article** : un article présent sur au moins une ligne de ticket est archivé (il se rétablit
  depuis *Archives*, avec son type) ; un article jamais acheté est effacé avec ce qui tient à lui. Un type resté
  sans article est archivé, et les lignes de liste qui ne désignaient que lui gardent son nom en texte libre.
- **Ordre** des familles et des sous-catégories : de A à Z, sans tenir compte des accents ni des majuscules,
  « Autres » et « Divers » en dernier. Toutes les listes de noms (articles, types, magasins, enseignes)
  suivent la même règle, dans `CourseOrder`. Les catégories de la Banque gardent l'ordre de la Banque (`BankChoiceProvider`).
- **Fusionner deux articles** : l'article gardé qui n'a pas de type prend celui de l'autre, et la famille de ce type quand il a
  d'autres articles ; les réponses « ce sont deux articles » de l'autre valent pour lui ; il reprend aussi sa précision s'il n'en a pas. Un type retiré ou une précision vidée à la main ne sont pas redonnés.

### « Vendu », contenu et comparaison

- **« Vendu »** dit comment le prix s'affiche en magasin : « à la pièce » pour un paquet, même si son contenu est un poids ; « au poids » ou « au volume » quand le prix affiché est au kilo ou au litre. Le premier prix saisi (vu en rayon, offre, relevé Excel) d'un article jamais acheté le règle ; après un second prix ou un achat, seul le choix fait sur la fiche compte. « Ajouter à ma liste », le relevé Excel et la saisie d'un prix proposent toujours la pièce quand le contenu ou le nombre d'unités est connu.
- **Contenu lu dans Open Food Facts** (« Lire le nom allemand et le contenu du paquet ») : montré une fois à côté des cases, enregistré seulement après « Reprendre » puis « Enregistrer ». « 6 bouteilles de 1,5 L », « 6 canettes 33 cl », « 6 x 4 x 125 g » ou « 500 g + 100 g » ne se lisent pas sans risque : le texte est montré, le contenu reste à écrire. Les unités en toutes lettres (« 1,5 litres », « 500 grammes »), les décilitres et les milliers (« 1 500 g », « 1,000 g », « 12 000 ml ») se lisent.
- **Fusion de deux articles** : le contenu et le nombre d'unités de l'article gardé ne se complètent que s'ils vont ensemble (jamais « 6 unités » d'un pack sur une bouteille seule). Quand les deux contenus diffèrent, les achats, les offres et les prix relevés repris gardent le poids ou le volume de leur fiche d'origine (« Contenu gardé de la fiche réunie » sur la page du ticket, à part du contenu saisi : `course_receipt_line.kept_quantity` et `kept_unit`) : leur prix au kilo ou au litre ne change pas. Quand les nombres d'unités diffèrent, ils gardent de même leur nombre d'unités (« Nombre d'unités de cet achat » sur le ticket) : leur prix à l'unité ne change pas. Pour un type comparé à la pièce, un achat déjà fait dont le paquet n'avait pas de nombre d'unités connu garde « 1 unité », qu'il vienne de la fiche reprise ou de la fiche gardée ; pour un type comparé au kilo ou au litre, les achats repris au nombre inconnu gardent aussi « 1 unité » ; pour un type compté dans une unité nommée (tablette, gourde…), les achats repris gardent « 1 unité » quand les deux contenus sont connus et différents ; la confirmation le dit. Les lignes des tickets encore à relire gardent le contenu et le nombre d'unités comme les achats confirmés, et la relecture les montre. Quand le contenu de la fiche gardée vient d'un remplissage de Claude, les achats repris portent eux-mêmes leur contenu : annuler ce remplissage dans le journal ne vide que la fiche. Un contenu saisi sur la ligne passe devant le contenu gardé. Donner un autre article à la ligne, ou retirer son contenu, efface le contenu et le nombre gardés ; corriger le reste du ticket les conserve. « Fusionner dans l'article choisi » demande alors la même confirmation que « Rapprochements proposés », avec les deux contenus. Les offres identiques et les prix vus en rayon du même jour, dans le même magasin et pour le même contenu, ne restent pas en double.
- **Contenu d'une autre unité que la comparaison** (un poids pour un type comparé au litre) : la fiche, « Comparer » et « Articles à compléter » le disent (« contenu en poids, comparaison au litre ») au lieu de demander un contenu déjà connu.
- **Ce qu'un prix paie** s'écrit partout de la même façon, par `CourseUnits::phrase()` (dans le navigateur, `assets/lib/count-phrase.js` pour un nombre d'unités ; les deux sont comparés à `tests/Fixtures/count_phrases.json`, et le prix d'une unité, `countedPrice()`, à `tests/Fixtures/counted_prices.json`) : « 1,20 € le kg », « 2,00 € la tablette », « 1,80 € les 6 œufs », « 1,35 € pour 1,5 l » (nombre décimal) ; une unité dont le genre n'est pas dans sa liste s'écrit « pour 1 … ».
- **Prix sous 0,10 €** : un prix qui n'est pas un centime rond s'écrit avec 3 décimales (« 0,045 € / pièce », « 0,013 € / lavage »), et 4 au gramme et au millilitre (« 0,0125 € / g ») ; tous les autres prix en ont 2. Une seule règle, `CourseUnits::amount()`, la même dans le navigateur (`priceDecimals()`, `assets/lib/price_axis.js`) : les deux sont comparées à `tests/Fixtures/unit_prices.json`. Dans le relevé Excel, elle vaut pour les textes ; les cases de prix restent des nombres.
- **« Le moins cher »** se dit à partir de deux prix comparables : entre les enseignes (fiche d'un type, tableau « Comparer »), et entre les articles d'un magasin (ligne de la liste, sa copie sur l'appareil) ; avec un seul, la ligne dit « Article connu » (`cheapest`, `CourseCatalog::build()`).
- **« Ailleurs »** (page d'un magasin) : le prix le plus bas d'un autre magasin parmi les prix récents ; un prix ancien (réglage « prix ancien », 180 jours par défaut) n'est pris qu'à défaut de prix récent comparable, avec la mention « ancien ».
- **Comparatif par magasin d'un article** : un prix qui ne se ramène pas à la mesure des autres (vendu au poids quand les autres le sont à la pièce, contenu inconnu) vient en dernier, avec sa raison et « non comparé » ; les prix anciens viennent après les récents.
- **Prix publics** : quand le code-barres d'un article change ou est retiré, les prix publics de l'ancien code sont retirés de sa fiche (`CourseBarcodePriceListener`) ; ceux du nouveau code se cherchent avec « Chercher les prix publics » ; un prix rendu par deux recherches n'est enregistré qu'une fois.
- **Achats d'un magasin archivé** : ils restent comptés (nombre d'achats, date du dernier, habitude) ; leurs prix et leurs libellés n'entrent plus dans les comparaisons.
- **« Comparer » un type** : la page du type montre, par enseigne, les mêmes prix que sa fiche (`CourseCatalog::chainPrices()`) ; la courbe suit l'unité de comparaison du type, comme la fiche ; les achats sans contenu sont comptés à part, sous la courbe. Plusieurs types de produit choisis donnent un graphique par unité (kilo, litre, œuf…) ; un type sans aucun prix comparable est cité avec sa raison.
- **Un article vendu en paquets de contenus différents** (150 g et 300 g, boîte de 6 et boîte de 12) : ses prix ne se comparent jamais au prix du paquet, mais au kilo, au litre ou à l'unité, et les deux contenus sont écrits (`CoursePackPrices`). La règle vaut pour les alertes de hausse et de baisse, les changements de prix, le comparatif par magasin, la courbe d'un article, la colonne « ailleurs » de la page d'un magasin, le contrôle du prix à la relecture d'un ticket et le panier par magasin. Le panier compte alors la même quantité dans chaque magasin, celle du plus petit paquet ; un article qui ne s'y ramène pas n'y entre pas. Il compare d'abord les deux magasins qui partagent le plus d'articles comparables.
- **Tuiles du catalogue** : la tuile d'un type montre, par enseigne, le prix le plus bas connu, offre ou ticket ; celle d'un article montre d'abord son offre valable. Sous chaque prix est écrit d'où il vient (« Offre jusqu'au … », « Ticket du … », « Vu en rayon le … », « Trouvé sur le web le … ») et, sur un type de plusieurs articles, de quel article.
- **Deux articles au même nom dans un type** : l'enseigne, ou à défaut le libellé du ticket, s'ajoute à leur nom partout où l'on choisit un article.

### Relevé de prix (fichier Excel)

*Courses → Suivi → Relevé de prix*, ou le bouton « Relevé de prix (Excel) » d'une liste. Rien à installer ni à régler.

- **Fichier** : une ligne par article, trois colonnes par magasin (ancien prix tel que payé en caisse, sa date et sa
  source, nouveau prix à remplir). Seules les cases jaunes se modifient ; la feuille est protégée sans mot de passe.
  La ligne 1 et la colonne A, masquées, portent les identifiants : ne pas les supprimer.
- **Import** : un aperçu d'abord, rien n'est enregistré avant la confirmation. Chaque prix gardé devient un prix vu
  en rayon, à la date écrite au-dessus de la colonne du magasin (vide : l'écran la demande
  avant l'aperçu, aujourd'hui proposé, jamais une date à venir). Même article, même
  magasin, même jour : le prix est remplacé, jamais doublé.
- **À vérifier** (décoché d'office) : écart de plus de 30 % avec l'ancien prix hors promotion
  (`CoursePriceSurveyImporter::VARIATION`), ligne ou colonne déplacée, texte qui n'est plus en face de son article,
  unité différente de l'ancien prix, plus de deux décimales, relevé de plus d'un an.
- **Refusé** : prix illisible, nul ou négatif, formule, date illisible ou à venir, article ou magasin inconnu ou
  archivé, article en double, fichier d'un autre compte. Fichiers acceptés : `.xlsx` sans macros, 5 Mo au plus.
- Le fichier envoyé est gardé chiffré une heure dans `var/course-pending-uploads`, le temps de confirmer. Passé ce délai il
  ne peut plus être repris ; il est effacé au prochain envoi en attente ou par `app:courses:read` (toutes les 5 min sur
  le Raspberry Pi), et à la suppression du compte.

---

## 3 ter. File de lecture, verrous et compte administrateur

### Variables

| Variable | Valeur | Rôle |
|---|---|---|
| `LOCK_DSN` | `flock` | Verrous par fichier : un ticket n'est lu ou enregistré que par un seul processus à la fois, les écritures de tickets d'un compte et les écritures d'opérations de la Banque se font l'une après l'autre (un second envoi attend quelques secondes, puis la page dit que rien n'a été enregistré), une recherche d'articles ou un rangement payant ne tourne qu'une fois par compte (écran, file et ligne de commande), une recherche des prix du jour qu'une fois par liste, et une photo d'étiquette ne part qu'une fois à la fois. Les verrous des tickets, de la file, des recherches, des étiquettes et du budget Claude portent la base de données : une copie de travail sur la même machine ne gêne pas l'application |
| `MESSENGER_TRANSPORT_DSN` | `doctrine://default?auto_setup=0` | La file des travaux de fond est gardée dans la base (table `messenger_messages`, créée par les migrations) |
| `ADMIN_ACCOUNT` | un login, ou plusieurs séparés par des virgules | Comptes administrateurs. Comparaison à l'identique, majuscules comprises. Absente ou vide : aucun administrateur. Le statut est remis d'accord avec cette ligne à chaque connexion du compte (mot de passe ou « se souvenir de moi ») : après un changement, le compte doit se reconnecter |

### Comment la file fonctionne

Passent par la file : la lecture d'un ticket envoyé (image ou PDF scanné), la préparation de son image pour la
relecture, la relecture d'un long ticket par Claude à la demande, la recherche des articles par Claude et la recherche des prix du jour.

**Il n'y a rien à lancer**, ni en développement ni en production. Quand un travail est déposé, l'application
lance elle-même un ouvrier à part (`php bin/console app:courses:work`). Il traite la file, puis s'arrête quand
elle est vide. Un seul ouvrier tourne à la fois (verrou) ; en lancer un second ne fait rien.

- La page qui a envoyé le ticket n'attend pas : l'écran « Tickets » montre l'état de chaque ticket (« Dans la
  file de lecture », « Lecture en cours… », « Nouvel essai de lecture… », « La lecture n'a pas abouti ») et se met à
  jour seul ; un ticket en échec porte le badge « Échec de l'analyse ».
- Une lecture que l'outil ne mène pas au bout (Tesseract en panne, fichier illisible) n'est pas reprise : le
  ticket passe tout de suite en « Échec de l'analyse », avec la raison en clair. L'erreur technique (chemins, réglages,
  message d'un programme) va au journal du serveur, jamais à l'écran (`CourseReadingException` : seuls ces messages se montrent).
- Une lecture qui arrête PHP net (mémoire ou durée permise dépassée) passe aussi le ticket en « Échec de l'analyse », avec la raison ; son
  fichier est gardé et ses lignes peuvent être saisies à la main. Une relecture par Claude arrêtée ainsi laisse le ticket tel quel, avec
  une remarque (`CourseReadingCrashGuard`). Le travail est retiré de la file : il n'est pas relancé, car il s'arrêterait au même endroit.
- Une erreur hors de la lecture elle-même (base occupée, ouvrier interrompu) est reprise seule, trois fois au
  plus, avec un délai qui double. Après le dernier essai, le ticket passe en « Échec de l'analyse » et le travail
  est rangé dans les échecs de la file.
- Un travail payant (recherche des articles, prix du jour, relecture d'un long ticket) n'est **jamais** rejoué après une erreur : il est
  rangé dans les échecs, pour ne pas payer deux fois.
- Si le poste redémarre pendant une lecture, le travail reste dans la file : il est repris au prochain passage
  sur l'écran « Tickets » (au plus tard 20 minutes après l'arrêt, délai au bout duquel la file considère un
  travail entamé comme abandonné).
- Si PHP en ligne de commande est introuvable sur la machine, la file n'est pas utilisée : le ticket est lu tout
  de suite, et la page attend la fin de la lecture.
- Une page longue (« Lire maintenant », Claude, service extérieur) rend la session avant de commencer (`FreesSession`) : les
  autres pages du même navigateur ne l'attendent pas. Une demande à Claude qui trouve le budget du compte déjà pris par une
  autre attend 10 secondes au plus, puis renonce et le dit : rien n'est lancé.

### Commandes utiles

| Commande | Ce qu'elle fait |
|---|---|
| `php bin/console app:courses:work` | Traite la file puis s'arrête. Sans effet si un ouvrier tourne déjà |
| `php bin/console messenger:stats` | Nombre de travaux en attente |
| `php bin/console messenger:failed:show` | Liste les travaux abandonnés ; `messenger:failed:show <id> -vv` donne l'erreur |
| `php bin/console messenger:failed:retry <id>` | Rejoue un travail abandonné (pour un travail payant, cela relance l'appel à Claude) |
| `php bin/console messenger:failed:remove <id>` | L'efface |

### En production (Debian, Raspberry Pi) : facultatif

Le lancement à la demande suffit. Pour ne dépendre d'aucune visite de l'écran après un redémarrage, une tâche
planifiée peut relancer la file chaque minute ; elle ne fait rien quand un ouvrier tourne ou que la file est vide :

```
* * * * * cd /var/www/html && php bin/console app:courses:work --env=prod >/dev/null 2>&1
```

Sur un Raspberry Pi préparé avec `deploy/pi/preparer-pi.sh`, une ligne équivalente est déjà en place, avec un
journal (`var/log/courses-work.log`) et un arrêt pendant les mises à jour (`docs/installation-raspberry-pi.md`,
section 10).

La tâche doit tourner sous le même compte que le serveur web (`www-data`), pour partager les verrous et les
fichiers de cache.

### Au doigt : cibles de 44 px

Sur téléphone, et sur tout écran tactile, ce qui se touche répond sur au moins 44 × 44 px : la règle est la même dans toute
l'application, dans `assets/styles/app.css` (boutons, champs, cases). Pour un
lien ou une icône : `.tap` agrandit la zone qui répond sans grossir le dessin (il faut de la place autour), `.tap-box` donne
44 px à la cible elle-même, `.tap-line` sert aux liens tronqués et aux lignes de tableau serrées (`.tap` y serait coupé), `.tap-check`
au `<label>` qui entoure une case seule, `.tap-row` à la rangée de tableau qu'un lien couvre entièrement ; `.tap-none` laisse l'appui à
la case qui entoure un lien trop petit (calendrier des échéances : l'appui choisit le jour, dont le détail porte les liens). `npx playwright test tests/e2e/courses-touch-targets.spec.js` (et `touch-targets.spec.js` pour l'Accueil, la Banque, la Nounou, le compte et la connexion) ouvre chaque écran des Courses à
360 × 740 et échoue sur une cible plus petite ou un débordement en largeur ; un nouvel écran s'ajoute à sa liste. Dans un gabarit, la variante Tailwind
`touch:` (`touch:min-h-[2.75rem]`) suit la même condition que cette règle ; `max-sm:` oublierait un téléphone couché et une tablette.

Téléphone couché (moins de 27 lignes de haut) : les barres collées dans la page (`sticky` avec `top-14` ou `bottom-…`) défilent avec elle. Un champ
refusé (`:invalid` ou `aria-invalid`) amené à l'écran s'arrête avant les barres du haut et du bas. Une image d'article d'un autre site
(`referrerpolicy="no-referrer"`) qui ne répond pas est remplacée par un panier (`assets/lib/missing-images.js`).
Au clavier, un élément qui reçoit le focus sous une barre collée ou fixe en est dégagé, sur toutes les pages
(`assets/lib/focus-clear.js`, chargé par `assets/app.js`) ; `tests/e2e/focus-clear.spec.js` parcourt à la touche Tab la relecture d'un
ticket, « Articles à compléter » et « Prix à vérifier ».
`tests/e2e/course-screens-fit.spec.js` contrôle ces règles, ainsi que le texte agrandi et l'en-tête de « Mes courses ».

Les mêmes tests cherchent les défauts de mise en page qu'une mesure de cible ne voit pas (`flaws`, dans
`tests/e2e/support/touch.js`) : texte coupé sans « … », compte collé à son libellé, texte plus large que son bouton ou sa
cellule, bouton hors de son cadre, rubrique courante hors de l'écran. `tests/e2e/layout.spec.js` les rejoue avec des noms
longs, retire un type de produit de « Comparer » et contrôle les jours fériés du planning. « … » n'apparaît que si le texte
est directement dans l'élément `truncate` : ne pas y mettre un lien `.tap-box`, mais `.tap-line` avec `truncate` sur le lien.
Dans un `.tap-box`, l'espace entre un texte et un compte disparaît : ajouter `gap-1`.

La rubrique courante est amenée à l'écran par le script en ligne de `templates/_shell/_mobile_nav.html.twig`, rejoué quand la
largeur de la rangée ou d'une pastille change ; il ne dépend pas du script principal.

Les listes d'écrans sont dans `tests/e2e/support/pages.js`, communes à tous ces tests. `tests/e2e/screen-sizes.spec.js` les ouvre
au doigt sur un téléphone couché (740 × 360) et une tablette (768 × 1024), puis sur un téléphone dont la taille de police du
navigateur est à 130 % et 150 %, puis à 150 % sur un téléphone couché, une tablette et un écran de 1024 px : rien de coupé (ni au
milieu d'un mot), de couvert ni hors de l'écran. Tous les seuils de largeur sont en « em » (`tailwind.config.js`, styles, `matchMedia`) :
identiques aux pixels à la taille ordinaire, ils donnent à un texte agrandi la mise en page plus étroite. Ne pas en écrire en
pixels. Les règles propres au téléphone agrandi sont à la fin de `assets/styles/app.css`, sous `@media (max-width: 19em)`.

Le texte réservé aux lecteurs d'écran (`sr-only`) d'une zone qui défile a besoin que cette zone soit positionnée, sinon il élargit
la page : `app.css` le fait pour toute classe `overflow-*-auto`.

Échap ferme chaque menu et chaque fenêtre et rend le focus au bouton d'ouverture, même si le focus n'est plus dedans : l'écoute
se fait donc sur la fenêtre du navigateur (`@keydown.escape.window`, `keydown@window->`). `tests/e2e/escape.spec.js` le contrôle.
Seule la fenêtre du dessus se ferme (`isTop`, dans `assets/lib/dialog.js`). Le retour du navigateur ou du téléphone la ferme aussi, sans
quitter la page : donner à `holdFocus` la fonction qui ferme (`close`). `tests/e2e/courses-screens.spec.js` le contrôle.

Une confirmation de ticket refusée montre tous les points à la fois : en haut leur nombre et un lien vers chacun, à côté de chaque champ son message
et la marque d'erreur ; le premier champ prend le focus. Des champs vides ou mal écrits sont dits sans recharger la page (`check`, dans
`course_receipt_review_controller.js`) ; une saisie complète est vérifiée par le serveur. Un nouveau refus de saisie dans
`CourseReceiptReviewService` passe par `refuse($message, $champ)`, avec le nom du champ dans le formulaire, et laisse la vérification continuer. Les
questions de la Banque (catégorie manquante, répartition gardée ou refaite) dépendent des montants : elles viennent une fois lignes, total et paiements acceptés.

Deux magasins qui semblent être le même sont proposés sur la page *Magasins* : chaque bouton « Réunir » est à côté de sa paire, nomme le magasin gardé et
demande confirmation. Rien n'est réuni sans elle.

### Montants affichés (tous les espaces)

Un montant ne se coupe jamais en fin de ligne : espace insécable entre les milliers, espace fine insécable devant « € » ou « $ ». Une seule
règle, écrite deux fois : `App\Service\FrenchNumber` (filtres Twig `money` et `decimal`) et `assets/lib/money-text.js`. Ne pas écrire
`number_format(2, ',', ' ')` ni « € » à la main dans un gabarit ou un message : `tests/Unit/FrenchNumberTest.php` le refuse. Les exports
CSV et Excel gardent des espaces ordinaires (`FrenchNumber::plain`).

### Montants tapés (tous les espaces)

Un montant se tape dans un champ de texte (`type="text" inputmode="decimal"`), jamais dans un `type="number"` : le navigateur y remplace en silence une saisie qu'il ne lit pas. La règle est la même côté serveur (`FrenchNumber::parse`) et dans les pages (`numberText` de `assets/lib/money-text.js`) ; sa table complète est `tests/Fixtures/amounts.json`, lue par `tests/Unit/FrenchNumberTest.php` et `tests/e2e/typed-amounts.spec.js`.

Un champ qui accepte un montant négatif porte `inputmode="text"` : le clavier décimal de l'iPhone n'a pas de touche « - ». Ce sont le solde initial et le seuil de solde bas d'un compte, le contrôle du solde, l'hypothèse de « Trésorerie à venir », la régularisation d'un paiement et le montant d'une ligne de ticket. Dans un formulaire Symfony : option `signed`.

| Saisie | Lue |
|---|---|
| `12,5` · `12.5` · `12,` · `,5` | 12,5 · 12,5 · 12 · 0,5 |
| `1 234,56 €` (toutes les sortes d'espaces) | 1234,56 |
| `1.234,56` · `1,234.56` · `1.234.567,89` | 1234,56 · 1234,56 · 1234567,89 : le dernier des deux signes est celui des décimales |
| `1.234` · `1,234` | 1,234 : un seul signe est toujours celui des décimales ; un montant est ensuite arrondi au centime (1,23 €) |
| `+12` · `-12,50` · `−12,50` (signe typographique) | 12 · -12,5 · -12,5 |
| `€ 12,50` · `12,50 €` · `12€95` | 12,5 · 12,5 · 12,95 |
| `60 %` | 60 dans un champ de pourcentage (part attendue, taux d'un prêt) ; refusé ailleurs |
| `1'234` · `1’234,56` (apostrophe des milliers) | 1234 · 1234,56 |
| `1.234.567` · `12€5` · `12 euros` · `250 g` · `1e3` · `--5` | refusé |
| `12 95` · `12, 50` · `12.5,0` · `3,50.` · `1 234,56.` | refusé : une espace, un point ou une apostrophe ne séparent que des groupes de trois chiffres, et un signe final après des décimales ne se devine pas |
| caractère invisible dans le nombre (espace sans largeur, marque d'ordre des octets) | refusé |
| `100 000 000` | refusé : trop grand |

- **Maximum** : 99 999 999,99 partout (`FrenchNumber::MAXIMUM`, `MAXIMUM` de `money-text.js`), la plus grande valeur de la colonne la plus étroite (`DECIMAL(10,2)` : tarifs, versements, régularisations, consignes). Au-delà, le message le dit.
- **Arrondi** : au centime, un demi-centime compte pour un centime entier (1,005 donne 1,01), dans la page (`roundTo`) comme au serveur (`round`).
- **Champ obligatoire** : un montant qui doit dépasser zéro porte aussi `NotBlank` : sans lui, des espaces donneraient zéro. Une entrée négative est refusée, jamais changée de signe.
- **Fichiers de la banque** : `BankCsvAnalyzer::number` suit la même règle, plus les parenthèses et le « - » final des relevés.
- **Refus** : une saisie illisible n'est jamais enregistrée autrement, ni remplacée par zéro, une moyenne ou une valeur vide. Le message montre la saisie, et le champ la garde. Dans une liste, les lignes lisibles sont enregistrées ; les autres sont comptées et nommées. Un réglage vidé ou illisible garde sa valeur, et la page le dit. « Budget Courses » refuse aussi trois décimales.
- **Dans un formulaire Symfony** : `NumberType` et `MoneyType` sans `html5` (`PastedNumberExtension` applique la règle) ; option `percentage` pour un pourcentage. À la main : `FrenchNumber::typed` ou `BankRequestResolver::typedAmount`, qui refusent avec le message.
- **Relecture d'un ticket** : ses champs portent `data-number` (`zero` : pas de négatif ; `positive` : plus grand que zéro), vérifiés par la page avant l'envoi.

### Un envoi à la fois (tous les espaces)

Un formulaire `POST` déjà parti ne repart pas tant que la page n'a pas changé (double clic, Entrée puis clic), avant comme après l'arrivée des scripts : `templates/_early_submit.html.twig`. Un envoi arrêté par la page (confirmation refusée, envoi sur place, liste hors ligne) ne compte pas ; le retour en arrière et « Quitter la page ? » refusé rendent le formulaire. Un envoi arrêté par Échap (sauf si la page s'en est servie) ou par le bouton du navigateur (API Navigation ; ailleurs, Échap ou le délai) le rend aussi. Sans signe d'arrêt, il est rendu après 7 minutes : nginx coupe une demande à 400 s (`fastcgi_read_timeout`), une réponse lente ne peut donc plus arriver. Un formulaire dont la réponse est un fichier laisse la page en place : il porte `data-submit-again` (aujourd'hui, le seul est celui du relevé de prix).

Chaque fois qu'il rend les formulaires, ce garde émet `submit:released` sur la fenêtre. Un script qui change la page à l'envoi (bouton désactivé, message d'attente, confirmation retenue) l'écoute pour la remettre en état : `busy_controller.js`, `confirm_controller.js`. Test : `tests/e2e/waiting-state.spec.js`, sur chaque formulaire qui porte `busy`.

### Formulaire refusé (tous les espaces)

`assets/lib/refused-form.js` : une notification dit le refus, le premier champ en erreur est amené à l'écran et prend le focus, et chaque champ en erreur est relié à son message (`aria-invalid`, `aria-describedby`). Dans un formulaire Symfony, `form_errors` écrit le nom du champ (`data-errors-for`) : un champ écrit à la main est relié de même s'il garde ce nom. Un formulaire écrit à la main et refusé par un message est retrouvé par l'adresse et les noms des champs de l'envoi (`data-refused-form`), jamais par une valeur : ni secret, ni identifiant (tests : `SecretsNeverRedisplayedTest`, `ForeignIdentifierRedisplayTest`). Quand plusieurs formulaires d'une page ont la même adresse et les mêmes champs (personnes du foyer, alertes, biens et dettes), le modèle marque celui qui est refusé (`data-refused`) : le message cite la saisie, ou l'intitulé du champ. La relecture d'un ticket a sa propre liste. Test : `tests/e2e/refused-form.spec.js`.

### Formulaires longs (tous les espaces)

PHP ne lit que `max_input_vars` champs par envoi (1000 par défaut) et ignore la suite ; un ticket en compte quinze par ligne. L'application ne dépend pas de ce réglage :

- **À l'envoi**, `assets/lib/form_pack.js` (chargé sur toutes les pages) regroupe en un seul champ, `_packed`, les champs de tout formulaire qui en compte plus de 200. Le jeton et les fichiers restent à part.
- **À l'arrivée**, `App\EventSubscriber\WholeFormSubscriber` les remet en place avant toute action, comme PHP les aurait lus, pour un compte connecté seulement.
- **Envoi coupé** (script absent) : il est reconnu au nombre de champs reçus, ou au dernier champ `_form_end` manquant. Rien n'est enregistré ; la relecture d'un ticket revient avec toute la saisie et demande de recharger la page (le navigateur renvoie le formulaire, la saisie s'affiche de nouveau et le script se charge) ; les autres pages le disent.
- **Limites** : 30 200 champs (2 000 lignes de ticket de quinze champs, et 200 champs pour le magasin, le total et les paiements) et 4 Mo de texte par envoi.

Un nouveau formulaire dont le nombre de champs suit les données porte `<input type="hidden" name="_form_start" value="1">` en premier et `_form_end` en dernier.

### Visionneuse de la relecture

L'écran de relecture montre le ticket à côté des lignes. La ligne en cours n'est surlignée que si le processus PHP
**du serveur web** trouve Tesseract : mettre le chemin complet dans `TESSERACT_BINARY_PATH` si le binaire n'est
pas dans le `PATH` de ce processus. Sans Tesseract, l'image s'affiche sans surbrillance, et un nouvel essai est
fait 15 minutes plus tard.

### Réglages dans `config/services.yaml`

| Paramètre | Défaut | Rôle |
|---|---|---|
| `app.courses.alert_percent` | 10 | Écart, en pour cent, à partir duquel une hausse, une baisse ou un « moins cher ailleurs » est signalé sur un article d'habitude |
| `app.courses.alert_doubtful_percent` | 50 | Au-delà de cet écart, en pour cent, un « moins cher ailleurs » n'est plus annoncé : l'article va dans « Prix à vérifier », avec les deux prix et le contenu utilisé pour chacun. Après « Ce prix est juste », l'écart est annoncé comme les autres, tant que la confirmation tient |
| `app.courses.price_check_subcategory_factor` | 10 | « Prix à vérifier » : un article seul dans son type est signalé quand son prix au kilo, au litre ou à l'unité dépasse ce nombre de fois la médiane des articles de sa sous-catégorie comparés dans la même unité. « Ce prix est juste » et les trois cas de retour (autre contenu, autre type, achat très différent) valent comme pour les autres |
| `app.courses.price_check_subcategory_min` | 3 | Nombre d'articles comparables qu'il faut pour cela ; en dessous, rien n'est signalé (avec deux, un seul prix faux déplacerait la médiane) |
| `app.courses.alert_months` | 3 | Période, en mois, sur laquelle la hausse ou la baisse se mesure |
| `app.courses.price_check_high` | 2.0 | À la relecture, une ligne est signalée quand son prix vaut au moins ce nombre de fois le dernier prix connu |
| `app.courses.price_check_low` | 0.5 | Ou au plus ce nombre de fois. Signalement seul, jamais bloquant |

Les réglages du parcours de courses (nombre de magasins, gain minimal) et le modèle de Claude se changent à
l'écran, dans *Courses → Réglages → Réglages*. Le prix public de chaque modèle y est affiché (dollars par million de jetons
envoyés / reçus) ; la grille est dans `src/Service/Course/Ai/CourseAiPricing.php`, à mettre à jour si Anthropic
change ses tarifs.

**Prix d'un autre magasin de la même enseigne.** Quand un magasin n'a pas de prix pour un article, ou n'en a qu'un plus ancien
que le délai des réglages, le prix récent d'un autre magasin de la même enseigne est compté pour lui, avec la mention
« prix vu chez … » sur la ligne, dans la fiche ouverte depuis la liste et sur la feuille imprimée. Un prix récent du magasin lui-même
passe toujours avant.

Modèles proposés : Claude Opus 5.6 (par défaut pour un nouveau compte), Sonnet 5.6, Opus 5.5, Sonnet 5.5, Haiku 5.5,
Fable 5.2 et Fable 5.1. Opus 5.6 et les deux Fable demandent que le compte Anthropic conserve les données 30 jours :
c'est le cas d'un compte ordinaire. Sinon l'application le dit à l'écran, et la conservation s'active dans la console
Anthropic (page « Data retention »).

**Cache des demandes à Claude.** Chaque demande commence par ce qui ne change pas de l'une à l'autre (outils, consignes, listes) ; Anthropic
le garde 5 minutes, prolongées à chaque relecture. Un jeton relu coûte 5 % du prix d'envoi avec Opus et Sonnet 5.5 et 5.6, un jeton écrit 25 % de plus.
Le cache ne change pas les réponses. Les repères sont posés par `AnthropicGateway::stableBlock()` :

| Usage | Début relu d'une demande à l'autre | Ce qui empêche la relecture |
|---|---|---|
| Lecture d'un ticket | Consignes | Plus de 5 minutes entre deux tickets |
| Étiquette de rayon | Aucun repère : consignes sous le minimum de 512 jetons | |
| Rangement du catalogue | Outil et consignes, toutes familles confondues ; pour une famille envoyée en plusieurs demandes, aussi ses listes | Passer d'un rangement complet à un rangement des nouveaux articles : l'outil diffère |
| Lignes de ticket non reconnues | Outil, consignes, familles et types de produit | Un type créé entre deux demandes : seules les listes sont réécrites |
| Recherche d'articles | Outils, consignes, familles et types de produit ; toute la demande entre ses propres échanges | Un lot de taille différente : la limite de recherches web fait partie des outils |
| Prix du jour | Outils et consignes ; toute la demande entre ses propres échanges | Deux magasins sans le même nombre de lignes, pour la même raison |

Changer de modèle repart d'un cache vide. `course_ai_usage` garde, par demande, les jetons relus (`cache_read_tokens`) et écrits
(`cache_write_tokens`), tous deux compris dans `input_tokens` ; vides pour les demandes d'avant ces colonnes ou restées sans réponse.
*Courses → Réglages*, « Budget Claude », en tire la part relue du mois et l'économie, ou le surcoût quand trop peu a été relu.

**Rangement complet par lot.** `app:courses:tidy-catalogue` sans option de réponse immédiate envoie ses demandes par lot (Message
Batches d'Anthropic) : tous les jetons à moitié prix, résultat différé (« most batches completing within 1 hour », 24 h au plus). Les
rangements qui suivent un ticket restent immédiats. `CourseTidyBatch` fait tout ; les tables sont `course_tidy_run` et `course_tidy_request`.

- **Lancement** : le bouton « Ranger tout le catalogue (par lot, -50 %) » du Journal de Claude, ou la commande. Le bouton annonce une
  « estimation haute » (chaque demande au prix du lot, réponse la plus longue), demande confirmation, et ne part pas si l'estimation a
  augmenté depuis l'affichage. Il est éteint quand un rangement complet attend.
- **Reprise** : `app:courses:read` (toutes les 5 min sur le Raspberry Pi) interroge Anthropic, applique ce qui est revenu et envoie la
  suite. Sans tâche planifiée, l'ouverture du Journal de Claude réveille l'ouvrier, au plus toutes les 5 minutes.
- **Application** : même code et même journal qu'un rangement immédiat, sur le catalogue du moment. Un choix fait pendant l'attente
  est respecté ; un article archivé ou passé dans une autre famille entre-temps est laissé.
- **Famille de plus de 60 articles** : ses parties partent dans des lots successifs, chacune avec les types de produit rendus par les
  précédentes. Ensemble, elles nommeraient le même type de plusieurs façons. Le délai vaut donc pour chaque partie.
- **Demande déclinée** : les lots n'ont pas de repli. Elle repart une fois, au lot suivant, à un autre modèle permis (Opus et Fable : Opus 4.8 ;
  Sonnet : Sonnet 5 ; Haiku : aucun), sauf refus `reasoning_extraction` et `general_harms`.
- **Budget** : la somme réservée à l'envoi est au prix du lot, avec une réponse de 8 000 jetons plus 400 par article (32 000 au plus). Ce qui
  dépasse le reste du mois attend que les premières demandes soient réglées. `course_ai_usage.by_batch` marque ces demandes.
- **Envoi refusé pour un moment** (limite du compte Anthropic, connexion jamais établie) : rien n'est facturé ; les demandes repartent au
  passage suivant, et sont abandonnées au 12ᵉ refus de suite. Une erreur du serveur d'Anthropic, elle, laisse un doute : jamais renvoyée d'office.
- **Annulation** : chaque lot en cours est arrêté ; si l'un d'eux ne peut pas l'être, l'écran le dit. Ce qu'Anthropic avait commencé peut finir ; c'est alors payé et appliqué, et s'annule au
  journal. L'écran dit combien de familles étaient rangées et ce qui a été payé.
- **Conservation** : Anthropic garde demandes et réponses jusqu'à 29 jours. L'application ne les efface pas avant.

| Issue d'une demande de lot | Compté dans le mois |
|---|---|
| Réponse reçue | Le coût réel, à moitié prix ; 0 pour un refus qu'Anthropic ne facture pas |
| Expirée au bout de 24 h, annulée, ou en erreur chez Anthropic | 0 : non facturée |
| Envoi interrompu ou sans réponse, résultat introuvable | La somme réservée, coût réel inconnu ; jamais renvoyée d'office |

### Budget Claude et panneau d'administration

Le budget est tenu en dollars, par compte et par mois civil ; l'écran l'affiche en euros au taux fixe
`app.courses.ai_euro_rate` de `config/services.yaml` (0,92 par défaut).

| Compte | Règle |
|---|---|
| Ordinaire | Toutes les fonctions de Claude sont fermées tant qu'un palier (5, 10 ou 15 $ par mois) n'est pas choisi dans *Courses → Réglages → Réglages* **et** marqué payé par un administrateur. Un palier payé vaut jusqu'à son retrait |
| Administrateur (`ADMIN_ACCOUNT`) | Pas de palier : un garde-fou mensuel (100 $ par défaut), qu'il modifie lui-même dans le panneau |

Avant chaque appel, son coût maximal est réservé ; si le reste du mois ne le couvre pas, l'appel n'a pas lieu.
Pour les recherches sur le web (articles, prix du jour), la somme réservée est une « estimation haute » : demande, réponse la plus longue,
recherches et pages permises à une taille fixe (10 000 et 6 000 jetons), et relectures internes de Claude (dix allers-retours, la limite
d'Anthropic avant de rendre la main). Des résultats plus longs peuvent la dépasser.
La réservation est ramenée au coût réel dès la réponse. Rien ne se reporte d'un mois sur l'autre. Une demande n'est
jamais renvoyée toute seule après un échec : une réservation couvre une seule demande à la fois.

Ce que compte chaque issue :

| Issue de la demande | Compté dans le mois |
|---|---|
| Réponse reçue (aboutie, déclinée par Claude, coupée ou inutilisable) | Le coût réel, d'après les jetons et les recherches sur le web |
| Sans réponse : délai dépassé, connexion coupée après l'envoi, réponse arrivée incomplète, erreur 408 ou 5xx d'Anthropic (dont 529, service surchargé), traitement interrompu sur le serveur | Le coût maximal réservé. Le coût réel est inconnu : Anthropic a pu facturer la demande |
| Refus d'Anthropic avant traitement : autres erreurs 4xx (clé refusée, demande refusée, 429 trop de demandes) | 0. Si la demande avait déjà reçu des réponses (recherche en plusieurs échanges), le coût réel de ces réponses |
| Connexion jamais établie (serveur introuvable, connexion refusée) | Comme un refus |
| Budget insuffisant ou fermé : la demande ne part pas | 0, rien n'est inscrit |

Les demandes sans réponse du mois sont listées dans *Courses → Réglages*, section « Budget Claude », avec la mention
« sans réponse : coût réel inconnu ». La console Anthropic donne le montant réellement facturé.

Le panneau est à `/admin` (lien « Administration » du menu de l'utilisateur) : paliers à marquer payés ou à
retirer, consommé du mois de chaque compte, retrait de la seconde étape de connexion d'un compte. Chaque geste
s'inscrit au journal d'audit.

### Budget courses (objectif de dépenses)

Sans rapport avec le budget Claude ci-dessus : c'est un objectif de dépenses, fixé dans Courses > Réglages, section « Budget courses ». Sans objectif, rien ne s'affiche, sauf l'invitation de l'écran « Dépenses ».

- **Période** : d'un salaire à la veille du suivant (`BankPayPeriods`, seule source pour « Dépense de la période » et pour le budget ; mois civil sans salaire ni revenu mensuel). Chaque période repart de l'objectif entier.
- **Compté** : les tickets confirmés de la période, sauf les familles décochées (« hors budget »). Chaque ligne va dans sa famille ; un ajustement sans famille est réparti au prorata des familles du ticket. Consignes, espèces et bons d'achat comptent comme dans « Dépense de la période ». Les tickets à relire ne comptent pas : leur nombre et leur total lu sont écrits à part.
- **Estimation de fin de période** : déjà dépensé + dépense moyenne par jour des 3 dernières périodes complètes × jours restants, à partir de demain. Une période est complète si le premier ticket confirmé date de son premier jour ou d'avant. Moins de 3 : pas d'estimation.
- **Historique** : table `course_budget`, une ligne par période où l'objectif a changé (clé `AAAA-MM` de `BankPayPeriods`, stable quand un salaire est avancé). L'objectif d'une période est la dernière ligne à cette clé ou avant ; montant vide : objectif retiré.
- **Affichage** : `CourseBudgetStatus` fait le calcul une fois pour « Dépenses » (périodes passées : `?periode=AAAA-MM`), la ligne sous le total de « Mes courses » (`assets/alpine/shop/budget.js`, lisible sans réseau avec la date du dernier chiffre), la pastille « Budget » de « À voir », le compteur de « Dépenses » dans le menu et l'Accueil.

### Journal de Claude

*Courses → Suivi → Journal de Claude* : tout ce que Claude a changé dans le catalogue — le type de produit donné à un
article, un type renommé, les compléments d'une fiche (précision, marque, contenu, sous-catégorie) et l'unité de
comparaison. Changer le type d'un article qui en a déjà un attend l'accord de l'utilisateur quand cela vient de la
recherche des articles ; le reste est appliqué tout de suite et s'annule ligne par ligne (« accepté le » ne se lit que
sur ce qui a été demandé). Un champ que l'utilisateur vide lui-même (marque, précision, contenu, nombre d'unités,
code-barres) reste vide : Claude ne le remplit plus. Une proposition égale à ce qui est déjà enregistré n'est ni gardée
ni montrée. Un changement annulé n'est ni refait ni
proposé à nouveau, et ce que l'utilisateur a choisi lui-même n'est jamais remplacé. Un changement dont l'article ou le type de produit a été
archivé ou réuni à un autre depuis ne s'annule plus : sa ligne le dit. Le journal se filtre par nature de
changement et se cherche (un grand rangement en écrit plusieurs centaines) ; sans filtre, il montre les 300 derniers.
Rien à régler. La commande de rangement (`app:courses:tidy-catalogue`) et la recherche des articles y écrivent aussi
quand elles sont lancées à la main. Les deux demandent le contenu TOTAL du paquet et son nombre d'unités (« 6X1,5L » : 9 l, 6 unités) : enregistrés quand la réponse est sûre et la case vide, proposés à côté sinon. Les propositions de Claude pour les lignes de ticket non reconnues ne passent pas
par ce journal : elles ne sont jamais appliquées sans le bouton « Reprendre » de la relecture.

### Relecture d'un ticket : ce qui n'est jamais fait sans vous

- **Contenu lu dans le libellé** (« 500G », « 6X1,15L ») : jamais écrit sur l'article, même nouveau. Il est proposé à
  côté des cases de sa fiche (« Lu dans le libellé d'un ticket : 500 g ») avec « Reprendre », par le même mécanisme que
  les propositions de Claude. « 6X1,15L » propose 6 × 1,15 l, « 500G +50% 750G » propose 750 g ; une fiche publique qui
  écrit deux totaux différents (« 500 g / 750 g ») ne propose rien. Ce que vous saisissez dans la fenêtre « Nouvel article » est enregistré tel quel.
- **Code-barres déjà sur un autre article** : la relecture le demande chaque fois (« Ce code-barres est déjà sur
  l'article … ») : le déplacer sur l'article de la ligne, ou le laisser. Sans réponse, il ne bouge pas : deux articles
  ne portent jamais le même code. Un ticket confirmé sans relecture ne déplace jamais un code.
- **Répartition par catégorie faite ou modifiée à la main dans la Banque** : aucune action sur un ticket ne la refait ni
  ne la perd sans votre accord. Est reconnue : une ventilation faite avant tout ticket, et toute répartition changée
  (catégorie, montants ou libellés) depuis qu'un ticket l'a écrite (empreinte `bank_transaction.receipt_split`). Une
  simple catégorie posée avant le premier ticket n'est pas reconnue : rien ne dit si elle vient de vous ou d'une règle.
  Une ventilation écrite par un ticket et restée dans la Banque après lui (opération vérifiée, archivée) garde son empreinte :
  elle n'est pas prise pour une ventilation faite à la main. Renommer une catégorie de la Banque ne change rien à tout cela, une fois
  passée la migration `Version20261224030000` (elle complète les empreintes anciennes, sans toucher un montant ni une catégorie).
  - *Confirmer ou corriger un ticket* : la page demande chaque fois « Garder celle de la Banque » ou « La refaire
    d'après … » ; si le ticket quitte l'opération, « La refaire d'après les autres tickets » ou « La remettre comme avant
    le ticket ». *Archiver un ticket* : même question avec la confirmation. Sans réponse, elle est gardée.
  - *Changement de famille d'un article, commandes, ouvrier, reprise hors ligne* : une répartition modifiée dans la Banque
    est toujours gardée. La page du ticket montre les deux répartitions, avec un bouton « La refaire d'après ce ticket ».
  - *Confirmation sans relecture* : le ticket reste à relire, avec la raison. De même quand la quantité et le prix à l'unité lus
    d'un article ou d'une consigne ne redonnent pas son montant (exactement pour une seule pièce, à 0,02 € près au-delà ; au poids, le prix au kilo peut être arrondi au centime) : la raison
    nomme la ligne. De même quand une ligne est marquée « lecture incertaine » à la relecture (`CourseReceiptLine::isUncertain()`).
    Les chiffres imprimés sont gardés tels quels : une ligne (article ou consigne) dont la quantité et le prix ne redonnent pas le
    montant, ou dont le montant ou le prix à l'unité a été calculé pour plusieurs exemplaires, est marquée ainsi. Une ligne
    au poids de Kaufland ne l'est pas : son prix au kilo, non imprimé, est calculé d'après le poids. Une ligne de facture Auchan Drive
    est marquée quand ses chiffres imprimés se contredisent : (prix HT − remise) × quantité = montant HT, puis montant HT et taux de TVA =
    montant payé, chaque prix étant arrondi au centime. Une remise
    Auchan n'est enregistrée que si le ticket l'imprime ; elle est marquée quand elle ne vaut pas l'écart entre le prix normal et le prix payé.
    Une ligne d'ajustement (remise sur tout le panier) n'est ainsi marquée que si les lignes ne tombent pas juste avec le total ;
    un article Auchan Drive dont le prix à l'unité, illisible, a été calculé l'est toujours.
    C'est le cas de tout ticket papier Auchan lu par le serveur : son lecteur marque ainsi chaque article sans détail de quantité. De même quand l'opération est vérifiée et que le ticket
    changerait la répartition qu'un ticket y a déjà écrite (la famille d'un article a changé depuis, par exemple).
    De même quand un compte a été choisi à l'envoi du ticket et que l'opération trouvée, seule ou partagée, est sur un autre compte :
    « l'opération trouvée est sur un autre compte que celui choisi ». Sans compte choisi, l'opération est cherchée sur tous les comptes.
  - *Ticket détaché d'une opération* : la répartition qu'elle avait avant le ticket lui est rendue. Si une de ses catégories est archivée ou
    n'existe plus, ou si le montant de l'opération a changé, elle n'est pas rétablie : le message dit pourquoi et la donne en entier
    (libellés, montants, catégories).
  - Une opération créée par un ticket, complétée dans la Banque (pièce jointe, répartition, personne, charge anticipée, marque
    « Opération exceptionnelle », modification sur sa page), puis remplacée par une correction est archivée avec ces ajouts, pas supprimée ;
    le message les nomme, et ses pièces jointes se téléchargent depuis les Archives.
  - Corriger un ticket garde le libellé et la date saisis dans la Banque sur l'opération qu'il a créée ; le montant et le compte
    suivent le ticket, et le message dit ce qui a été gardé ou remis. Une valeur est tenue pour saisie quand l'opération a été modifiée sur sa
    page et que cette valeur n'est pas celle que le ticket y avait écrite. Une opération vérifiée ou reconnue dans un relevé ne change pas.
  - Une ligne de relevé du même montant se rapproche de l'opération créée par un ticket jusqu'à 10 jours d'écart, contre 4 jours pour une
    opération saisie dans la Banque. Au-delà, elle est proposée comme une nouvelle opération.
  - Quand plusieurs opérations conviennent, l'aperçu du relevé les liste toutes et propose l'enseigne puis la date (`BankStatementMatcher`) : d'abord la
    ligne dont le libellé nomme l'enseigne ou le magasin du ticket (accents, majuscules et ponctuation mis à part ; « LECLERC » pour « E.Leclerc », « ITM », un
    nom coupé comme « CARREF »), puis la date la plus proche, sur tout le relevé et quel que soit l'ordre du fichier. Une opération sans ticket suit la même
    règle avec son libellé. Une opération ne va qu'à une ligne ; chaque choix fait à la main refait les propositions des autres lignes.
    Certains mots, communs à plusieurs enseignes, n'en nomment aucune à eux seuls : « super », « hyper », « marché », « market », « supermarché »,
    « hypermarché », « express », « drive », « halle », « halles », « grand », « grande », « maison », « magasin », « magasins », « boulangerie »,
    « boucherie », « pharmacie », « épicerie », « fromagerie », « librairie », « courses », « système », « primeur », « station ».
  - La réservation d'une charge anticipée n'est jamais proposée comme l'opération d'un ticket. Une dépense que le ticket crée peut remplacer cette
    réservation : la case « Rattacher à la charge anticipée » le propose, et le rattachement suit la date et le compte du ticket.
  - Le compte choisi à la main reste choisi quand la liste des opérations se recharge. Une opération créée par le ticket passe sur ce compte.
  - Une opération créée par un ticket reçoit la personne par défaut de son compte.
  - Si la correction change le montant d'une opération ventilée, garder n'est pas possible : l'enregistrement
    est refusé et le dit.
- **Reste d'une opération** plus grande que ses tickets : il garde la catégorie choisie à la première confirmation, ou celle que
  l'opération avait. Il n'est demandé qu'une fois pour tous les tickets de l'opération, et l'écran distingue la part du ticket et
  la part de l'opération qu'aucun ticket ne porte.
- **Ticket qui paie une part d'une opération** dont l'autre ticket est archivé : ses libellés, articles et familles se corrigent tant
  que l'opération et le montant payé ne changent pas. Un autre montant est refusé, avec les façons d'en sortir.
- **Baisser le montant d'une opération** qui paie des tickets : refusé si le nouveau montant est inférieur au total payé pour ces
  tickets ; le message nomme les tickets et les montants. Il faut d'abord corriger ou détacher le ticket. L'augmenter reste possible :
  l'opération et le ticket disent alors quelle part de l'opération le ticket paie. Une échéance de prêt recalculée ne passe pas non plus
  sous ce total. Si une opération est déjà plus petite que ses tickets, sa page et celle de chaque ticket donnent les deux montants et leur écart.
- **Écriture dans la Banque pendant l'enregistrement d'un ticket** (modification, vérification, archivage, ventilation, traitement
  par lot, virement, import et son annulation, récurrences, prêts, charges anticipées, versements de garde) : elle attend son tour, 10 secondes au plus, puis relit
  l'opération avant ses contrôles. Au-delà, rien n'est enregistré et la page garde la saisie avec un bouton « Réessayer ». La mise à
  jour quotidienne (`app:bank:generate`) passe alors ce compte et le dit.
- **Article archivé ou fusionné** : une ligne de ticket ne le prend pas, à la relecture, à la correction ou au rattachement d'une ligne ;
  le refus nomme la ligne et propose l'article gardé après la fusion. Une ligne qui portait déjà un article archivé le garde.
- **Opération et virement interne** : une opération qui paie un ticket ne se convertit pas en virement interne ; l'écran nomme le
  ticket à détacher d'abord. Aucune répartition n'est écrite dans un virement interne.
- **Changer la famille d'un article** (formulaire d'un article sans type de produit, « Classer les articles ») : les lignes des tickets
  confirmés suivent, et la répartition de leurs opérations est refaite. Si des opérations vérifiées sont concernées, la page dit
  combien de tickets et combien d'opérations, et demande s'il faut les refaire ; rien n'est enregistré avant la réponse. Avec « Garder
  leur répartition actuelle dans la Banque », la page de chaque ticket le dit, avec le bouton « La refaire d'après ce ticket ». Quand
  personne ne peut répondre (recherche des articles par Claude, reprise hors ligne, commandes), une opération vérifiée n'est pas refaite,
  et le message, la sortie de la commande, le journal ou, pour une action faite sans réseau, l'écran « Conflits » le dit. La famille donnée par un type de produit (fiche du type, article
  qui rejoint un type) et la fusion de deux articles ne changent ni les tickets confirmés ni leurs opérations.
- **`app:courses:remap-categories`** ne refait que les tickets des familles qu'elle vient de rattacher. Elle laisse, et nomme, les
  opérations vérifiées, les répartitions modifiées dans la Banque et celles qui ne suivaient déjà plus la famille (réponse « Garder »).
- **Type d'une opération (dépense ou entrée)** : il ne change pas tant que l'opération paie un ticket (l'écran le nomme) ou porte une
  ventilation. Quand la nature d'une opération change, sa catégorie et sa ventilation doivent convenir à la nouvelle nature : le
  formulaire refuse sinon. Enregistrée sans changer de nature ni de catégorie, une opération garde la sienne.
- **Dates tapées ou lues** (achat, offre, fin de promotion, relevé de prix, lecture d'un ticket) : un jour qui existe, entre 2000 et 2099 ;
  une date d'achat n'est pas à venir. Une date tapée hors de ces règles est refusée avec un message ; une date lue est laissée vide.
- **Changer la catégorie de la Banque d'une famille** : quand des tickets confirmés ont une répartition écrite avec l'ancienne catégorie,
  l'enregistrement demande s'il faut la refaire. Une répartition modifiée dans la Banque et une opération vérifiée ne sont jamais
  refaites. Avec « Garder leur répartition actuelle dans la Banque », la page de la famille et celle de chaque ticket le disent, avec un
  bouton pour la refaire plus tard. Changer la catégorie par défaut ne refait rien non plus, et le message nomme les familles concernées.
- **Catégories proposées pour une dépense** (famille, catégorie par défaut, ticket, versement de garde) : les catégories de dépense
  en service, dans l'ordre des listes de la Banque. Une famille garde sa catégorie archivée tant qu'une autre n'est pas choisie.
- **Règle de catégorie de la Banque** dont la catégorie est archivée : elle ne classe plus rien, et la page des règles le dit.
- **Annuler un import de la Banque** : une opération importée est gardée, et comptée dans les opérations conservées du message
  d'annulation, si elle a été modifiée ou ventilée, attribuée à une autre personne ou convertie en virement interne (l'opération
  miroir ne change pas), si sa vérification a été retirée puis remise à la main (celle que pose l'import porte l'instant du lot et
  ne protège pas l'opération), si elle paie un ticket (non archivé), porte une pièce jointe ou est rattachée à une charge anticipée. Les
  autres sont archivées.
- **Catégorie de la Banque par défaut** (« Alimentation » à la création du compte) : elle reçoit le montant qu'aucune famille ne
  range (un ticket fait d'un seul ajustement, le reste sans catégorie d'une opération plus grande que ses tickets). Elle est retenue
  par son identifiant (`course_settings.fallback_bank_category_id`) : la renommer ne change rien. Un compte qui n'en a encore
  retenu aucune prend, une fois, la seule catégorie en service nommée « Alimentation », même créée à la main. Archivée ou absente, rien n'est
  créé ni rattaché à sa place :
  - *Familles et sous-catégories* demande laquelle prendre, et si les familles restées sur la catégorie archivée la suivent ; la
    page Tickets et la relecture le rappellent. Les opérations déjà écrites dans la Banque ne changent pas ;
  - *à la confirmation*, la page montre le montant concerné et demande sa catégorie, pour ce ticket seulement
    (`course_receipt.fallback_bank_category_id`). La répartition fait toujours le montant de l'opération ;
  - *sans personne pour répondre* (confirmation sans relecture, commande, ouvrier), le ticket reste à relire, avec la raison. Une
    répartition à refaire est laissée telle quelle et signalée.
  Colonnes ajoutées par la migration `Version20261224060000`.
- **Famille rattachée à une catégorie archivée de la Banque** : rien n'est écrit dans cette catégorie. À la confirmation, la page le
  dit, montre le montant concerné (la part de cette famille seulement) et demande quelle catégorie prendre, pour ce ticket, même si
  la catégorie par défaut est en service. Sans personne pour répondre, le ticket reste à relire, avec la raison ; une répartition à
  refaire (article changé de famille, commande) est laissée telle quelle et signalée.
- **Familles fournies par l'application** : un compte sans aucune famille (active ou archivée) reçoit toutes les familles, et les
  catégories de la Banque qui leur manquent sont créées. Ensuite, rien n'est créé dans la Banque : si la catégorie attendue n'existe pas
  sous son nom (renommée, archivée) ou existe en double, *Familles et sous-catégories* nomme la famille concernée et demande
  quelle catégorie prendre ; `app:courses:remap-categories` et `app:bank:generate` la nomment dans leur sortie. Une famille
  rattachée à une catégorie en service garde son rattachement, même si cette catégorie est renommée.
- **Une demande à la fois** : deux demandes à Claude pour le même ticket ne partent jamais en même temps.

### Fichiers des tickets

Les fichiers des tickets ne sont pas dans la base : un fichier chiffré par pièce (clé `DOCUMENT_ENCRYPTION_KEY`)
dans le dossier `tickets/` **voisin du fichier de la base** (`bdd/tickets/` pour `bdd/data.db`). La base n'en
garde que l'empreinte.

- **Sauvegarder les deux** : la base seule ne sait plus montrer un ticket. `php bin/console app:backup:database`
  copie la base et les fichiers (sous-dossier `tickets/` du dossier des sauvegardes).
- Le dossier doit être accessible en écriture au compte du serveur web (comme `bdd/`).
- Une copie de la base faite ailleurs pour un essai a son propre dossier `tickets/` à côté d'elle : copier aussi
  ce dossier si les tickets doivent s'y afficher.

| Commande | Ce qu'elle fait |
|---|---|
| `php bin/console app:courses:ticket-files` | Contrôle : chaque ticket a son fichier, il se déchiffre, son contenu est celui attendu. N'écrit rien |
| `php bin/console app:courses:ticket-files --export` | Écrit dans le dossier les fichiers de tickets encore enregistrés dans la base. À lancer avant la migration `Version20261203200000`, qui refuse de s'appliquer tant que ce n'est pas fait |
| `php bin/console app:courses:ticket-files --accept-missing` | Note que la perte des fichiers absents **aujourd'hui** est acceptée : ils sont encore comptés, mais ne sont plus une erreur (ni pour le contrôle, ni pour le paquet du Raspberry Pi), et la page de leur ticket le dit. Un fichier absent plus tard, ou un fichier abîmé, reste une erreur. Refuse d'agir si aucun fichier n'est présent (c'est alors le dossier qui manque). Faire une sauvegarde avant |
| `php bin/console app:courses:ticket-files --images` | Relit chaque image gardée et compare ce qui s'y lit au ticket enregistré. N'écrit rien, aucun appel extérieur |
| `php bin/console app:courses:ticket-files --restore-images=<dossier>` | Cherche dans ce dossier l'image d'origine des images gardées trop réduites, et montre la liste. N'écrit rien sans `--apply`, qui remplace seulement celles dont l'origine est certaine et met les fichiers remplacés de côté dans `var/`. Faire une sauvegarde avant |
| `php bin/console app:courses:ticket-files --put-back=<dossier>` | Remet les fichiers mis de côté par `--apply`. Ils restent dans `var/images-de-tickets-remplacees/` jusqu'à ce que vous supprimiez ce dossier ; ceux d'un compte supprimé partent avec lui |
| `php bin/console app:courses:ticket-files --prune` | Supprime les fichiers que plus aucun ticket ne désigne (compte supprimé, envoi interrompu) |

Pour une base dont les fichiers de tickets sont encore enregistrés dans la base, dans cet ordre : sauvegarde,
`app:courses:ticket-files --export`,
`doctrine:migrations:execute 'DoctrineMigrations\Version20261203200000' --up` (cette migration seulement), puis
`app:courses:ticket-files` pour contrôler.

### Textes chiffrés

Ce qui est lu ou saisi dans les Courses est chiffré dans la base avec `BANK_ENCRYPTION_KEY` (`BankEncryptionService`) :
magasins (nom, enseigne, adresse, position), familles et sous-familles, articles, types, codes-barres, listes, libellés
appris, notes d'offres, remarques et paiements lus sur les tickets, catégorie et ventilation d'une opération avant son ticket, lieux de recherche, formats de tickets, images.
Restent lisibles les montants, les quantités, les dates, les unités, les réglages, la couleur et l'icône des familles.

- **Dans une entité**, une colonne chiffrée a le type `encrypted_name` (texte toujours présent), `encrypted_text` (texte
  facultatif) ou `encrypted_json` (liste) et s'appelle `encrypted_…` ; la propriété se lit et s'écrit en clair
  (`App\Doctrine\EncryptedTextType`). Une nouvelle colonne de texte se déclare ainsi : `CourseEncryptedDatabaseTest`
  échoue sinon.
- **Jamais de recherche ni de tri SQL sur une telle colonne** : `findBy(['name' => …])` ne trouve rien. Les tris se font en
  PHP ; les recherches passent par une empreinte (`CourseTextKey`, colonnes `label_key`, `name_key`, `hint_key`,
  `barcode_key`), propre au compte et à la colonne et tenue à jour à chaque enregistrement (`CourseTextKeyListener`).
- **Perdre ou changer `BANK_ENCRYPTION_KEY`** rend ces textes, les images et les empreintes inutilisables, sans
  recours : la clé se garde hors de l'appareil, avec les sauvegardes.
- Les anciennes colonnes lisibles sont retirées par `Version20261224020000`, qui refuse de passer s'il y reste un texte ;
  le fichier est ensuite réécrit (`VACUUM`).
- Les sauvegardes faites avant le chiffrement contiennent encore les textes lisibles.

`php bin/console app:courses:encrypt-texts` contrôle que tout se déchiffre et que les empreintes sont justes (voir
`docs/commands.md`).

### Photo de l'étiquette en rayon

« Photographier l'étiquette » est dans les trois saisies d'un prix vu en rayon : la fenêtre de la liste, la fiche d'un
produit, le lecteur de code-barres. L'article et le magasin sont choisis avant la photo. Seul l'intérieur du cadre de
visée est envoyé (une photo choisie dans les fichiers part entière). Rien n'est rempli d'office : chaque valeur lue
est montrée avec son bouton « Reprendre ».

- **Lecture sur le serveur par Tesseract**, en allemand (`deu`) pour un magasin en Allemagne, en français (`fra`)
  sinon. La langue est donnée à chaque lecture : `TESSERACT_LANGUAGES` ne sert qu'aux tickets et n'a pas à changer.
  Les deux paquets doivent être installés ; s'il en manque un, l'écran le dit et le prix se tape à la main. Le script
  du Raspberry Pi installe les deux.
- **La photo est supprimée** dès la lecture finie. Une exception : prise sans réseau et sans aucun prix lu, elle est
  gardée chiffrée dans le dossier `etiquettes` voisin de la base (`CourseLabelPhotoStore`), montrée dans « Prix
  d'étiquettes à valider », et supprimée dès que Claude a répondu, qu'un prix est enregistré ou que l'étiquette est
  écartée. Si l'appel à Claude échoue, elle reste. Sans décision, elle est supprimée après 30 jours : à l'ouverture de
  cet écran, à l'arrivée d'une autre étiquette, ou par `app:courses:read` (toutes les 5 min sur le Raspberry Pi). Les
  sauvegardes ne la copient pas.
- **Le prix de base** (« Prix au kg », « 1 kg = », « je 100 g ») sert seulement à contrôler le prix. La consigne
  (« Pfand ») est dite à part, jamais proposée comme prix.
- **Contenu différent de la fiche** : « Pour ce prix seulement » l'enregistre avec le prix (et avec l'offre si c'est
  une promotion), « Corriger la fiche » change l'article (demande le réseau).
- **« Demander à Claude »** n'apparaît que si aucun prix n'a été lu, avec son coût maximal. Il utilise le modèle le
  moins cher de `CourseAiPricing` et compte dans le budget Claude du mois sous l'usage `label`.
- **Sans réseau** : la photo attend sur l'appareil (magasin `etiquettes` de la base `courses-hors-ligne`), part par
  `POST /courses/offline/label`, et la lecture attend dans « Prix d'étiquettes à valider » (`/courses/labels`, table
  `course_label_reading`). Le prix validé porte la date de la photo. Refusée par le serveur (422, avec la raison), la photo
  reste sur l'appareil : « Hors ligne » montre la raison et propose « Réessayer l'envoi ».

La justesse sur de vraies étiquettes n'est pas mesurée : les essais portent sur des étiquettes dessinées
(`tests/Fixtures/generate_label_images.php`). Tests : `CourseLabelParserTest.php`, `CourseLabelTest.php`,
`tests/e2e/courses-labels.spec.js` (donner `TESSERACT_BINARY_PATH` en entier, français et allemand installés : sinon la suite
s'arrête aussitôt en disant ce qui manque).

### Application installable et liste hors ligne

L'appareil photo, la lecture de code-barres en direct, la liste hors ligne et l'installation sur l'écran d'accueil
exigent une adresse « sûre » pour le navigateur : `http://127.0.0.1` l'est, `http://192.168.x.x` ne l'est pas, et
toute adresse en HTTPS l'est. En production, servir `/sw.js` et `/manifest.webmanifest` avec l'en-tête
`Cache-Control: no-cache`, pour qu'une nouvelle version soit prise sans attendre.

**Ce qui marche sans réseau.** Toute l'application s'ouvre depuis les pages gardées sur l'appareil (synchronisation de
l'appareil, suivie sur l'écran « Hors ligne » du menu). Accueil, Banque et Nounou sont alors en lecture seule. Courses reste utilisable :

| Sans réseau | Détail |
|---|---|
| Listes de courses | Créer, renommer, archiver ; ajouter une ligne, changer quantité, unité ou article, cocher, retirer. Les prix d'une ligne ajoutée viennent du relevé gardé sur l'appareil (`GET /courses/shop/price-book`) |
| Catalogue | Créer un article, corriger un article (nom, type, marque, précision, famille et sous-catégorie, contenu, unité, code-barres), le supprimer ; régler une fiche (nom du type, famille, unité de comparaison) |
| Prix vus en rayon | Notés, datés du moment où ils ont été vus |
| Photos d'étiquette de rayon | Gardées sur l'appareil, envoyées au retour du réseau, lues, puis effacées (gardées sur le serveur jusqu'à la décision si aucun prix n'est lu, 30 jours au plus) ; le prix lu attend dans « Prix d'étiquettes à valider » |
| Photos de ticket | Gardées sur l'appareil (20 Mo au plus par fichier) avec le compte et le profil d'import choisis sur « Importer un ticket » (leurs identifiants seuls), envoyées au retour du réseau, puis retirées de l'appareil. Un choix devenu impossible (compte archivé) ne fait pas perdre le ticket : il est pris sans lui, et l'écran « Conflits » le dit |
| Demande le réseau | La relecture d'un ticket, l'import d'un relevé de prix, tout ce qui appelle Claude, « Terminer », « Tout décocher », « Retirer les articles pris », « Ce prix est juste », la lecture d'un code-barres |

**Synchronisation de l'appareil.** Le service worker (`public/sw.js`) copie sur l'appareil la liste d'adresses de
`GET /offline/manifest` (`OfflineManifest`) : une adresse à la fois, avec une pause égale au temps de la réponse, par tranches
d'une minute, au plus une fois toutes les 30 minutes pendant que l'application est ouverte. Tant qu'elle n'est pas terminée, ce
qui n'est pas encore copié ne s'ouvre pas sans réseau.

- **Ordre de lecture**, donné par la liste (`groups`, chaque adresse porte son groupe `g`) : fichiers de l'application, Accueil
  et écran « Hors ligne », pages des Courses (listes, catalogue, tickets, magasins), fiches produit, photos d'articles et logos,
  Banque, Nounou.
- **Ce qui n'est pas dans la liste** : une adresse qui répond `no-store` ne peut pas être gardée. C'est le cas de `/search/index`
  (index de la recherche rapide, données personnelles), qui n'y figure donc pas.
- **Page qui renvoie ailleurs** (compte d'un prêt vers le prêt, `/nanny` vers la nounou en cours) : sa copie est gardée sous
  l'adresse d'arrivée, elle compte comme copiée et n'est pas redemandée. Sa rubrique, dans « Ce qui s'ouvre sans réseau »,
  est montrée comme gardée.
- **Suivi** sur l'écran « Hors ligne », en direct et sans rechargement : un état (« Synchronisation en cours : 240 sur 586
  (40 %) », « Synchronisation complète », « Synchronisation incomplète : 240 sur 586 », « Synchronisation arrêtée », « Jamais
  synchronisé ») avec sa raison et ce qu'il faut faire, une barre de progression, le groupe en cours, un temps restant estimé
  (d'après le rythme que l'écran vient d'observer, sur 20 secondes au plus, hors fichiers de l'application ; rien n'est dit
  avant 5 secondes d'observation et dix adresses), et le détail par groupe (« x sur y »,
  complet, en cours, en attente ou incomplet, avec la conséquence d'un groupe incomplet). Pendant une lecture, « X sur Y » compte
  les adresses à jour sur celles de la liste ; hors lecture, celles qui ont une copie sur l'appareil. X ne dépasse jamais Y.
  Le service worker prévient les pages au plus une fois par seconde (message `rechauffage`), enregistre son état toutes les deux
  secondes, et donne l'inventaire de l'appareil à la demande (message `inventaire`).
- **Rappel sur les autres pages** : tant que l'appareil ne garde pas tout, le bandeau du haut dit « Synchronisation de cet
  appareil : 240 sur 586 (40 %) » pendant une lecture, « Synchronisation de cet appareil incomplète : 240 sur 586 » sinon, avec
  « Voir » vers l'écran « Hors ligne » (le lien répond sur tout le bandeau). Sur un écran étroit (moins de 640 px), le texte
  est plus court : « Synchronisation : 240 sur 586 (40 %) ». Tout autre message du bandeau passe avant. Quand l'appareil
  garde tout, il le dit quelques secondes, puis plus rien : une remise à jour des copies ne s'affiche pas. Le rappel revient
  quand il manque des copies (adresse nouvelle pas encore copiée, copie retirée par le navigateur), avec les nombres de
  l'inventaire. Hors réseau, le bandeau « Hors ligne » ajoute « synchronisation incomplète : 240 sur 586 » et le même lien.
- **Texte agrandi sur téléphone** (écran de moins de 19 caractères de large) : sur « Opérations » de la Banque, les totaux
  défilent avec la page au lieu de rester collés en haut, pour ne pas couvrir la liste quand un bandeau est affiché.
- **Interruption et reprise** : rien n'empêche la mise en veille. Application en arrière-plan ou écran éteint, la synchronisation
  s'interrompt ; au retour au premier plan elle reprend où elle en était, et l'écran « Hors ligne » le dit. Une lecture commencée
  depuis moins de 2 heures continue (`RESUME_AGE`), y compris quand la liste d'adresses est redemandée (après 20 minutes, ou par
  « Synchroniser maintenant ») : ce qu'elle a déjà copié n'est pas relu. Au-delà de 2 heures, une nouvelle lecture commence.
  Une fois la synchronisation complète, « Synchroniser maintenant » relit tout. Une adresse que le serveur n'a pas fournie
  n'est pas redemandée pendant la même lecture, sauf par « Synchroniser maintenant ».
- **Fiche produit pas encore copiée**, ouverte sans réseau : la fiche le dit et propose « Voir la synchronisation ».

**La file d'envoi.** Une seule file sur l'appareil (IndexedDB `courses-hors-ligne`, `assets/lib/offline.js`), un seul
envoi (`assets/lib/courses_sync.js` vers `POST /courses/shop/replay`, puis `POST /courses/offline/receipt` pour chaque
photo), un seul compteur (bandeau, écran « Hors ligne »). Les actions partent seules au retour du réseau, dans
l'ordre, chacune avec l'heure où elle a été faite et un identifiant : reçue deux fois, elle n'est faite qu'une fois
(tables `course_offline_action` et `course_shop_gesture`, oubliées après 30 jours). Une action et son accusé de
réception sont écrits dans la même transaction, un ticket photographié et le sien aussi. Un geste fait en ligne sur la liste (ajout, coche, quantité, unité, article,
retrait), un prix vu en rayon, un réglage de fiche, un article corrigé ou supprimé portent eux aussi leur identifiant : si la
réponse se perd, l'appareil les garde et les renvoie, le serveur les reconnaît et ne les refait pas (`CourseReceivedActions`,
en-tête `X-Maisonnee-Action` ; `ids` pour les gestes de la liste). Premier produit ajouté sans liste en cours : si la réponse se
perd, l'appareil ouvre une liste qui porte l'identifiant de cet ajout (`first`) ; à l'envoi, le serveur reprend la liste qu'il avait
déjà créée, ou en crée une. Session expirée pendant la coupure : l'application reste utilisable,
et tout part après la reconnexion. Une erreur 502, 503 ou 504 du serveur web (application qui redémarre) est traitée
comme une coupure : le geste est gardé. Une requête de fond ou une page demandée d'avance par le navigateur, sans session valable,
reçoit un 401 et ne touche ni au cookie de session, ni au cookie « Se souvenir de moi » (`ExpiredSessionCookieSubscriber`) : elle
ne peut pas défaire une connexion en cours. Elle ne change pas non plus la page où la connexion ramène, celle que vous aviez
demandée (`TargetPathSubscriber`, `SecondStepRequiredHandler`) ; une image ou une pièce jointe non plus (`Sec-Fetch-Dest`).

Une action que le serveur ne peut pas traiter (erreur pendant son enregistrement) est annulée, refusée avec sa raison sur l'écran
« Conflits », et les autres passent. Une base verrouillée ou injoignable n'est pas un refus : l'envoi échoue, et ce qui n'a pas été
fait reste sur l'appareil. Une photo sur laquelle le serveur échoue reste aussi, sans retenir les suivantes.

- **Horloges** : entre deux appareils, le geste le plus récent l'emporte, sauf sur une ligne déjà retirée, qui reste retirée. L'envoi joint l'heure de l'appareil (`now`) ;
  le serveur ajoute l'écart avec la sienne à l'heure de chaque geste. Un téléphone qui retarde ou avance ne fausse pas l'ordre.
  Un geste n'est jamais daté après l'heure du serveur, et dans un envoi, l'ordre reste celui où les gestes ont été faits
  (`CourseDeviceClock`). Un geste fait pendant un envoi est daté de la fin de cet envoi (`assets/lib/exchanges.js`) : décocher
  pendant que la coche voyage encore n'est pas perdu.
  Un retrait n'enlève que la quantité que l'écran montrait (`shown`), en ligne comme sans réseau : ce qu'un autre appareil a
  ajouté demeure, et l'écran le dit en nommant la ligne (`CourseShopListEditor::less()`). Quand il prend toute la ligne, il se
  compare à tous ses changements (quantité, unité, coche, article, ajout du même produit) : fait avant le dernier d'entre
  eux, il est refusé, la ligne reste, et l'écran dit que le retrait n'a pas été appliqué.
  Un changement reçu pour une ligne déjà retirée, même fait après le retrait, n'est pas appliqué, et l'écran le dit en nommant la ligne. En ligne, un geste sur une ligne retirée ailleurs donne le même message.
  Écrivent la même valeur, et se comparent donc entre eux (`CourseShopSync::nature()`) : quantité, « + » et « − », unité et ajout du
  même produit ; article et type ; cocher et décocher. Le tableau ci-dessous dit ce que devient chaque quantité.
- **Gestes sur toute la liste** (`CourseShopWholeList`, ils demandent le réseau) : l'écran joint au geste les lignes qu'il montre
  (`lines`). « Retirer les articles pris » et « Tout décocher » ne touchent que les lignes qu'il montrait prises à l'appui, et
  « Retirer les articles pris » n'en enlève que la quantité affichée ; ce qui a été coché ailleurs reste coché, ce qui a été décoché
  ailleurs reste dans la liste, et un message nomme ces lignes. « Terminer cette liste » (« Courses terminées » en magasin) ne change
  aucune ligne ; le message nomme celles qui restent à prendre sans que l'écran le montre. Les gestes en attente sur l'appareil partent
  d'abord. Sans réponse du serveur, le geste refait sur le même écran garde son identifiant : il n'est appliqué qu'une fois.
- **Geste appliqué autrement que demandé** (ligne partagée en deux, 9 999, quantité la plus basse) : l'écran le dit. Le message est gardé
  30 jours, chiffré, avec l'identifiant du geste (`course_offline_action`) : si la réponse se perd, le geste renvoyé rend le même
  (`CourseShopSync::keepNote()`).
- **« + » et « − » sur une ligne cochée entre-temps**, que l'écran montrait à prendre : ce qui est ajouté va sur une ligne à prendre, un « − »
  est pris d'abord sur cette ligne, et un « + » rend d'abord ce que des « − » avaient pris sur la ligne cochée
  (`CourseShopListEditor::step()`), en un envoi, en plusieurs, ou en ligne sur un écran en retard. Un seul message par ligne et par envoi.
- **Coche** : elle vaut toujours pour la quantité que l'écran montrait (`shown`), en ligne comme sans réseau. La liste en demande
  plus : la ligne garde cette part, cochée, et le reste va sur une ligne à prendre (6 cochés, 3 à prendre) ; l'écran le dit en
  nommant la ligne. La liste en demande moins : la ligne est cochée avec sa quantité, rien ne reste à prendre.
- **Décocher une ligne séparée en deux** : les deux lignes à prendre se réunissent, avec la somme des quantités, si rien ne les
  distingue (type, article, marque, unité) et si la somme ne dépasse pas 9 999. Sont réunies la ligne que l'écran montrait aussi à
  prendre (`with`) et celle du reste de cette coche ; « Tout décocher » réunit de même les lignes de l'écran. Une autre ligne du même produit, que l'écran
  ne montrait pas, reste à part (`CourseShopListEditor::rejoin()`).
- **Ajout fait sans réseau d'un produit déjà sur la liste** : les deux n'ont qu'une ligne. Tant que l'écran ne montre que cet
  ajout, les gestes faits dessus le disent (`own`) et ne touchent que cette part. Une autre unité ou un autre article donne à la part sa
  propre ligne.
- **Article hors catalogue écrit à la main** : le champ se vide dès l'appui, un second appui pendant l'envoi n'ajoute donc rien, et ce qui est
  écrit ensuite reste. Si l'ajout échoue, le texte revient, sauf si un autre est déjà écrit. La recherche et le lecteur de codes-barres
  ajoutent leur propre texte sans toucher au champ (`addFree()`, `assets/alpine/shop/gestures.js`).
- **Quantité d'une ligne** : 9 999 au plus, saisie ou obtenue par des ajouts. Un « − » ne descend pas sous le pas du bouton (1 pièce,
  0,25 kg ou litre, 50 g ou ml), même quand deux appareils baissent la même ligne ; l'écran dit l'un et l'autre. Retirer la part d'un
  ajout fait sans réseau laisse exactement le reste, même plus petit que ce pas.

- **Deux gestes reçus au même instant** : chaque geste en ligne sur une liste (`CourseListWrite`), chaque envoi de la file, « Archiver »
  et la réunion de deux lignes lisent et écrivent dans une seule transaction, qui prend la place d'écriture de la base avant
  de lire quoi que ce soit (`WriteTransaction`). La seconde requête attend, puis part de ce que la première a laissé : aucun geste
  n'est perdu, et deux premiers ajouts simultanés ne créent qu'une liste. La base reste prise plus de 15 secondes : rien n'est écrit, et le
  serveur répond 503 sans message d'erreur. L'appareil traite cette réponse comme une absence de réseau : le geste va dans sa file sous le même
  identifiant, puis repart. « Archiver » et le choix d'un conflit reviennent à leur page avec un message.
- **Écran en retard** : un retrait qui enlèverait une ligne cochée ou décochée ailleurs entre-temps, un changement d'unité quand la quantité ou
  l'unité n'est plus celle de l'écran (`shown`), et une coche quand l'unité est devenue d'une autre sorte sont refusés, en ligne comme sans
  réseau. La ligne reste telle qu'elle est et l'écran la nomme (`CourseShopSync::staleRemoval()`, `staleUnit()`, `staleTick()`).
- **Résultat déjà là** : le même choix fait plus tard ailleurs (cocher, décocher, même unité, même quantité exacte, même article, même
  type) n'est ni refusé ni signalé (`CourseShopSync::alreadyThere()`). Exception : l'écran a coché plus que la ligne cochée et le reste est
  encore à prendre ; la coche est alors refusée et dite.

**Quantités : qui l'emporte.** Deux appareils, A et B, sur une ligne de 3 pièces. Un geste envoyé deux fois ne compte qu'une fois : son
identifiant décide. Chaque ligne du tableau est vérifiée par `tests/Functional/CourseListQuantityRulesTest.php`.

| Geste de A, sans réseau | Pendant ce temps, B | Résultat après l'envoi de A |
|---|---|---|
| « + » (la différence, +1) | « + » | 5, dans tous les ordres d'arrivée |
| « + » | quantité exacte 9, choisie après le « + » de A | 9 ; si le « + » arrive ensuite, il est refusé et dit |
| « + » | quantité exacte 9, choisie avant le « + » de A | 10 si le 9 arrive d'abord ; si le « + » arrive d'abord, le 9 est refusé et dit (4) |
| « + » | l'unité change (en kg) | refusé et dit : une pièce ne se compte pas en kilos ; de g à kg, la différence est convertie |
| « + » | coche la ligne (3 affichés) | 3 cochés, 1 à prendre, dans les deux ordres |
| « + » puis « − », ou « − » puis « + » | coche la ligne (3 affichés) | 3 cochés, rien à prendre : les deux se compensent |
| « + », « + », « − » | coche la ligne (3 affichés) | 3 cochés, 1 à prendre |
| « − » | coche la ligne (3 affichés) alors que la liste demande 5 | 3 cochés, 1 à prendre : le « − » est pris d'abord sur la ligne du reste |
| « − » sur une ligne de 2 | « − » aussi | 1, et l'écran dit que le bouton ne descend pas plus bas |
| « − » sur une ligne de 1 | la porte à 5, avant ou après | 4 : seule la quantité affichée est retirée, et l'écran le dit si la ligne demandait déjà plus à l'arrivée du geste |
| « Retirer » (3 affichés) | porte la ligne à 5, avant ou après | 2, de même |
| « Retirer », ou « − » sur une ligne de 1 | la coche (1 affiché) alors que la liste demande 5 | 1 coché, 3 à prendre : la quantité affichée est prise sur la ligne du reste |
| « Retirer » (3 affichés) | quantité exacte 9, choisie après le geste de A | 9 ; le retrait est refusé et dit |
| « Retirer » (3 affichés) | l'unité change (en kg) | refusé et dit ; de g à kg, la quantité affichée est convertie |
| « Retirer » (3 affichés) | change l'article, ou coche les 3, après le geste de A | la ligne reste ; le retrait est refusé et dit |
| « Retirer les articles pris », au retour du réseau (3 affichés, à prendre) | coche les 3, avant ou après | 3 cochés, et l'écran nomme la ligne |
| « Retirer les articles pris », au retour du réseau (3 affichés, pris) | porte la ligne à 5, toujours cochée | 2 cochés, et l'écran le dit |
| « Retirer les articles pris », au retour du réseau (3 affichés, pris) | décoche la ligne | 3 à prendre, et l'écran nomme la ligne |
| « Tout décocher », au retour du réseau (3 affichés, à prendre) | coche les 3, avant ou après | 3 cochés, et l'écran nomme la ligne |
| « Terminer cette liste », au retour du réseau (ligne absente de l'écran) | ajoute les 3 | liste terminée, 3 à prendre, et l'écran nomme la ligne |
| « Archiver » dans « Listes de courses » (page affichée avant le changement) | ajoute, retire ou change une ligne | liste non archivée ; la page le dit et nomme les ajouts |
| « + » sur une ligne de 9 999 | rien | 9 999, et l'écran le dit |
| quantité exacte 4 | ajout du même produit ou « + », plus tard | le geste de A est refusé et dit ; la quantité de B reste |
| coche (3 affichés) | quantité portée à 5, avant ou après | 3 cochés, 2 à prendre |
| coche (3 affichés) | quantité baissée à 1 | 1 coché, rien à prendre |
| coche puis décoche | quantité portée à 5 | 5 à prendre, sur une seule ligne |
| coche (3 affichés) | coche aussi (3 affichés), avant ou après | 3 cochés ; aucun message, aucun conflit |
| décoche | décoche aussi, avant ou après | 3 à prendre ; aucun message, aucun conflit |
| unité changée (1 kg) | la même unité et la même quantité (1 kg), avant ou après | 1 kg ; aucun message, aucun conflit |
| quantité exacte 4 | la même quantité exacte 4, avant ou après | 4 ; aucun message, aucun conflit |
| « Retirer » (3 affichés, à prendre), ou « − » sur une ligne de 1 | la coche avant le geste de A, sans que l'écran de A le montre | la ligne reste, cochée ; l'écran la nomme |
| « Retirer » (3 affichés, cochés) | décoche la ligne avant le geste de A | 3 à prendre ; l'écran nomme la ligne |
| change l'unité (3 pièces affichées, 1 kg choisi) | « + » (4 pièces), avant ou après | 4 pièces ; le changement d'unité est refusé et dit |
| change l'unité (3 pièces affichées, 1 kg choisi) | la même unité, une autre quantité (2 kg) | 2 kg ; refusé et dit |
| coche (3 pièces affichées) | l'unité change (1 kg), avant ou après | 1 kg à prendre ; la coche est refusée et dite ; de g à kg, la quantité affichée est convertie |
| coche une ligne de 5 (5 affichés) | en coche 3 (3 affichés), après le geste de A | 3 cochés, 2 à prendre ; la coche de A est refusée et dite |
| ajoute 1 du même produit | rien | 4 |
| ajoute 1, puis retire son ajout | rien, ou un autre ajout | il reste ce que B demande (3, plus l'ajout de B) |
| ajoute 1, puis le met à 2 | rien | 5 |
| ajoute 1, le coche, puis le décoche | rien, ou coche les 3 autres | rien n'est coché par A : 4 à prendre, ou 3 cochés et 1 à prendre |
| ajoute 1, puis retire son ajout | quantité exacte 6, choisie ensuite en voyant l'ajout | 6 ; le retrait est refusé et dit |
| ajoute 1, puis retire son ajout | coche la ligne sans voir l'ajout (3 affichés) | 3 cochés ; la part retirée est celle qui restait à prendre |

- **Liste archivée ou créée ailleurs** : « Mes courses » et le catalogue le voient à la relecture (retour au premier plan, retour
  du réseau, geste refusé), sans recharger la page (`GET /courses/shop/current`).
- **Envoi qui échoue** : retenté toutes les 15 secondes, et dit une fois par série d'échecs. Chaque demande de l'envoi a un délai au bout
  duquel elle est abandonnée (jeton 15 secondes, actions 30 secondes, photo 2 minutes) : une demande sans réponse ne bloque pas la file.
- **Prix en rayon ou étiquette d'un article, ou d'un magasin, réuni à un autre depuis** (`CourseMergedArticle`) : le prix va à celui qui
  est gardé, au bout de la suite des réunions, avec le contenu et le nombre d'unités de l'article où il a été noté s'ils diffèrent (mêmes règles que
  les achats). « Conflits » le dit en le nommant. Le même jour, il ne remplace qu'un prix du même contenu. Au bout de la suite, un
  article ou un magasin archivé ou supprimé : refusé, avec cette raison.
- **Type ou article réuni à un autre depuis** : la ligne va à celui qui l'a repris (`CourseTypeSuccession::current()` et
  `heir()`). Type réparti entre plusieurs : la ligne propose le choix. Article ou type choisi qui n'est plus proposé : la ligne ne change pas, et l'écran le dit. Article disparu au moment d'un ajout : le type est ajouté sans lui, et l'écran le dit à la place du message de réussite.
- **Relecture tardive** : la liste relue en arrière-plan n'est prise que si son compteur (`version`) n'est pas plus ancien que
  celui de l'écran ; une copie gardée sur l'appareil, que si elle est plus récente. Une réponse lente ne défait donc pas un geste
  ni les prix du jour acceptés entre-temps.
- **Arrondi des montants estimés** (total d'une ligne, d'un magasin, d'un parcours, feuille imprimée) : au centime, un
  demi-centime compte pour un centime entier (0,665 € donne 0,67 €), sur le serveur (`CourseUnits::cents()`) comme sur l'appareil
  (`cents()`, `assets/alpine/shop/plan.js`). Les deux calculs sont comparés aux mêmes 22 050 cas
  (`tests/Fixtures/estimate_cents.json`). Les montants lus sur un ticket ne sont jamais recalculés ainsi.
- **Archiver une liste** joint la liste telle qu'elle était affichée : si le serveur a la même, ce n'est pas un conflit,
  même quand la réponse à un envoi précédent s'est perdue. « Archiver » de la page « Listes de courses » suit la même règle
  (`CourseListAsShown`) : une liste changée depuis l'affichage de la page n'est pas archivée, et le message nomme ce qui y a été ajouté.
- **Offre qui finit ou qui commence** : la liste et le relevé de prix gardés portent aussi les prix d'après la fin de chaque
  offre comptée, et ceux du premier jour de chaque offre déjà saisie qui commence plus tard (`later`, `CourseOfferEnds`),
  pour chaque produit seulement les jours où ses prix changent. Sans réseau, l'appareil les compte dès ce jour-là, comme le serveur.
- **Plusieurs offres valables le même jour** pour le même article dans le même magasin : toutes restent enregistrées, la
  moins chère est le prix utilisé (`CoursePriceBook::latest()`, au kilo, au litre ou à l'unité quand le contenu est connu,
  sinon au prix affiché ; « Bonnes affaires » fait de même sur l'appareil). Quand elle finit, la suivante prend le relais.
  Une offre identique à une autre (article, magasin, prix avec son unité et son contenu, dates et note) n'est pas ajoutée
  une seconde fois, et l'écran le dit (`CourseOfferRepository::identity()`, règle unique). Le contenu se compare converti
  (500 g et 0,5 kg), et une offre sans contenu a celui de l'article ; une autre note fait une seconde offre.

**« Conflits »** (menu de Courses, avec un compteur ; `/courses/conflicts`). La fusion se fait réglage par réglage :
ce que personne d'autre n'a touché passe seul. Le même réglage changé des deux côtés, une suppression de ce qui a
été modifié entre-temps (ou l'inverse), un prix en rayon plus ancien qu'un autre noté depuis le même jour, des gestes
sur une liste qui n'existe plus ou qui est archivée, un geste de la liste refusé, une saisie refusée : rien n'est écrasé ni perdu en silence, l'écran montre les deux
valeurs avec leurs dates et laisse choisir. « Rétablir » un article supprimé et lui appliquer la modification se
font ensemble, ou pas du tout. Une famille changée sans réseau est enregistrée ; si la Banque a gardé la répartition d'une opération
(modifiée dans la Banque, vérifiée, ou refusée), l'écran porte « Action enregistrée » et dit ce qui n'a pas suivi, jusqu'à « J'ai compris ».

Un geste refusé sur une liste nomme toujours sa ligne, à l'écran comme dans « Conflits », et compte dans le compteur : un conflit par
message, donc un seul pour tous les gestes d'une liste archivée ou disparue, qui les nomme (20 noms au plus). Seule exception : retirer
une ligne déjà retirée est dit à l'écran sans entrer dans « Conflits », la liste étant telle que demandé.

**Ce que l'appareil calcule sans réseau.** Le prix d'une ligne, les parcours, « Prix à vérifier » et « Aussi sur la liste dans une autre
unité » suivent les lignes affichées, avec les mêmes règles que le serveur. Pour deux magasins d'une même enseigne, le prix retenu dépend
de l'unité de la ligne : la liste et le relevé gardés portent aussi le prix des autres sortes d'unité, quand c'en est un autre
(`byUnit`, `CourseShoppingListOptimizer::pricesOf()`).

**Ce que l'appareil garde, et quand il le perd.** Pages, listes, actions en attente et photos sont gardées en
clair. Tout est retiré à la déconnexion, y compris la recherche gardée par les autres onglets ouverts, à la suppression
du compte, et quand un autre compte se connecte sur le même appareil. Ce que l'appareil est seul à avoir (actions, photos de
ticket et d'étiquette, y compris celles que le serveur a refusées) est compté et annoncé avant une déconnexion ou une suppression
du compte. À la suppression du compte, rien n'est effacé tant que le serveur ne l'a pas confirmée : mot de passe refusé, session
expirée ou serveur muet, l'appareil garde tout. Quand un autre compte se connecte, l'effacement a déjà eu lieu : un message dit ce
qui a été effacé (des nombres, sans contenu), et revient jusqu'à « J'ai compris » (`noteLost()`, `assets/lib/account.js`).
Le dernier magasin d'un prix vu en rayon et la liste ouverte partent aussi (`forgetChoices()`, `assets/lib/device.js`). Restent les réglages
d'affichage de l'appareil (thème, écran allumé, blocs, catalogue par type ou par article, aides et installation masquées, menu
replié), le numéro du dernier compte et la date de la dernière déconnexion.
« Vider cet appareil » garde les actions, les photos et les refus pas encore lus. Chaque action et chaque photo porte le compte
qui l'a gardée : l'envoi attend la fin du vidage, et le serveur refuse le lot entier (409) s'il contient l'action d'un
autre compte. Les pages gardées portent aussi leur compte (en-tête `X-Maisonnee-Compte`) : entre l'envoi du
formulaire de connexion et la première page rendue pour le compte connecté, aucune copie n'est servie, et jamais
celle d'un autre compte. Les images de ticket ne sont jamais gardées en copie.

**Onglet resté ouvert pendant une déconnexion.** Il ne garde plus rien sur l'appareil et le dit. Quand le même compte se
reconnecte, il reprend de lui-même, sans être rechargé : une saisie en cours n'est pas perdue.

**Retour sur « Mes courses ».** La liste est relue quand la page revient au premier plan ou par « Précédent », au plus une fois
toutes les quinze secondes ; un retour plus rapproché attend la fin de ce délai.

**Synchronisation coupée.** Une demande perdue alors que le serveur répond aux pages arrête la synchronisation ; elle reprend 30 secondes
plus tard, là où elle en était. Sans réseau, elle reprend à son retour.

**Place manquante.** La synchronisation s'arrête en le disant sur l'écran « Hors ligne », garde ce qui l'était déjà, et n'est pas
retentée avant 30 minutes, sauf par « Synchroniser maintenant ». Une action ou une photo qui ne tient plus sur l'appareil est refusée
avec cette raison.

**« Précédent » après une déconnexion.** Aucune page privée ne revient, dans aucun espace :

- la réponse à la déconnexion, à la suppression du compte et à chaque connexion demande au navigateur de vider son propre cache,
  pages et photos (`Clear-Site-Data: "cache"`, `security.yaml` et `BrowserCacheSubscriber`). Il faut HTTPS, ou l'adresse
  127.0.0.1 ;
- une page retrouvée par « Précédent » est toujours redemandée au serveur par le service worker, jamais prise dans le cache du
  navigateur (`display` dans `public/sw.js`). Après une déconnexion, il ne garde plus aucune réponse jusqu'à la connexion suivante ;
- sans service worker, ou pour une page restée dans la mémoire du navigateur, un script du haut de page la masque et la redemande
  (`_pwa_head.html.twig`).

Session expirée sans déconnexion : « Précédent » mène à la connexion, puis à la page demandée. Une page encore dans la mémoire du
navigateur s'affiche avec le bandeau « Votre session a expiré ». Sans réseau, les pages gardées s'ouvrent toujours, jusqu'à la
déconnexion ou à la connexion d'un autre compte. Un navigateur qui ignore `Clear-Site-Data` peut conserver sur son disque les photos
d'articles et les logos (30 jours) : aucune page ne les montre, et leur adresse n'est pas devinable.

**Synchronisation application fermée.** Sur un téléphone où l'application est installée (Chrome sur Android, Periodic
Background Sync), les pages gardées sont relues même application fermée, au plus toutes les 12 heures environ, au
moment que choisit le téléphone. Conséquence sur la session : à chaque passage, le cookie « Se souvenir de moi » déjà
présent et encore valable repart pour 7 jours (`PeriodicSyncRememberSubscriber`). Un tel téléphone reste donc
connecté jusqu'à la déconnexion, un changement de mot de passe, ou l'activation ou le retrait de la seconde étape.
Rien n'est accordé de plus : sans la case « Se souvenir de moi », ou sans le code de la seconde étape, pas de cookie ;
les pages qui exigent le mot de passe l'exigent toujours.

**Limites.** Non vérifié sur un vrai téléphone ni application installée. Une photo que le serveur refuse (trop
lourde, illisible) reste sur l'appareil, signalée sur l'écran « Hors ligne », jusqu'à ce qu'elle soit retirée. Un geste
refusé sur une liste qui n'est pas à l'écran est dans « Conflits », et redit à la prochaine ouverture de cette liste. Après un mot de passe
envoyé, si le serveur ne répond plus, les pages gardées ne s'ouvrent pas tant qu'il n'a pas répondu (« Connexion en
cours »). Tests : `tests/Functional/CourseOfflineReplayTest.php`, `CourseOfflineReviewTest.php`, `CourseLostAnswerTest.php`,
`CourseMergedWhileOfflineTest.php`, `CourseListQuantityRulesTest.php`, `tests/e2e/shop-device-lines.spec.js`, `tests/e2e/shop-free-entry.spec.js`, `tests/e2e/shop-other-screen.spec.js`, `CourseShopListPricesTest.php`, `PeriodicSyncSessionTest.php`, `tests/e2e/shop-lost-answers.spec.js`,
`tests/e2e/courses-offline.spec.js`, `courses-offline-review.spec.js`, `courses-device-losses.spec.js`, `offline.spec.js`, `offline-sync-tracking.spec.js`,
`periodic-sync.spec.js`, `tests/Functional/OfflineShellTest.php`.

---

## 3 quater. Mise en ligne : comptes, connexion, en-têtes

Tout fonctionne en HTTP sur le poste (`http://127.0.0.1`). Le HTTPS est posé devant l'application (par l'hébergeur,
ou par nginx sur le Raspberry Pi : `docs/installation-raspberry-pi.md`) ; rien n'est à changer dans l'application,
sauf `TRUSTED_PROXIES` derrière un proxy (voir plus bas).

### Comptes

| Sujet | Fonctionnement |
|---|---|
| Inscription par l'écran | **Fermée par défaut.** `/register` renvoie à la connexion et les liens « Créer un compte » ne s'affichent pas. `REGISTRATION_OPEN=1` la rouvre |
| Créer un compte | `php bin/console app:user:create <login>` : le mot de passe est demandé deux fois, sans être affiché (8 caractères au moins). `--email=...` est facultatif. `--password=...` existe pour les scripts, mais laisse le mot de passe dans l'historique des commandes |
| Administrateur | Le login figure dans `ADMIN_ACCOUNT` (section 3 ter) ; le statut est pris à la connexion suivante |

### Connexion

- **Essais de mot de passe** : 5 échecs par identifiant et par adresse en 15 minutes (25 par adresse, tous
  identifiants confondus). Au-delà, la connexion est refusée jusqu'à la fin du délai, même avec le bon mot de
  passe. Une connexion réussie remet le compteur à zéro. Réglage : `login_throttling` dans
  `config/packages/security.yaml`. Débloquer tout de suite : `php bin/console cache:pool:clear cache.rate_limiter`.
- **Déconnexion** : le lien porte un jeton ; un lien posé sur un autre site ne peut pas déconnecter quelqu'un.
  Dans un gabarit, écrire `logout_path('main')`, jamais `path('app_logout')`.
- **Cookies** : celui de la session et celui de « Se souvenir de moi » sont illisibles par le JavaScript, ne partent
  pas depuis un autre site (`SameSite=Lax`) et sont réservés au HTTPS : toujours en production, et hors production
  dès que le site est servi en HTTPS.

### Seconde étape de connexion

Facultative : chacun l'active dans *Compte et sécurité* avec une application d'authentification (QR code ou clé à
recopier), puis reçoit dix codes de secours à usage unique, montrés une seule fois.

- Le code est demandé à chaque connexion par mot de passe, pas au retour par « Se souvenir de moi ».
- Activer, retirer ou remettre à zéro la seconde étape (comme changer le mot de passe) annule les cookies
  « Se souvenir de moi » de ce compte : chaque appareil devra se reconnecter une fois.
- **Essais** : 5 codes faux en 15 minutes bloquent les codes du compte jusqu'à la fin du délai (réglage
  `rate_limiter: second_step` dans `config/packages/framework.yaml`). Se reconnecter
  par mot de passe ne remet pas ce compte à zéro et ne rouvre pas les codes. Un code déjà utilisé est refusé.
- **Délai** : cinq minutes au plus entre le mot de passe et le code ; ensuite, le mot de passe est redemandé.
- **Horloge** : le serveur et le téléphone doivent être à l'heure ; 15 secondes d'écart sont tolérées.
- **Téléphone perdu** : un code de secours ; sinon un administrateur retire la seconde étape du compte, dans le
  panneau (`/admin`) ou par `php bin/console app:user:2fa-reset <login>`. Le compte se reconnecte alors avec son
  seul mot de passe et peut la réactiver.
- Le secret est chiffré en base avec `BANK_ENCRYPTION_KEY` ; les codes de secours sont gardés sous forme
  d'empreintes liées à `APP_SECRET`. **Changer l'une de ces deux valeurs** rend la seconde étape (ou les codes de
  secours) inutilisable pour les comptes qui l'avaient activée : la retirer par la commande, puis la réactiver.
- Le nom affiché dans l'application d'authentification est « Maisonnée » (`issuer` dans
  `config/packages/scheb_2fa.yaml`).

### Derrière le proxy de l'hébergeur

Quand un proxy pose le HTTPS devant l'application, celle-ci ne voit que l'adresse du proxy. Donner cette adresse
dans `.env.local` :

```
TRUSTED_PROXIES=127.0.0.1
```

(plusieurs adresses séparées par des virgules, une plage comme `10.0.0.0/8`, ou `private_ranges`). Sans cette
ligne, aucun proxy n'est cru : tous les visiteurs auraient la même adresse pour la limite d'essais, et les
cookies ne seraient pas réservés au HTTPS.

### En-têtes de sécurité

Posés sur chaque page par `config/packages/nelmio_security.yaml` : interdiction d'afficher le site dans un cadre,
`X-Content-Type-Options: nosniff`, politique de `Referer`, et une politique de contenu (`Content-Security-Policy`) :
la page ne charge que les fichiers de l'application, plus les photos d'articles en HTTPS. Une ressource venue
d'un autre site (police, script, carte) serait bloquée : l'ajouter à cette politique si un jour il en faut une.

Deux permissions restent ouvertes pour les scripts, `unsafe-inline` et `unsafe-eval` : Alpine.js évalue les
expressions écrites dans les gabarits, et quelques listes déroulantes des écrans Banque, Nounou et
Courses portent un `onchange` en ligne.

---

## 4. Dépannage — messages d'erreur du module et leur cause

Ces messages sont ceux renvoyés par l'application elle-même (`App\Service\Course\ImageTextExtractor`,
`App\Service\Course\PdfTextExtractor` et `App\Service\Course\CourseReceiptLocalReader`) lorsqu'une dépendance externe manque ou est mal configurée :

| Message affiché | Cause probable | Solution |
|---|---|---|
| "Le serveur n'a pas réussi à lire cette image (programme Tesseract)." | Tesseract n'est pas installé, ou `TESSERACT_BINARY_PATH` pointe vers un chemin invalide. L'erreur du programme est dans le journal du serveur (`var/log/`, « Ticket non lu. »), jamais à l'écran | Reprendre §1.1 (Windows) ou §2.1 (Debian) ; vérifier `tesseract --version` en ligne de commande avec le même utilisateur que le serveur web (`www-data` en prod) |
| "Ce PDF ne contient pas de texte lisible directement (...) et Ghostscript n'est pas installé sur ce serveur pour le convertir en image. (...)" | `GHOSTSCRIPT_BINARY_PATH` est vide | Renseigner `GHOSTSCRIPT_BINARY_PATH` dans `.env.local` (§1.3 Windows / §2.3 Debian) |
| "Ce PDF ne contient pas de texte lisible directement (...) et sa conversion en image par Ghostscript a échoué. (...)" | `GHOSTSCRIPT_BINARY_PATH` pointe vers un binaire absent ou invalide, ou Ghostscript a échoué sur ce PDF précis (fichier corrompu, PDF protégé par mot de passe...) | Lire l'erreur de Ghostscript dans le journal du serveur (`var/log/`, « Ticket non lu. ») et vérifier le binaire en ligne de commande ; en attendant, réexporter le ticket en photo (JPEG/PNG), qui se lit sans Ghostscript |
| "La lecture de ce fichier s'est arrêtée sur une erreur inattendue du serveur." | Fichier abîmé (classeur Excel, par exemple) ou panne du serveur | Lire l'erreur dans le journal du serveur (« Ticket non lu. ») ; saisir les lignes à la main ou renvoyer le fichier |
| "La conversion Ghostscript n'a produit aucune page image pour ce PDF." | Ghostscript s'est exécuté sans erreur mais n'a produit aucune page (PDF vide ou format non pris en charge) | Vérifier le PDF à la main (l'ouvrir, vérifier qu'il contient au moins une page) ; réexporter le ticket en photo si le problème persiste |
| "Aucun texte n'a pu être extrait de ce fichier. Vérifiez la qualité de la photo ou du scan, ou complétez le ticket à la main." | OCR exécuté mais photo illisible (floue, mal cadrée, trop sombre) | Réessayer avec une photo plus nette ; ce n'est pas un problème d'installation |

Dans tous les cas, un fichier dont l'analyse automatique échoue reste visible dans *Courses → Tickets →
À relire*, avec le badge « Échec de l'analyse » : l'utilisateur peut alors compléter le ticket à la main depuis
l'écran de relecture. L'échec de l'OCR n'empêche jamais de saisir le ticket à la main.

---

## 5. Pourquoi pas Imagick ?

La conversion PDF → image n'utilise pas l'extension PHP Imagick (son coder PDF s'appuie lui-même sur Ghostscript
en interne), pour les raisons suivantes :

- Le build `php_imagick` distribué pour Windows (zip PECL) ne fonctionne pas tel quel : il lui manque les
  DLL de "coders" par format, nécessitant une manipulation manuelle supplémentaire (récupérer une
  distribution ImageMagick complète et fusionner son dossier `modules\`, plus déclarer trois variables
  d'environnement `MAGICK_CODER_MODULE_PATH`/`MAGICK_CODER_FILTER_PATH`/`MAGICK_CONFIGURE_PATH`).
- Même une fois cette configuration correctement faite, le coder PDF de ce build est bogué en
  pratique : la conversion échoue systématiquement avec une erreur interne de gestion de chemin temporaire
  ("unable to create temporary file"), un défaut du binaire lui-même et non de la configuration.

`App\Service\Course\PdfTextExtractor` appelle donc directement le binaire Ghostscript en ligne de commande
(via `Symfony\Component\Process\Process`, voir `GHOSTSCRIPT_BINARY_PATH`), ce qui est fiable sur
Windows comme sous Debian et évite entièrement la dépendance à Imagick pour ce module. L'extension `ext-imagick`
n'est donc pas nécessaire au module Courses.
