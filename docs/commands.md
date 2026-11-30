Commandes à exécuter pour appliquer la mise à jour :

sudo usermod -aG www-data marco
sudo chgrp -R www-data /var/www/html
sudo chmod -R g+rwX /var/www/html
sudo find /var/www/html -type d -exec chmod g+s {} \;

Réaliser la compile des fichiers
Installer les mises à jour et compiler

sudo composer u
sudo npm i
sudo npm run build

Vider le dossier temporaire

sudo rm -R /var/www/html/var/log/*
sudo rm -R /var/www/html/var/cache/prod/*

Remettre les droits corrects partout

sudo chown -R www-data:www-data /var/www/html

sudo find /var/www/html/var -type d -exec chmod 2775 {} \;
sudo find /var/www/html/var -type f -exec chmod 664 {} \;
sudo chmod +x /var/www/html/bin/console
sudo chmod +x /var/www/html/bin/phpunit
sudo chmod +x /var/www/html/bin/migrate-old-database.php

Mettre la base à jour (après chaque mise à jour du code)

sudo -u www-data php /var/www/html/bin/console doctrine:migrations:migrate --no-interaction --env=prod

Tâche quotidienne du module Bank

Une fois par jour, cette commande génère les occurrences des récurrences et les échéances de prêt,
passe en « réelles » les opérations prévues arrivées à leur date et crée les alertes « à vérifier ».
L'ouverture du tableau de bord fait la même chose en secours, mais ne doit plus être le seul déclencheur.

sudo -u www-data php /var/www/html/bin/console app:bank:generate --env=prod

Planification sur le Raspberry Pi (tous les jours à 6 h 10), avec la table cron de www-data :

sudo crontab -u www-data -e

puis ajouter la ligne :

10 6 * * * php /var/www/html/bin/console app:bank:generate --env=prod >> /var/www/html/var/log/bank-generate.log 2>&1

Vérifier que la tâche est enregistrée et relire son journal :

sudo crontab -u www-data -l
tail -n 20 /var/www/html/var/log/bank-generate.log

Tâche quotidienne de la partie Nounou

Une fois par jour, cette commande passe en « réalisées » les gardes terminées, prépare les semaines à venir
des nounous réglées en « semaines fixes », crée les notifications de garde (une seule fois par événement)
et tient à jour la copie du calendrier scolaire (une fois par mois ; sans connexion, la copie en place
continue de servir). Relancée le même jour, elle ne crée rien en double.

sudo -u www-data php /var/www/html/bin/console app:kidcare:generate --env=prod

Planification (tous les jours à 6 h 20), dans la même table cron que la tâche Bank :

20 6 * * * php /var/www/html/bin/console app:kidcare:generate --env=prod >> /var/www/html/var/log/kidcare-generate.log 2>&1

Le calendrier scolaire vient de https://data.education.gouv.fr : seule la zone (A, B ou C) est transmise.

Remise d'aplomb des paiements de garde (à la demande)

Recalcule chaque mois de chaque nounou et reporte en reliquat les écarts entre dû et versé des mois soldés.
Déjà passée sur la base ; à relancer seulement après une reprise de données faite hors de l'application.

sudo -u www-data php /var/www/html/bin/console app:kidcare:ledger --env=prod

Sauvegarde quotidienne de la base

Toute la comptabilité tient dans un seul fichier. Cette commande en écrit une copie datée dans
var/backups et ne garde que les plus récentes (30 par défaut). La copie est faite par SQLite lui-même :
elle est cohérente même si l'application écrit au même moment.

sudo -u www-data php /var/www/html/bin/console app:backup:database --env=prod --keep=30

Pour écrire les sauvegardes ailleurs (une clé USB montée, par exemple) :

sudo -u www-data php /var/www/html/bin/console app:backup:database --env=prod --dir=/mnt/sauvegarde/kidcare

Planification (tous les jours à 3 h 30), dans la même table cron que la tâche Bank :

30 3 * * * php /var/www/html/bin/console app:backup:database --env=prod >> /var/www/html/var/log/backup.log 2>&1

Une sauvegarde gardée sur la même carte SD que la base ne protège pas d'une panne de la carte :
recopie régulièrement var/backups sur un autre support.

Fichiers de travail des imports

Le temps de l'aperçu, un fichier importé ou un relevé synchronisé est gardé dans var/bank_incoming.
Il est effacé à l'intégration, et au bout d'un jour s'il est abandonné. Le dossier doit être accessible
en écriture à www-data (c'est le cas avec les droits posés plus haut sur var).

Synchronisation bancaire (facultative)

Le réglage se fait dans l'application : Banque > Outils > Synchronisation bancaire. L'adresse de retour à
déclarer chez Enable Banking y est affichée ; elle dépend de l'adresse à laquelle tu ouvres l'application.
Le Raspberry Pi doit pouvoir joindre https://api.enablebanking.com.

Courses : lecture des tickets

La lecture d'une photo ou d'un scan se fait sur la machine, avec Tesseract (français et allemand) et
Ghostscript (pour un PDF scanné). L'allègement des images demande l'extension GD de PHP. Une photo
HEIC (iPhone) demande en plus un outil de conversion. Sur le Raspberry Pi :

sudo apt install tesseract-ocr tesseract-ocr-fra tesseract-ocr-deu ghostscript php-gd libheif-examples
sudo systemctl restart apache2

Le nom exact du paquet GD dépend de la version de PHP installée (php8.1-gd, par exemple).
Vérifier ensuite que les outils répondent, puis reporter leur chemin dans .env.local
(TESSERACT_BINARY_PATH, GHOSTSCRIPT_BINARY_PATH ; TESSERACT_LANGUAGES=fra suffit, l'allemand est
ajouté tout seul quand il est installé) :

which tesseract gs heif-convert
tesseract --list-langs

Après l'envoi d'une photo ou d'un scan, la page répond tout de suite et la lecture se fait à part
(commande ci-dessous, lancée par l'application). Si ce lancement n'est pas possible sur le serveur, le
ticket est lu pendant l'envoi, comme avant. Pour rattraper un ticket resté « en cours de lecture »,
la commande peut aussi tourner dans la table cron de www-data, toutes les cinq minutes :

sudo -u www-data php /var/www/html/bin/console app:courses:read --env=prod

*/5 * * * * php /var/www/html/bin/console app:courses:read --env=prod >> /var/www/html/var/log/courses-read.log 2>&1

Courses : charger un dossier de tickets, rattacher les catégories

Charger d'un coup tous les tickets d'un dossier et de ses sous-dossiers (PDF, images, TXT, DOCX), comme
s'ils étaient envoyés un par un depuis l'application. Avec --confirm-sure, les tickets sûrs sont
confirmés sans relecture quel que soit le réglage ; sans l'option, le réglage de Courses > Réglages
décide. Les fichiers ne sont ni déplacés ni modifiés ; un dossier lancé deux fois est chargé deux fois
(les seconds tickets sont alors signalés « doublon possible » et restent à relire). --only=texte ne
charge que les fichiers dont le nom contient ce texte. Sauvegarder la base avant.

php bin/console app:backup:database
php bin/console app:courses:import-folder /chemin/des/tickets --confirm-sure --env=prod

Retenter la confirmation sans relecture des tickets à relire (même effet que le bouton « Revérifier les
tickets à relire ») : après un import d'opérations dans la Banque, l'archivage d'un doublon, ou l'arrivée
du second ticket d'une opération partagée. --archive=identifiant archive d'abord un ticket (option
répétable) :

php bin/console app:courses:confirm-sure --env=prod

Sur une base créée avant décembre 2026, rattacher une fois les catégories de Courses à leur catégorie de
la Banque (hygiène, animaux, vêtements... au lieu de tout envoyer dans « Alimentation ») ; les catégories
de la Banque qui manquent sont créées. Sans effet la seconde fois :

php bin/console app:courses:remap-categories --env=prod

Courses : lecture par Claude (facultative)

Poser la clé de l'API Anthropic dans .env.local, sur une ligne, sans guillemets :

CLAUDE_API_KEY=...

Sans cette ligne, la lecture par Claude reste éteinte et rien ne part chez Anthropic. Le modèle, la
lecture automatique et le plafond mensuel se règlent dans l'application : Courses > Outils > Réglages.
Le Raspberry Pi doit pouvoir joindre https://api.anthropic.com.

Courses : services ouverts (à la demande seulement)

Magasins du secteur, prix publics, nom allemand et code-barres passent par ces adresses, que le
Raspberry Pi doit pouvoir joindre : nominatim.openstreetmap.org, overpass-api.de,
prices.openfoodfacts.org, world.openfoodfacts.org, search.openfoodfacts.org.

Contrôles avant mise en production

php bin/phpunit
php vendor/bin/phpstan analyse
php vendor/bin/phpstan analyse -c phpstan-bank.neon
npx playwright test
