Installation et mises à jour sur le Raspberry Pi

Tout est décrit dans docs/installation-raspberry-pi.md : préparation du Pi (deploy/pi/preparer-pi.sh),
paquet préparé sur le PC (deploy/pc/preparer-paquet.sh) et mise en service après chaque copie
(sudo maisonnee-apres-copie). Ne pas lancer « composer u », « npm i » ni « npm run build » sur le Pi.

Mise à jour, en bref :

bash deploy/pc/preparer-paquet.sh --mise-a-jour      (sur le PC, dans Git Bash)
sudo maisonnee-apres-copie --pause                     (sur le Pi, avant la copie)
copier le contenu du paquet dans /var/www/html          (FileZilla, transfert binaire)
sudo maisonnee-apres-copie                             (sur le Pi : dépendances, sauvegarde, migrations, cache, tâches)

Les commandes ci-dessous s'écrivent sur le Pi avec « php », qui y désigne PHP 8.4 depuis la préparation
(« php8.4 », écrit dans les lignes cron, est équivalent), et --env=prod.

Tâche quotidienne du module Bank

Une fois par jour, cette commande génère les occurrences des récurrences et les échéances de prêt,
passe en « réelles » les opérations prévues arrivées à leur date et crée les alertes « à vérifier ».
L'ouverture du tableau de bord fait la même chose en secours, mais ne doit pas être le seul déclencheur.
La sortie nomme les familles de Courses dont la catégorie de la Banque reste à choisir ; rien n'est créé à leur place.

sudo -u www-data php /var/www/html/bin/console app:bank:generate --env=prod

Planification sur le Raspberry Pi (tous les jours à 6 h 10). La table cron de www-data est écrite par
« sudo maisonnee-apres-copie » à partir de /etc/maisonnee/crontab-www-data (docs/installation-raspberry-pi.md,
section 10) : pour changer une tâche, modifier ce fichier puis lancer
« sudo crontab -u www-data /etc/maisonnee/crontab-www-data » ; une modification faite par « crontab -e »
serait perdue au passage suivant. Chaque ligne commence par « test -e /etc/maisonnee/taches-actives && »
(tâches suspendues pendant une mise à jour) et appelle php8.4 :

10 6 * * * test -e /etc/maisonnee/taches-actives && php8.4 /var/www/html/bin/console app:bank:generate --env=prod >> /var/www/html/var/log/bank-generate.log 2>&1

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

20 6 * * * test -e /etc/maisonnee/taches-actives && php8.4 /var/www/html/bin/console app:kidcare:generate --env=prod >> /var/www/html/var/log/kidcare-generate.log 2>&1

Le calendrier scolaire vient de https://data.education.gouv.fr : seule la zone (A, B ou C) est transmise.

Remise d'aplomb des paiements de garde (à la demande)

Recalcule chaque mois de chaque nounou et reporte en reliquat les écarts entre dû et versé des mois soldés.
À lancer seulement après une reprise de données faite hors de l'application.

sudo -u www-data php /var/www/html/bin/console app:kidcare:ledger --env=prod

Sauvegarde quotidienne de la base

Toute la comptabilité tient dans un seul fichier. Cette commande en écrit une copie datée dans
var/backups et ne garde que les plus récentes (30 par défaut). La copie est faite par SQLite lui-même :
elle est cohérente même si l'application écrit au même moment. Les fichiers des tickets de caisse, qui
vivent hors de la base (bdd/tickets), sont copiés dans le sous-dossier tickets des sauvegardes : seuls les
nouveaux le sont à chaque passage, et aucun n'est retiré.

sudo -u www-data php /var/www/html/bin/console app:backup:database --env=prod --keep=30

Pour écrire les sauvegardes ailleurs (une clé USB montée, par exemple) :

sudo -u www-data php /var/www/html/bin/console app:backup:database --env=prod --dir=/mnt/sauvegarde/maisonnee

Planification (tous les jours à 3 h 30), dans la même table cron que la tâche Bank :

30 3 * * * test -e /etc/maisonnee/taches-actives && umask 077 && php8.4 /var/www/html/bin/console app:backup:database --env=prod >> /var/www/html/var/log/backup.log 2>&1

Une sauvegarde gardée sur la même carte SD que la base ne protège pas d'une panne de la carte :
recopier régulièrement var/backups sur un autre support.

Fichiers de travail des imports

Le temps de l'aperçu, un fichier importé ou un relevé synchronisé est gardé dans var/bank_incoming.
Il est effacé à l'intégration, et au bout d'un jour s'il est abandonné. Le dossier doit être accessible
en écriture à www-data (c'est le cas avec les droits posés par « sudo maisonnee-apres-copie »).

Synchronisation bancaire (facultative)

Le réglage se fait dans l'application : Banque > Réglages > Synchronisation bancaire. L'adresse de retour à
déclarer chez Enable Banking y est affichée ; elle dépend de l'adresse à laquelle l'application est ouverte.
Le Raspberry Pi doit pouvoir joindre https://api.enablebanking.com.

Courses : lecture des tickets

La lecture d'une photo ou d'un scan se fait sur la machine, avec Tesseract (langues de TESSERACT_LANGUAGES) et
Ghostscript (pour un PDF scanné). L'allègement des images demande l'extension GD de PHP. Une photo
HEIC (iPhone) demande en plus un outil de conversion. Sur le Raspberry Pi, deploy/pi/preparer-pi.sh
installe tesseract-ocr (fra et deu), ghostscript, php8.4-gd et libheif-examples, et pose leurs chemins
dans .env.local (TESSERACT_BINARY_PATH, GHOSTSCRIPT_BINARY_PATH, TESSERACT_LANGUAGES=fra ; la ligne
TESSERACT_LANGUAGES fait foi : « fra,deu » lit aussi l'allemand, parmi les langues installées). Vérifier que les outils répondent :

which tesseract gs heif-convert
tesseract --list-langs

Après l'envoi d'une photo ou d'un scan, la page répond tout de suite et la lecture se fait à part
(commande ci-dessous, lancée par l'application). Si ce lancement n'est pas possible sur le serveur, le
ticket est lu pendant l'envoi. Pour rattraper un ticket resté « Lecture en cours »,
la commande peut aussi tourner dans la table cron de www-data, toutes les cinq minutes :

sudo -u www-data php /var/www/html/bin/console app:courses:read --env=prod

*/5 * * * * test -e /etc/maisonnee/taches-actives && php8.4 /var/www/html/bin/console app:courses:read --env=prod >> /var/www/html/var/log/courses-read.log 2>&1

L'ouvrier de la file des Courses (tickets à lire, recherches d'articles, images à préparer) est lancé
par l'application après chaque envoi ; ce qu'il écrit va dans var/log/courses-work.log. Planifié en plus
chaque minute, il reprend ce qui attend si ce lancement a échoué. File vide : il s'arrête aussitôt, et un
seul tourne à la fois. Avec --quiet, la tâche planifiée n'écrit dans ce journal que ses erreurs (sans
l'option, une ligne de démarrage chaque minute ferait grossir le fichier sur la carte SD) :

* * * * * test -e /etc/maisonnee/taches-actives && php8.4 /var/www/html/bin/console app:courses:work --env=prod --quiet >> /var/www/html/var/log/courses-work.log 2>&1

Courses : charger un dossier de tickets, rattacher les catégories

Charger d'un coup tous les tickets d'un dossier et de ses sous-dossiers (PDF, images, TXT, DOCX, CSV, XLS, XLSX), comme
s'ils étaient envoyés un par un depuis l'application. Avec --confirm-sure, les tickets sûrs sont
confirmés sans relecture quel que soit le réglage ; sans l'option, le réglage de Courses > Réglages > Réglages
décide. Les fichiers ne sont ni déplacés ni modifiés ; un fichier déjà envoyé (le même
fichier, porté par un ticket non archivé) est laissé de côté et signalé, sauf avec --force. Un fichier d'un autre format est nommé (IGNORE) et compté à part. --only=texte ne
charge que les fichiers dont le nom contient ce texte ; --user=numéro désigne le compte quand il y en a plusieurs. Sauvegarder la base avant.

sudo -u www-data php /var/www/html/bin/console app:backup:database --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:import-folder /chemin/des/tickets --confirm-sure --env=prod

Contrôler les fichiers des tickets (code de retour 1 s'il en manque un ou s'il est abîmé). --accept-missing note que la
perte des fichiers absents aujourd'hui est acceptée : ils ne sont plus une erreur, et la page de leur ticket le dit ; un
fichier absent plus tard en reste une. Sauvegarder la base avant --accept-missing.

sudo -u www-data php /var/www/html/bin/console app:courses:ticket-files --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:ticket-files --accept-missing --env=prod

Retrouver l'image d'origine des tickets gardés dans une taille trop réduite. La première commande montre la liste sans rien
écrire ; --apply remplace seulement les images dont l'origine est certaine, et met les fichiers remplacés de côté dans var/ ;
--put-back=dossier les remet ; la suppression d'un compte efface les siens. Une image qui vient déjà de l'origine trouvée est laissée : relancer --apply ne change rien. Sauvegarder la base avant --apply.

sudo -u www-data php /var/www/html/bin/console app:courses:ticket-files --restore-images=/chemin/des/tickets --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:ticket-files --restore-images=/chemin/des/tickets --apply --env=prod

Retenter la confirmation sans relecture des tickets à relire (même effet que le bouton « Revérifier les
tickets à relire ») : après un import d'opérations dans la Banque, l'archivage d'un doublon, ou l'arrivée
du second ticket d'une opération partagée. Un ticket dont la quantité et le prix d'un article ou d'une consigne ne redonnent pas le montant de
la ligne (exactement pour une seule pièce, à 0,02 € près au-delà), dont une ligne est marquée « lecture incertaine », ou qui porte la remarque « Page à vérifier », reste à relire. --archive=identifiant archive d'abord un ticket (option
répétable) ; si son opération règle aussi d'autres tickets et que sa répartition a été modifiée dans la Banque, elle y est gardée.
Un ticket confirmé, archivé ou en cours de lecture depuis le début de la commande est laissé, et nommé (de même pour
app:courses:read et app:courses:recognize-lines) :

sudo -u www-data php /var/www/html/bin/console app:courses:confirm-sure --env=prod

Un ticket dont l'opération est vérifiée reste à relire si le confirmer changeait la répartition faite à la main, ou déjà écrite par un ticket.

Rattacher une fois les catégories de Courses à leur catégorie de
la Banque (hygiène, animaux, vêtements... au lieu de tout envoyer dans « Alimentation ») . Aucune
catégorie n'est créée dans la Banque : une famille dont la catégorie attendue n'existe pas sous son nom (renommée, archivée) ou
existe en double est nommée, à rattacher dans « Familles et sous-catégories ». Seul un compte sans aucune famille reçoit
automatiquement les familles et les catégories qui manquent. Ne dépend pas du nom « Alimentation », qui peut être changé ;
si cette catégorie par défaut est archivée, rien n'est pris à sa place : « Familles et sous-catégories » demande laquelle. Les familles qui restent sans
catégorie de la Banque en service et que la commande ne sait pas rattacher sont nommées : à choisir dans « Familles et
sous-catégories ». Seuls les tickets confirmés des familles
rattachées par la commande voient la répartition de leur opération refaite. Une opération vérifiée, une répartition modifiée dans la
Banque ou qui ne suivait déjà plus la famille n'est pas refaite : le ticket est nommé, et sa page permet de la refaire. Sans effet la seconde fois :

sudo -u www-data php /var/www/html/bin/console app:courses:remap-categories --env=prod

Courses : recherche des articles par Claude (facultative)

Recherche des articles jamais recherchés : type de produit, précision, marque, contenu, famille, fiche Open Food
Facts et photo. Demande la clé CLAUDE_API_KEY. Sans option, tous les articles jamais recherchés ;
--limit=20 --spread pour un essai sur 20 articles pris à tour de rôle dans les enseignes ; --model= pour
un autre modèle que celui des réglages (par exemple claude-opus-5-6) ; --product=identifiant pour refaire un article ; --auto pour
respecter le réglage et le plafond du mois (c'est ainsi que l'application la lance après un ticket). Un article dont le nom
porte un nom de personne ou un numéro personnel, ou vient d'un document qui n'est pas un ticket, n'est pas envoyé : la
commande, le bouton « Nommer … nouveaux articles » et Courses > Réglages en disent le nombre et la raison.

sudo -u www-data php /var/www/html/bin/console app:courses:research-products --limit=20 --spread --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:research-products --env=prod

Le Raspberry Pi doit pouvoir joindre https://api.anthropic.com, world.openfoodfacts.org et
search.openfoodfacts.org ; les photos sont chargées par le navigateur depuis images.openfoodfacts.org.

Courses : rangement du catalogue par Claude (facultatif)

Chaque article reçoit son type de produit, large (« Œufs », « Lait », « Emmental »), et sa précision
(« plein air », « demi-écrémé », « râpé ») ; chaque type sa sous-catégorie et son unité de comparaison
(au kilo, au litre, à l'unité) ; le contenu d'un article est complété quand Claude en est sûr, proposé
sinon (page « Articles à compléter », jamais posé d'office). Famille par famille, sans recherche sur le
web. Tout est appliqué tout de suite et s'annule ligne par ligne dans Courses > Suivi > Journal de Claude.
Ce que vous avez choisi vous-même (type d'un article, nom d'un type, précision, contenu, unité) et ce que
vous avez annulé dans le journal ne sont jamais remplacés. Claude ne change pas la famille d'un type : il
la signale seulement (ligne « famille suggérée »). Demande la clé CLAUDE_API_KEY.
Sans --pending, --contents, --finish, --dry-run ni --cache, c'est un rangement complet : il part chez Claude par lot
(Message Batches), à moitié prix, et la commande rend la main tout de suite. Résultat attendu sous 1 h le plus souvent,
24 h au plus ; app:courses:read (toutes les 5 min) le reprend et l'applique, sans autre processus. Sur le PC, sans tâche
planifiée, c'est l'ouverture du Journal de Claude qui le fait, ou la même commande avec --collect. Le bouton « Ranger tout
le catalogue » du Journal de Claude fait la même chose, après avoir annoncé l'estimation haute du coût. L'état, le montant payé et
l'annulation sont dans Courses > Suivi > Journal de Claude. Un seul rangement complet à la fois par compte.
Avec une de ces options, la réponse est immédiate, au prix ordinaire.
--family="Boissons" pour une seule famille (option répétable) ; --pending pour ne ranger que les nouveaux
articles (c'est ce que fait la recherche des articles quand elle se termine) ; --contents pour ne
demander que les contenus qui manquent ; --finish sans appel à Claude, pour réunir les fiches devenues
identiques (avec --dry-run : dit combien de fiches seraient réunies, sans rien écrire) ; --journal=fichier pour garder la liste des changements (pas pour un rangement complet : ils sont au Journal de Claude).
ATTENTION, --dry-run ENVOIE les demandes à Claude : il dit ce que Claude propose sans rien changer au catalogue, mais les
libellés partent et la demande est payée et comptée dans le budget (il ne se combine pas avec --collect, qui applique les
réponses reçues). La première ligne affichée donne le nombre de demandes envoyées. Pour ne rien envoyer : --sans-envoi liste les
demandes qui partiraient, sans contacter Claude ni rien écrire ; il marche aussi sans CLAUDE_API_KEY. C'est la seule commande dont
--dry-run contacte un service extérieur : app:courses:recognize-lines --dry-run et toutes les autres n'envoient rien.
--cache=dossier garde chaque réponse, si bien que la même commande relancée sans --dry-run applique ces
réponses sans les repayer ; --cached-only interdit toute nouvelle demande. Le dossier contient vos
libellés en clair : effacez-le ensuite.
Ne pas modifier le code ni vider le cache pendant qu'elle tourne.

sudo -u www-data php /var/www/html/bin/console app:courses:tidy-catalogue --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:tidy-catalogue --sans-envoi --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:tidy-catalogue --dry-run --cache=/var/www/html/var/rangement --journal=/var/www/html/var/log/rangement.txt --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:tidy-catalogue --cache=/var/www/html/var/rangement --cached-only --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:tidy-catalogue --pending --env=prod

Courses : ranger un type de produit dans une famille, réunir deux types

Les mêmes gestes que dans la fiche d'un type, pour en faire plusieurs d'un coup. Ce sont vos choix :
Claude ne les remplace plus. Les tickets déjà confirmés ne sont pas réécrits. N'appellent pas Claude.
--dry-run montre ce qui changerait sans rien écrire.

sudo -u www-data php /var/www/html/bin/console app:courses:file-type --user=1 --type="Café en grains" --family="Épicerie sucrée" --subcategory="Café, Thé & Cacao" --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:join-types --user=1 --from="Œufs plein air" --into="Œufs" --env=prod

Courses : même famille pour tous les articles d'un type de produit

La famille et la sous-catégorie se règlent sur le type de produit, pour tous ses articles. Cette commande
aligne les types dont les articles ne sont pas d'accord : la famille de la majorité, et à égalité celle de
l'article le plus acheté. Les tickets confirmés et la Banque ne sont pas réécrits. N'appelle pas Claude.
--dry-run montre ce qui changerait sans rien écrire ; sans effet la seconde fois.

sudo -u www-data php /var/www/html/bin/console app:courses:normalise-types --dry-run --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:normalise-types --env=prod

Courses : magasins en double et logos des enseignes

Sans option, montre les magasins enregistrés deux fois. Un double sûr porte le même nom, aux accents, majuscules, tirets
et espaces près ; un nom qui en prolonge un autre (« Lidl Strasbourg », « Lidl Strasbourg Neudorf ») est seulement signalé. --list les liste tous ; --apply réunit les doubles
sûrs ; --rename="7=Nouveau nom" renomme le magasin numéro 7 ; --logos cherche sur Wikimedia le logo des
enseignes qui n'en ont pas (seul le nom de l'enseigne indiquée sur un magasin est envoyé, jamais le nom d'un magasin sans enseigne ;
--retry pour celles déjà cherchées).

sudo -u www-data php /var/www/html/bin/console app:courses:stores-tidy --list --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:stores-tidy --apply --logos --env=prod

Courses : prix du jour d'une liste (facultatif, payant)

Lancée par le bouton « Prix du jour » d'une liste de courses. Une demande à Claude par magasin (six au plus), avec
recherche sur le web, seulement pour les articles de la liste qui ont déjà un prix (ticket, rayon, offre) dans un magasin
de la même enseigne ; un magasin sans aucun de ces articles n'est pas interrogé. À l'essai du 23/12/2026 : 2 prix trouvés
pour 9 recherches, environ 0,30 $ par magasin, payés même sans résultat. Les prix trouvés ne comptent pas tant qu'ils ne
sont pas acceptés sur la liste (« Voir le résultat »), et seulement le jour même.
La fenêtre s'ouvre avec les seuls magasins du parcours conseillé cochés ; l'estimation haute affichée est celle des magasins cochés
(demande, réponse la plus longue, recherches et pages permises à une taille fixe, relectures internes de Claude).
La remarque de Claude sur un prix trouvé est affichée avec ce prix. Une recherche qui passe minuit : les prix trouvés avant
minuit ne sont plus proposés, ils ne valaient que la veille.

sudo -u www-data php /var/www/html/bin/console app:courses:day-prices --list=IDENTIFIANT --store=IDENTIFIANT --env=prod

Courses : articles en double à réunir (propositions)

Cherche les articles créés deux fois parce que le libellé du ticket a été lu ou écrit autrement
(« GT YORRE EAU GAZEU.. » et « ST YORRE EAU GAZEU.. ») : même enseigne et libellés presque identiques,
ou même type de produit et libellés proches ; jamais deux contenus, deux marques ou deux précisions
différents. Les paires sont ajoutées à la page « Rapprochements proposés » : rien n'est réuni sans vous,
et une paire déjà proposée ou refusée n'est pas reproposée. N'appelle pas Claude.
--dry-run montre ce qui serait proposé sans rien écrire ; --user=identifiant de connexion pour un seul
compte.

sudo -u www-data php /var/www/html/bin/console app:courses:propose-duplicates --dry-run --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:propose-duplicates --env=prod

Courses : revoir les rapprochements en attente (sans IA, gratuit)

Revoit les « Rapprochements proposés » encore en attente avec les règles d'aujourd'hui, et retire ceux
qu'elles ne proposeraient plus : deux précisions données et différentes (deux goûts, deux parfums, deux
tailles : ce sont deux déclinaisons, pas un doublon), deux marques données et différentes, une fiche
archivée. Une paire qui porte le même code-barres reste proposée ; deux contenus connus et différents
aussi (la page les signale, et chaque contenu s'y corrige). Aucune fiche n'est réunie, archivée ni
modifiée : seules ces propositions quittent la page, et une paire retirée n'est plus jamais proposée.
La commande affiche le nombre de propositions retirées et, pour chacune, les deux articles en clair et la
raison. Le rangement du catalogue fait la même revue de lui-même (après la modification d'un article,
une recherche de Claude ou une remise en ordre). À lancer une fois après une sauvegarde de la base, pour
les propositions d'avant les précisions. --dry-run montre ce qui serait retiré sans rien écrire ;
--user=numéro ou identifiant de connexion pour un seul compte.

sudo -u www-data php /var/www/html/bin/console app:courses:review-suggestions --dry-run --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:review-suggestions --env=prod

Courses : lignes de liste restées « Hors catalogue » après un rangement (sans IA)

Rattache les lignes de liste de courses et les prix du jour restés sur un type de produit qui n'a plus d'article.
Le nouveau type est celui où ses articles sont allés, d'après le journal de Claude (changements faits et non
annulés) et le type actuel de ces articles. S'il y a plusieurs types possibles, ou aucun, rien n'est choisi : la
ligne est affichée avec les types possibles. Annuler ensuite le changement dans le journal rend la ligne à son
ancien type. Ensuite, deux lignes d'une même liste qui désignent le même article ou type, dans la même unité et toutes les
deux à prendre (ou toutes les deux prises), n'en font plus qu'une : les quantités s'additionnent. Unités différentes,
ou une seule des deux prise : les deux restent, et la commande le dit. --dry-run montre ce qui serait fait sans rien
écrire ; --user=numéro ou identifiant de connexion
pour un seul compte. Sauvegarder la base avant.

sudo -u www-data php /var/www/html/bin/console app:courses:repair-list-lines --dry-run --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:repair-list-lines --env=prod

Courses : consignes des anciens tickets enregistrées comme article ou ajustement (sans IA)

Les lignes de ticket dont le libellé ne dit rien d'autre qu'une consigne (Pfand, Pfandartikel, Einwegpfand,
« 6 x 0,25 PFAND », Consigne...) et qui étaient enregistrées comme article ou comme ajustement deviennent des
consignes. Aucun montant, aucun total de ticket ne change ; l'historique des prix de ces tickets est refait. Un ticket
rapproché d'une opération vérifiée de la Banque, ou dont la répartition dans la Banque changerait, n'est pas touché :
il est affiché, de même qu'un ticket en cours de lecture ou d'enregistrement ailleurs. Un libellé ambigu (« Cola Pfand ») est affiché, pas changé. La commande affiche aussi les articles
qui n'ont plus aucun achat ensuite. --dry-run montre ce qui serait fait sans rien écrire ; --user=numéro ou
identifiant de connexion pour un seul compte. Sauvegarder la base avant.

sudo -u www-data php /var/www/html/bin/console app:courses:repair-deposits --dry-run --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:repair-deposits --env=prod

Courses : lignes de ticket non reconnues, demandées à Claude (facultatif, payant)

Pour les tickets à relire dont des lignes ne correspondent à aucun article (un ticket allemand resté
sous ses libellés) : une demande à Claude par ticket, sans recherche sur le web. Avec --confirmed, aussi
les lignes restées sans article des tickets confirmés (non archivés) : leurs propositions sont montrées
sur la page « Corriger ce ticket » ; ni les lignes, ni les montants, ni la Banque ne changent. Claude propose pour
chaque ligne un type de produit (un type existant quand il convient), une marque, une précision, un
contenu et une famille. Ses réponses sont gardées et montrées à la relecture, sous chaque ligne : rien
n'est appliqué sans « Reprendre ». Un libellé déjà demandé, identifié ou non, n'est pas redemandé par la
commande : un libellé que Claude n'a pas reconnu se redemande à la main, ligne par ligne, par le bouton
« Redemander à Claude » de la relecture.
C'est ce que fait l'application après la lecture d'un ticket quand la recherche automatique des produits
est active (tickets à relire seulement), et le bouton « Demander à Claude pour les lignes non reconnues »
de la relecture (« … pour les lignes sans article » sur la page qui corrige un ticket confirmé).
Ce qui part chez Anthropic : le libellé et le prix de ces lignes, l'enseigne et le pays du ticket, vos
types de produit et vos familles. Ne partent pas : une ligne ou un type où le serveur repère un nom de personne
ou un numéro personnel, ni aucune ligne lue par le serveur sur un document qui, en tout ou en partie, ne ressemble pas à un ticket de caisse. Demande la clé CLAUDE_API_KEY ; comptée sur le budget Claude du compte.
--dry-run dit combien de lignes de quels tickets partiraient, sans rien envoyer (gratuit) ;
--receipt=identifiant pour un seul ticket ; --user=numéro ou identifiant de connexion pour un seul compte ;
--model= pour un autre modèle que celui des réglages.

sudo -u www-data php /var/www/html/bin/console app:courses:recognize-lines --dry-run --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:recognize-lines --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:recognize-lines --confirmed --dry-run --env=prod

Adresses à joindre en plus : www.wikidata.org et commons.wikimedia.org (logos).
L'extension GD de PHP est nécessaire pour les photos d'articles et les logos.

Courses : lecture par Claude (facultative)

Poser la clé de l'API Anthropic dans .env.local, sur une ligne, sans guillemets. Sur le Raspberry Pi, elle
est reprise du .env.local du PC à la préparation ; pour la changer, modifier /etc/maisonnee/env.local puis
lancer « sudo maisonnee-apres-copie » :

CLAUDE_API_KEY=...

Sans cette ligne, la lecture par Claude reste éteinte et rien ne part chez Anthropic. Le modèle, la
lecture automatique et le palier mensuel se règlent dans l'application : Courses > Réglages > Réglages
(le garde-fou mensuel d'un compte administrateur se règle dans Administration).
Le Raspberry Pi doit pouvoir joindre https://api.anthropic.com.

Courses : services ouverts (à la demande seulement)

Magasins du secteur, prix publics, nom allemand et code-barres passent par ces adresses, que le
Raspberry Pi doit pouvoir joindre : nominatim.openstreetmap.org, overpass-api.de,
prices.openfoodfacts.org, world.openfoodfacts.org, search.openfoodfacts.org.

Contrôles avant mise en production (sur le PC, dans le dépôt)

php bin/phpunit
php vendor/bin/phpstan analyse
php vendor/bin/phpstan analyse -c phpstan-bank.neon
npx playwright test

Journal de l'application sur le PC

En développement, l'application écrit un fichier par jour, var/log/dev-AAAA-MM-JJ.log, et garde les 3 derniers. Les adresses y sont
écrites sans ce qui suit le « ? » (commune, position, recherche), et les demandes faites aux services extérieurs n'y sont pas. Un
ancien var/log/dev.log n'est plus écrit ni effacé par l'application : il peut contenir d'anciens textes lisibles.

Libellés d'échéance de prêt sans accents

Des échéances portent le libellé « Echeance pret … » sans accents. Cette commande renomme ces échéances en
« Échéance prêt … », sauf celles retouchées à la main. Elle n'affiche que des nombres. Sauvegarder d'abord,
essayer avec --dry-run, puis lancer pour de bon. Pour une première installation sur Raspberry Pi, elle se lance
sur le PC, avant la préparation du paquet (docs/installation-raspberry-pi.md, section 7).

sudo -u www-data php /var/www/html/bin/console app:backup:database --env=prod
sudo -u www-data php /var/www/html/bin/console app:bank:relabel-installments --dry-run --env=prod
sudo -u www-data php /var/www/html/bin/console app:bank:relabel-installments --env=prod

Chiffrement des pièces jointes de la Banque

Une pièce jointe à une opération est chiffrée dans la base avec
DOCUMENT_ENCRYPTION_KEY, comme les tickets et les documents des nounous. Une pièce enregistrée en clair
reste lisible ; cette commande la chiffre à son tour (pièces archivées comprises). Une pièce déjà
chiffrée est laissée telle quelle : la commande peut être relancée sans risque. Elle n'affiche que des
nombres. Pour une première installation sur Raspberry Pi, preparer-paquet.sh --installation la lance sur
le PC (docs/installation-raspberry-pi.md, section 7). Sinon, sauvegarder d'abord, essayer avec --dry-run,
puis lancer pour de bon :

sudo -u www-data php8.4 /var/www/html/bin/console app:backup:database --env=prod
sudo -u www-data php8.4 /var/www/html/bin/console app:bank:encrypt-attachments --dry-run --env=prod
sudo -u www-data php8.4 /var/www/html/bin/console app:bank:encrypt-attachments --env=prod

Chiffrement des textes des Courses

Les magasins, familles, articles, codes-barres, listes, libellés appris et images des Courses sont chiffrés dans la base
avec BANK_ENCRYPTION_KEY. Cette commande chiffre ce qui est encore lisible dans une base plus ancienne, relit chaque valeur
et s'annule entièrement au moindre écart. Une valeur déjà chiffrée est laissée telle quelle : la commande peut être relancée sans
risque, et sert alors de contrôle. Elle n'affiche que des nombres. --dry-run fait tout le travail puis l'annule ; quand il ne reste rien à
chiffrer, il cherche aussi chaque texte dans le fichier de la base et dit combien d'anciens s'y lisent encore (fichier pas réécrit).
--clear-readable vide en plus les anciennes colonnes lisibles, une fois tout chiffré et relu.
Avant d'écrire, la commande prouve la clé sur une valeur déjà chiffrée. Une base d'une version sans chiffrement n'en a aucune : la
commande refuse alors et le dit. Vérifier que BANK_ENCRYPTION_KEY est la clé à garder et qu'elle est notée hors du serveur (sans elle, les
textes sont perdus), puis ajouter --first-encryption, une seule fois. Dès qu'une valeur chiffrée existe, l'option est sans effet : une clé
qui ne l'ouvre pas est toujours refusée. Sauvegarder d'abord :

php bin/console app:backup:database
php bin/console app:courses:encrypt-texts --dry-run
php bin/console app:courses:encrypt-texts
php bin/console app:courses:encrypt-texts --clear-readable

Puis retirer les colonnes vidées (la migration refuse s'il y reste un texte) et réécrire le fichier : sans VACUUM, les anciens
textes restent dans ses pages libres. Les sauvegardes antérieures les gardent lisibles :

php bin/console doctrine:migrations:execute 'DoctrineMigrations\Version20261224020000' --up
php bin/console doctrine:migrations:execute 'DoctrineMigrations\Version20261224050000' --up
php bin/console dbal:run-sql "VACUUM"
php bin/console dbal:run-sql "PRAGMA wal_checkpoint(TRUNCATE)"

Même réécriture après les migrations Version20261225120000 (état d'une opération avant son ticket) et Version20261225140000 (comptes et dernière erreur
d'une connexion bancaire) : elles retirent des colonnes lisibles, dont les anciennes valeurs restent dans les pages libres du fichier jusqu'au VACUUM.
Sur le PC, application arrêtée (une migration déjà passée ne se relance pas : seul le VACUUM reste alors à faire) :

php bin/console app:backup:database
php bin/console doctrine:migrations:execute 'DoctrineMigrations\Version20261225110000' --up
php bin/console doctrine:migrations:execute 'DoctrineMigrations\Version20261225120000' --up
php bin/console doctrine:migrations:execute 'DoctrineMigrations\Version20261225130000' --up
php bin/console doctrine:migrations:execute 'DoctrineMigrations\Version20261225140000' --up
php bin/console dbal:run-sql "VACUUM"
php bin/console dbal:run-sql "PRAGMA wal_checkpoint(TRUNCATE)"

Les sauvegardes faites avant gardent ces valeurs lisibles.

Contrôle : relancer « app:courses:encrypt-texts --dry-run », qui doit dire « aucun ancien texte des Courses ni des notifications ne s'y lit ».

Créer un compte, retirer la seconde étape d'un compte

L'inscription par l'écran est fermée par défaut. Le mot de passe est demandé sans être affiché ; --password= le laisserait dans
l'historique des commandes. La seconde commande sert quand le téléphone est perdu : le compte se connecte ensuite avec son seul mot de passe.

sudo -u www-data php /var/www/html/bin/console app:user:create IDENTIFIANT --env=prod
sudo -u www-data php /var/www/html/bin/console app:user:2fa-reset IDENTIFIANT --env=prod

Courses : contrôler le relevé des prix, et la lecture des tickets

app:courses:prices compare le relevé des prix aux tickets confirmés et aux offres (code de retour 1 s'il y a un écart) ; --rebuild le
refait. app:courses:corpus relit les tickets de référence de docs/tickets et compare à la lecture attendue (sur le PC ; détail dans
docs/courses-module-setup.md). N'appellent pas Claude.

app:courses:masking-check compte les tickets enregistrés dont le texte porte une ligne que les règles de masquage actuelles
retirent (adresse, caissier, nom, autre), et combien d'entre eux ont été lus par Claude, ou envoyés à Claude pour lecture sans que sa réponse soit gardée. À lancer après un changement de ces règles.
Le second tableau range les tickets par nombre de mots différents propres aux tickets dans leur texte lu : en dessous de 4, ce texte
n'est pas pris pour celui d'un ticket et ne part plus. N'affiche que des nombres, n'écrit rien, n'envoie rien. Ne dit pas ce qui a été envoyé : chaque ticket l'a été avec les règles
du jour de sa lecture.

sudo -u www-data php /var/www/html/bin/console app:courses:prices --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:prices --rebuild --env=prod
sudo -u www-data php /var/www/html/bin/console app:courses:masking-check --env=prod
php bin/console app:courses:corpus

Toutes les commandes et leurs options

Les options communes de Symfony (--env, --quiet, --help...) valent pour toutes. Une option suivie de =… attend une valeur.
Un argument est entre <>. tests/Functional/CommandsDocTest.php vérifie que cette liste suit l'application.

app:bank:encrypt-attachments : Chiffre les pièces jointes de la Banque encore enregistrées en clair.
  --dry-run : Compter sans rien enregistrer
app:bank:generate : Génère les occurrences des récurrences et les échéances de prêt, et passe en réelles les opérations dues.
app:bank:relabel-installments : Accentue le libellé des échéances de prêt écrites sans accents (« Echeance pret » devient « Échéance prêt »).
  --dry-run : Compter sans rien enregistrer
app:courses:confirm-sure : Retente la confirmation sans relecture des tickets de courses à relire.
  --archive=… : Identifiant public d'un ticket à archiver avant la vérification (option répétable).
app:courses:corpus <folder> : Relit les tickets de référence et compare à la lecture attendue.
  <folder> : Dossier des tickets de référence.
  --update : Enregistrer la lecture actuelle comme lecture attendue (après l'avoir vérifiée).
  --only=… : Ne relire que les fichiers dont le chemin contient ce texte.
  --languages=… : Langues de lecture optique à essayer à la place de TESSERACT_LANGUAGES (ex. « deu+fra »).
  --reference=… : Fichier de la lecture attendue (par défaut : reference.json dans le dossier).
  --report=… : Écrire la lecture actuelle complète dans ce fichier (JSON), sans toucher à la référence.
app:courses:day-prices : Cherche les prix du jour d'une liste de courses dans les magasins donnés, pour les articles déjà connus dans leur enseigne (appel payant à Claude).
  --list=… : Identifiant public de la liste de courses
  --store=… : Identifiant public d'un magasin (option répétable, six au plus)
  --model=… : Modèle à utiliser (celui des réglages par défaut)
app:courses:encrypt-texts : Chiffre les textes des Courses et des notifications encore lisibles dans la base.
  --dry-run : Faire tout le travail et toutes les vérifications, puis tout annuler. Rien à chiffrer : cherche aussi d'anciens textes restés lisibles dans le fichier de la base.
  --clear-readable : Une fois tout chiffré et vérifié, vider les colonnes lisibles. Refusé tant que l'application les écrit.
  --first-encryption : Base qui n'a encore aucune valeur chiffrée : accepter la clé BANK_ENCRYPTION_KEY de ce serveur sans preuve. Sans cette option, la commande refuse. Sans effet dès qu'une valeur chiffrée existe : elle doit s'ouvrir avec la clé.
app:courses:file-type : Range un type de produit et tous ses articles dans une famille et une sous-catégorie.
  --user=… : Identifiant du compte
  --type=… : Nom du type de produit
  --family=… : Nom de la famille d'arrivée
  --subcategory=… : Nom de la sous-catégorie d'arrivée (aucune si omis)
  --dry-run : Dire ce qui changerait, sans rien écrire
app:courses:import-folder <folder> : Charge tous les tickets de courses d'un dossier.
  <folder> : Dossier des tickets.
  --user=… : Identifiant (numéro) de l'utilisateur ; inutile s'il n'y en a qu'un.
  --confirm-sure : Confirmer sans relecture les tickets sûrs, quel que soit le réglage.
  --only=… : Ne charger que les fichiers dont le nom contient ce texte.
  --force : Charger aussi un fichier déjà envoyé (le même fichier, porté par un ticket non archivé).
app:courses:join-types : Réunit un type de produit dans un autre, avec tous ses articles.
  --user=… : Identifiant du compte
  --from=… : Nom du type de produit à réunir (il disparaît)
  --into=… : Nom du type de produit qui le reçoit (il doit exister)
  --dry-run : Dire ce qui changerait, sans rien écrire
app:courses:masking-check : Compte les tickets enregistrés dont le texte porte une ligne personnelle (nombres seulement, n'écrit rien, n'envoie rien).
app:courses:normalise-types : Aligne la famille et la sous-catégorie des articles de chaque type de produit sur celles de la majorité.
  --dry-run : Montrer ce qui changerait, sans rien écrire.
  --user=… : Seulement ce compte (identifiant de connexion).
app:courses:prices : Vérifie ou refait le relevé des prix à partir des tickets confirmés et des offres.
  --rebuild : Refaire les prix « ticket » et « offre » (les prix vus en rayon, publics et du web ne sont pas touchés).
  --user=… : Seulement ce compte (identifiant de connexion).
app:courses:propose-duplicates : Propose de réunir les articles du catalogue que leurs libellés de ticket rapprochent (sans IA, sans rien réunir).
  --dry-run : Montrer ce qui serait proposé, sans rien écrire.
  --user=… : Seulement ce compte (identifiant de connexion).
app:courses:read <receipt> : Lit les tickets de courses en attente de lecture.
  <receipt> : Identifiant public du ticket à lire ; sans lui, tous les tickets en attente sont lus.
app:courses:recognize-lines : Demande à Claude ce que sont les lignes non reconnues des tickets à relire (propositions montrées à la relecture, jamais appliquées d'office).
  --user=… : Seulement ce compte (son numéro, ou son identifiant de connexion).
  --receipt=… : Seulement ce ticket (identifiant public).
  --confirmed : Aussi les lignes sans article des tickets confirmés (non archivés).
  --dry-run : Dire combien de lignes de quels tickets seraient envoyées, sans rien envoyer.
  --model=… : Modèle de Claude (par défaut : celui des réglages du compte).
app:courses:remap-categories : Rattache les catégories de Courses à leur catégorie de la Banque.
app:courses:repair-deposits : Range en « consigne » les lignes de consigne des anciens tickets enregistrées comme article ou ajustement (sans IA ; aucun montant ne change).
  --dry-run : Montrer ce qui serait fait, sans rien écrire.
  --user=… : Seulement ce compte (numéro du compte ou identifiant de connexion).
app:courses:repair-list-lines : Rattache au bon type de produit les lignes de liste et les prix du jour restés sur un type sans article (sans IA ; ne choisit jamais entre plusieurs types).
  --dry-run : Montrer ce qui serait fait, sans rien écrire.
  --user=… : Seulement ce compte (numéro du compte ou identifiant de connexion).
app:courses:research-products : Recherche avec Claude les articles des Courses jamais recherchés.
  --user=… : Identifiant (numéro) de l'utilisateur ; inutile s'il n'y en a qu'un.
  --limit=… : Nombre d'articles au plus.
  --spread : Avec --limit : un échantillon qui parcourt les enseignes à tour de rôle.
  --model=… : Modèle à utiliser à la place de celui des réglages (claude-opus-5-6, claude-sonnet-5-6, claude-opus-5-5, claude-sonnet-5-5, claude-haiku-5-5, claude-fable-5-2 ou claude-fable-5-1).
  --product=… : Identifiant public d'un article à rechercher, même déjà recherché (option répétable).
  --auto : Recherche automatique : seulement si elle est active dans les réglages, et tant que le budget Claude du compte le permet.
app:courses:review-suggestions : Retire des « Rapprochements proposés » en attente ceux que les règles d'aujourd'hui ne proposeraient plus (sans IA, sans toucher aux fiches).
  --dry-run : Montrer ce qui serait retiré, sans rien écrire.
  --user=… : Seulement ce compte (numéro du compte ou identifiant de connexion).
app:courses:stores-tidy : Montre les magasins en double, les réunit (--apply) et cherche les logos des enseignes (--logos).
  --user=… : Identifiant du compte (tous les comptes par défaut)
  --list : Liste d'abord tous les magasins actifs
  --apply : Réunit les doubles sûrs (sans cette option, la commande ne fait que les montrer)
  --rename=… : Renomme un magasin : numéro=nouveau nom (le numéro est celui de --list)
  --logos : Cherche sur Wikimedia le logo des enseignes qui n'en ont pas : leur nom y est envoyé, même sans --apply
  --retry : Avec --logos : cherche aussi les logos déjà cherchés sans succès
app:courses:ticket-files : Fichiers des tickets : contrôle, export depuis la base, ménage.
  --export : Écrire le fichier des pièces encore gardées dans la base
  --prune : Supprimer les fichiers que plus aucune pièce ne désigne
  --accept-missing : Accepter la perte des fichiers absents aujourd'hui : ils ne sont plus signalés comme une erreur
  --images : Relire chaque image gardée et comparer ce qui s'y lit au ticket enregistré : n'écrit rien, aucun appel extérieur
  --restore-images=… : Dossier où chercher l'image d'origine des images gardées trop réduites : montre la liste, n'écrit rien sans --apply
  --dry-run : Avec --restore-images : montrer seulement (c'est déjà le cas sans --apply)
  --apply : Avec --restore-images : remplacer les images dont l'origine est certaine ; les fichiers remplacés sont mis de côté dans var/
  --put-back=… : Remettre les fichiers mis de côté dans ce dossier par --apply
app:courses:tidy-catalogue : Range le catalogue avec Claude : sous-catégories, unités de comparaison, contenus des paquets, types de produit harmonisés (appel payant).
  --user=… : Identifiant du compte (tous les comptes par défaut)
  --family=… : Ne ranger que cette famille (option répétable)
  --model=… : Modèle à utiliser (celui des réglages par défaut)
  --pending : Ne ranger que ce qui ne l'est pas encore (nouveaux articles)
  --contents : Ne demander que les contenus qui manquent : les sûrs sont enregistrés, les autres proposés dans la page « Articles à compléter »
  --finish : Sans appel à Claude : seulement réunir les fiches devenues identiques et archiver les types de produit vides
  --collect : Reprendre tout de suite les rangements complets envoyés par lot, sans attendre app:courses:read
  --dry-run : Essai à blanc : dire ce que Claude propose, sans rien changer au catalogue. ATTENTION, cet essai ENVOIE les demandes à Claude : elles sont payées et comptées dans le budget, sauf si la réponse est déjà dans --cache (pour ne rien envoyer : --sans-envoi). Avec --finish : dire combien de fiches seraient réunies, sans rien écrire ni envoyer
  --sans-envoi : Ne rien envoyer et ne rien écrire : lister les demandes qui partiraient chez Claude avec les autres options données (aucun coût)
  --cache=… : Dossier où garder la réponse de chaque demande : la même demande refaite n'est pas payée deux fois (essai à blanc, puis application). Libellés en clair : à effacer ensuite
  --cached-only : Avec --cache : ne rien demander à Claude, n'appliquer que les réponses déjà gardées (aucun coût)
  --journal=… : Fichier où écrire la liste des changements (pas pour un rangement complet par lot : ils sont au Journal de Claude)
app:courses:work : Traite la file des Courses (tickets à lire, recherches), puis s'arrête quand elle est vide.
  --time-limit=… : Durée maximale en secondes pendant laquelle de nouveaux travaux sont pris (par défaut : 3600).
app:backup:database : Sauvegarde la base de données et ne garde que les sauvegardes les plus récentes.
  --keep=… : Nombre de sauvegardes à conserver (par défaut : 30)
  --dir=… : Dossier des sauvegardes (par défaut : var/backups)
app:kidcare:generate : Gardes des cycles, états, notifications et calendrier scolaire de la partie Nounou.
app:kidcare:ledger : Recalcule les mois des nounous et reporte les écarts des mois soldés.
app:user:create <username> : Crée un compte (l'inscription par l'écran est fermée par défaut).
  <username> : Identifiant de connexion, tel qu'il sera tapé (majuscules comprises).
  --email=… : Adresse e-mail du compte (facultative).
  --password=… : Mot de passe. Sans cette option, il est demandé sans être affiché (recommandé : il ne reste pas dans l'historique des commandes).
app:user:2fa-reset <username> : Retire la seconde étape de connexion d'un compte (téléphone perdu).
  <username> : Identifiant de connexion du compte, tel qu'il est tapé (majuscules comprises).
