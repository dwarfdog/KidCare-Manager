# Installation de Maisonnée sur le Raspberry Pi

Ce document décrit l'installation de Maisonnée sur un Raspberry Pi, puis ses mises à jour.

Le travail est fait par trois scripts du dépôt :

| Script | Où il tourne | Rôle |
|---|---|---|
| `deploy/pi/preparer-pi.sh` | Pi, une fois (peut être relancé) | Prépare tout le Pi : système, PHP 8.4, nginx, HTTPS, pare-feu, tâches planifiées, `.env.local` |
| `deploy/pc/preparer-paquet.sh` | PC, dans Git Bash | Prépare le dossier à copier : code, front compilé et, pour l'installation ou le remplacement de la base, la base et les tickets |
| `deploy/pi/apres-copie.sh` | Pi, après chaque copie | Installé sous le nom `maisonnee-apres-copie`. Vérifie la copie, installe les dépendances, sauvegarde, migre, vide le cache, relance les tâches |

## En bref

**Première installation**

1. Copier sur le Pi, dans `~/maisonnee/` : `deploy/pi/preparer-pi.sh`, `deploy/pi/apres-copie.sh` et le `.env.local` du PC (section 2).
2. Sur le Pi : renseigner l'adresse du Pi dans `IP_PI`, en tête de `~/maisonnee/preparer-pi.sh` (section 2).
3. Sur le Pi : `sudo bash ~/maisonnee/preparer-pi.sh --essai`, puis `sudo bash ~/maisonnee/preparer-pi.sh` (taper OUI).
4. Redémarrer le Pi si le script le demande.
5. Sur chaque appareil : installer l'autorité locale depuis `http://<adresse-du-pi>/` (section 11).
6. Sur le PC : `bash deploy/pc/preparer-paquet.sh --installation`.
7. Copier le contenu du dossier produit dans `/var/www/html` (FileZilla, transfert binaire, section 4).
8. Sur le Pi : `sudo maisonnee-apres-copie`.
9. Vérifier (section 12). À partir de là, la base de référence est celle du Pi.

**Mise à jour** : section 14.

**Remplacer la base du Pi par celle du PC** (Pi déjà en service) : section 15.

---

## 1. Prérequis

**Sur le Pi**

- Raspberry Pi OS 64 bits, base Debian 12 (bookworm), avec un accès à Internet (paquets, Composer).
- Une adresse IPv4 fixe sur le réseau local (réservée dans la box), dans un réseau en /24. Dans ce document, elle est notée `<adresse-du-pi>`.
- Un compte utilisateur membre des groupes `sudo` et `www-data`.
- Une session SSH ouverte depuis le même réseau /24. Le script refuse de démarrer sinon, parce que le pare-feu couperait la session.

Vérification :

```bash
grep VERSION_CODENAME /etc/os-release     # VERSION_CODENAME=bookworm
dpkg --print-architecture                  # arm64
ip -4 addr show | grep '<adresse-du-pi>/24' # une ligne
id                                         # ... sudo ... www-data
echo $SSH_CLIENT                           # mêmes trois premiers nombres que l'adresse du Pi
```

**Sur le PC**

- Git Bash, PHP 8.4 et npm dans Git Bash (ceux qui servent déjà au projet).
- FileZilla, connecté en SFTP au Pi avec ce compte.
- Le `.env.local` du PC (section 4).

Vérification, dans Git Bash à la racine du dépôt :

```bash
php -r 'echo PHP_VERSION, "\n";'    # 8.4.x
npm -v
```

**Les trois secrets**

`APP_SECRET`, `BANK_ENCRYPTION_KEY` et `DOCUMENT_ENCRYPTION_KEY` doivent aussi être gardés hors du Pi, par exemple dans un gestionnaire de mots de passe. Sans eux, une sauvegarde de la base est illisible : libellés bancaires, secret de la seconde étape, tickets, documents, ainsi que les textes et les images des Courses (magasins, familles, articles, codes-barres, listes) sont chiffrés. Une clé perdue ou changée ne se remplace pas : ce qu'elle a chiffré est définitivement illisible.

---

## 2. Système et paquets

### Copier les scripts et le `.env.local` du PC

Sur le Pi :

```bash
mkdir -p ~/maisonnee
```

Avec FileZilla, en transfert **binaire** (menu Transfert > Type de transfert > Binaire), copier dans `~/maisonnee/` :

- `deploy/pi/preparer-pi.sh` ;
- `deploy/pi/apres-copie.sh` ;
- le fichier `.env.local` de la racine du dépôt du PC.

Vérification :

```bash
ls -la ~/maisonnee                                   # les trois fichiers
grep -c $'\r' ~/maisonnee/preparer-pi.sh             # 0 (sinon : sed -i 's/\r$//' ~/maisonnee/*.sh)
```

### Renseigner l'adresse du Pi

`IP_PI` est vide dans le dépôt : tant qu'elle n'est pas renseignée, `preparer-pi.sh` refuse de démarrer. Le réseau autorisé par le pare-feu en découle (mêmes trois premiers nombres, /24). La commande `maisonnee-apres-copie` reçoit cette adresse au moment de son installation.

```bash
sed -i 's/^IP_PI=""$/IP_PI="<adresse-du-pi>"/' ~/maisonnee/preparer-pi.sh
grep -n '^IP_PI=' ~/maisonnee/preparer-pi.sh          # IP_PI="<adresse-du-pi>"
```

### Essai, puis préparation

```bash
sudo bash ~/maisonnee/preparer-pi.sh --essai
```

Le mode essai fait tous les contrôles, affiche ce qui serait fait et ne modifie rien. Si tout est correct :

```bash
sudo bash ~/maisonnee/preparer-pi.sh
```

Le script demande une seule confirmation (taper `OUI`), puis s'arrête à la première erreur. Il peut être relancé : ce qui est déjà en place est vérifié et laissé tel quel. Son journal est `/var/log/maisonnee-preparation.log`.

| Étape | Ce que fait le script | Détail |
|---|---|---|
| 1 | `apt update` et `apt full-upgrade` (les fichiers de configuration existants sont gardés) | |
| 2 | Paquets : php8.4-{cli, fpm, opcache, sqlite3, intl, mbstring, gd, zip, xml, curl}, nginx, openssl, ufw, avahi-daemon, avahi-utils, tesseract-ocr avec fra et deu, ghostscript, libheif-examples, sqlite3, unzip, curl, cron, logrotate, unattended-upgrades | |
| 3 | `php` désigne PHP 8.4 (PHP 8.1, s'il est installé, le reste) | |
| 4 | Réglages de PHP 8.4 | section 9 |
| 5 | Apache et PHP-FPM 8.1, s'ils sont présents, arrêtés et désactivés, pas désinstallés | |
| 6 | Le Pi s'appelle `maisonnee` ; Avahi annonce `maisonnee.local` en IPv4 | section 11 |
| 7 | Autorité locale et certificat HTTPS ; commande `maisonnee-certificat` installée dans `/usr/local/sbin` | section 11 |
| 8 | nginx seul, en HTTPS | section 9 |
| 9 | Une application déjà présente dans `/var/www/html` est déplacée ; `/var/www/html` est préparé vide | sections 3 et 5 |
| 10 | `.env.local` du Pi écrit dans `/etc/maisonnee/env.local` ; la copie du PC est effacée | section 4 |
| 11 | Composer passe en 2.9.5 | section 6 |
| 12 | Tâches planifiées préparées, rotation de leurs journaux | section 10 |
| 13 | Mises à jour automatiques : sécurité Debian et PHP 8.4 | ci-dessous |
| 14 | Pare-feu | section 11 |
| 15 | Commande `maisonnee-apres-copie` installée dans `/usr/local/sbin` | |

Si le script affiche « La mise à niveau demande un redémarrage » :

```bash
sudo reboot
```

Vérification :

```bash
cat /etc/maisonnee/preparation-terminee          # date de fin de la préparation
php -v | head -n1                                # PHP 8.4.x
systemctl is-active nginx php8.4-fpm             # active, active
systemctl is-enabled apache2 php8.1-fpm          # disabled, disabled
tesseract --list-langs                           # deu, eng, fra, osd
```

### Mises à jour du système

Les mises à jour de sécurité de Debian et les versions correctives de PHP 8.4 (dépôt de PHP) s'installent seules chaque jour, sans redémarrage automatique. Le reste du système se met à jour à la main, une fois par mois :

```bash
sudo apt update && sudo apt full-upgrade
ls /var/run/reboot-required 2>/dev/null && sudo reboot
```

Vérification :

```bash
cat /etc/apt/apt.conf.d/20auto-upgrades /etc/apt/apt.conf.d/52maisonnee-php
sudo unattended-upgrade --dry-run --debug 2>&1 | grep -i 'allowed origins'
```

---

## 3. Sauvegarde de l'existant

**Sur le Pi**, le script de préparation garde tout ce qu'il remplace :

- une application déjà présente dans `/var/www/html` est déplacée dans `/var/www/html.ancienne-AAAAMMJJ` ; un retour reste possible (section 13) ;
- toute la configuration de nginx est copiée dans `/etc/maisonnee/sauvegarde-nginx` ;
- Apache et PHP-FPM 8.1, s'ils sont présents, sont arrêtés et désactivés, pas désinstallés.

**Sur le PC**, `preparer-paquet.sh --installation` sauvegarde la base et les tickets dans `var/deploiement/sauvegardes-pc` avant de toucher à la base (chiffrement des pièces jointes, copie).

Vérification :

```bash
ls -d /var/www/html.ancienne-*                       # sur le Pi
ls /etc/maisonnee/sauvegarde-nginx/sites-enabled     # sur le Pi : les sites nginx d'avant la préparation
ls var/deploiement/sauvegardes-pc                    # sur le PC, dans Git Bash
```

Une fois l'installation validée, la copie de l'application précédente peut être retirée :

```bash
sudo rm -rf /var/www/html.ancienne-AAAAMMJJ
```

---

## 4. Ce qu'il faut copier, et le `.env.local`

### Le `.env.local` du Pi

Le script de préparation l'écrit à partir du `.env.local` du PC. Il lit le fichier sans jamais afficher une valeur.

| Variables | Origine |
|---|---|
| `APP_SECRET`, `BANK_ENCRYPTION_KEY`, `DOCUMENT_ENCRYPTION_KEY`, `CLAUDE_API_KEY`, `ADMIN_ACCOUNT`, `APP_CURRENCY`, `CARE_DEFAULT_START`, `CARE_DEFAULT_END`, `CARE_DEFAULT_MEALS`, `MAILER_FROM`, `REGISTRATION_EMAIL_VERIFICATION_REQUIRED`, `EMAIL_VERIFICATION_GRACE_DAYS`, `MESSENGER_TRANSPORT_DSN` | Reprises du PC telles quelles. Une variable absente du PC garde la valeur par défaut de l'application |
| `APP_ENV=prod`, `APP_DEBUG=0`, `DATABASE_URL="sqlite:///%kernel.project_dir%/bdd/data.db"`, `DATABASE_SQLITE_WAL=1`, `LOCK_DSN=flock:///var/www/html/var/lock`, `TESSERACT_BINARY_PATH=/usr/bin/tesseract`, `TESSERACT_LANGUAGES=fra,deu`, `GHOSTSCRIPT_BINARY_PATH=/usr/bin/gs`, `MAILER_DSN=null://null`, `TRUSTED_PROXIES=`, `REGISTRATION_OPEN=0` | Imposées sur le Pi, quelle que soit la valeur du PC |
| Toute autre variable du PC | Non reprise ; seul son nom est affiché |

- La copie maîtresse est `/etc/maisonnee/env.local` (root:www-data, 640).
- `maisonnee-apres-copie` la recopie dans `/var/www/html/.env.local` (www-data, 600) à chaque passage, puis écrit `.env.local.php` (`composer dump-env prod`, www-data, 600).
- La copie du PC envoyée à côté du script est effacée par `shred -u`. Sur une carte SD, l'effacement physique n'est pas garanti (la carte répartit ses écritures) : le fichier est retiré, sans plus.

Pour changer une valeur plus tard :

```bash
sudo nano /etc/maisonnee/env.local
sudo maisonnee-apres-copie
```

Vérification : les trois empreintes (12 caractères) affichées par le Pi doivent être celles du PC. Le PC les affiche à la fin de `preparer-paquet.sh`, le Pi à l'étape 10 de `preparer-pi.sh` (écriture du `.env.local`) et à la fin de `maisonnee-apres-copie`.

### Le paquet préparé sur le PC

Dans Git Bash, à la racine du dépôt :

```bash
bash deploy/pc/preparer-paquet.sh --installation
```

Depuis PowerShell, `bash` lance WSL (`C:\Windows\System32\bash.exe`), où PHP et npm du PC sont introuvables : appelez Git Bash par son chemin.

```powershell
& 'C:\Program Files\Git\bin\bash.exe' deploy/pc/preparer-paquet.sh --installation
```

Le script :

1. vérifie PHP 8.4, npm et le `.env.local`, et qu'aucun Encore ne tourne (`encore dev --watch`, `dev-server`) ;
2. compile le front (`npm run build`) et vérifie que `public/build/manifest.json` vient d'être réécrit ;
3. (installation et remplacement de la base) contrôle les fichiers des tickets (`app:courses:ticket-files`) et s'arrête s'il en manque un dont la perte n'a pas été acceptée (`--accept-missing`) ou s'il est abîmé, puis sauvegarde la base du PC ;
4. (installation et remplacement de la base) chiffre les pièces jointes de la Banque encore en clair : essai d'abord, puis, s'il y en a, confirmation par OUI, chiffrement et nouvel essai qui doit trouver 0 ;
5. (installation et remplacement de la base) copie la base par `app:backup:database` (copie cohérente) avec les fichiers des tickets, puis contrôle son intégrité ; pour un remplacement, la base et les tickets vont dans `base-du-pc/` et non dans `bdd/` ;
6. assemble le code à partir d'une liste d'inclusion : `bin/console`, `config/`, `migrations/`, `public/` (avec `build/`, sans `bundles/` ni `var/`, un cache de tests), `src/`, `templates/`, `translations/`, `composer.json`, `composer.lock`, `symfony.lock`, `.env` ;
7. écrit `.maisonnee-paquet` (nom, mode, date, commit ; pour un remplacement de la base, les empreintes des deux clés de chiffrement) et `.maisonnee-empreintes` (SHA-256 de chaque fichier) ;
8. affiche le chemin du dossier, les empreintes des clés et la suite.

Ne partent jamais sur le Pi : `.env.local`, `vendor/`, `node_modules/`, `tests/`, `var/` ni `bin/phpunit`.

Le dossier produit est `var/deploiement/maisonnee-AAAAMMJJ-HHMM-installation/`.

### La copie

Dans FileZilla :

1. Transfert > Type de transfert > **Binaire**. En mode automatique, FileZilla convertirait les fins de ligne des fichiers PHP, Twig et YAML ; la vérification du Pi refuserait alors la copie.
2. À gauche, ouvrir le dossier produit ; à droite, `/var/www/html`.
3. Tout sélectionner à gauche, y compris `.env`, `.maisonnee-paquet` et `.maisonnee-empreintes`, puis Envoyer.
4. Lors d'une mise à jour, à la question sur les fichiers existants : Écraser, avec « Toujours utiliser cette action ».

Puis, sur le Pi :

```bash
sudo maisonnee-apres-copie
```

Vérification : la commande compare chaque fichier copié à son empreinte du PC et s'arrête sur la liste des fichiers manquants ou différents. Le message attendu est « Copie complète et identique au paquet du PC ».

---

## 5. Droits

Tout appartient à www-data. Le compte utilisateur, membre du groupe www-data, peut copier les mises à jour. `maisonnee-apres-copie` repose ces droits à chaque passage.

| Chemin | Propriétaire | Droits |
|---|---|---|
| `/var/www/html` et le code | www-data:www-data | dossiers 2775, fichiers 664 |
| `.env` | www-data:www-data | 660 |
| `.env.local`, `.env.local.php` | www-data:www-data | 600 |
| `bdd/` (base et tickets) | www-data:www-data | dossiers 2770, fichiers 660 |
| `var/`, `var/lock`, `var/log`, `var/sessions` | www-data:www-data | 2770 |
| `var/backups` | www-data:www-data | 700 (copies en 600) |
| `vendor/` | www-data:www-data | posés par Composer |
| `/etc/maisonnee/env.local` | root:www-data | 640 |
| `/etc/maisonnee/tls` | root | 700 (clés en 600) |

Vérification :

```bash
stat -c '%U:%G %a %n' /var/www/html /var/www/html/bdd /var/www/html/bdd/data.db \
  /var/www/html/.env.local /var/www/html/.env.local.php /var/www/html/var/backups /etc/maisonnee/env.local
```

---

## 6. Composer et contrôle du build

- Composer 2.9.5 est installé par la préparation (`COMPOSER_VERSION` dans `deploy/pi/preparer-pi.sh`).
- `maisonnee-apres-copie` lance, en tant que www-data :
  - `composer install --no-dev --optimize-autoloader --classmap-authoritative` ;
  - `composer check-platform-reqs --no-dev` (version de PHP et extensions) ;
  - `composer dump-env prod`.
- Le dossier de travail de Composer est `/var/lib/maisonnee/composer`.
- Le front est compilé sur le PC seulement : Node n'est pas nécessaire sur le Pi.
- Le build est contrôlé deux fois : sur le PC (`manifest.json` réécrit par la compilation), puis sur le Pi (`manifest.json` et `entrypoints.json` présents, et identiques à ceux du PC).

Vérification :

```bash
composer --version                                   # Composer version 2.9.5
sudo -u www-data env COMPOSER_HOME=/var/lib/maisonnee/composer \
  composer --working-dir=/var/www/html check-platform-reqs --no-dev
ls -l /var/www/html/public/build/manifest.json /var/www/html/public/build/entrypoints.json
```

---

## 7. Migrations et commandes ponctuelles

`maisonnee-apres-copie` sauvegarde la base (`app:backup:database`), puis lance `doctrine:migrations:migrate` et vérifie `doctrine:migrations:up-to-date`.

Commandes ponctuelles :

- `app:bank:encrypt-attachments` est lancée sur le PC par `preparer-paquet.sh --installation`, avant la copie de la base.
- `app:bank:relabel-installments` accentue le libellé des échéances de prêt écrites « Echeance pret ». Elle se lance sur le PC, après une sauvegarde, avant la préparation du paquet ; la base copiée en hérite.
- `app:courses:encrypt-texts` chiffre les textes des Courses. Sur une base du Pi où ils sont encore lisibles, `maisonnee-apres-copie` s'en charge (voir ci-dessous).
- Rien d'autre n'est à lancer sur le Pi.

**Chiffrement des textes des Courses et des notifications.** Le code et la base changent ensemble : le code qui lit ces textes chiffrés et la base convertie vont dans la même mise à jour. `maisonnee-apres-copie` fait tout, dans cet ordre :

1. sauvegarde de la base ;
2. migrations ; celles qui retirent les colonnes lisibles refusent tant que ces colonnes ont un contenu, et le message de refus s'affiche : c'est attendu, deux fois au plus (les Courses, puis les notifications) ;
3. `app:courses:encrypt-texts --clear-readable` : chiffre, relit chaque valeur, puis vide les colonnes lisibles ; au moindre écart, tout est annulé et la commande s'arrête ;
4. reprise des migrations, qui retirent les colonnes (les étapes 3 et 4 sont refaites pour les notifications) ;
5. réécriture du fichier de la base (`VACUUM`), parce que les anciens textes y restent dans des pages libres. Cette étape est refaite à chaque passage de `maisonnee-apres-copie` : si une mise à jour a été coupée juste avant elle, relancer la commande finit le travail.

À savoir :

- La commande installée sur le Pi doit être celle de cette version : la réinstaller **avant** la mise à jour (section 14, « Si `deploy/pi/apres-copie.sh` a changé »). L'ancienne s'arrêterait sur le refus de l'étape 2, tâches planifiées suspendues.
- La clé `BANK_ENCRYPTION_KEY` du Pi doit être celle qui a chiffré sa base ; elle ne change pas à cette occasion.
- Une base qui n'a encore aucune valeur chiffrée (version sans chiffrement) arrête l'étape 3 : la clé ne peut pas y être prouvée. Vérifier que `BANK_ENCRYPTION_KEY` est la clé à garder et qu'elle est notée hors du Pi, lancer une seule fois la commande ci-dessous, puis relancer `maisonnee-apres-copie`, qui reprend les migrations et les tâches planifiées :

  ```bash
  sudo -u www-data php8.4 /var/www/html/bin/console app:courses:encrypt-texts --clear-readable --first-encryption --env=prod
  ```

- Ces migrations ne se défont pas : revenir à la version précédente demande de restaurer aussi la base sauvegardée juste avant (section 13).
- Les sauvegardes antérieures, dans `var/backups` et ailleurs, gardent les textes lisibles. Rien ne les supprime à votre place.

Si la réécriture du fichier a échoué, la relancer :

```bash
sudo -u www-data php8.4 /var/www/html/bin/console dbal:run-sql 'VACUUM' --env=prod
sudo -u www-data php8.4 /var/www/html/bin/console dbal:run-sql 'PRAGMA wal_checkpoint(TRUNCATE)' --env=prod
```

Vérification :

```bash
sudo -u www-data php8.4 /var/www/html/bin/console doctrine:migrations:up-to-date --env=prod
sudo -u www-data php8.4 /var/www/html/bin/console app:bank:encrypt-attachments --dry-run --env=prod
# Essai : 0 pièce(s) jointe(s) à chiffrer ...
sudo -u www-data php8.4 /var/www/html/bin/console app:courses:encrypt-texts --dry-run --env=prod
# Fichier de la base : aucun ancien texte des Courses ni des notifications ne s'y lit (... textes différents cherchés).
# Essai, rien n'a été enregistré : 0 valeur(s) à écrire. ...
```

La dernière commande cherche chaque texte des Courses dans le fichier de la base. Si elle affiche « … ancien(s) texte(s) des Courses ou des notifications se lisent encore dans le fichier de la base », la réécriture n'a pas eu lieu : lancer les deux commandes ci-dessus (`VACUUM`, puis `PRAGMA wal_checkpoint(TRUNCATE)`), puis refaire la vérification. Elle écrit pour cela une copie temporaire de la base dans le dossier temporaire du système, effacée aussitôt.

---

## 8. Cache

`maisonnee-apres-copie` :

- supprime `var/cache/prod` avant Composer, parce que le cache d'une version précédente peut désigner des classes disparues ;
- refait le cache (`cache:clear`) après les migrations ;
- recharge PHP-FPM (`reload`), ce qui vide OPcache sans couper une lecture de ticket en cours.

Avec OPcache réglé pour ne pas revérifier les fichiers, un fichier modifié à la main n'est pris en compte qu'après ce rechargement. Le plus simple est de relancer `sudo maisonnee-apres-copie`.

Vérification :

```bash
sudo -u www-data php8.4 /var/www/html/bin/console about --env=prod | grep -E 'Environment|Debug'
# Environment prod / Debug false
```

---

## 9. Serveur web, PHP-FPM et OPcache

**nginx** sert seul l'application (`/etc/nginx/sites-available/maisonnee`) :

- HTTPS sur 443, pour `maisonnee.local` et l'adresse du Pi seulement ; tout autre nom est refusé sans réponse (444) ;
- sur 80 : la page du certificat d'autorité (`http://<adresse-du-pi>/`), et un renvoi vers HTTPS pour tout le reste ;
- seul `public/index.php` est exécuté ; les fichiers commençant par un point ne sont jamais servis ;
- `client_max_body_size 25m` et `fastcgi_read_timeout 400s` ;
- compression gzip ; cache d'un an pour `/build/` ; `no-cache` pour `/sw.js` et `/manifest.webmanifest` ;
- les adresses `/calendar/feed/` ne sont pas écrites dans le journal d'accès (leur jeton est secret) ;
- le journal d'accès (`/var/log/nginx/access.log`, format `maisonnee`) note les adresses sans ce qui suit le « ? » (commune, position, recherche), sans la page d'où l'on vient et sans les codes-barres lus ; le journal des erreurs (`/var/log/nginx/error.log`) garde l'adresse complète d'une demande qui a échoué ;
- pas de HSTS.

**PHP-FPM 8.4** (`/etc/php/8.4/fpm/conf.d/99-maisonnee.ini`) :

- `date.timezone = Europe/Paris` (aussi pour la console) ;
- `memory_limit = 256M` ;
- `upload_max_filesize = 20M`, `post_max_size = 25M` ;
- `max_input_vars = 5000` (champs lus par envoi) ;
- OPcache : `validate_timestamps = 0`, 128 Mo, 20 000 fichiers.

`max_execution_time` reste à 30 s : l'application relève elle-même la limite pour la lecture d'un ticket. `pm.max_children` reste à 5.

Vérification :

```bash
sudo nginx -t
curl -s -o /dev/null -w '%{http_code}\n' http://<adresse-du-pi>/                     # 200 (page du certificat)
curl -s -o /dev/null -w '%{http_code}\n' http://<adresse-du-pi>/login                # 301 (vers https)
curl -s -o /dev/null -w '%{http_code}\n' --cacert /etc/maisonnee/tls/ca.crt https://<adresse-du-pi>/login   # 200
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: autre.example' http://127.0.0.1/  # 000 (refusé)
sudo php-fpm8.4 -i | grep -E '^(memory_limit|upload_max_filesize|post_max_size|max_input_vars|opcache.validate_timestamps|date.timezone) '
```

---

## 10. Tâches planifiées

La table cron de www-data est écrite par `maisonnee-apres-copie` à partir de `/etc/maisonnee/crontab-www-data`.

| Heure | Commande | Journal |
|---|---|---|
| 3 h 30 | `app:backup:database` (avec `umask 077`) | `var/log/backup.log` |
| 6 h 10 | `app:bank:generate` | `var/log/bank-generate.log` |
| 6 h 20 | `app:kidcare:generate` | `var/log/kidcare-generate.log` |
| toutes les 5 min | `app:courses:read` | `var/log/courses-read.log` |
| chaque minute | `app:courses:work --quiet` | `var/log/courses-work.log` |

- Toutes les lignes appellent `php8.4` avec `--env=prod`.
- Chaque ligne commence par `test -e /etc/maisonnee/taches-actives &&`. `maisonnee-apres-copie --pause` retire ce fichier pendant une mise à jour ; `maisonnee-apres-copie` le remet.
- Ces cinq journaux tournent chaque mois ; 6 mois sont gardés, compressés (`/etc/logrotate.d/maisonnee`).
- Le journal de l'application (`var/log/prod-AAAA-MM-JJ.log`) garde 14 jours.

Pour changer une tâche, modifier le fichier, puis l'installer. Une modification faite par `crontab -e` serait perdue au passage suivant de `maisonnee-apres-copie`, et relancer `preparer-pi.sh` réécrit le fichier.

```bash
sudo nano /etc/maisonnee/crontab-www-data
sudo crontab -u www-data /etc/maisonnee/crontab-www-data
```

Vérification (le lendemain de l'installation pour les deux dernières lignes) :

```bash
sudo crontab -u www-data -l | grep -c 'bin/console'     # 5
ls -l /etc/maisonnee/taches-actives                       # présent : tâches actives
sudo tail -n 5 /var/www/html/var/log/backup.log
sudo ls -lt /var/www/html/var/backups | head -n 5
```

**Sauvegardes** : elles restent sur la carte SD, comme la base. Si la carte meurt, base, tickets et copies disparaissent ensemble. De temps en temps, copiez `/var/www/html/var/backups` sur le PC avec FileZilla.

---

## 11. HTTPS et pare-feu

### Le certificat

| Élément | Durée | Fichier |
|---|---|---|
| Autorité locale « Maisonnée - autorité locale », limitée à `maisonnee.local` et à l'adresse du Pi (même volée, sa clé ne peut signer pour aucun autre site) | 10 ans | `/etc/maisonnee/tls/ca.crt` |
| Certificat du site, pour `maisonnee.local` et l'adresse du Pi | 2 ans | `/etc/maisonnee/tls/site.crt` |

Le certificat du site se renouvelle sans rien changer sur les appareils :

```bash
sudo openssl x509 -enddate -noout -in /etc/maisonnee/tls/site.crt   # date de fin
sudo maisonnee-certificat                 # renouvelle s'il reste moins de 60 jours
sudo maisonnee-certificat --renouveler    # renouvelle maintenant
```

Le renouvellement n'est pas automatique : notez la date de fin (deux ans après l'installation).

### Installer l'autorité sur chaque appareil

Une seule fois par appareil. Ouvrir `http://<adresse-du-pi>/`, puis « Télécharger le certificat d'autorité ». La page affiche aussi les empreintes de l'autorité ; le script de préparation les affiche dans son bilan.

**Android (Chrome)**

1. Paramètres > Sécurité (ou Sécurité et confidentialité) > Chiffrement et identifiants (parfois sous « Autres paramètres de sécurité ») > Installer un certificat > **Certificat CA**. Le chemin varie selon le téléphone ; la recherche des Paramètres trouve « certificat CA ».
2. Accepter l'avertissement (« Installer quand même »), puis choisir `maisonnee-ca.crt` dans les téléchargements.
3. Vérifier : Paramètres > … > Identifiants de confiance > onglet Utilisateur : « Maisonnée - autorité locale ».
4. Fermer complètement Chrome, puis ouvrir `https://<adresse-du-pi>/` : le cadenas apparaît sans avertissement.

**Windows (Chrome et Edge, qui utilisent le magasin de Windows)**

1. Ouvrir le fichier téléchargé, puis « Installer le certificat… ».
2. Emplacement : Utilisateur actuel.
3. « Placer tous les certificats dans le magasin suivant » > Parcourir > **Autorités de certification racines de confiance**.
4. Terminer. Windows affiche l'empreinte (SHA-1) : elle doit être celle de la page. Répondre Oui.
5. Fermer et rouvrir Chrome et Edge, puis ouvrir `https://maisonnee.local/`.

### Quelle adresse utiliser

- Windows résout `maisonnee.local`. Si un téléphone n'ouvre pas `https://maisonnee.local/`, utilisez `https://<adresse-du-pi>/` sur ce téléphone.
- Pour le navigateur, ce sont deux sites distincts : connexion, application installée et données hors ligne sont séparées. Choisissez une adresse par appareil et gardez-la.
- La synchronisation bancaire demande une adresse unique (section 12).

### Le pare-feu

ufw refuse tout ce qui entre, sauf depuis le réseau local du Pi (le /24 de son adresse) :

- 22/tcp (SSH), 80/tcp (page du certificat, renvoi), 443/tcp (application) ;
- 5353/udp (mDNS, pour `maisonnee.local`).

Les autres ports sont fermés. Un appareil d'un autre réseau (Wi-Fi invité, par exemple) n'atteint pas le Pi.

Vérification :

```bash
sudo ufw status verbose
avahi-resolve -4 -n maisonnee.local          # maisonnee.local <adresse-du-pi>
```

---

## 12. Vérifications après l'installation

À la fin, `maisonnee-apres-copie` vérifie seul :

- l'application en production, sans débogage ;
- `https://maisonnee.local/login` et `https://<adresse-du-pi>/login` : réponse 200, cookies Secure ;
- la page du certificat ;
- Tesseract : chaque langue de `TESSERACT_LANGUAGES` installée (`fra` et `deu`) ;
- la base intègre, en mode WAL ;
- les migrations à jour.

Il affiche aussi les empreintes des clés.

À faire ensuite, dans l'ordre :

1. **Empreintes** : comparer les trois empreintes du Pi à celles du PC. Une seule différence : ne rien saisir, et reprendre la section 4.
2. **Connexion** : se connecter avec son compte sur chaque appareil.
3. **Seconde étape (code à 6 chiffres)** : Compte et sécurité (`/account`) > seconde étape. Scanner le code avec l'application d'authentification, puis garder les codes de secours hors du Pi. L'horloge du Pi doit être juste (`timedatectl` : « System clock synchronized: yes »).
4. **Administration** : si le login du compte est dans `ADMIN_ACCOUNT`, `/admin` s'ouvre après une connexion complète (mot de passe et code).
5. **Essais** :
   - ouvrir l'accueil, la Banque, la partie Nounou et les Courses ;
   - envoyer la photo d'un ticket : la lecture se fait à part (journal `var/log/courses-work.log`) ;
   - installer l'application sur le téléphone (menu de Chrome > Installer l'application, ou Ajouter à l'écran d'accueil).
6. **Synchronisation bancaire** (facultative) :
   - choisir une adresse (`https://maisonnee.local` ou `https://<adresse-du-pi>`) ;
   - inscrire `https://<adresse>/bank/sync/callback` dans le tableau de bord Enable Banking ;
   - ouvrir l'application par cette adresse pour synchroniser.
7. **Le lendemain** : vérifier les journaux des tâches (section 10).
8. **PC** : ne plus saisir dans l'application du PC. Après l'installation, la base de référence est celle du Pi ; une mise à jour ne recopie jamais la base.

Journal de l'application, en cas d'erreur :

```bash
sudo tail -n 50 /var/www/html/var/log/prod-$(date +%F).log
```

---

## 13. Retour arrière

### Revenir à l'installation précédente (avant validation)

```bash
sudo crontab -u www-data -r
sudo systemctl disable --now php8.4-fpm
sudo rm /etc/nginx/sites-enabled/maisonnee
sudo cp -a /etc/maisonnee/sauvegarde-nginx/sites-enabled/. /etc/nginx/sites-enabled/
sudo mv /var/www/html /var/www/html.nouvelle-$(date +%Y%m%d)
sudo mv /var/www/html.ancienne-AAAAMMJJ /var/www/html
sudo update-alternatives --set php /usr/bin/php8.1
sudo systemctl enable --now php8.1-fpm apache2
sudo nginx -t && sudo systemctl reload nginx
```

Ces commandes rétablissent la configuration d'avant la préparation : sites nginx sauvegardés, ancien dossier `/var/www/html`, PHP 8.1 par défaut, Apache et PHP-FPM 8.1 relancés.

Vérification : `curl -sI http://<adresse-du-pi>/` répond par l'application précédente.

Le pare-feu, le nom `maisonnee` et PHP 8.4 restent en place ; seuls les ports ouverts par le pare-feu restent joignables.

### Restaurer une sauvegarde de la base

```bash
sudo maisonnee-apres-copie --pause        # suspend les tâches, attend, sauvegarde l'état actuel
sudo systemctl stop php8.4-fpm
cd /var/www/html
sudo ls -1 var/backups/ | grep '^data-'  # choisir la copie (data-AAAAMMJJ-HHMMSS.db)
sudo -u www-data cp var/backups/data-AAAAMMJJ-HHMMSS.db bdd/data.db.restauree
sudo -u www-data sqlite3 bdd/data.db.restauree 'PRAGMA integrity_check;'   # ok
sudo rm -f bdd/data.db-wal bdd/data.db-shm
sudo -u www-data mv bdd/data.db.restauree bdd/data.db
sudo maisonnee-apres-copie                # sauvegarde, migre si besoin, redémarre PHP-FPM, reprend les tâches
```

- Les fichiers `-wal` et `-shm` de la base remplacée doivent être retirés **avant** de mettre la copie en place ; sinon SQLite les appliquerait à la copie.
- Tout ce qui a été saisi après la copie choisie est perdu.
- Si `bdd/tickets` a été perdu, les fichiers des tickets sont dans les sauvegardes (aucun n'y est jamais retiré) :

```bash
sudo -u www-data sh -c 'mkdir -p /var/www/html/bdd/tickets && cp -n /var/www/html/var/backups/tickets/* /var/www/html/bdd/tickets/'
```

Une copie de la base n'est lisible qu'avec les mêmes trois secrets.

### Revenir à la version précédente après une mise à jour

Chaque `maisonnee-apres-copie --pause` archive le code en place, avec `vendor/`, dans `var/backups/code-AAAAMMJJ-HHMMSS.tar.gz` (les trois plus récentes sont gardées).

```bash
sudo maisonnee-apres-copie --pause        # archive aussi la version à abandonner
sudo systemctl stop php8.4-fpm
cd /var/www/html
sudo ls -1 var/backups/ | grep '^code-'   # choisir l'archive faite JUSTE AVANT la mise à jour à abandonner
sudo rm -rf bin config migrations public src templates translations vendor \
  composer.json composer.lock symfony.lock .env .maisonnee-paquet .maisonnee-empreintes
sudo tar -xzf var/backups/code-AAAAMMJJ-HHMMSS.tar.gz
```

Si la mise à jour abandonnée avait des migrations, restaurez aussi la base sauvegardée juste avant elle : section précédente, à partir de `sudo -u www-data cp`. Sinon :

```bash
sudo maisonnee-apres-copie
```

---

## 14. Mise à jour (procédure courte)

1. Sur le PC, dans Git Bash à la racine du dépôt :

   ```bash
   bash deploy/pc/preparer-paquet.sh --mise-a-jour
   ```

   Depuis PowerShell : `& 'C:\Program Files\Git\bin\bash.exe' deploy/pc/preparer-paquet.sh --mise-a-jour`.

   Le paquet ne contient que le code : la base de référence est celle du Pi.
2. Sur le Pi :

   ```bash
   sudo maisonnee-apres-copie --pause
   ```

   La commande suspend les tâches planifiées, attend la fin d'une lecture de ticket en cours, puis sauvegarde la base et le code.
3. FileZilla, en transfert binaire : copier tout le contenu du paquet dans `/var/www/html`, en écrasant.
4. Sur le Pi :

   ```bash
   sudo maisonnee-apres-copie
   ```

5. Vérifier la fin du message (« Mise à jour en service »), puis ouvrir l'application.

Bon à savoir :

- Les fichiers d'une version précédente qui ne font plus partie du code sont mis de côté dans `var/ancien-code/AAAAMMJJ-HHMMSS/`. On peut les supprimer après vérification.
- `maisonnee-apres-copie` refuse un paquet d'**installation** une fois le Pi en service, car sa base aurait remplacé celle du Pi. Il indique alors la sauvegarde à restaurer. Pour remplacer volontairement la base du Pi par celle du PC : section 15.
- **Si `deploy/pi/apres-copie.sh` a changé dans le dépôt** : avant l'étape 2, le copier dans `~/maisonnee/`, puis l'installer avec l'adresse du Pi :

  ```bash
  sudo install -m 755 ~/maisonnee/apres-copie.sh /usr/local/sbin/maisonnee-apres-copie
  sudo sed -i 's/^IP_PI=""$/IP_PI="<adresse-du-pi>"/' /usr/local/sbin/maisonnee-apres-copie
  grep -n '^IP_PI=' /usr/local/sbin/maisonnee-apres-copie    # IP_PI="<adresse-du-pi>"
  ```

- **Si `deploy/pi/preparer-pi.sh` a changé** : renseigner `IP_PI` dans la nouvelle copie (section 2), puis le relancer, sans `.env.local` à côté de lui. Il garde alors `/etc/maisonnee/env.local`, et réécrit la configuration de nginx (c'est ainsi qu'un Pi déjà installé reçoit le format du journal d'accès, section 9). Les anciens journaux (`/var/log/nginx/access.log*`) gardent les adresses complètes jusqu'à leur rotation. Contrôle, après avoir ouvert quelques pages :

  ```bash
  grep -c 'access.log maisonnee' /etc/nginx/sites-available/maisonnee    # 4
  sudo tail -n 20 /var/log/nginx/access.log    # aucun « ? » dans les adresses
  ```

- Relancer `sudo maisonnee-apres-copie` sans rien copier est sans risque : par exemple après avoir changé `/etc/maisonnee/env.local`.

---

## 15. Remplacer la base du Pi par celle du PC

À utiliser quand le Pi est en service mais que le travail a continué sur le PC, à partir d'une copie de la base du Pi : la base du PC doit redevenir celle du Pi. Un paquet d'installation est refusé sur un Pi en service, et un paquet de mise à jour ne contient pas la base : ce cas a son propre paquet.

Ce qui a été saisi sur le Pi depuis la copie de sa base n'est pas dans la base du PC : après le remplacement, l'application ne le montre plus. La base du Pi et ses fichiers restent dans `var/backups` ; rien n'est supprimé.

### Avant de commencer

1. Ne plus rien saisir sur le Pi.
2. Copier dans `~/maisonnee/` du Pi, en transfert binaire : `deploy/pi/preparer-pi.sh` et `deploy/pi/apres-copie.sh` de cette version et, si une valeur du `.env.local` du PC a changé depuis la préparation du Pi, ce `.env.local`.
3. Sur le Pi, renseigner l'adresse du Pi puis relancer la préparation (section 2) :

   ```bash
   sed -i 's/^IP_PI=""$/IP_PI="<adresse-du-pi>"/' ~/maisonnee/preparer-pi.sh
   sudo bash ~/maisonnee/preparer-pi.sh --essai
   sudo bash ~/maisonnee/preparer-pi.sh
   ```

   La préparation garde ce qui existe (dossier de l'application, autorité et certificat), installe les paquets qui manquent (dont `tesseract-ocr-deu`), réécrit les réglages de PHP et de nginx, refait `/etc/maisonnee/env.local` quand le `.env.local` du PC est à côté d'elle, et installe la commande `maisonnee-apres-copie` de cette version. L'ancienne commande refuserait le paquet (« Mode du paquet inconnu »).
4. Redémarrer le Pi si la préparation le demande.

### Le remplacement

1. Sur le PC, dans Git Bash à la racine du dépôt :

   ```bash
   bash deploy/pc/preparer-paquet.sh --remplacement-base
   ```

   Depuis PowerShell : `& 'C:\Program Files\Git\bin\bash.exe' deploy/pc/preparer-paquet.sh --remplacement-base`.

   Le dossier produit est `var/deploiement/maisonnee-AAAAMMJJ-HHMM-remplacement-base/`. Il contient le code, et dans `base-du-pc/` la base du PC et ses fichiers de tickets. À partir de ce moment, ne plus rien saisir sur le PC : ce qui y serait saisi ne serait pas sur le Pi.
2. Sur le Pi :

   ```bash
   sudo maisonnee-apres-copie --pause
   ```

3. FileZilla, en transfert binaire : copier tout le contenu du paquet dans `/var/www/html`, en écrasant (fichiers commençant par un point et dossier `base-du-pc` compris).
4. Sur le Pi :

   ```bash
   sudo maisonnee-apres-copie
   ```

   La commande, dans cet ordre :

   - vérifie que la copie est complète et identique au paquet, base du PC comprise ;
   - compare les empreintes de `BANK_ENCRYPTION_KEY` et de `DOCUMENT_ENCRYPTION_KEY` du Pi à celles du PC, et s'arrête si elles diffèrent : une base chiffrée avec d'autres clés serait illisible ;
   - contrôle l'intégrité de la base du PC ;
   - affiche, pour chacune des deux bases, la dernière connexion et la dernière action de Banque journalisée, puis demande de taper `OUI` ;
   - suspend les tâches planifiées et arrête PHP-FPM ;
   - copie la base du Pi dans `var/backups/base-du-pi-avant-remplacement-AAAAMMJJ-HHMMSS.db` (hors de la rotation des sauvegardes de chaque nuit) et contrôle cette copie ;
   - met la base du PC à la place de celle du Pi ;
   - déplace les fichiers de tickets et les photos d'étiquettes du Pi dans `var/backups/fichiers-du-pi-avant-remplacement-AAAAMMJJ-HHMMSS/`, puis met en place les fichiers de tickets du PC ;
   - continue comme pour une mise à jour : droits, dépendances, sauvegarde, migrations, cache, PHP-FPM, tâches planifiées, vérifications.
5. Vérifier la fin du message (« La base du PC est en service sur le Pi »), comparer les trois empreintes affichées avec celles du PC, puis ouvrir l'application. La référence est de nouveau la base du Pi : les mises à jour suivantes se font par la section 14.

Bon à savoir :

- Tant que `OUI` n'a pas été tapé, la base du Pi est inchangée.
- Une commande coupée pendant le remplacement se relance : elle reprend à l'étape où elle s'était arrêtée, sans refaire les précédentes (repère `/etc/maisonnee/remplacement-de-base`). PHP-FPM reste arrêté jusque-là, et l'application ne répond pas.
- Revenir à la base du Pi d'avant : section 13, « Restaurer une sauvegarde de la base », avec `var/backups/base-du-pi-avant-remplacement-….db`, et remettre ses fichiers depuis `var/backups/fichiers-du-pi-avant-remplacement-…/tickets` dans `bdd/tickets`. `maisonnee-apres-copie`, lancée à la fin de cette procédure, migre alors cette base comme lors d'une mise à jour (section 7).
- Les sauvegardes du Pi faites avant le chiffrement des textes des Courses et des notifications gardent ces textes lisibles (section 7). Rien ne les supprime à votre place.
- Les images de tickets mises de côté sur le PC par `app:courses:ticket-files --restore-images … --apply` (`var/images-de-tickets-remplacees/`) ne font pas partie du paquet.

---

## Annexe : ce que la préparation installe sur le Pi

| Chemin | Contenu |
|---|---|
| `/usr/local/sbin/maisonnee-apres-copie` | `deploy/pi/apres-copie.sh` |
| `/usr/local/sbin/maisonnee-certificat` | Création et renouvellement du certificat |
| `/etc/maisonnee/env.local` | `.env.local` maître du Pi |
| `/etc/maisonnee/crontab-www-data` | Tâches planifiées de www-data |
| `/etc/maisonnee/taches-actives` | Présent quand les tâches sont actives |
| `/etc/maisonnee/tls/`, `/etc/maisonnee/http/` | Autorité, certificat du site, page du certificat |
| `/etc/maisonnee/sauvegarde-nginx/` | Configuration de nginx avant la préparation |
| `/etc/maisonnee/preparation-terminee`, `dossier-prepare`, `installation-faite`, `paquet-verifie`, `remplacement-de-base`, `historique-mises-en-service` | Repères des scripts |
| `/etc/nginx/sites-available/maisonnee` | Site nginx |
| `/etc/php/8.4/fpm/conf.d/99-maisonnee.ini`, `/etc/php/8.4/cli/conf.d/99-maisonnee.ini` | Réglages de PHP 8.4 |
| `/etc/logrotate.d/maisonnee` | Rotation des journaux des tâches |
| `/etc/apt/apt.conf.d/20auto-upgrades`, `52maisonnee-php` | Mises à jour automatiques |
| `/var/lib/maisonnee/composer` | Dossier de travail de Composer pour www-data |
| `/var/log/maisonnee-preparation.log`, `/var/log/maisonnee-apres-copie.log` | Journaux des scripts |
