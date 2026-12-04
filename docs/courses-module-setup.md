# Module Courses — dépendances externes à installer

Le module Courses lit les tickets de caisse (photo, PDF, DOCX, TXT, CSV, XLSX) **d'abord en local**
(lecture optique, lecteurs par enseigne). Depuis le 30/11/2026, des services extérieurs peuvent s'y ajouter,
tous réglables dans Courses > Plus > Réglages : la relecture d'un ticket par Claude (Anthropic) quand la
lecture locale ne tombe pas juste avec le total, la recherche des produits et le rangement du catalogue
par Claude, les prix du jour, et des services ouverts (Open Food Facts, Open Prices, OpenStreetMap, logos
de Wikimedia). Sans la ligne `CLAUDE_API_KEY=…` dans `.env.local`, rien ne part chez Anthropic. Ce qui part
et ce qui est masqué avant l'envoi est décrit dans `docs/audit-courses.md` (sections 10 à 14).

Les librairies PHP de la lecture locale (`thiagoalessio/tesseract_ocr`,
`smalot/pdfparser`, `phpoffice/phpword`, `league/csv`, `phpoffice/phpspreadsheet`) sont déjà déclarées dans
`composer.json` et s'installent avec `composer install` — rien à faire de ce côté.

Ce guide couvre uniquement ce qui est **externe à l'application** (binaires système) et qui n'est donc pas
installé automatiquement par Composer/npm.

## Vue d'ensemble

| Composant | Sert à | Obligatoire ? |
|---|---|---|
| Binaire **Tesseract OCR** (+ paquet de langue français) | Lire le texte d'une photo de ticket, ou d'une page de PDF scanné rasterisée par Ghostscript | **Oui**, sans lui aucune analyse de photo/PDF scanné n'est possible |
| Binaire **Ghostscript** | Convertir les pages d'un PDF scanné (image, sans texte natif) en image PNG avant OCR | Optionnel, seulement si vous importez des PDF *images* (tickets photographiés puis enregistrés en PDF) |

Sans Ghostscript, tout le reste du module fonctionne normalement : photos, PDF **texte** (factures
numériques), DOCX, TXT, CSV, XLSX. Seul le cas particulier "PDF contenant une image scannée, sans texte
extractible directement" échoue proprement avec un message explicite invitant à réexporter le ticket en
photo, plutôt que de faire planter l'application.

Les formats CSV/XLSX/TXT/DOCX n'ont besoin d'aucune de ces dépendances : ils sont lus par les librairies
Composer déjà installées.

**Aucune extension PHP n'est requise pour ce module** (ni Imagick, ni autre) : la conversion PDF → image est
effectuée en appelant directement le binaire Ghostscript en ligne de commande (`App\Service\Course\PdfTextExtractor`),
sans passer par l'extension PHP Imagick. Ce choix a été fait après avoir constaté en pratique que le coder
PDF d'Imagick n'est pas fiable sur certains builds Windows (voir l'historique en fin de document si vous
aviez commencé à installer Imagick pour ce module — ce n'est plus nécessaire, vous pouvez le désinstaller).

---

## 1. Windows (poste de développement)

### 1.1. Tesseract OCR

1. Télécharger l'installeur officiel (build UB-Mannheim, la référence pour Windows) :
   https://github.com/UB-Mannheim/tesseract/wiki
2. Lancer l'installeur. À l'étape de sélection des composants, cocher **"Additional language data"** puis
   **French** (`fra`) pour installer le paquet de langue en même temps que le binaire.
3. Noter le dossier d'installation (par défaut `C:\Program Files\Tesseract-OCR`).
4. Ajouter ce dossier au `PATH` système (Paramètres → Système → Informations système → Paramètres système
   avancés → Variables d'environnement → `Path` → Ajouter `C:\Program Files\Tesseract-OCR`), **ou** laisser
   tel quel et renseigner le chemin complet dans `TESSERACT_BINARY_PATH` (voir §1.3).
5. Vérifier dans un terminal (redémarré après la modification du `PATH`) :
   ```powershell
   tesseract --version
   tesseract --list-langs
   ```
   `fra` doit apparaître dans la liste des langues.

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
celles de la ligne qui le sont réellement. Mesuré sur les 42 tickets de référence : avec `fra` seul, 13 tickets
sur 43 tombent juste ; avec `fra,deu`, 23.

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
sudo apt install -y tesseract-ocr tesseract-ocr-fra
```

Vérifier :

```bash
tesseract --version
tesseract --list-langs   # "fra" doit apparaitre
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

Ne pas oublier, lors du déploiement (voir `docs/commands.md`), que ces variables suivent le même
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

`fra` doit apparaitre dans la sortie. Ensuite, dans l'application : *Courses → Importer un ticket*, envoyer
une photo de ticket lisible, et vérifier que l'écran de relecture affiche des lignes cohérentes (voir
`docs/commands.md` pour le reste du cycle de déploiement standard, sans particularité pour ce module).

Si Ghostscript a été installé (PDF scannés), vérifier qu'il est bien appelable avec le chemin/valeur
renseigné dans `GHOSTSCRIPT_BINARY_PATH` — par exemple sous Windows :

```powershell
& "C:\Program Files\gs\gs10.07.1\bin\gswin64c.exe" --version
```

puis tester depuis l'application avec un vrai PDF scanné (image sans texte natif) : *Courses → Importer un
ticket*, envoyer le PDF, et vérifier que l'écran de relecture affiche des lignes cohérentes plutôt que le
message "L'analyse automatique a echoue".

---

## 3 bis. Commandes de contrôle

Aucune n'appelle Claude. Les deux premières n'écrivent rien dans la base.

| Commande | Ce qu'elle fait |
|---|---|
| `php bin/console app:courses:corpus` | Relit les tickets de `docs/tickets` (dossier hors de Git) par l'application seule et compare chaque lecture à la lecture attendue, gardée dans `docs/tickets/reference.json`. Code de retour 1 dès qu'un ticket est lu autrement. Compter trois minutes pour 42 fichiers |
| `php bin/console app:courses:corpus --update` | Enregistre la lecture actuelle comme lecture attendue, une fois vérifiée |
| `php bin/console app:courses:corpus --languages=deu+fra` | Essaie d'autres langues de lecture optique, sans toucher à la configuration ; `--only=Lidl` ne relit que les fichiers dont le chemin contient ce texte ; `--report=fichier.json` écrit la lecture complète |
| `php bin/console app:courses:prices` | Vérifie que le relevé des prix (`course_price_observation`) concorde avec les tickets confirmés et les offres. Code de retour 1 s'il y a un écart |
| `php bin/console app:courses:prices --rebuild` | Refait les prix des tickets et des offres dans le relevé (après une restauration ou une intervention à la main dans la base). L'application tient ce relevé à jour seule : cette commande n'est pas à lancer en temps normal |

---

## 3 ter. File de lecture, verrous et compte administrateur

### Variables

| Variable | Valeur | Rôle |
|---|---|---|
| `LOCK_DSN` | `flock` | Verrous par fichier : un ticket n'est lu que par un seul processus à la fois, une recherche payante ne tourne qu'une fois par compte |
| `MESSENGER_TRANSPORT_DSN` | `doctrine://default?auto_setup=0` | La file des travaux de fond est gardée dans la base (table `messenger_messages`, créée par les migrations) |
| `ADMIN_ACCOUNT` | un login, ou plusieurs séparés par des virgules | Comptes administrateurs. Comparaison à l'identique, majuscules comprises. Absente ou vide : aucun administrateur. Le statut est remis d'accord avec cette ligne à chaque connexion du compte (mot de passe ou « se souvenir de moi ») : après un changement, le compte doit se reconnecter |

### Comment la file fonctionne

Passent par la file : la lecture d'un ticket envoyé (image ou PDF scanné), la préparation de son image pour la
relecture, la recherche des produits par Claude et la recherche des prix du jour.

**Il n'y a rien à lancer**, ni en développement ni en production. Quand un travail est déposé, l'application
lance elle-même un ouvrier à part (`php bin/console app:courses:work`). Il traite la file, puis s'arrête quand
elle est vide. Un seul ouvrier tourne à la fois (verrou) ; en lancer un second ne fait rien.

- La page qui a envoyé le ticket n'attend pas : l'écran « Tickets » montre l'état de chaque ticket (dans la
  file, lecture en cours, nouvel essai, lecture non aboutie) et se met à jour seul.
- Une lecture que l'outil ne mène pas au bout (Tesseract en panne, fichier illisible) n'est pas reprise : le
  ticket passe tout de suite en « Échec de l'analyse », avec le message d'erreur.
- Une erreur hors de la lecture elle-même (base occupée, ouvrier interrompu) est reprise seule, trois fois au
  plus, avec un délai qui double. Après le dernier essai, le ticket passe en « Échec de l'analyse » et le travail
  est rangé dans les échecs de la file.
- Un travail payant (recherche des produits, prix du jour) n'est **jamais** rejoué après une erreur : il est
  rangé dans les échecs, pour ne pas payer deux fois.
- Si le poste redémarre pendant une lecture, le travail reste dans la file : il est repris au prochain passage
  sur l'écran « Tickets » (au plus tard 20 minutes après l'arrêt, délai au bout duquel la file considère un
  travail entamé comme abandonné).
- Si PHP en ligne de commande est introuvable sur la machine, la file n'est pas utilisée : le ticket est lu tout
  de suite, et la page attend la fin de la lecture, comme avant.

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

La tâche doit tourner sous le même compte que le serveur web (`www-data`), pour partager les verrous et les
fichiers de cache.

### Visionneuse de la relecture

L'écran de relecture montre le ticket à côté des lignes. La ligne en cours n'est surlignée que si le processus PHP
**du serveur web** trouve Tesseract : mettre le chemin complet dans `TESSERACT_BINARY_PATH` si le binaire n'est
pas dans le `PATH` de ce processus. Sans Tesseract, l'image s'affiche sans surbrillance, et un nouvel essai est
fait 15 minutes plus tard.

### Réglages dans `config/services.yaml`

| Paramètre | Défaut | Rôle |
|---|---|---|
| `app.courses.alert_percent` | 10 | Écart, en pour cent, à partir duquel une hausse, une baisse ou un « moins cher ailleurs » est signalé sur un produit d'habitude |
| `app.courses.alert_months` | 3 | Période, en mois, sur laquelle la hausse ou la baisse se mesure |
| `app.courses.price_check_high` | 2.0 | À la relecture, une ligne est signalée quand son prix vaut au moins ce nombre de fois le dernier prix connu |
| `app.courses.price_check_low` | 0.5 | Ou au plus ce nombre de fois. Signalement seul, jamais bloquant |

Les réglages du parcours de courses (nombre de magasins, gain minimal) et le modèle de Claude se changent à
l'écran, dans *Courses → Réglages*. Le prix public de chaque modèle y est affiché (dollars par million de jetons
envoyés / reçus) ; la grille est dans `src/Service/Course/Ai/CourseAiPricing.php`, à mettre à jour si Anthropic
change ses tarifs.

### Budget Claude et panneau d'administration

Le budget est tenu en dollars, par compte et par mois civil ; l'écran l'affiche en euros au taux fixe
`app.courses.ai_euro_rate` de `config/services.yaml` (0,92 au départ).

| Compte | Règle |
|---|---|
| Ordinaire | Toutes les fonctions de Claude sont fermées tant qu'un palier (5, 10 ou 15 $ par mois) n'est pas choisi dans *Courses → Réglages* **et** marqué payé par un administrateur. Un palier payé vaut jusqu'à son retrait |
| Administrateur (`ADMIN_ACCOUNT`) | Pas de palier : un garde-fou mensuel (100 $ au départ), qu'il modifie lui-même dans le panneau |

Avant chaque appel, son coût maximal est réservé ; si le reste du mois ne le couvre pas, l'appel n'a pas lieu.
La réservation est ramenée au coût réel dès la réponse. Rien ne se reporte d'un mois sur l'autre.

Le panneau est à `/admin` (lien « Administration » du menu de l'utilisateur) : paliers à marquer payés ou à
retirer, consommé du mois de chaque compte, retrait de la seconde étape de connexion d'un compte. Chaque geste
s'inscrit au journal d'audit.

### Journal de Claude

*Courses → Plus → Journal de Claude* : ce que Claude propose pour les noms usuels (à accepter ou refuser) et ce
qu'il a complété de lui-même (à annuler si besoin). Rien à régler. La commande de rangement
(`app:courses:tidy-catalogue`) et la recherche des produits y écrivent aussi quand elles sont lancées à la main.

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
| `php bin/console app:courses:ticket-files --export` | **Avant** la migration `Version20261203200000` sur une base qui garde encore les fichiers : les écrit dans le dossier. La migration refuse de partir sans cela |
| `php bin/console app:courses:ticket-files --prune` | Supprime les fichiers que plus aucun ticket ne désigne (compte supprimé, envoi interrompu) |

Mise à jour d'une autre machine, dans cet ordre : sauvegarde, `app:courses:ticket-files --export`,
`doctrine:migrations:migrate`, puis `app:courses:ticket-files` pour contrôler.

### Application installable et liste hors ligne

L'appareil photo, la lecture de code-barres en direct, la liste hors ligne et l'installation sur l'écran d'accueil
exigent une adresse « sûre » pour le navigateur : `http://127.0.0.1` l'est, `http://192.168.x.x` ne l'est pas, et
toute adresse en HTTPS l'est. En production, servir `/sw.js` et `/manifest.webmanifest` avec l'en-tête
`Cache-Control: no-cache`, pour qu'une nouvelle version soit prise sans attendre.

---

## 3 quater. Mise en ligne : comptes, connexion, en-têtes

Tout fonctionne en HTTP sur le poste (`http://127.0.0.1`). Le HTTPS est posé par l'hébergeur ; rien n'est à
changer dans l'application ce jour-là, sauf `TRUSTED_PROXIES` (voir plus bas).

### Comptes

| Sujet | Fonctionnement |
|---|---|
| Inscription par l'écran | **Fermée par défaut.** `/register` renvoie à la connexion et les liens « Inscription » ne s'affichent pas. `REGISTRATION_OPEN=1` la rouvre |
| Créer un compte | `php bin/console app:user:create <login>` : le mot de passe est demandé deux fois, sans être affiché (8 caractères au moins). `--email=...` est facultatif. `--password=...` existe pour les scripts, mais laisse le mot de passe dans l'historique des commandes |
| Administrateur | Le login figure dans `ADMIN_ACCOUNT` (section 3 ter) ; le statut est pris à la connexion suivante |

### Connexion

- **Essais de mot de passe** : 5 échecs par identifiant et par adresse en 15 minutes (25 par adresse, tous
  identifiants confondus). Au-delà, la connexion est refusée jusqu'à la fin du délai, même avec le bon mot de
  passe. Une connexion réussie remet le compteur à zéro. Réglage : `login_throttling` dans
  `config/packages/security.yaml`. Débloquer tout de suite : `php bin/console cache:pool:clear cache.rate_limiter`.
- **Déconnexion** : le lien porte un jeton ; un lien posé sur un autre site ne peut pas déconnecter quelqu'un.
  Dans un gabarit, écrire `logout_path('main')`, jamais `path('app_logout')`.
- **Cookies** : celui de la session et celui de « rester connecté » sont illisibles par le JavaScript, ne partent
  pas depuis un autre site (`SameSite=Lax`) et sont réservés au HTTPS dès que le site est servi en HTTPS.

### Seconde étape de connexion

Facultative : chacun l'active dans *Mon compte* avec une application d'authentification (QR code ou clé à
recopier), puis reçoit dix codes de secours à usage unique, montrés une seule fois.

- Le code est demandé à chaque connexion par mot de passe, pas au retour par « rester connecté ».
- Activer, retirer ou remettre à zéro la seconde étape (comme changer le mot de passe) annule les cookies
  « rester connecté » de ce compte : chaque appareil devra se reconnecter une fois.
- **Essais** : 5 codes faux en 15 minutes bloquent les codes du compte jusqu'à la fin du délai (réglage
  `rate_limiter: second_step` dans `config/packages/framework.yaml`). Les codes faux comptent aussi dans la
  limite d'essais de mot de passe de la même adresse. Un code déjà utilisé est refusé.
- **Horloge** : le serveur et le téléphone doivent être à l'heure ; 15 secondes d'écart sont tolérées.
- **Téléphone perdu** : un code de secours ; sinon un administrateur retire la seconde étape du compte, dans le
  panneau (`/admin`) ou par `php bin/console app:user:2fa-reset <login>`. Le compte se reconnecte alors avec son
  seul mot de passe et peut la réactiver.
- Le secret est chiffré en base avec `BANK_ENCRYPTION_KEY` ; les codes de secours sont gardés sous forme
  d'empreintes liées à `APP_SECRET`. **Changer l'une de ces deux valeurs** rend la seconde étape (ou les codes de
  secours) inutilisable pour les comptes qui l'avaient activée : la retirer par la commande, puis la réactiver.
- Le nom affiché dans l'application d'authentification est « KidCare & Bank Manager » (`issuer` dans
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
la page ne charge que les fichiers de l'application, plus les photos de produits en HTTPS. Une ressource venue
d'un autre site (police, script, carte) serait bloquée : l'ajouter à cette politique si un jour il en faut une.

Deux permissions restent ouvertes pour les scripts, `unsafe-inline` et `unsafe-eval` : Alpine.js évalue les
expressions écrites dans les gabarits, et quelques listes déroulantes des écrans Banque et Gardes portent un
`onchange` en ligne.

---

## 4. Dépannage — messages d'erreur du module et leur cause

Ces messages sont ceux renvoyés par l'application elle-même (`App\Service\Course\ImageTextExtractor` et
`App\Service\Course\PdfTextExtractor`) lorsqu'une dépendance externe manque ou est mal configurée :

| Message affiché | Cause probable | Solution |
|---|---|---|
| "Impossible d'executer l'OCR local (Tesseract). Verifiez que le binaire est installe et accessible (TESSERACT_BINARY_PATH=...)" | Tesseract n'est pas installe, ou `TESSERACT_BINARY_PATH` pointe vers un chemin invalide | Reprendre §1.1 (Windows) ou §2.1 (Debian) ; verifier `tesseract --version` en ligne de commande avec le meme utilisateur que le serveur web (`www-data` en prod) |
| "(...) Ghostscript n'est pas configure sur ce serveur (...)" | `GHOSTSCRIPT_BINARY_PATH` est vide | Renseigner `GHOSTSCRIPT_BINARY_PATH` dans `.env.local` (§1.3 Windows / §2.3 Debian) |
| "(...) la conversion en image via Ghostscript a echoue sur ce serveur (...)" avec un detail d'erreur Ghostscript | `GHOSTSCRIPT_BINARY_PATH` pointe vers un binaire absent/invalide, ou Ghostscript a echoue sur ce PDF precis (fichier corrompu, PDF protege par mot de passe...) | Verifier le binaire en ligne de commande avec le message d'erreur Ghostscript inclus dans le message ; reexporter le ticket en photo (JPEG/PNG) en attendant, qui fonctionne sans Ghostscript |
| "La conversion Ghostscript n'a produit aucune page image pour ce PDF" | Ghostscript s'est execute sans erreur mais n'a produit aucune page (PDF vide ou format non supporte) | Verifier le PDF manuellement (l'ouvrir, verifier qu'il contient bien au moins une page) ; reexporter le ticket en photo si le probleme persiste |
| "Aucun texte n'a pu etre extrait de ce fichier" | OCR execute mais photo illisible (flou, mal cadree, trop sombre) | Reessayer avec une photo plus nette ; ce n'est pas un probleme d'installation |

Dans tous les cas, un fichier qui echoue a l'analyse automatique reste visible dans *Courses → Tickets →
A relire* avec le message d'erreur exact : l'utilisateur peut alors completer le ticket manuellement depuis
l'ecran de relecture, l'echec de l'OCR n'empeche jamais de saisir le ticket a la main.

---

## 5. Note historique — pourquoi pas Imagick ?

Une version antérieure de ce guide recommandait d'installer l'extension PHP Imagick pour effectuer la
conversion PDF → image (en s'appuyant sur son coder PDF, lui-même basé sur Ghostscript en interne). Cette
approche a été abandonnée après un audit en conditions réelles :

- Le build `php_imagick` distribué pour Windows (zip PECL) ne fonctionne pas tel quel : il lui manque les
  DLL de "coders" par format, nécessitant une manipulation manuelle supplémentaire (récupérer une
  distribution ImageMagick complète et fusionner son dossier `modules\`, plus déclarer trois variables
  d'environnement `MAGICK_CODER_MODULE_PATH`/`MAGICK_CODER_FILTER_PATH`/`MAGICK_CONFIGURE_PATH`).
- Même une fois cette configuration correctement faite, le coder PDF de ce build s'est révélé bogué en
  pratique : la conversion échoue systématiquement avec une erreur interne de gestion de chemin temporaire
  ("unable to create temporary file"), un défaut du binaire lui-même et non de la configuration.

`App\Service\Course\PdfTextExtractor` appelle donc directement le binaire Ghostscript en ligne de commande
(via `Symfony\Component\Process\Process`, voir `GHOSTSCRIPT_BINARY_PATH`), ce qui s'est révélé fiable sur
Windows comme sous Debian et évite entièrement la dépendance à Imagick pour ce module. Si `ext-imagick`
était installé uniquement pour Courses, il peut être désinstallé sans impact.
