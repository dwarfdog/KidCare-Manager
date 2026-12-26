# Maisonnée

<div align="center">
  <img src="https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white" alt="PHP Version">
  <img src="https://img.shields.io/badge/Symfony-6.4%20LTS-000000?logo=symfony&logoColor=white" alt="Symfony Version">
  <img src="https://img.shields.io/badge/Doctrine%20ORM-3.3%2B-FF5733?logo=doctrine&logoColor=white" alt="Doctrine ORM">
  <img src="https://img.shields.io/badge/License-MIT-green.svg" alt="License">
</div>

<div align="center">
  <img src="https://img.shields.io/badge/Webpack-5%2B-8DD6F9?logo=webpack&logoColor=black" alt="Webpack">
  <img src="https://img.shields.io/badge/TailwindCSS-3.4%2B-06B6D4?logo=tailwindcss&logoColor=white" alt="TailwindCSS">
  <img src="https://img.shields.io/badge/Alpine.js-3.14%2B-8BC0D0?logo=alpine.js&logoColor=white" alt="Alpine.js">
  <img src="https://img.shields.io/badge/Stimulus-3%2B-DD1100?logo=stimulus&logoColor=white" alt="Stimulus">
  <img src="https://img.shields.io/badge/FullCalendar-6.1%2B-0078D7?logo=google-calendar&logoColor=white" alt="FullCalendar">
  <img src="https://img.shields.io/badge/Chart.js-4.5%2B-FF6384?logo=chartdotjs&logoColor=white" alt="Chart.js">
</div>

---

## À propos du projet

**Maisonnée** est une application web tout-en-un conçue pour simplifier la gestion du quotidien
familial autour de trois espaces : la garde d'enfants (Nounou), les finances personnelles (Banque) et le suivi
des courses (Courses), réunis par l'espace Accueil. Plutôt que de jongler entre plusieurs outils déconnectés,
l'application centralise planning des nounous, comptabilité personnelle et dépenses alimentaires dans une seule
interface cohérente, où les modules s'alimentent entre eux (un versement à la nounou se reporte en opération
de la Banque, un ticket de caisse confirmé se répartit dans les bons budgets, etc.).

Le projet met un point d'honneur à la **confidentialité des données** : les informations sensibles (IBAN,
libellés de transactions, documents administratifs, texte brut des tickets de caisse) sont chiffrées en
base (AES-256-GCM).

La lecture des tickets de caisse commence **toujours en local** (OCR Tesseract, extraction du texte des PDF,
lecteurs par enseigne). Le service d'IA de Claude (API d'Anthropic) n'est appelé que si la variable
`CLAUDE_API_KEY` est renseignée dans `.env.local` : sans elle, rien ne part chez Anthropic. Avec la clé, un
ticket est envoyé à Claude dans deux cas : à la demande, depuis l'écran de relecture d'un ticket non confirmé, ou
automatiquement quand le réglage de lecture automatique est actif (Courses > Réglages > Réglages) et que la lecture
locale ne tombe pas juste avec le total du ticket. Chaque appel consomme le budget Claude du compte (paliers de
5, 10 ou 15 $ par mois à activer par un administrateur ; garde-fou mensuel pour un administrateur) : sans budget
ouvert, rien n'est envoyé.

Ce qui part pour la lecture d'un ticket : l'image du ticket (découpée en bandes) dont les lignes personnelles
repérées sont recouvertes d'un bandeau blanc, et le texte lu localement sans ces lignes. Sont retirées avant
l'envoi : le nom et l'adresse du client, le bloc du paiement par carte (fin du numéro, terminal, autorisation),
le prénom ou numéro du caissier, le numéro de carte ou de compte de fidélité, toute ligne portant un IBAN, « Merci » suivi d'un prénom et d'un nom,
les adresses e-mail et les numéros de téléphone (celui du magasin compris).
Le repérage se fait sur des mots et des formes connus : une ligne personnelle d'une forme inconnue, ou que
l'OCR a mal lue, peut partir. Une partie de l'image que l'OCR n'a pas lue (un second ticket sur la même photo, un
en-tête flou) part telle quelle : il faut photographier un seul ticket à la fois. Une image que l'OCR ne lit pas assez bien, dans aucun sens, n'est pas envoyée : seul
le texte lu part, et le ticket l'indique. Une image bien lue mais sans mots de ticket ne laisse rien partir, ni image ni texte ; une partie de photo ou une page écartée non plus. Ni le nom de l'utilisateur, ni ses comptes, ni ses autres tickets ne sont
envoyés. Les autres fonctions qui utilisent Claude (recherche des produits, rangement du catalogue, prix du jour)
envoient des informations de catalogue : nom de l'article, libellés de ticket avec enseigne et pays, type de produit et
son unité de comparaison, précision, marque, contenu et nombre d'unités, vente à la pièce, au poids ou au volume,
code-barres et fiche Open Food Facts de ce code, dernier prix, familles, sous-catégories et types de produit du
catalogue ; pour les prix du jour, aussi l'article choisi ou la marque voulue, la commune du magasin, la date du jour et si un prix y est déjà connu. Courses > Réglages > Réglages active la recherche
automatique des produits (un produit nommé est rangé dans la foulée) et affiche le bouton « Prix du jour » de la
liste de courses (la recherche part à la demande).
D'autres services ouverts (Open Food Facts, Open Prices, OpenStreetMap, Wikimedia) sont interrogés à la demande
pour les fiches produits, les prix publics, les magasins et les logos. Détails : [`docs/courses-module-setup.md`](docs/courses-module-setup.md).

### Les trois modules

| Module | Rôle |
|---|---|
| **Nounou** | Planning des nounous, heures de garde, absences, paiements et documents administratifs |
| **Banque** | Comptes, transactions, budgets, catégories, prêts, objectifs d'épargne et analyses financières |
| **Courses** | Import et analyse automatique de tickets de caisse, suivi des prix, listes de courses optimisées |

Un **tableau de bord unifié**, personnalisable par l'utilisateur, réunit en un coup d'œil les informations
essentielles des trois modules.

---

## Sommaire

- [Fonctionnalités](#fonctionnalités)
  - [Nounou — Gestion de la garde d'enfants](#nounou--gestion-de-la-garde-denfants)
  - [Banque — Gestion financière personnelle](#banque--gestion-financière-personnelle)
  - [Courses — Suivi des courses et tickets de caisse](#courses--suivi-des-courses-et-tickets-de-caisse)
  - [Fonctionnalités transverses](#fonctionnalités-transverses)
- [Stack technique](#stack-technique)
- [Prérequis](#prérequis)
- [Installation](#installation)
- [Validation locale](#validation-locale)
- [Documentation complémentaire](#documentation-complémentaire)
- [Licence](#licence)
- [Disclaimer et contribution](#disclaimer-et-contribution)

---

## Fonctionnalités

### Nounou — Gestion de la garde d'enfants

**Nounous et tarifs**
- Une fiche par nounou : tarifs, réglages (enfant gardé par défaut, compte et jour du paiement, organisation
  des semaines) et totaux par année. Une nounou détachée peut être rattachée à nouveau avec son historique.
- Fiches partageables entre plusieurs foyers (co-parents, garde partagée) via un code de partage unique,
  avec protection contre les doublons et transfert automatique de propriété en cas d'inactivité.
- Grille de taux horaires/repas historisée par nounou, avec date d'effet : un tarif s'applique à partir de sa
  date d'effet ; ajouter, modifier ou supprimer un tarif recalcule les mois non payés concernés, et c'est refusé
  dès qu'un mois déjà payé est touché.

**Planning interactif**
- Calendrier (FullCalendar) en vues jour, semaine, mois et liste du mois ; le planning s'ouvre sur la
  dernière nounou consultée, un sélecteur permet d'en changer. Seule la période affichée est chargée.
- Espace « Nounou » : Planning, Paiements, Nounous, Modèles, et un groupe Outils (Indisponibilités, Documents,
  Calendrier à partager, Rapports et exports).
- Bandeau du mois : gardes réalisées, encore prévues, montant attendu, état du paiement.
- Vignettes d'horaires prêtes à l'emploi à glisser sur un jour (gérées dans la rubrique Modèles, rangées par
  heure), saisie rapide avec répétition sur plusieurs jours, duplication d'une garde.
- Champ d'heure rapide : saisie libre (« 645 », « 6h45 »), raccourcis des horaires fréquents, ±5 minutes, grille.
- Séances de garde avec créneaux, nombre de repas, enfant gardé, statut (Prévue, puis Réalisée
  automatiquement, ou Annulée) et motif d'annulation (absence, congé payé/non payé, maladie, fermeture...).
- Accord demandé avant d'enregistrer une garde qui en chevauche une autre ou qui touche un mois soldé.
- Séances de garde à cheval sur minuit automatiquement scindées jour par jour pour un calcul d'heures exact.
- Modèles de semaine réutilisables, composés dans une grille de sept jours où l'on pose ses vignettes, avec
  heures et coût estimés, prévisualisation, application sur plusieurs semaines d'un coup ; un créneau déjà
  occupé n'est jamais recréé.
- Semaines flexibles ou semaines fixes par nounou : en semaines fixes, un cycle de semaines types prépare les
  gardes à l'avance, en laissant de côté les créneaux qui chevauchent une garde existante ou une indisponibilité
  et, si l'option est cochée, les jours fériés et les vacances scolaires.
- Jours fériés (dont ceux d'Alsace-Moselle) et vacances scolaires de la zone choisie affichés dans le planning.

**Absences et documents**
- Suivi des congés et absences par type (enfant/nounou malade, congé payé/non payé, fermeture...) ; une
  indisponibilité propose d'annuler les gardes qu'elle couvre.
- Export ICS et flux d'abonnement calendrier privé (Google/Apple Calendar) par nounou.
- Coffre-fort documentaire chiffré par nounou (pièce d'identité, contrat, certificats) avec suivi des
  dates d'expiration.

**Paiements et rapports**
- Récapitulatif mensuel par nounou calculé à partir des gardes facturables, au centime exact.
- Paiement en plusieurs versements (date, mode, note), chacun **reportable en opération de la Banque**. L'opération reçoit la personne par défaut du compte.
  La catégorie prise d'office (« Nounou » à la création du compte) suit la même règle que celle des virements internes ;
  à défaut, elle se choisit pour le versement. Retirer un versement supprime aussi son opération et, si elle est devenue un
  virement interne, l'autre opération de ce virement. Si l'une d'elles est vérifiée, le retrait est refusé et une page en
  donne le motif. Pour un virement interne, une opération reconnue dans un relevé bancaire, une pièce jointe ou un ticket de courses, une
  page nomme d'abord ce qui sera supprimé (les opérations, les pièces jointes) et ce qui sera détaché (le ticket, conservé sans opération), et demande une confirmation.
- Reliquats, en plus ou en moins, reportés d'un mois sur l'autre : écart au moment de solder, garde modifiée
  dans un mois déjà soldé, régularisation à la main. Pour chaque mois soldé, dû − versé − reporté = 0.
- Ce qui reste à verser entre dans la trésorerie à venir de la Banque, au jour et sur le compte choisis.
- Relevé CSV/PDF d'un mois soldé ; rapports sur une période (CSV, XLSX, PDF), par nounou et par enfant ;
  bilan annuel comparé à l'année précédente à période égale.

### Banque — Gestion financière personnelle

**Comptes et opérations**
- Trois types de comptes : courant, livret / épargne, prêt.
- Opérations réelles ou prévues ; une opération prévue passe en réelle toute seule à sa date.
- **Saisie rapide** : le libellé propose ceux déjà utilisés et reprend leur catégorie ; « enregistrer et
  saisir une autre », duplication, panneau de saisie sans quitter la liste, virement prérempli.
- Recherche par libellé ou par montant, filtres par compte, catégorie, personne et état, raccourcis de
  période (ce mois, mois dernier, 3 mois, tout).
- **Vérification** : un clic suffit (avec « Annuler » pendant quelques secondes), ou par lot après un
  récapitulatif. Une opération vérifiée est verrouillée : compte, date, montant et statut ne changent plus
  tant que la vérification n'est pas retirée.
- **Contrôle du solde** : le solde lu à la banque est comparé au solde calculé ; s'ils sont égaux, tout est
  vérifié d'un coup, sinon l'écart est expliqué.
- Virements internes compte à compte. Leur catégorie (« Virement interne » à la création du compte) est retenue par son
  identifiant : la renommer ne change rien. Archivée, absente ou en double, la page « Catégories » de la Banque demande
  laquelle prendre, et aucun virement n'est enregistré ni modifié d'ici là.
- **Ventilation d'une opération** en plusieurs catégories, pièces
  jointes (tickets, factures), historique de chaque opération.
- Récurrences mensuelles ou annuelles (loyer, salaire, abonnements), dont les **virements récurrents** vers
  un livret. Chaque occurrence est identifiée par sa date théorique : la déplacer ou l'archiver ne la fait
  pas recréer, et modifier la règle conserve les prévisions retouchées à la main.
- Une tâche quotidienne (`app:bank:generate`, voir [`docs/commands.md`](docs/commands.md)) génère les
  occurrences, passe en réelles les opérations dues et crée les alertes « opération à vérifier ».
- Export CSV, Excel et PDF d'une période, avec nature, personne, solde après opération et pièces jointes.

**Des chiffres justes**
- **Nature des entrées** : revenu, remboursement, emprunt reçu ou retrait d'épargne. Seuls les revenus
  comptent dans les revenus ; un remboursement diminue les dépenses de sa catégorie.
- **Opération exceptionnelle** : affichée partout, écartée des moyennes et des comparaisons.
- Catégories personnalisables (couleur, icône, famille besoins / envies / épargne), catégorisation en série
  avec proposition tirée de l'historique, règles d'auto-catégorisation.
- Budgets par catégorie, avec **budgets proposés** d'après les dépenses des derniers mois.

**Alimentation par la banque**
- **Import d'un fichier** : séparateur, dates et colonnes sont reconnus automatiquement ; un aperçu ligne à
  ligne précède toute écriture ; le réglage est mémorisé par compte.
- **Synchronisation bancaire** par Enable Banking (prestataire agréé), avec les clés de sa propre
  application : même aperçu avant intégration.
- Dans les deux cas, une ligne déjà intégrée n'est pas reprise (sauf si son opération a été archivée
  par « Annuler l'import ») et une ligne qui correspond à une
  opération connue est proposée au rapprochement, au lieu de créer un doublon.

**Prêts, épargne et patrimoine**
- Prêts en cartes (en cours, à compléter, terminés) avec échéancier généré automatiquement. Le capital
  restant dû part du dernier capital constaté et des échéances réalisées depuis ; historique des constats,
  **taux estimé** à partir de deux constats, taux et assurance facultatifs, saisie groupée.
- **Capacité d'emprunt** : taux d'endettement (repère 35 %), simulateur de nouveau prêt, calendrier de
  libération, report d'une mensualité libérée, trajectoire de désendettement, remboursement anticipé.
- Livrets suivis comme des comptes, outil pour transformer l'épargne saisie en dépense en virements,
  objectifs alimentés par un compte ou par une récurrence, matelas de sécurité en mois de dépenses.
- Patrimoine net : actifs valorisés à la main, combinés aux soldes des comptes.

**Prévisions**
- Calendrier des échéances jour par jour, avec solde projeté et point bas.
- **Trésorerie à venir** sur 6 à 24 mois, en deux lectures : les engagements connus seuls, puis un scénario
  qui ajoute les dépenses courantes habituelles et des hypothèses « et si ».
- Avertissement sur le tableau de bord quand le solde prévu d'un compte passe sous son seuil.

**Usage à deux**
- Personnes du foyer : chaque compte, récurrence, prêt et opération peut être attribué à une personne ou
  au foyer. Dépenses par personne et **contribution de chacun aux charges communes**.

**Analyses**
- Tableau de bord : reste à vivre jusqu'à la prochaine paie et rythme de dépense, opérations à vérifier,
  sept prochains jours, mois en cours, comptes, principales catégories.
- Analyses sur 6, 12 ou 24 mois, par mois civil ou **de paie à paie** : revenus contre dépenses, catégories,
  période contre période, réel contre budget. Graphiques interactifs (Chart.js).
- **Bilan mensuel** imprimable et répartition **besoins / envies / épargne** (repère 50/30/20).
- Une seule alerte, « opération à vérifier » : une notification, une seule fois, quand une récurrence ou
  une échéance passée en réelle automatiquement n'est toujours pas vérifiée après le délai choisi.

### Courses — Suivi des courses et tickets de caisse

**Import de tickets, lecture locale d'abord**
- Import par photo (OCR Tesseract), PDF **texte** (extraction directe) ou PDF **scanné/image** (conversion
  automatique via Ghostscript puis OCR), DOCX, TXT, CSV ou XLSX. Ces lectures s'exécutent sur le serveur ; la
  relecture par Claude est facultative (voir « À propos du projet »).
- Profils d'import réutilisables (mapping de colonnes) pour les exports CSV/XLSX récurrents d'une même
  enseigne.

**Relecture des tickets**
- Chaque import atterrit sur un écran de relecture où l'utilisateur valide ou corrige chaque ligne (produit,
  catégorie, quantité, unité, prix) avant tout enregistrement ; un ticket « sûr » (total et paiements qui tombent juste, chaque
  paiement par carte retrouvant une seule opération de la Banque, magasin reconnu, aucun prix qui déclenche
  l'alerte de prix de la relecture, aucun ticket déjà confirmé qui lui ressemble) est confirmé sans relecture tant que
  le réglage de confirmation automatique est actif (Courses > Réglages > Réglages). Les lignes à faible confiance de détection
  sont signalées.

**Catalogue intelligent**
- Un même produit peut porter un libellé différent d'un magasin à l'autre : l'application **apprend
  automatiquement** l'association magasin + libellé → produit à chaque confirmation, pour un catalogue
  produits toujours propre et uniforme.
- Répertoire de magasins (point de vente précis, regroupable par enseigne) et catalogue produits (catégorie,
  unité de référence, quantité de conditionnement).

**Intégration Banque**
- À la confirmation d'un ticket, chaque paiement réglé depuis un compte porte une opération de la Banque :
  une opération déjà présente (ligne venue de la banque, saisie à la main), qui garde son montant, sa date et
  son libellé, ou une opération créée par le ticket. Sa répartition est posée automatiquement par **catégorie de
  la Banque** d'après la famille de chaque ligne, en ventilation quand plusieurs catégories sont touchées — les
  budgets de la Banque se mettent à jour sans aucune saisie supplémentaire. Un paiement « Hors Banque » (bon
  d'achat, cagnotte, espèces) n'écrit rien dans la Banque.
- Le produit associé à une ligne reste corrigeable après confirmation, sans toucher au montant ni à
  l'opération de la Banque.

**Prix et listes de courses**
- Évolution du prix d'un produit dans le temps et comparatif entre magasins, avec graphiques (Chart.js).
- Chiffrage d'une liste de courses dans les magasins d'habitude : tout dans un seul magasin, ou réparti sur
  deux ou trois magasins quand le gain dépasse le seuil choisi dans *Courses > Réglages > Réglages* (nombre de magasins
  au plus, gain minimal) ; seuls les prix récents comptent.

### Fonctionnalités transverses

- **Tableau de bord unifié et personnalisable** : réorganisation, masquage et réduction des blocs de
  l'Accueil (À retenir, Situation financière, Nounou et dernières opérations, Courses, Budgets, objectifs et
  paiements de garde) par glisser-déposer, préférence sauvegardée par utilisateur.
- **Notifications internes** centralisées (garde imminente, mois à solder, document arrivant à échéance, garde
  pendant une indisponibilité, opération à vérifier) avec badge non-lu.
- **Archives unifiées** : les éléments archivés des trois espaces (comptes, opérations, récurrences, nounous
  détachées, gardes, documents, tickets, magasins, produits...) restent consultables en lecture seule depuis
  un écran unique ; rien ne se restaure depuis cet écran, et seul un prêt saisi par erreur se supprime
  définitivement depuis sa fiche.
- **Thème clair, sombre ou celui de l'appareil** sur toute l'application : bouton dans la barre du haut, choix
  gardé dans le navigateur. Les PDF et l'impression restent clairs.
- **Comptes utilisateurs** : inscription par l'écran fermée par défaut (`REGISTRATION_OPEN=1` pour l'ouvrir ; sinon
  `php bin/console app:user:create <identifiant>`), vérification d'e-mail optionnelle, connexion "se souvenir
  de moi", seconde étape de connexion facultative (application d'authentification), gestion du profil,
  changement de mot de passe et suppression de compte.
- **Sécurité et confidentialité** : chiffrement AES-256-GCM au repos des données sensibles (IBAN, libellés
  financiers, documents, texte OCR brut), hachage des mots de passe, protection CSRF systématique.

---

## Stack technique

**Backend** — PHP 8.4, Symfony 6.4 LTS, Doctrine ORM 3.3+, base SQLite, Doctrine
Migrations. Lecture facultative des tickets par l'API Claude via `anthropic-ai/sdk`. Traitement local des tickets de caisse via `thiagoalessio/tesseract_ocr` (OCR), `smalot/pdfparser`
(PDF texte), Ghostscript (rasterisation des PDF scannés), `phpoffice/phpword` et `phpoffice/phpspreadsheet`
(DOCX/XLSX), `league/csv` (CSV) et `dompdf/dompdf` (export PDF).

**Frontend** — Webpack Encore, TailwindCSS, Stimulus (contrôleurs JS légers), Alpine.js (interactions
inline), FullCalendar (planning), Chart.js (graphiques), Tippy.js (infobulles), SweetAlert2 (confirmations),
Notyf (notifications toast). Un envoi demandé avant l'arrivée du script qui s'en occupe est retenu puis rejoué
(`templates/_early_submit.html.twig`) ; un formulaire déjà parti ne
repart pas (double clic) ; sans JavaScript, les formulaires s'envoient d'eux-mêmes.

**Tests** — PHPUnit (unitaires et fonctionnels), Playwright (bout-en-bout navigateur), PHPStan (analyse
statique).

---

## Prérequis

- PHP 8.4.
- Extensions PHP : `ctype`, `dom`, `fileinfo`, `filter`, `gd`, `iconv`, `intl`, `mbstring`, `openssl`, `simplexml`, `xml`, `xmlreader`, `xmlwriter` et `zip`.
- Pilote PDO SQLite (`pdo_sqlite`), sous Linux et Windows.
- Composer 2, Node.js 22.18+ (ou 24.11+) et npm.
- *(Optionnel, module Courses)* Tesseract OCR et Ghostscript pour l'analyse de photos et de PDF scannés —
  voir [`docs/courses-module-setup.md`](docs/courses-module-setup.md) pour l'installation détaillée
  (Windows et Debian). Sans ces binaires, le reste du module fonctionne normalement (PDF texte, DOCX, CSV,
  XLSX) ; seule l'analyse de tickets scannés/photographiés est indisponible.

La plateforme Composer est verrouillée sur PHP 8.4.16. Les fichiers de verrouillage Composer et npm doivent rester versionnés pour installer les mêmes versions des dépendances.

## Installation

1. Cloner le dépôt puis installer les dépendances :

   ```bash
   git clone https://github.com/dwarfdog/KidCare-Manager.git
   cd KidCare-Manager
   composer install
   npm install
   ```

2. Copier `.env` vers `.env.local`, puis renseigner au minimum `DATABASE_URL`, `APP_SECRET`,
   `BANK_ENCRYPTION_KEY` et `DOCUMENT_ENCRYPTION_KEY`. Pour le module Courses, `TESSERACT_BINARY_PATH` et
   `GHOSTSCRIPT_BINARY_PATH` peuvent être surchargés si les binaires ne sont pas dans le `PATH` système, et
   `CLAUDE_API_KEY` active la lecture par Claude (voir
   [`docs/courses-module-setup.md`](docs/courses-module-setup.md)).

3. Initialiser la base et construire les ressources :

   ```bash
   php bin/console doctrine:database:create --if-not-exists
   php bin/console doctrine:migrations:migrate --no-interaction
   npm run build
   ```

4. Créer un compte (l'inscription par l'écran est fermée par défaut) :

   ```bash
   php bin/console app:user:create <identifiant>
   ```

## Validation locale

```bash
npx playwright install chromium
php bin/phpunit
composer analyse
php bin/console lint:container
php bin/console lint:twig templates
php bin/console doctrine:schema:validate
npm run build
npm run test:e2e
composer audit
npm audit
```

Le test navigateur utilise une base SQLite dédiée dans `var/` et ne touche pas aux données de développement.

## Documentation complémentaire

- [`docs/installation-raspberry-pi.md`](docs/installation-raspberry-pi.md) — installation sur un Raspberry Pi :
  script de préparation, copie des fichiers et mise en service.
- [`docs/commands.md`](docs/commands.md) — commandes de la console et tâches planifiées (cron) : Banque, Nounou,
  sauvegarde de la base, Courses.
- [`docs/courses-module-setup.md`](docs/courses-module-setup.md) — dépendances externes du module Courses
  (Tesseract OCR, Ghostscript), file de lecture, budget Claude, comptes et connexion, en-têtes de sécurité,
  avec un guide de dépannage des messages d'erreur.

---

## Licence

Ce projet est distribué sous licence [MIT](LICENSE).

---

## Disclaimer et contribution

Ce projet a été conçu et développé pour répondre à un **besoin personnel** en matière de gestion du
foyer (garde d'enfants, finances, courses). Bien qu'il soit entièrement fonctionnel et partageable, il n'a
pas été pensé comme un produit commercial.

### Points importants à noter :
- **Améliorations possibles** : je suis ouvert aux suggestions et contributions, mais elles seront intégrées en fonction de mes disponibilités et de leur pertinence avec l'objectif initial du projet.
- **Activité secondaire** : ce projet n'est pas ma priorité principale. Les mises à jour et correctifs seront effectués de manière sporadique.
- **Pas de garantie** : bien que j'aie conçu le projet avec soin, il est partagé "tel quel". Il peut comporter des limitations ou des fonctionnalités perfectibles.

### Contribution :
Si vous souhaitez contribuer :
1. Soumettez une **issue** sur le dépôt pour signaler un problème ou proposer une fonctionnalité.
2. Envoyez une **pull request** pour des contributions directes. Toutes les propositions seront examinées avec attention.

Merci de votre compréhension et de votre intérêt pour ce projet !
