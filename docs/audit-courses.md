# Audit de la partie Courses

Audit du 30/11/2026. Périmètre : tickets de caisse, ventilation par catégorie, lien avec la Banque, suivi des prix par produit et par magasin, listes de courses, magasins, prix et offres des enseignes.

Ce document dit ce qui existe, ce qui a été corrigé, ce qui demande ton choix, ce qui manque et ce que je propose. Rien n'a été commité.

## 1. Méthode

- Lecture complète du code de la partie Courses (3 contrôleurs, 21 services, 12 entités, 18 écrans) et de son lien avec la Banque.
- Essais réels sur une copie de la base, dans un navigateur : import, relecture, confirmation, liste de courses, analyses, en clair et en sombre.
- Tous les formats de fichier essayés : photo, photo inclinée, PDF avec texte, PDF scanné, texte, Word, CSV, XLSX, format non pris en charge.
- Tickets d'essai **fictifs**, écrits d'après la forme habituelle des tickets de cinq enseignes. Tu as prévu de me donner un dossier de vrais tickets : tant que ce n'est pas fait, la lecture des vrais formats d'enseigne n'est pas vérifiée.

## 2. Tes réponses

| Question | Réponse |
|---|---|
| Déroulement | Comme pour Nounou : audit et corrections d'abord, puis tu choisis ce que je construis |
| Base réelle sans aucune donnée Courses | Normal : le module n'a jamais servi en vrai. Sa structure peut évoluer sans reprise de données |
| Vrais tickets pour les essais | Oui, dans un dossier que tu me donneras plus tard |
| Enseignes | Magasins U, E.Leclerc, Lidl / Aldi, Carrefour / Auchan / Intermarché |
| Forme des tickets | Les quatre : ticket dématérialisé, photo du ticket papier, scan à plat, saisie à la main |
| Appareil | Ordinateur surtout |
| Tesseract sur le Raspberry Pi | Pas encore installé |

## 3. Ce qui existe et fonctionne

| Fonction | État constaté |
|---|---|
| Import d'un fichier puis écran de relecture obligatoire | Fonctionne. Rien n'est écrit dans la Banque avant la confirmation |
| Lecture d'une photo (Tesseract, sur la machine) | Fonctionne sur ce PC, y compris image inclinée. Environ 1 à 4 secondes par ticket d'essai |
| PDF avec texte, PDF scanné (Ghostscript puis Tesseract), Word, texte | Lus |
| Création de l'opération dans la Banque à la confirmation | Fonctionne : une opération par ticket, sur le compte choisi |
| Ventilation par catégorie de la Banque | Fonctionne, y compris sur trois catégories (tests existants) |
| Mémoire des associations libellé du ticket → produit, par magasin | Fonctionne : au second ticket du même magasin, produits et catégories sont proposés |
| Suivi du prix d'un produit et comparatif par magasin | Fonctionne, à partir des tickets confirmés |
| Listes de courses avec deux calculs (un seul magasin, chaque article au moins cher) | Fonctionne, avec les défauts corrigés ci-dessous |
| Catalogue : produits, magasins, catégories, profils d'import | Fonctionne |

## 4. Défauts corrigés

| Défaut constaté | Correction |
|---|---|
| Liste de courses : un prix au kilo était multiplié par un nombre de pièces (2 pièces de travers à 12,95 € le kilo comptées 25,90 €) | Un prix n'est utilisé que si son unité se compare à celle de l'article (kg et g, l et ml, pièce et pièce). Sinon l'article est signalé « non chiffré » |
| Liste de courses : le résultat disait « 2 articles » sans dire lesquels, ni à quel prix, ni de quand datait le prix | Chaque article est détaillé par magasin : quantité, prix à l'unité, date du prix, montant. Les articles sans prix connu sont nommés |
| Tableau de bord : un ticket daté du premier jour de la période n'était pas compté dans « Dépense de la période » | La comparaison se fait de date à date |
| Relecture : aucun moyen de voir que la somme des lignes différait du total du ticket | L'écran affiche le total à payer lu sur le ticket, la somme des lignes et l'écart, mis à jour pendant la saisie, avec un avertissement en cas d'écart |
| Relecture : une date d'achat vide était remplacée en silence par la date du jour | Refus avec un message ; la saisie est conservée |
| Relecture : saisir comme « nouveau » un produit ou un magasin qui existe déjà créait un doublon | Le produit ou le magasin du même nom est repris |
| Relecture : le champ « Montant » passait seul à la ligne | Mise en page sur deux rangées régulières |
| Import : un même ticket importé deux fois pouvait être confirmé deux fois sans alerte | La relecture signale un ticket déjà confirmé du même jour et du même montant, avec un lien |
| Import : un fichier lu sans aucune ligne reconnue annonçait « Ticket analysé » | Message clair : aucune ligne reconnue, saisie à la main |
| Import d'un CSV ou d'un XLSX sans profil : aucune ligne lue (la colonne « Total » était prise pour la fin du ticket) | Les colonnes sont reconnues à leur en-tête (produit, quantité, prix unitaire, total). Le profil d'import reste possible pour les autres cas |
| Reconnaissance des produits : « Lait » était proposé pour « Laitue », « Pain » pour « Pains au chocolat » | Le rapprochement se fait sur des mots entiers |
| Produits et magasins listés par date de création | Ordre alphabétique partout (listes, relecture, liste de courses, analyses) |
| Affichages : « 2,000 piece », « 12,9500 € », libellés sans accent | « 2 », « 0,596 kg », « 12,95 € / kg », accents rétablis, messages reformulés |

## 5. Défauts qui demandent ton choix (non corrigés)

| Constat | Conséquence aujourd'hui |
|---|---|
| **Les remises ne sont pas lues.** Les lignes « remise », « réduction », « bon de réduction » sont écartées, et une ligne négative est refusée à la relecture | Sur le ticket d'essai payé 10,52 €, la Banque reçoit 12,02 €. L'écart est maintenant affiché, mais le montant écrit reste la somme des lignes |
| **Chaque ticket crée une nouvelle opération dans la Banque.** Il n'existe aucun rattachement à une opération déjà présente | Si la ligne de la banque est arrivée avant le ticket (synchronisation, import de relevé), la dépense est comptée deux fois. Dans l'autre sens (ticket d'abord), le rapprochement existant de la Banque fonctionne, à condition que le montant soit exact |
| **Un seul compte par ticket.** Pas de paiement en plusieurs moyens (titres-restaurant, bon d'achat, espèces plus carte) | Le montant entier part sur un seul compte |
| **Archiver un ticket confirmé laisse son opération dans la Banque**, et rien ne relie l'opération au ticket depuis la Banque | Ticket et opération peuvent diverger sans que rien ne le signale |
| **Un ticket confirmé n'est plus modifiable**, sauf le produit d'une ligne | Une erreur de montant, de date ou de catégorie ne se corrige pas |
| **Pas de saisie sans fichier** | Pour saisir un ticket à la main il faut d'abord importer un fichier, même vide |
| **Lecture calibrée sur un seul format** (un ticket Système U) | Sur mes tickets fictifs à la forme Leclerc, Lidl et Carrefour, presque aucune ligne n'est lue (lettre de TVA après le prix, colonne quantité). À confirmer sur tes vrais tickets |
| **Prix comparés sans tenir compte de la contenance** | Un paquet de 500 g et un paquet de 1 kg du même produit se comparent au prix de la pièce |
| **Fichiers des tickets stockés dans la base, non chiffrés** (20 Mo au plus par fichier), alors que les libellés le sont | La base grossit vite avec des photos, et les sauvegardes avec elle |
| **Lecture faite pendant la requête** | Sur le Raspberry Pi, une photo lourde peut dépasser le temps accordé à une page. Non mesuré : Tesseract n'y est pas installé |
| **Photos d'iPhone (HEIC) refusées** | À convertir en JPEG avant l'import |

## 6. Ta demande, point par point

| Point de ta demande | État |
|---|---|
| Gestion des tickets de caisse | Existe : import, relecture, historique, archivage. Manquent la saisie sans fichier et la modification d'un ticket confirmé |
| Ventilation automatique des éléments | Existe par catégorie. Automatique seulement pour les produits déjà vus dans le même magasin ; la première fois, chaque ligne est à classer à la main |
| Rattachement à des opérations bancaires existantes | **Manque.** Seule la création d'une nouvelle opération existe |
| Suivi des prix par produit et par magasin | Existe, d'après tes tickets seulement. Sans contenance, sans vue d'ensemble (hausses, baisses, panier) |
| Liste de courses avec les magasins où payer le moins cher | Existe, d'après le dernier prix payé. Une liste ne contient que des produits déjà au catalogue. Pas de prise en compte de l'ancienneté d'un prix ni des offres |
| Récupération des magasins du secteur | **Manque.** Les magasins sont créés à la main ou à la relecture |
| Choix des magasins d'habitude | **Manque.** Tous les magasins ont le même poids |
| Récupération des prix et des offres dans ces magasins | **Manque.** Voir la section 7 |

## 7. Sources extérieures : ce que j'ai trouvé

Recherche du 30/11/2026. Je n'ai encore appelé aucun de ces services ; ce qui suit vient de leur documentation publique et reste à essayer.

| Besoin | Source possible | Ce qu'il faut savoir |
|---|---|---|
| Magasins du secteur | OpenStreetMap (service Overpass) | Gratuit, sans compte. Donne nom, enseigne, adresse et position des supermarchés autour d'un point. Il faut lui envoyer une position ou une commune |
| Prix par magasin | Open Prices (Open Food Facts) | Base ouverte, alimentée par des contributeurs. Prix reliés à un code-barres et à un magasin OpenStreetMap. Couverture inégale selon les magasins ; je n'ai pas vérifié la tienne |
| Prix des enseignes | Aucune interface publique officielle trouvée pour Leclerc, Carrefour, Système U, Lidl, Auchan, Intermarché | Les seuls accès existants passent par l'aspiration des sites de drive : fragile (les sites changent et bloquent les robots) et contraire à leurs conditions d'utilisation. Je ne le recommande pas |
| Offres et catalogues | Aucune donnée ouverte trouvée | Les sites de catalogues sont des services privés sans accès documenté |

Deux décisions antérieures sont touchées : « lecture 100 % locale, aucun service extérieur » et « aucune donnée de localisation ». Chercher les magasins du secteur ou des prix publics suppose d'envoyer au moins une commune et des codes-barres à un service extérieur.

## 8. Propositions

Par ordre d'utilité, à mon avis.

1. **Montant juste dans la Banque.** Lire les remises comme des lignes en moins, écrire dans la Banque le total réellement payé, et ne confirmer que lorsque la somme des lignes tombe juste avec le total (ou avec une ligne d'ajustement que tu valides).
2. **Rattachement à l'opération existante.** À la confirmation, chercher sur le compte une opération du même montant à quelques jours près. Si elle existe : la rattacher et lui appliquer la ventilation, sans rien créer. Sinon : créer l'opération comme aujourd'hui. Depuis la Banque, un lien vers le ticket.
3. **Lecture des tickets de tes enseignes.** Un lecteur par forme de ticket, réglé et testé sur tes vrais tickets. Les tickets dématérialisés d'abord : ce sont les plus fiables.
4. **Ticket confirmé modifiable**, avec mise à jour de l'opération et de sa ventilation, et archivage cohérent des deux côtés.
5. **Saisie d'un ticket sans fichier.**
6. **Classement automatique dès le premier achat** : catégorie proposée d'après des mots du libellé (lait, yaourt, lessive), puis d'après tes corrections.
7. **Prix comparables** : contenance du produit et prix ramené au kilo ou au litre.
8. **Magasins du secteur et magasins d'habitude** : recherche autour d'une commune, choix de tes magasins, et calculs de la liste limités à ceux-là.
9. **Liste de courses plus libre** : article sans produit au catalogue, liste depuis les achats fréquents, prix trop ancien signalé.
10. **Offres** : faute de source ouverte, saisie rapide d'une offre vue (produit, magasin, prix, dates), prise en compte dans la liste de courses.
11. **Prix publics Open Prices**, en complément de tes tickets, si l'essai montre que tes magasins y figurent. Cela demande d'enregistrer le code-barres des produits.
12. **Vue d'ensemble des prix** : produits qui ont le plus augmenté, coût d'un panier type par magasin.
13. **Fichiers des tickets** : chiffrés et rangés hors de la base, avec une taille réduite pour les photos.
14. **Raspberry Pi** : installation de Tesseract et de Ghostscript, mesure du temps de lecture, lecture en tâche de fond si besoin.

## 9. Vérifications

| Contrôle | Résultat |
|---|---|
| Tests PHPUnit | 168 tests, verts. 8 nouveaux pour la partie Courses (unités, mots entiers, tableurs, liste de courses, relecture, import) |
| PHPStan | Aucune erreur, sur les deux configurations |
| Twig | 106 fichiers valides |
| Compatibilité PHP 8.1 | 331 fichiers contrôlés, aucune erreur |
| Parcours au navigateur, sur une copie | Import (9 fichiers), relecture, confirmation, second ticket du même magasin, liste de courses, analyses ; écran de relecture vu en clair et en sombre |

Non vérifié :

- la lecture de vrais tickets de tes enseignes (tickets fictifs seulement) ;
- la lecture sur le Raspberry Pi (Tesseract absent) ;
- les services extérieurs de la section 7 (aucun appel fait) ;
- l'usage au téléphone.

Données : aucune écriture dans la base réelle. Elle ne contenait aucune donnée Courses et n'en contient toujours pas.

## 10. Ce qui a été construit ensuite (30/11/2026)

Tes réponses du 30/11 : les 11 défauts de la section 5 sont à traiter et les 14 propositions de la section 8 sont retenues. Tu as ajouté trois demandes : les magasins allemands (avec le nom allemand des produits), le réglage des formats de ticket depuis l'application, et la lecture par Claude en renfort.

### 10.1 Lecture des tickets

Un lecteur par forme de ticket, réglé sur tes 42 fichiers de `docs/tickets` : Lidl (application), Auchan, Auchan Drive (ticket et facture), Kaufland, dm, KiK, Norma, Action, Gifi, Stokomani, Super U. Une forme inconnue passe par le lecteur de repli.

| Fichiers | Lus au centime près, sans Claude |
|---|---|
| Lidl, captures de l'application (11) | 11 |
| Auchan Drive, factures PDF (7) | 7 |
| Kaufland, tickets PDF (2) | 2 |
| Scans (22) | 7 : Action, Gifi, KiK, un Super U, trois Auchan |

Les 15 autres scans sont lus en grande partie ; l'écart vient de caractères mal reconnus par la lecture optique (un « 2,75 » lu « 2,15 »). Sur ces scans, la relecture par Claude a rendu un ticket juste dans les quatre essais faits (Auchan, Super U, dm, Kaufland).

Ce que la lecture sait faire de plus qu'avant : remises (sur la ligne de l'article, ou sur tout le panier), consigne allemande, quantités et poids, code-barres quand le ticket le porte, total à payer et moyens de paiement, date écrite en toutes lettres, long ticket scanné en deux morceaux côte à côte, ligne illisible gardée à sa place « à compléter », scan qui contient plusieurs tickets (depuis la section 11 : un ticket créé par bloc).

### 10.2 Montant juste et lien avec la Banque

- Une ligne a un montant avant remise et une remise ; le prix suivi est le prix normal, la remise est une promotion datée.
- Le ticket ne se confirme que si la somme payée des lignes égale le total à payer ; un écart normal se valide par une ligne d'ajustement.
- Paiement en plusieurs parties : chaque partie a un compte ou est « hors Banque ». Les catégories sont réparties au prorata sur chaque opération.
- Pour chaque partie payée depuis un compte : choix entre créer une opération ou rattacher une opération existante du même montant (proposée de 2 jours avant à 10 jours après la date du ticket ; les autres opérations du même montant, jusqu'à 120 jours, restent choisissables). Une opération rattachée garde montant, date et libellé ; une opération vérifiée le reste.
- Un ticket confirmé se corrige ; l'archiver retire l'opération qu'il avait créée (sauf si elle est vérifiée ou reconnue dans un relevé) et rend sa catégorie à une opération rattachée. Depuis la Banque, l'opération montre son ticket.
- Saisie d'un ticket sans fichier.

### 10.3 Prix, liste de courses, offres

Contenance lue dans le libellé et prix ramené au kilo ou au litre ; classement automatique des lignes ; article libre et produits fréquents dans une liste ; prix ancien signalé ; offres saisies à la main ; magasins d'habitude ; vue d'ensemble (plus fortes hausses, coût d'un même panier par magasin) ; pays du magasin et libellés allemands dans l'historique d'un produit ; six catégories non alimentaires.

### 10.4 Services extérieurs (toujours à la demande)

| Service | Sert à | Ce qui est envoyé | Vérifié par un vrai appel |
|---|---|---|---|
| OpenStreetMap | Magasins autour d'une commune | Nom de la commune, puis coordonnées et rayon | Oui. Lent : environ 30 s, parfois saturé |
| Open Prices | Prix publics d'un produit | Code-barres, identifiant OpenStreetMap du magasin | Oui |
| Open Food Facts | Nom allemand, contenance | Code-barres | Oui |
| Open Food Facts | Code-barres à partir d'un nom | Mots saisis | Oui, résultats peu fournis |
| Claude (Anthropic) | Relecture d'un ticket | Image aux lignes personnelles blanchies, texte sans ces lignes | Oui, 4 tickets |

Lignes retirées avant l'envoi à Claude : nom et adresse du client, bloc de la carte bancaire, nom ou numéro du caissier. Les numéros de fidélité ne sont pas retirés (ton choix). Limite : le repérage se fait à des mots connus ; une ligne personnelle d'une forme inconnue, ou que la lecture optique n'a pas su lire, n'est pas masquée.

### 10.5 Réglage d'un format depuis l'application

Depuis un ticket mal lu : texte lu numéroté, description de la forme, résultat en direct. Le format décrit les colonnes avant et après le libellé, la place du libellé (même ligne, au-dessus, en dessous, étalé sur plusieurs lignes), la ligne de détail « quantité x prix ». Il passe devant la lecture intégrée ; le supprimer la rétablit.

### 10.6 Fichiers, lecture à part, HEIC

Fichier du ticket chiffré dans la base, image ramenée à une version légère après lecture. Photo ou scan lus à part de la page (commande `app:courses:read`). Photo HEIC convertie à l'import.

### 10.7 Vérifications

| Contrôle | Résultat |
|---|---|
| Tests PHPUnit | 187 tests, verts (19 nouveaux pour la partie Courses) |
| PHPStan | Aucune erreur, sur les deux configurations |
| Twig | 111 fichiers valides |
| Compatibilité PHP 8.1 | 391 fichiers contrôlés, aucune erreur |
| Parcours au navigateur, sur une copie | Envoi de vrais scans, lecture à part, relecture par Claude, confirmation, réglage de format, magasins du secteur, offres, liste de courses, analyses, réglages ; en clair et en sombre |

Non vérifié :

- le Raspberry Pi : Tesseract, Ghostscript, lancement de la lecture à part, temps de lecture ;
- une vraie photo HEIC (l'outil de ce PC lit le HEIC mais n'en écrit pas : je n'ai pas pu en fabriquer une) ;
- une photo de ticket prise au téléphone (tes fichiers sont des scans à plat et des captures d'écran) ;
- le rattachement à une opération sur tes vraies opérations : aucune de la copie n'avait le montant du ticket confirmé ; il est vérifié par les tests automatiques ;
- les tickets E.Leclerc, Carrefour, Intermarché, Aldi : aucun dans le dossier ;
- l'usage au téléphone.

## 11. Second passage (30/11/2026, soir) : audit, lien avec la Banque, catalogue, tickets coupés

Tes demandes : auditer et fiabiliser tout le périmètre Courses, rattacher les tickets aux opérations déjà dans la Banque, capitaliser les produits par enseigne, traiter les longs tickets coupés en deux.

### 11.1 Défauts trouvés et corrigés

| Défaut | Correction |
|---|---|
| L'opération à rattacher n'était cherchée que sur le compte choisi dans le paiement : le ticket Action de 16,17 € ne trouvait pas son opération | La recherche porte sur tous les comptes (hors prêts) ; l'opération apporte son compte. Une seule opération proche : elle est déjà sélectionnée |
| Confirmer un ticket qui porte deux fois le même libellé, dans un magasin nouveau, faisait échouer l'enregistrement | Un seul libellé appris par magasin et par confirmation |
| Lidl : la ligne de poids (« 0,212 kg x 1,99 EUR/kg ») devenait un article à 0 € et la remise suivante se perdait | Le poids complète l'article qui précède |
| Super U : sans date de vente lisible, la date de fin d'une offre (« Du … au … ») était prise pour la date du ticket | Les dates d'une période ne sont plus jamais retenues ; la date reste vide et la relecture la demande |
| Bande Auchan Drive de deux commandes : seul le premier ticket était lu | Un ticket par bloc, chacun avec son paiement, à partir du même fichier |
| Long ticket coupé en deux : Claude recevait la feuille découpée en travers | Chaque morceau est lu puis envoyé à part, le début (à gauche) avant la suite (à droite). Trois scans à un seul morceau étaient pris à tort pour des tickets coupés : la détection exige deux morceaux larges |
| Toutes les catégories de Courses pointaient vers « Alimentation » | Correspondance que tu as validée ; cinq catégories créées dans la Banque (Animaux, À classer, Papeterie, Bricolage & Jardin, Maison & Décoration) |
| Propositions de catégorie : les mots appris sur des tickets jamais relus se renforçaient tout seuls ; « jus de pomme » allait aux fruits, « Kinder-Hose » aux sucreries | Seuls les tickets relus par toi apprennent ; liste de mots refaite, produits transformés avant les fruits et légumes |
| Un ticket Auchan pouvait être rangé dans le magasin « Auchan Drive » sur une simple ressemblance | Sans relecture, seule une correspondance sûre vaut (nom identique ou en-tête déjà associé) ; la ressemblance reste une proposition à l'écran |
| Prix au kilo affichés avec quatre décimales | Deux décimales |
| Doublon cherché seulement le même jour parmi les tickets confirmés | Même enseigne, même total, à trois jours près, y compris parmi les tickets à relire |

### 11.2 Ce qui est nouveau

- **Confirmation sans relecture des tickets sûrs** (réglable, active) : lignes justes avec le total lu, paiements qui font ce total, et chaque paiement par carte retrouve une seule opération réelle de la Banque, du même montant, de 2 jours avant à 10 jours après, tous comptes confondus. Avant ta première opération dans la Banque : confirmé « hors Banque ». Sinon le ticket reste à relire, avec la raison écrite (écart, aucune opération, plusieurs opérations, réglé sans carte, date illisible, doublon possible).
- **Montant proche** : sans opération du montant exact, l'écran de relecture montre les opérations d'un montant voisin (le total lu est peut-être faux, ou l'opération regroupe plusieurs tickets).
- **Page d'un magasin** : tous les produits achetés là, dernier prix, prix au kilo ou au litre, nombre d'achats, et le prix le plus bas relevé ailleurs.
- **Libellé d'un produit selon l'enseigne** (Analyses, fiche du produit) et **fusion de deux produits** ou **de deux magasins** créés en double.
- **Classer les produits** : une page pour ranger d'un coup les produits restés dans « Autres » ; les tickets confirmés suivent et la répartition de leurs opérations est refaite dans la Banque. Il en va de même quand tu changes la catégorie d'un produit sur sa fiche.
- Commandes `app:courses:import-folder` et `app:courses:remap-categories` (voir `docs/commands.md`).

### 11.3 Chargement de tes 42 fichiers dans la vraie base

Sauvegarde faite avant (`bdd/data.db.backup-20261130-200655`). Résultat : 43 tickets (une bande en portait deux).

| | Tickets |
|---|---|
| Confirmés sans relecture, rattachés à une opération existante | 23 |
| Confirmés sans relecture, hors Banque (Lidl d'avant tes comptes) | 11 |
| À relire | 9 |
| En échec | 0 |

- La Banque compte toujours 944 opérations et la même somme qu'avant : aucune opération créée, supprimée ni changée de montant. Les 23 opérations rattachées ont pris la répartition par catégorie de leur ticket ; archiver un ticket rend à son opération la catégorie qu'elle avait.
- Claude a relu 15 scans (1,00 $ estimé) ; ses 15 lectures ont été retenues.
- Catalogue : 487 produits, 14 magasins, 701 lignes de ticket.
- 94 produits sont dans « Autres », donc leur part des opérations est dans « À classer » : page « Classer les produits ».
- À relire : trois tickets sans date lisible (Norma, deux Super U) ; un ticket Auchan dont aucune opération n'a le montant ; les deux commandes Auchan Drive du 12/10 (13,28 € et 1,08 €), en double (facture et bande scannée) et sans opération de ces montants ; le scan de la commande du 27/09, doublon de sa facture déjà confirmée.

### 11.4 Vérifications

| Contrôle | Résultat |
|---|---|
| Tests automatiques | 196 tests, tous verts (dont 5 nouveaux parcours : confirmation sans relecture, cas non sûrs, bande de deux tickets, page d'un magasin et fusion, classement des produits) |
| PHPStan (général et Banque), gabarits Twig, compatibilité PHP 8.1 | aucune erreur (113 gabarits, 398 fichiers) |
| Parcours au navigateur, sur une copie chargée des 42 fichiers | Liste des tickets, relecture avec opération présélectionnée, correction d'un ticket confirmé sans relecture, archivage (l'opération retrouve sa catégorie), pages des magasins, produits, analyses, réglages |

Non vérifié : le Raspberry Pi ; une photo prise au téléphone ; un ticket coupé en plus de deux morceaux ou posé autrement que gauche puis droite (tu as confirmé que cela n'arrive pas).

### 11.5 Opération partagée par plusieurs tickets, et doublon de facture (30/11/2026, fin de soirée)

Tes deux remarques, et ce que l'audit a montré :

- **Les 43,16 € du 29/09.** L'application avait bien cherché 43,16 € (les deux bons d'achat de 20 € déduits des 83,16 €), pas 83,16 €. L'opération existait, mais elle était déjà rattachée à la facture numérique de cette même commande, confirmée juste avant ; le scan en était le doublon. Deux défauts : le message disait « aucune opération trouvée » au lieu de le dire, et le contrôle de doublon avait manqué le scan parce que l'enseigne y était lue « Auchan » et non « Auchan Drive ». Corrigé : le ticket est signalé « doublon probable du ticket du …, qui porte déjà l'opération de … € », avec le lien, et reste à relire.
- **Deux commandes réglées en une fois.** Une opération de la Banque peut maintenant porter plusieurs tickets.

Règles retenues (tes réponses) :

1. D'abord une opération du montant exact de chaque ticket. Ce n'est que s'il n'y en a pas que l'application cherche une opération égale à la somme de ce ticket et d'un ou plusieurs autres tickets à relire.
2. Peuvent partager une opération : des tickets de la même enseigne, à un jour d'écart au plus, qu'ils viennent du même fichier ou non, sans limite de nombre.
3. Une seule combinaison possible : les tickets sont confirmés sans relecture et rattachés à la même opération. Plusieurs combinaisons : à relire, l'écran les propose.
4. L'opération garde son montant, sa date, son libellé et sa vérification. Sa répartition par catégorie réunit les tickets, chacun pour le montant de son paiement. Tant qu'un des tickets n'est pas confirmé, sa part garde la catégorie que l'opération avait. Archiver un ticket refait la répartition avec ceux qui restent ; archiver le dernier rend à l'opération sa catégorie d'origine.
5. À l'écran de relecture, l'opération partagée est proposée et dite telle (« partagée avec le ticket de … € du … ») ; depuis la Banque, l'opération montre tous ses tickets.

Nouveau aussi : le bouton « Revérifier les tickets à relire » (liste des tickets) et la commande `app:courses:confirm-sure`, à utiliser après avoir ajouté des opérations dans la Banque ou archivé un doublon.

Dans ta base (sauvegarde `bdd/data.db.backup-20261130-212757`) : le scan en double de la commande du 27/09 est archivé ; les deux factures du 12/10 (13,28 € et 1,08 €) sont confirmées et se partagent l'opération de 14,36 € du 13/10, répartie en Animaux 13,28 € et Alimentation 1,08 €. Tu avais déjà archivé toi-même les deux tickets de la bande scannée et confirmé trois autres tickets. Il ne reste aucun ticket à relire ; la Banque compte toujours 944 opérations pour la même somme.

Vérifié : 198 tests verts (dont deux nouveaux parcours : opération partagée par une bande, puis par deux fichiers à un jour d'écart, et doublon probable), essai sur une copie de ta base avant de toucher la vraie. Non vérifié au navigateur : l'affichage de l'opération partagée dans l'écran de relecture (couvert par les tests côté serveur seulement).

## 12. Recherche des produits par Claude et catalogue par nom usuel (02/12/2026)

Ta demande : que Claude recherche chaque produit à partir de son libellé (catégorie, rapprochements entre enseignes), et que le catalogue se lise par nom usuel, avec la photo quand elle existe, et l'évolution du prix par enseigne au clic.

### 12.1 Ce qui est construit

- **Recherche d'un produit.** Claude reçoit les libellés du produit avec l'enseigne et le pays, son code-barres et sa contenance s'ils sont connus, son dernier prix et sa catégorie. Il interroge Open Food Facts (c'est l'application qui exécute la recherche), puis le web quand il ne trouve rien. Il rend : le nom usuel (français, sans marque, avec la contenance), la marque, la contenance, la catégorie, le code-barres de la fiche ouverte si c'est bien le même article, une fiche voisine pour la photo, et son degré d'assurance.
- **Ce qui est appliqué.** Le nom usuel (le produit rejoint le groupe de ce nom), la marque, la contenance si elle manquait, la catégorie sauf celle que tu as choisie toi-même, la photo. Une recherche peu assurée ne change rien : le produit reste dans « Produits sans nom usuel ». Les tickets confirmés et la répartition de leurs opérations dans la Banque suivent les nouvelles catégories.
- **Deux niveaux.** Le nom usuel regroupe les produits équivalents de toutes les marques. Deux fiches du même article sont réunies d'office quand c'est sûr (même code-barres, ou même nom usuel, même marque et même contenance) ; sinon le rapprochement est proposé (Courses > Produits > rapprochements proposés), à accepter ou refuser.
- **Catalogue.** La page Produits est la vue par nom usuel : photo, catégorie, prix par enseigne, dépliable en articles et en libellés de ticket. Le bouton « Vue détaillée » rend la table d'avant, un produit par ligne. Un clic sur un nom usuel ouvre l'évolution de son prix, une courbe par enseigne (au kilo ou au litre dès que tous les achats le permettent), le dernier prix par enseigne, ses articles et ses achats.
- **Fiche d'un produit.** Nom usuel et marque modifiables à la main, bouton « Rechercher avec Claude », état de la dernière recherche.
- **Réglages.** Recherche automatique des nouveaux produits (éteinte tant que tu n'as pas choisi le modèle et le plafond), modèle, plafond mensuel en nombre de produits, compteur du mois à part de celui des lectures de tickets.
- **Commande** `app:courses:research-products` (voir `docs/commands.md`).

### 12.2 Essai réel sur 20 produits (copies de ta base)

Les mêmes 20 produits, pris à tour de rôle dans les enseignes.

| | Opus 5.5 | Sonnet 5.5 |
|---|---|---|
| Produits nommés | 19 sur 20 | 17 sur 20 |
| Laissés tels quels (libellé trop obscur) | 1 | 3 |
| Photos trouvées | 5 | 3 |
| Recherches Open Food Facts / web | 14 / 0 | 9 / 0 |
| Coût estimé | 0,29 $ | 0,12 $ |
| Durée | environ une minute | moins d'une minute |

Un premier essai avait été fait avec une recherche Open Food Facts qui ne rendait rien dès que la demande comptait plusieurs mots : je l'ai corrigée (la recherche ouverte n'accepte que les fiches qui portent tous les mots ; l'application complète maintenant par celles qui en portent le plus) et j'ai refait l'essai. Les quatre passes ont coûté 0,83 $ au total.

Ce que l'essai montre :

- Opus lit mieux les libellés difficiles : « POUCE OEUFS SOL X6 » donne « Œufs de poules élevées au sol x 6 » (Sonnet : « plein air ») ; « ROSE LED VER,BO » donne une rose sous cloche en verre (Sonnet, au premier essai : « verte »).
- Les photos sont rares : Open Food Facts connaît mal les marques d'enseigne et pas du tout le bazar. Sans images du web (ton choix), il faut s'attendre à une photo pour un produit sur quatre ou cinq.
- La recherche sur le web n'a presque pas servi : Claude identifie la plupart des produits par le libellé.
- Le coût pour les 537 produits serait de l'ordre de 8 $ avec Opus et de 3 $ avec Sonnet, d'après ces 20 produits.

### 12.3 Rattrapage de ta base (02/12/2026, Opus 5.5)

Tes choix : Opus 5.5, rattrapage lancé, recherche automatique active avec un plafond de 500 produits par mois. Sauvegarde faite avant : `bdd/data.db.backup-20261202-195151`.

| | |
|---|---|
| Produits recherchés | 537 |
| Nommés et regroupés | 528, sous 449 noms usuels |
| Laissés tels quels (libellé trop obscur) | 9 |
| Noms usuels achetés dans au moins deux enseignes | 45 (8 produits seulement l'étaient avant) |
| Photos | 150 produits |
| Catégories changées | 126 produits ; il reste 7 produits en « Autres » (87 avant) |
| Fiches réunies d'office | 4 |
| Rapprochements proposés | 19, à accepter ou refuser |
| Recherches Open Food Facts / web | 457 / 44 |
| Durée | 32 minutes |
| Coût estimé | 9,84 $ (l'essai laissait attendre environ 8 $) |

Dans la Banque : toujours 959 opérations pour la même somme. La répartition de 17 des 27 opérations rattachées a suivi les nouvelles catégories ; la part rangée dans « À classer » est passée de 373,20 € à 42,79 €.

### 12.4 Limites connues, non vérifié

- Le nom usuel garde parfois la marque quand le produit n'a pas d'autre nom (« Bonbons Haribo Color-Rado »).
- Deux produits équivalents ne sont regroupés que si Claude leur a donné exactement le même nom usuel : des variantes d'écriture peuvent subsister (à corriger depuis la fiche du produit, champ « Nom usuel »).
- La contenance est parfois déduite du prix (« format 500 g supposé ») : la recherche le dit alors dans sa remarque, qui n'est pas gardée dans la base.
- Le lancement à part de la recherche après un ticket n'a été vérifié que par les tests, pas sur un vrai envoi.
- Non vérifié sur le Raspberry Pi.

## 13. Ergonomie, familles et unités de comparaison (02/12/2026, soir)

Demande : de grandes familles avec des sous-catégories, la fiche d'un produit en fenêtre plutôt qu'en nouvelle page, une liste de courses que l'on compose sans connaître les libellés des tickets, des prix ramenés à une même unité, des magasins et des enseignes cohérents, des photos et des logos, et les prix du jour par recherche ouverte.

### 13.1 Tes décisions

- Les 18 catégories deviennent les familles ; je propose les sous-catégories, Claude y range les produits. La Banque reste liée à la famille.
- Fiche d'un produit en fenêtre partout où un produit apparaît ; la page complète reste accessible.
- Tu prépares à l'ordinateur et tu lis la liste au téléphone en magasin.
- Une unité de comparaison par nom usuel : kilo, litre, ou unité comptée (œuf, couche, lingette, lavage…). Le prix payé reste visible.
- Le nom usuel ne porte ni marque ni contenance : « Coquillettes » réunit le paquet de 500 g et celui de 1 kg.
- Une ligne de liste est un nom usuel ; l'application prend l'article le moins cher de chaque magasin, sauf si tu choisis un article.
- La liste dit les deux lectures : tout dans un magasin, ou chaque article au moins cher.
- Magasins : doubles sûrs réunis d'office, à l'import aussi ; un hypermarché et son Drive sont deux magasins de la même enseigne.
- Photos envoyées à la main, gardées dans la base ; logos cherchés sur Wikimedia, remplaçables à la main.
- Prix du jour : Open Prices et Claude sur le web, à la demande depuis une liste ; la commune du magasin peut partir chez Anthropic.
- L'accueil de Courses est la liste en préparation.

### 13.2 Ce qui est construit

**Navigation.** Cinq onglets suivent le parcours : Mes courses, Catalogue, Comparer, Tickets, Magasins. Le reste (dépenses, offres, familles, listes, profils d'import, réglages) est sous « Plus ». L'ancien tableau de bord est devenu « Dépenses ».

**Mes courses** (accueil). À gauche le catalogue : recherche, « Mes habituels », familles, sous-catégories, une carte par nom usuel avec photo et prix par enseigne. À droite la liste : quantités, prix de chaque ligne, total. En tête de liste, les deux lectures (« Au moins cher, dans N magasins » avec l'économie, et « Tout chez … » pour chaque magasin, avec ce qui y manque). Un article hors catalogue se tape en bas de liste. Chaque geste est enregistré sans recharger la page.

**En magasin.** Le même écran, bouton « En magasin » : un bloc par magasin à visiter, les articles rangés par famille, une grande case à cocher par ligne, une barre d'avancement. Sur téléphone, les onglets s'effacent pour ne laisser que la liste.

**Fiche d'un produit.** Elle s'ouvre en fenêtre depuis le catalogue, la liste, la page d'un magasin, la comparaison, la vue détaillée et les rapprochements : dernier prix par enseigne dans l'unité de comparaison (avec le prix payé, la date et la source), courbe par enseigne, articles avec leurs libellés de ticket par enseigne, achats. On y envoie une photo, on y complète une contenance, on y change le nom usuel, la sous-catégorie et l'unité de comparaison. La même adresse ouvre la fiche en page complète (nouvel onglet, ou sans JavaScript).

**Comparer.** Deux à quatre produits choisis par recherche, famille et sous-catégorie : un tableau enseigne par produit dans la même unité, le moins cher marqué, et une courbe par produit. L'adresse garde la sélection.

**Unité de comparaison.** Chaque nom usuel a la sienne. Un prix au kilo se déduit de la contenance (du ticket, du produit, ou saisie) ; un prix à l'unité comptée, du nombre d'unités du paquet. Un prix qui ne peut pas être ramené à l'unité reste affiché tel que vendu, marqué « à compléter », et n'entre pas dans le classement.

**À compléter.** L'écran liste les articles dont le prix ne se ramène pas à l'unité de leur nom usuel. Quand Claude a pu estimer la contenance, la case est pré-remplie avec ce que le prix devient (« soit 11,45 € / kg ») ; rien n'est utilisé tant que tu n'as pas enregistré.

**Familles et sous-catégories.** Page « Familles et sous-catégories » : ajouter, renommer, retirer une sous-catégorie. Les familles créées par défaut ont retrouvé leurs accents (« Épicerie salée », « Crèmerie & Produits laitiers »…).

**Magasins et enseignes.** Les doubles sûrs sont signalés et réunis d'un bouton ; à l'import, un en-tête écrit autrement (accents, tirets, espaces, commune en plus court) retrouve son magasin. Chaque enseigne a sa fiche et son logo ; « Auchan Drive » compte avec « Auchan ».

**Rangement par Claude** (`app:courses:tidy-catalogue`). Par famille, sans recherche sur le web : sous-catégorie, unité de comparaison, nom usuel harmonisé (sans marque ni contenance), contenance sûre enregistrée, contenance probable proposée. Un produit nouvellement nommé par la recherche est rangé dans la foulée.

**Prix du jour** (bouton sur une liste). Claude cherche, magasin par magasin, le prix actuel des articles de la liste ; un prix n'est gardé qu'avec sa page d'origine.

### 13.3 Ce qui a été fait sur ta base

Sauvegardes avant chaque écriture, dans `bdd/` : `data.db.backup-20261202-212507` (schéma), `-213340` (magasins), `-215134` (noms des familles), `-215303` (rangement), `-220438`, `-220924` (contenances).

| | |
|---|---|
| Magasins | 17 → 15 : « AuchanDrive Schweighouse » réuni à « Auchan Drive Schweighouse-Sur-Moder », « Super U Woërth » à « Super U Woerth » ; « Auchan » renommé « Auchan Schweighouse-sur-Moder » |
| Enseignes | 10, dont 8 avec logo (il manque Norma et Super U, à envoyer à la main) |
| Sous-catégories créées | 95 |
| Articles rangés dans une sous-catégorie | 525 sur 533 |
| Noms usuels | 449 → 405 (234 renommés, 45 réunis à un autre) ; 8 articles restent sans nom |
| Noms usuels avec une unité de comparaison | 403 (281 au kilo, 48 au litre, 35 à l'unité comptée, 39 à la pièce) |
| Contenances | 2 enregistrées d'office, 104 proposées à confirmer, 261 articles à compléter en tout |
| Rapprochements d'articles proposés | 31 (19 avant), à accepter ou refuser |
| Coût du rangement | 3,26 $ (2,07 $ pour les noms, sous-catégories et unités ; 1,19 $ pour les contenances) |

Banque : toujours 959 opérations pour la même somme, 62 répartitions inchangées. Le rangement ne touche pas aux familles, donc pas à la Banque.

Le journal des changements de nom est dans `var/courses/rangement-20261202.txt`.

### 13.4 Essais payants (copies de la base)

| Essai | Résultat | Coût |
|---|---|---|
| Rangement, 2 familles, 19 articles | 7 noms changés, 4 fiches réunies, 3 contenances | 0,11 $ |
| Contenances, 1 famille, 63 articles | 34 propositions | 0,23 $ |
| Prix du jour, 5 produits, Lidl et Auchan Drive (recherche seule) | 0 prix sur 10 | 0,49 $ |
| Prix du jour, 5 produits, Kaufland et Auchan Drive (recherche et ouverture des pages) | 1 prix sur 10 | 1,09 $ |

Total : 1,92 $ sur les 3 $ accordés.

### 13.5 Limites connues, non vérifié

- **Prix du jour : rendement faible.** Un prix trouvé sur vingt recherches à l'essai, pour environ 0,50 $ par magasin. Les drives (Auchan) ne montrent leurs prix qu'une fois un magasin choisi sur leur site, ce que Claude ne peut pas faire ; Kaufland ne publie que quelques articles. La fenêtre de lancement le dit.
- **Open Prices** n'a rien pu donner : aucun de tes magasins n'est relié à OpenStreetMap (Magasins > Magasins du secteur).
- **261 articles à compléter.** Tant qu'ils ne le sont pas, leur prix reste « à la pièce » et ne se compare pas ; 104 ont une proposition à vérifier.
- Le rangement s'est arrêté sur une erreur à sa toute dernière étape (cache de l'application renouvelé pendant qu'il tournait, parce que je modifiais le code) : tout était déjà enregistré, l'étape manquante a été rejouée. Le résumé final n'a donc pas été imprimé ; les chiffres ci-dessus viennent de la base.
- Le lancement à part des prix du jour depuis le bouton n'a été vérifié que par la commande, pas depuis le navigateur sur ta base.
- Le nom usuel d'une fiche réunit des articles que Claude juge interchangeables : à corriger depuis la fiche si un regroupement te paraît faux.
- Non vérifié sur le Raspberry Pi (l'extension GD de PHP y est nécessaire pour les photos et les logos).
- La suite Playwright du projet (`npx playwright test`) n'a pas été rejouée ; les écrans ont été parcourus au navigateur sur une copie de la base, en clair, en sombre et en largeur de téléphone.

### 13.6 Vérifications

200 tests verts (1 550 vérifications), dont six nouveaux pour cette demande ; PHPStan (général et Banque) sans erreur ; 119 gabarits valides ; compatibilité PHP 8.1 sur 439 fichiers ; conteneur de services valide ; schéma de la base en accord avec le code.

## 14. Audit complet du 03/12/2026 : défauts, corrections, questions, propositions

Demande : inspecter toute la partie Courses (fonctionnement, moteurs, interactions, cohérence, écrans), corriger les défauts objectifs au fil de l'eau, proposer de vraies améliorations inspirées de ce que font les plateformes professionnelles. Règles convenues : rien deviner ; corriger sans demander un défaut objectif (calcul faux, plantage, affichage cassé, incohérence entre deux écrans, faille) ; s'arrêter et demander dès qu'une correction touche une règle métier, une décision déjà prise, la structure de la base ou le lien avec la Banque ; les améliorations sont proposées, pas construites.

### 14.1 Méthode

- **Lecture du code** en cinq passes : liste de courses, magasins et services extérieurs ; relecture, confirmation et lien avec la Banque ; sécurité des routes (plus de 70) ; catalogue, noms usuels et prix ; lecture des tickets. Périmètre : 9 contrôleurs, une soixantaine de services, 23 entités, 31 gabarits, environ 31 000 lignes.
- **Contrôles sur une copie de ta base**, en lecture seule : sommes des lignes, des paiements et des répartitions, lignes orphelines, libellés réels pour vérifier chaque défaut de calcul avant de le corriger.
- **Parcours au navigateur** (Chromium piloté par Playwright) : 42 pages en largeur de bureau et de téléphone, puis les gestes corrigés rejoués un par un.
- **Chaque constat est rangé** : « vérifié » (rejoué, ou lu dans le code par moi et confirmé sur les données) ou « relevé à la lecture, non rejoué ». Seuls les premiers ont été corrigés.

### 14.2 Incident : des essais au navigateur ont écrit dans ta vraie base

Le serveur d'essai (port 8092) devait tourner sur une copie. Il tournait sur `bdd/data.db`.

**Cause.** Lancé par `DATABASE_URL=<copie> php -S …`, le serveur intégré de PHP ne range pas les variables d'environnement là où Symfony les cherche (`$_ENV`, `$_SERVER`) : la valeur du fichier `.env` a gagné. Les commandes `bin/console`, elles, respectent la variable ; j'avais vérifié la redirection par une commande, pas par le serveur web.

**Ce qui a été écrit** (comparaison table par table avec la copie prise à 09 h 09) : 9 lignes dans ta liste « Test », un ticket n° 44 resté « lecture en cours » (envoi d'essai de `Ticket-Gifi-1.pdf`), son fichier, deux lignes du journal, et la date de dernière connexion. Rien dans la Banque, les produits, les magasins, les prix ; aucun appel payant.

**Réparation**, avec ton accord : sauvegarde `bdd/data.db.backup-20261203-100200` (état d'avant nettoyage), répétition sur une copie fraîche, puis suppression de ces 13 lignes par un script qui refuse d'agir si l'état ne correspond pas exactement à ce qui était décrit. Contrôle : la base est identique à la copie de 09 h 09, hors date de dernière connexion. Les compteurs internes de numérotation n'ont pas été remis en arrière (le prochain ticket portera le n° 45) ; la base n'a pas été compactée.

**Ce qui change dans la méthode** : serveur d'essai lancé avec `php -d variables_order=EGPCS -S …`, base vérifiée **par HTTP** (panneau du profileur) avant chaque série, date de modification de la vraie base contrôlée après chaque série. Les essais ci-dessous ont été rejoués ainsi ; la vraie base n'a plus bougé.

À savoir : la section 13.5 parle d'écrans « parcourus au navigateur sur une copie de la base ». Je ne sais pas comment ce serveur-là avait été lancé ; la liste « Test », créée le 02/12 à 20 h 28 et vide, pourrait en venir (question 24).

### 14.3 Ce qui tient

| | |
|---|---|
| Tickets | 43, dont 39 confirmés (36 sans relecture) et 4 archivés |
| Sommes | Lignes = total pour chaque ticket ; paiements = total ; répartitions = montant de l'opération pour les 27 opérations liées |
| Catalogue | 537 produits, 450 noms usuels (45 archivés, vides), 17 magasins (2 archivés), 701 lignes de ticket, aucune ligne orpheline |
| Accès | Toutes les routes exigent une session ; aucune ne laisse lire ou modifier les données d'un autre compte ; jeton sur tous les envois ; pas d'injection relevée (SQL, commande, HTML) ; les appels extérieurs ne visent que des adresses fixes |
| Répartition en Banque | Le calcul en centimes entiers tombe toujours juste ; l'écran de relecture et le serveur calculent les mêmes totaux |

### 14.4 Défauts corrigés

| Domaine | Défaut | Correction |
|---|---|---|
| Liste | Le « + » d'une carte du catalogue créait une **seconde ligne** quand l'unité de la ligne avait été changée | Le « + » augmente la ligne existante (`course_shop.js`, `prepare.html.twig`) |
| Liste | Une coche restait affichée alors que l'envoi avait échoué (réseau coupé en magasin) | La coche revient en arrière |
| Liste | Des gestes rapides recevaient leurs réponses dans le désordre : l'écran pouvait afficher un état plus ancien que le serveur | Les envois partent un par un, dans l'ordre |
| Liste | Une liste archivée restait modifiable ; aucune commande à l'écran pour archiver une liste | Refus côté serveur ; bouton d'archivage sur l'écran des listes |
| Magasins | Réunir deux magasins perdait « magasin habituel » et laissait les prix du jour sur le magasin archivé | Les deux suivent le magasin gardé (`CourseStoreManager`) |
| Catalogue | **Renommer un nom usuel décrochait** ses lignes de liste et ses prix du jour : la ligne s'affichait « hors catalogue », sans prix | Ils suivent le nouveau nom (`CourseProductManager::replaceGroup`) |
| Catalogue | Réunir deux produits perdait prix du jour, nombre d'unités, marque et photo ; le nom usuel vidé gardait des lignes de liste | Tout suit le produit gardé |
| Catalogue | Corriger seulement une majuscule ou un accent d'un nom usuel restait sans effet | L'écriture est corrigée, la fiche garde son adresse |
| Catalogue | « Le moins cher » était marqué quand une seule enseigne avait un prix comparable | Marqué à partir de deux enseignes |
| Catalogue | Le bouton « Fusionner dans ce produit » faisait l'inverse (c'est le produit affiché qui est archivé) | « Fusionner dans le produit choisi » |
| Catalogue | La photo envoyée à la main était ignorée sur l'évolution des prix et la fiche d'un produit | Elle passe devant l'image d'Open Food Facts, comme ailleurs |
| Prix | Un simple « X10 » sur le ticket effaçait la contenance en grammes du produit (aucun cas dans ta base aujourd'hui) | La contenance mesurée du produit sert |
| Tickets | La page d'un long ticket pesait **5,8 Mo** (la liste des 533 produits répétée à chaque ligne) | 233 Ko : la liste est écrite une fois et versée à l'ouverture |
| Tickets | Sur cette page, une ligne dont le produit est archivé présélectionnait le premier produit de l'alphabet : un clic sur « OK » l'aurait réaffectée | Le produit de la ligne reste sélectionné |
| Tickets | Saisie perdue sans un mot quand le ticket avait été confirmé entre-temps | Message explicite |
| Tickets | Un double clic sur « Confirmer » envoyait deux demandes | Une seule part |
| Tickets | Archiver un ticket déjà archivé refaisait le travail ; « Relire avec Claude » acceptait un ticket archivé ou en cours de lecture | Refus avant tout appel payant |
| Tickets | L'historique s'arrêtait à 100 tickets en annonçant ce nombre comme le total | Vrai total, pages de 100 |
| Tickets | Le nombre de « confirmés sans relecture » après une vérification était estimé sur une fenêtre de temps | Compte exact |
| Lecture | **Un ticket qui faisait planter la lecture bloquait tous les suivants** (`app:courses:read`) | Chaque ticket est isolé ; celui en erreur passe « lecture échouée », rien de lui n'est enregistré à moitié |
| Lecture | La page d'envoi affirmait « analyse locale » alors que le ticket peut partir chez Claude | Le texte dit ce qui part, selon tes réglages |
| Lecture | **Un nom de client en capitales (« MME … ») n'était pas masqué** avant l'envoi à Claude, ni l'adresse qui suit | Masqué ; une ligne d'article qui commence comme une civilité (« MR PROPRE 2,49 ») ne l'est plus |
| Lecture | Lecteur générique : le total était pris sur le **sous-total**, les remises imprimées après étaient perdues | Le sous-total ne sert que faute d'autre total |
| Lecture | Fichier de plusieurs tickets : un échec laissait un ticket « en cours de lecture » pour toujours | Il passe « lecture échouée » |
| Lecture | `import-folder` : un ticket refusé pouvait être enregistré à moitié avec le suivant | Rien du ticket refusé n'est gardé |
| Lecture | Fichier texte ou CSV enregistré par Windows : toutes les lignes accentuées étaient perdues | Converti en UTF-8 |
| Lecture | Une date impossible rendue par Claude (30 février) devenait le 2 mars | Refusée : la date reste à saisir |
| Lecture | Une erreur inattendue de la relecture par Claude faisait échouer tout le ticket | La lecture locale reste, avec une remarque |
| Lecture | CSV : « 1,234.56 » était lu 1,23456 | Lu 1 234,56 |
| Lecture | Le message d'échec de Tesseract affichait tout le `PATH` du serveur à l'écran | Première ligne de l'erreur seulement |
| Sécurité | Après l'ajout d'un magasin du secteur, le paramètre `back` pouvait renvoyer vers un autre site | Adresse interne seulement |
| Sécurité | Le filtre des adresses d'image d'Open Food Facts acceptait d'autres domaines | Domaine vérifié en entier |
| Sécurité | Un fichier nommé `.heic` partait vers l'outil de conversion sans contrôle de son contenu | Signature du fichier vérifiée avant |
| Sécurité | Une photo de très grande taille arrêtait PHP net (mémoire) | Les traitements de confort sont sautés quand l'image ne tient pas en mémoire |
| Sécurité | Sous Linux, la copie temporaire en clair d'un ticket était lisible par les autres comptes de la machine | Droits réservés au serveur |

Nouveaux fichiers : `assets/controllers/course_product_select_controller.js`, `tests/Unit/Course/CourseReadingSafeguardsTest.php` ; un test de plus dans `CourseShopTest`.

### 14.5 Ce qui demande ton choix (rien n'est corrigé)

« Vérifié » : lu par moi dans le code ou constaté sur les données. « Relevé » : signalé par une passe de lecture, pas encore rejoué ; à confirmer avant toute correction.

**Lien avec la Banque**

| N° | Constat | État | Ma recommandation |
|---|---|---|---|
| 1 | Relecture : si la liste des opérations de la Banque ne peut pas être lue (réseau, session expirée), l'écran sélectionne « Créer une nouvelle opération » et écrit « Aucune opération de ce montant ». Risque : une dépense en double | Vérifié (`course_receipt_review_controller.js`) | Ne rien présélectionner et écrire « opérations non lues, réessayez » |
| 2 | Correction d'un ticket confirmé dont le montant change : l'opération qu'il porte n'est plus proposée (elle n'a plus « le bon montant ») ; à l'enregistrement elle est détachée ou supprimée, et une autre est créée | Vérifié dans le code (`CourseBankBridge::candidates`), non rejoué | Toujours proposer l'opération actuelle en tête, avec l'écart affiché |
| 3 | Archiver un ticket **supprime** l'opération qu'il avait créée (sauf vérifiée ou figée). C'est annoncé dans la fenêtre de confirmation | Vérifié (`CourseBankBridge::release`) | L'archiver dans la Banque au lieu de la supprimer |
| 4 | Deux tickets de même enseigne et même total à trois jours près : le second n'est jamais confirmé sans relecture (doublon possible) | Vérifié | Garder cette prudence |
| 5 | `app:courses:remap-categories` ne referait pas les répartitions des opérations | Relevé | À vérifier ensemble avant de s'en resservir |

**Prix, liste, catalogue**

| N° | Constat | État | Ma recommandation |
|---|---|---|---|
| 6 | « Dernier prix connu par enseigne » affiche en réalité le prix **le plus bas** parmi les articles du nom usuel | Vérifié | Renommer le libellé ; ne pas changer le calcul |
| 7 | Un prix de 2025 pèse autant qu'un prix d'hier dans « le moins cher » (il est seulement marqué « ancien ») | Vérifié | Un prix ancien ne gagne pas contre un prix récent d'une autre enseigne |
| 8 | Un prix du jour trouvé en promotion sur le web serait repris comme prix normal pendant 180 jours | Relevé | Le traiter comme une offre courte |
| 9 | Liste : « Tout chez X : 18,03 € (1 article sans prix) » s'affiche à côté d'un total complet de 16,21 €. Les deux ne se comparent pas | Vérifié à l'écran | Classer d'abord les magasins qui ont tout ; écrire « + 1 article sans prix » |
| 10 | Lecture « au moins cher » : cinq magasins pour 1,82 € d'économie | Vérifié à l'écran | Voir proposition C |
| 11 | « Produits dont le prix a le plus changé » : Haribo + 240 % (1,76 € → 5,99 €). Ce sont des paquets différents rangés sous le même produit, comparés à la pièce | Vérifié sur tes données | Ne comparer que même enseigne et même contenance, ou au kilo ; sinon ne pas afficher d'écart |
| 12 | Lecteur générique : un retour de consigne (« Pfandrückgabe −0,25 ») est lu comme une remise sur l'article précédent | Vérifié dans le code | En faire une ligne « consigne » négative |
| 13 | Norma : la lecture s'arrête au premier moyen de paiement ; un ticket payé en deux fois perdrait le second | Vérifié dans le code, pas de vrai ticket pour le montrer | Attendre un vrai ticket payé en deux fois |
| 14 | « COCA 33CL X6 » serait lu 330 ml et non 1,98 L. Aucun libellé de ta base n'a cette forme ; « X3 900G » (total déjà écrit) est bien lu | Vérifié | Ne rien changer tant qu'un vrai ticket ne le montre pas |

**Claude et coûts**

| N° | Constat | État | Ma recommandation |
|---|---|---|---|
| 15 | Le plafond du mois compte des appels (50), pas des dollars ; la relecture à la demande et le rangement n'y entrent pas ; un appel payé peut ne pas être compté si la lecture plante juste après | Vérifié en partie | Un budget unique en dollars (proposition G) |
| 16 | Deux produits auxquels Claude donne le même code-barres seraient réunis d'office | Relevé | Proposer le rapprochement au lieu de le faire |
| 17 | Une contenance de confiance « moyenne » serait appliquée d'office par la recherche | Relevé | La proposer, comme le fait déjà le rangement |
| 18 | Le même fichier envoyé deux fois donne deux tickets, sans avertissement (l'empreinte du fichier est calculée mais jamais comparée) | Vérifié (essai d'envoi) | Avertir à l'envoi : « déjà envoyé le … » |

**Avant toute mise sur internet** (dépasse la partie Courses)

| N° | Constat | État | Ma recommandation |
|---|---|---|---|
| 19 | L'inscription est ouverte : n'importe qui peut créer un compte, puis dépenser tes crédits Claude par les boutons à la demande | Relevé | Fermer l'inscription par un réglage |
| 20 | Aucune limite au nombre d'essais de mot de passe | Relevé | `symfony/rate-limiter` |
| 21 | Cookie « rester connecté » sans les drapeaux de sûreté, pas d'en-têtes de sécurité, déconnexion par simple lien | Relevé | Lot « mise en ligne » (proposition J) |
| 22 | Durée de session non réglée ; une fois expirée, chaque geste de la liste échoue sans proposer de se reconnecter | Relevé | Message « session expirée » avec bouton de reconnexion |

**Ta machine et ta base**

| N° | Constat | État |
|---|---|---|
| 23 | **Tesseract est introuvable sur ce PC** (ni dans le `PATH`, ni dans les dossiers habituels) : un scan ou une photo envoyés ici finissent en « Échec de l'analyse ». Tes 43 tickets ont tous été chargés le 30/11 entre 20 h 06 et 20 h 13, dont 11 photos lues par le lecteur Lidl : Tesseract était donc disponible ce soir-là, ici ou ailleurs | Vérifié |
| 24 | La liste « Test » (02/12, 20 h 28, vide) : est-elle de toi ? | Question |
| 25 | Banque : trois virements prévus (n° 930 à 932, datés des 24/12, 24/01 et 24/02) pointent vers une opération jumelle qui n'existe plus. Antérieur à mon passage, sans lien avec les tickets ; je n'y ai pas touché | Vérifié |

### 14.6 Constats de fond

- **Trois moteurs de prix** vivent côte à côte : celui du catalogue et de la liste (`CourseCatalog`), celui des courbes et des dépenses (`CourseProductPriceAnalyticsService`), et la page d'un produit. Ils ne choisissent pas le « dernier prix » de la même façon ; deux écrans peuvent donc donner deux prix au même article. Chacun relit tous les tickets confirmés à chaque page.
- **Lenteur à venir** : 420 à 440 requêtes SQL par page sur Mes courses, le catalogue, les dépenses et « À compléter » ; 784 Ko pour l'accueil, 1,7 Mo pour la vue détaillée. Sans gêne sur un PC ; à mesurer sur le Raspberry Pi.
- **Lecture en arrière-plan** : un processus lancé à la volée, sans file ni verrou. Deux lectures du même ticket peuvent se croiser (« Lire maintenant » pendant la lecture à part) ; sous Linux, un lancement raté n'est pas détecté.
- **Recherche** : « lait » rend les produits par ordre alphabétique, sans pertinence ni tolérance aux fautes.
- **Téléphone** : le bandeau et les onglets prennent environ 400 points de haut avant le premier produit.
- **Tests** : la suite complète monte à 504 Mo pour une limite de 512.

### 14.7 Propositions

Rien n'est construit. Effort : en jours de travail pour moi, essais compris.

**A. La liste utilisable sans réseau, en magasin**
- Constat : en magasin le réseau coupe ; aujourd'hui une coche hors ligne est simplement annulée.
- Inspiration : Bring!, AnyList, OurGroceries.
- Ce que ça change : la liste s'ouvre et se coche sans réseau, tout repart à la reconnexion ; l'application s'installe sur l'écran d'accueil du téléphone.
- Backend : une route de synchronisation qui accepte des gestes numérotés (rejouables sans doublon) et rend la version de la liste.
- Frontend : service worker, file d'attente locale (IndexedDB), manifeste, écran maintenu allumé en mode magasin.
- Librairies : `workbox-webpack-plugin`, `idb` (npm). HTTPS obligatoire.
- Effort : 4 à 6 jours.

**B. Un seul relevé des prix**
- Constat : trois moteurs, des écarts entre écrans, 400 requêtes par page (14.6).
- Inspiration : le modèle d'Open Prices et des comparateurs (Idealo) : une ligne par prix observé, avec sa source, sa date, sa contenance et son prix au kilo.
- Ce que ça change : le même prix partout, des pages rapides, la fraîcheur et la source toujours disponibles ; socle des propositions C et H.
- Backend : une table des prix observés, écrite à la confirmation d'un ticket et par les autres sources ; les trois moteurs la lisent. **Touche la structure de la base.**
- Frontend : rien de visible, sinon la vitesse et un badge de source homogène.
- Librairies : aucune.
- Effort : 5 à 8 jours, reprise des données comprise.

**C. Un parcours de courses réaliste**
- Constat : cinq magasins pour 1,82 € (question 10) ; totaux non comparables (question 9).
- Inspiration : les comparateurs de drives, les applications de trajet.
- Ce que ça change : « au plus deux magasins », « un magasin de plus seulement s'il fait gagner 3 € », prix anciens écartés ; trois lectures claires au lieu d'une liste de magasins.
- Backend : l'optimiseur reçoit un nombre maximal de magasins et un gain minimal ; il compare des paniers de même périmètre.
- Frontend : un curseur « 1, 2, 3 magasins » et le gain de chaque magasin ajouté.
- Librairies : aucune.
- Effort : 2 à 3 jours.

**D. Le code-barres au téléphone**
- Constat : 261 articles sans contenance ; l'ajout à la liste passe par la recherche.
- Inspiration : Yuka, Open Food Facts.
- Ce que ça change : viser un produit dans le placard ou en rayon l'ajoute à la liste, ouvre sa fiche, ou complète sa contenance et sa photo.
- Backend : une route « code-barres vers fiche » (Open Food Facts est déjà branché).
- Frontend : lecture par l'appareil photo (`BarcodeDetector` du navigateur, repli sur une librairie).
- Librairies : `@zxing/browser` (npm). HTTPS obligatoire.
- Effort : 2 à 3 jours.

**E. Le ticket pris en photo proprement**
- Constat : une photo de téléphone pèse 3 à 12 Mo, arrive de travers, parfois en HEIC que le serveur ne sait pas toujours convertir.
- Inspiration : Dext, Expensify.
- Ce que ça change : bouton « Photographier », image redressée, réduite et convertie en JPEG dans le navigateur avant l'envoi ; envoi direct depuis la galerie du téléphone (« Partager vers »).
- Backend : presque rien (le serveur reçoit un JPEG léger).
- Frontend : capture, recadrage, réduction ; cible de partage une fois l'application installée (proposition A).
- Librairies : aucune obligatoire ; `browser-image-compression` (npm) si l'on veut aller vite.
- Effort : 2 à 3 jours.

**F. La relecture avec le ticket sous les yeux**
- Constat : on relit des lignes sans voir le ticket ; un prix mal lu (4,23 € pour 1,42 €) passe si le total tombe juste par compensation.
- Inspiration : Veryfi, Mindee, Dext.
- Ce que ça change : l'image à côté des lignes, la ligne en cours surlignée sur l'image ; une alerte quand un prix s'écarte fort du dernier prix connu du produit.
- Backend : rendre la position des lignes (déjà calculée pour le masquage) ; contrôle de vraisemblance.
- Frontend : visionneuse à deux volets.
- Librairies : aucune.
- Effort : 3 à 4 jours.

**G. Une file de lecture fiable et un budget Claude en dollars**
- Constat : lecture lancée à la volée (14.6) ; plafond en appels, deux grilles de tarifs dans le code, dépenses à la demande hors plafond (question 15).
- Inspiration : toute application qui traite des documents en arrière-plan.
- Ce que ça change : un ticket n'est lu qu'une fois, un échec est repris, tu vois la file ; un seul budget mensuel en dollars pour toutes les fonctions, réservé avant chaque appel.
- Backend : Symfony Messenger (présent dans `vendor/`, pas encore utilisé par les Courses) avec un verrou par ticket ; un registre unique des dépenses ; à étudier ensuite, le cache de prompt et le traitement par lots d'Anthropic pour le rangement et la recherche.
- Frontend : l'état de la file sur l'écran des tickets, une jauge de budget dans les réglages.
- Librairies : `symfony/lock` (composer). Une tâche de fond à lancer sur le Pi.
- Effort : 3 à 4 jours.

**H. Alertes et tendances sur tes habituels**
- Constat : les prix sont stockés mais rien ne te prévient.
- Inspiration : Keepa, les alertes d'Idealo.
- Ce que ça change : « le café a pris 12 % en trois mois », « le paquet est passé de 500 g à 450 g au même prix », « moins cher chez Lidl depuis octobre ».
- Backend : calculs sur le relevé unique (proposition B).
- Frontend : un encart sur Mes courses et sur Dépenses.
- Librairies : aucune.
- Effort : 2 à 3 jours, après B.

**I. Une recherche qui trouve, et les rayons dans l'ordre**
- Constat : recherche alphabétique (14.6) ; en magasin les articles sont rangés par famille, pas dans l'ordre où tu parcours le magasin.
- Inspiration : Bring!, OurGroceries.
- Ce que ça change : fautes de frappe tolérées, tes habituels d'abord ; chaque magasin apprend l'ordre de ses rayons à l'ordre de tes coches.
- Backend : l'ordre des familles par magasin (**structure de la base**).
- Frontend : recherche locale dans le catalogue déjà chargé.
- Librairies : `minisearch` ou `fuse.js` (npm).
- Effort : 2 jours pour la recherche, 2 pour les rayons.

**J. Le lot « mise en ligne »**
- Constat : questions 19 à 22.
- Inspiration : les recommandations de l'OWASP et de Symfony.
- Ce que ça change : l'application peut être ouverte sur internet sans exposer ton compte ni tes crédits.
- Backend : inscription fermée, limite d'essais, cookies sûrs, proxys de confiance, en-têtes, déconnexion protégée, seconde étape de connexion.
- Frontend : écran de seconde étape ; message de session expirée.
- Librairies : `symfony/rate-limiter`, `nelmio/security-bundle`, puis `scheb/2fa-bundle` ou `web-auth/webauthn-symfony-bundle` (composer).
- Effort : 2 à 3 jours, hors mise en place du HTTPS sur le Pi.

**K. Un jeu de tickets de référence**
- Constat : chaque retouche d'un lecteur peut en casser un autre ; les tests n'utilisent que des tickets inventés.
- Inspiration : les jeux d'essai des éditeurs de lecture de documents.
- Ce que ça change : tes 42 fichiers de `docs/tickets` relus à chaque modification, avec le résultat attendu ; toute régression se voit.
- Backend : une commande qui rejoue le dossier et compare. Les textes lus restent hors de Git (ce sont de vrais tickets).
- Frontend : rien.
- Librairies : aucune. Tesseract nécessaire (question 23).
- Effort : 1 à 2 jours.

**L. Ce que Claude a changé, et l'annuler**
- Constat : le rangement a renommé 234 noms usuels et réuni 45 fiches ; la trace est un fichier texte.
- Inspiration : les suggestions à accepter ou refuser des éditeurs de texte.
- Ce que ça change : un écran « changements proposés » par lot, à accepter, refuser ou annuler après coup.
- Backend : journal des changements avec l'état d'avant (**structure de la base**).
- Frontend : écran de validation.
- Librairies : aucune.
- Effort : 3 jours.

### 14.8 Décisions passées que je te propose de rouvrir

| Décision | Ce que j'observe | Ce que je propose |
|---|---|---|
| Prix du jour cherchés par Claude sur le web (13.1) | Un prix trouvé sur vingt recherches, environ 0,50 $ par magasin (13.4) ; les drives ne montrent rien sans magasin choisi | Retirer le bouton, ou le garder caché derrière « avancé ». À la place : saisir en deux gestes un prix vu en rayon (proposition D aide), et lire les prix publics d'Open Prices une fois tes magasins reliés à OpenStreetMap |
| Fichiers des tickets gardés dans la base | La base est passée de 2,8 Mo à 15,5 Mo au chargement des 42 fichiers ; chaque sauvegarde recopie tout (`bdd/` pèse déjà près de 200 Mo) ; sur le Pi, c'est autant d'écriture sur la carte | Les fichiers, toujours chiffrés, dans un dossier à part ou une seconde base ; la base principale ne garde que leur empreinte. **Structure de la base** |
| Relecture automatique par Claude, modèle le plus cher par défaut | 1,00 $ pour 15 relectures automatiques ; rien ne dit qu'un modèle moins cher lirait moins bien | Mesurer sur le jeu de référence (proposition K) avant de choisir |
| « Dernier prix » qui est un minimum | Question 6 | Dire ce que l'écran calcule |
| Fusion d'office par code-barres | Question 16 | Proposer au lieu de faire |

### 14.9 Usage à plusieurs : à étudier plus tard

Tu ne veux pas de plusieurs utilisateurs pour le moment. À reprendre le jour venu : une liste partagée entre deux téléphones (chacun voit les coches de l'autre), un foyer avec plusieurs comptes sur le même catalogue, les droits de chacun sur la Banque. Aujourd'hui tout est rattaché à un seul compte, et deux appareils ouverts sur la même liste ne se voient pas : le dernier qui écrit l'emporte. La proposition A pose une partie du socle (gestes numérotés, version de la liste).

### 14.10 Non vérifié

- **Lecture optique de bout en bout** : l'envoi d'un vrai scan sur une copie a bien lancé la lecture à part et rendu son résultat en neuf secondes, mais elle a échoué faute de Tesseract sur ce PC (question 23). La relecture par Claude n'a donc pas été rejouée : 0 $ dépensé sur les 15 $ accordés.
- **Les défauts du lien avec la Banque** (questions 1 à 5) sont lus dans le code, pas rejoués au navigateur.
- Les constats marqués « relevé » en 14.5.
- Le Raspberry Pi, Safari sur iPhone, une vraie photo HEIC (aucun outil de conversion sur ce PC), un ticket Norma payé en deux fois.
- La suite Playwright du projet (`npx playwright test`) n'a pas été rejouée.
- Les corrections de droits de fichier ne valent que sous Linux.

### 14.11 Vérifications

208 tests verts (1 597 vérifications), dont huit nouveaux ; PHPStan sans erreur sur 408 fichiers ; 119 gabarits valides ; compatibilité PHP 8.1 sur 440 fichiers ; conteneur de services valide ; schéma de la base en accord avec le code ; `npm run build` réussi. Au navigateur, sur une copie dont l'isolement a été prouvé : le « + » (trois clics, toujours trois lignes, quantité de 1 à 4), des coches rapides (écran et serveur identiques), la coche annulée hors ligne, la page d'un ticket de 66 lignes (233 Ko, 533 produits versés à l'ouverture, produit conservé), le double clic sur « Enregistrer la correction » (un seul envoi), l'envoi d'un scan.

### 14.12 Tes réponses du 03/12/2026 (après lecture de 14.5 à 14.8)

| Sujet | Décision |
|---|---|
| Questions 1 à 13, 16 à 22 | Ma recommandation est retenue |
| Question 14 (« 33CL X6 ») | À traiter dès maintenant : 6 × 33 cl doit donner 1,98 L, pour un prix au litre juste |
| Question 15 (budget Claude) | Un budget unique pour toutes les fonctions, réglable **par compte**. À terme ce sera une option payante : l'utilisateur paie le montant choisi, ce qui active l'option et sa limite. Le paiement n'est pas dans ce chantier, mais le code doit le recevoir facilement |
| Question 23 (Tesseract) | Installé sur ce poste le 03/12 (5.5.3 ; langues `fra`, `eng`, `osd`) |
| Question 24 (liste « Test ») | Supprimée de la vraie base le 03/12 (sauvegarde `bdd/data.db.backup-20261203-110943`, répétition sur copie avant) |
| Question 25 (virements) | Détail ci-dessous ; suppression et correction de la cause en attente de ton accord |
| Propositions A à K | Validées. A, D et J doivent fonctionner et être testées **sans HTTPS** : il sera posé par l'hébergeur au déploiement. G : à vérifier dans l'environnement de développement, avec un guide si besoin |
| Proposition L | À confirmer (ta réponse porte deux fois la lettre « I ») |
| 14.8 | Tout est validé sauf le modèle : des essais avaient montré Opus 5.5 meilleur. Opus 5.5 reste le modèle par défaut ; Fable 5.1 et Fable 5.2 s'ajoutent aux choix ; le coût de chaque modèle est affiché |
| Infobulles | Tippy.js pour alléger les écrans (déjà installé : `tippy.js` 6.3.7, `assets/controllers/tippy_controller.js`) |

**Question 25, le détail.** Trois entrées prévues « Epargne Emeulynn » de 20,00 € sur le compte « Livret Enfant Emeulynn », aux 24/12/2026, 24/01/2027 et 24/02/2027 (n° 930, 931, 932). Elles étaient les jumelles des sorties prévues du Crédit Mutuel produites par la récurrence « Epargne Emeulynn » (20 € par mois). Le 01/12 à 20 h 51 la récurrence a été modifiée (elle tombe désormais le 30) : les sorties du 24 ont été remplacées par celles des 30/12, 30/01 et 28/02, avec de nouvelles jumelles sur le livret, mais les anciennes jumelles sont restées. Constaté dans les sauvegardes de `bdd/` : les sorties n° 551, 630 et 798 existent jusqu'à celle du 30/11 à 21 h 27 et plus dans celle du 02/12. Effet à l'écran : le livret annonce deux entrées de 20 € par mois ; son solde prévu est trop haut de 20 € fin décembre, 40 € fin janvier, 60 € fin février. Le Crédit Mutuel est juste. Lire la jumelle d'une de ces trois opérations lève une erreur (vérifié sur une copie).

### 14.13 Chantier : décisions et avancement (03/12/2026, après-midi)

Le chantier (points 1 à 25, propositions A à L, décisions de 14.8) se fait d'une traite, dans l'ordre : corrections, K, B, G et budget, C et H, F et E, D et I, A, J, L.

**Tes décisions prises en cours de route**

| Sujet | Décision |
|---|---|
| Proposition L | Confirmée |
| Question 25 (virements n° 930 à 932) | Supprimés de la vraie base, cause corrigée (`BankTransactionManager`) |
| Budget Claude | En dollars, affiché en euros au taux fixe de 1 $ = 0,92 € (réglable dans `config/services.yaml`). Compte ordinaire : trois paliers, 5 $, 10 $ ou 15 $ par mois ; tant que l'option n'est pas choisie et marquée payée par un administrateur, les fonctions de Claude restent fermées. Administrateur : pas de vérification, mais un garde-fou de 100 $ par mois, modifiable, avec le consommé affiché |
| Administrateur | Rôle gardé en base, donné ou retiré à chaque connexion d'après la variable `ADMIN_ACCOUNT` ; petit panneau d'administration dans le menu de l'utilisateur |
| Seconde étape de connexion | Facultative, activée par chacun dans son compte, avec codes de secours |
| Tesseract | `TESSERACT_LANGUAGES=fra,deu` : la ligne fait foi, seules les langues réellement installées sont utilisées |
| Promotion vue sur le web | Retenue 7 jours après son relevé, puis oubliée (`CoursePriceBook::WEB_PROMO_DAYS`) |
| Question 16 (code-barres) | Un code-barres n'est sûr que s'il a été lu sur un ticket. Sinon, deux fiches au même code ne sont pas réunies d'office : le rapprochement est proposé |
| Question 17 (contenance) | Une contenance trouvée avec une confiance moyenne est proposée, pas appliquée |
| Proposition B, prix au kilo | Il n'est pas gardé en base : il est calculé à la lecture, avec la contenance du ticket ou de la source, sinon celle de la fiche. Corriger une fiche corrige aussitôt tous ses prix |
| Proposition B, anciennes tables | `course_external_price` et `course_day_price` sont restées en place sans être lues, puis ont été supprimées le 03/12 à 16 h 18 (elles étaient vides) : migration `Version20261203170000`, répétition sur copie, sauvegarde `bdd/data.db.backup-20261203-161813` |
| Environnement | `LOCK_DSN=flock`, `MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=0` et `ADMIN_ACCOUNT=Lynda` sont dans tes fichiers ; `composer require "php:>=8.2"` est fait |
| Organisation | Deux agents en parallèle, sans fichier commun : le premier finit B puis fait G, C et H, J, L ; le second fait F et E, D et I, A. Le premier seul touche à la base, aux migrations, à `config/` et à la sécurité ; le second seul compile les assets |
| Tests | Pendant le développement : syntaxe, conteneur de services et tests du fichier modifié seulement. Une phase de test finale clôt le chantier (suite complète, PHPStan, jeu des 42 tickets, contrôle du relevé des prix, tour des écrans) |
| Budget, précisions du soir | Réservé avant chaque appel au coût maximal, refus si le reste est inférieur ; mois civil, rien ne se reporte ; « marquer payé » et « retirer » dans le panneau d'administration, sans e-mail ; les usages automatiques peuvent consommer tout le palier |
| Seconde étape, précisions du soir | Code demandé à chaque connexion par mot de passe, pas au retour par « rester connecté » ; dix codes de secours à usage unique, montrés une fois, régénérables ; téléphone perdu : commande serveur et panneau d'administration uniquement ; chacun peut retirer sa seconde étape avec son mot de passe et un code valide |
| Journal de Claude | Y entrent le rangement du catalogue et la recherche des produits, pas la lecture des tickets. Mode mixte : renommages et réunions de noms usuels existants attendent ton accord (par lot ou un par un) ; compléments simples appliqués et annulables tant que la fiche n'a pas été retouchée ; premier nom d'un article appliqué tout de suite et annulable ; fusions de fiches d'articles : propositions, non annulables une fois acceptées ; une proposition refusée n'est plus présentée |
| Fichiers des tickets | Vers `bdd/tickets/`, un fichier chiffré par pièce, la base ne garde que l'empreinte ; dossier ajouté à la sauvegarde et au `.gitignore` ; pièces jointes de la Banque non touchées |
| Prix vu en rayon | Compté comme un prix de ticket |

**Fait et vérifié**

- *Corrections des questions 1 à 18 et 22.* Relecture : plus de « Créer une nouvelle opération » choisie d'office quand la Banque n'a pas pu être lue (message et bouton « Réessayer ») ; l'opération en cours est toujours proposée en premier, avec son écart. Archiver un ticket archive l'opération qu'il avait créée. « 33CL X6 » vaut 1,98 L. Remboursement de consigne : ligne « consigne » négative. « Prix le plus bas connu par enseigne » (le calcul n'a pas changé, le titre dit ce qu'il fait) ; un prix ancien ne passe plus devant un prix récent ; magasins qui ont tout en tête de liste, « + 1 article sans prix » écrit ; écarts de prix comparés dans la même enseigne et le même libellé, sinon au kilo ou au litre. Fichier envoyé deux fois : prévenu, avec le lien vers le premier envoi et « Envoyer quand même ». Session expirée : bandeau « Se reconnecter », et une page restée ouverte reprend seule un jeton neuf.
- *K, jeu de tickets de référence.* `php bin/console app:courses:corpus` relit `docs/tickets` par l'application seule (ni base, ni Claude) et compare à `docs/tickets/reference.json`, hors de Git. Mesure sur les 42 fichiers : avec `fra` seul, 13 tickets sur 43 tombent juste ; avec `fra+deu`, 23. L'ordre des deux langues ne change rien.
- *B, relevé unique des prix.* Table `course_price_observation` : une ligne par prix observé (ticket, offre saisie, relevé public, prix du web). Elle se tient à jour seule à chaque enregistrement d'un ticket, d'une ligne ou d'une offre. `CoursePriceBook` est le seul lecteur : le catalogue, la liste, les courbes et la fiche d'un produit affichent le même dernier prix. Règle unique : le plus récent l'emporte ; à date égale le web passe devant le ticket, qui passe devant le relevé public ; une offre valable aujourd'hui passe devant tout. Contrôle et réparation : `php bin/console app:courses:prices` (`--rebuild`). Vraie base : migration `Version20261203150000` appliquée après répétition sur copie (sauvegarde `bdd/data.db.backup-20261203-145444`), 670 prix repris, contrôle sans écart.
- *Les 400 requêtes par page (14.6)* venaient des noms usuels lus un par un, pas des moteurs de prix : ils arrivent maintenant avec les produits, en une requête.

- *C, parcours de courses (étape 5).* « Où faire ces courses ? » propose un, deux ou trois magasins. Parcours à un magasin : le plus complet, puis le moins cher. Parcours à deux ou trois : la combinaison la moins chère qui couvre tous les articles chiffrés du premier, chaque magasin y prenant au moins un article. Le gain affiché est l'écart avec le parcours à un magasin de moins, à articles égaux ; un article que seul un magasin de plus sait chiffrer s'ajoute au total, jamais au gain. Le parcours conseillé ajoute un magasin tant que le gain atteint ton minimum. Réglages (Courses > Réglages, en base : colonnes `route_max_stores`, `route_min_gain_cents`, `day_prices_enabled` de `course_settings`, migration `Version20261203160000`, sauvegarde `bdd/data.db.backup-20261203-152257`) : 2 magasins au plus et 3,00 € de gain minimal au départ. Un prix plus vieux que ton délai sort des totaux : l'article est listé à part, « prix à vérifier », avec son dernier prix et sa date. « Prix du jour » n'apparaît que si tu coches le mode avancé dans les réglages.
- *H, alertes sur tes habituels.* Un produit est habituel s'il a été acheté au moins 2 fois en 6 mois. Trois alertes, sur « Mes courses » (les trois premières) et sur Dépenses (toutes) : hausse ou baisse d'au moins 10 % sur 3 mois dans l'enseigne du dernier achat ; paquet réduit (même enseigne, contenance lue en baisse, prix non baissé) ; moins cher ailleurs (prix au kilo ou au litre d'un autre de tes magasins au moins 10 % plus bas, hors offres, promotions et prix anciens). Seuil et période : `app.courses.alert_percent` et `app.courses.alert_months` dans `config/services.yaml`. Limite connue : une fiche qui réunit deux paquets différents sous une même contenance (« Haribo » dans tes données) peut donner une alerte fausse ; c'est la fiche qu'il faut séparer.
- *F, côté serveur (étape 6).* La relecture reçoit l'image du ticket (`/courses/receipts/{id}/image/{page}`, JPEG, jamais gardée par le navigateur ; les PDF sont rendus page par page par Ghostscript) et la position de chaque ligne sur l'image. Les positions viennent d'une relecture locale par Tesseract, rapprochée des libellés ; elles sont gardées en cache (des nombres, jamais le texte), rien en base. Sans Tesseract, l'image s'affiche sans surbrillance. Mesuré sur quatre de tes tickets : 5 lignes sur 5, 8 sur 9, 23 sur 23 et 67 sur 67 placées ; 2 à 6 s à la première ouverture, immédiat ensuite. Alerte de prix à la relecture : une ligne est signalée quand son prix vaut au moins le double, ou au plus la moitié, du dernier prix normal connu du produit (toutes enseignes, hors offres, promotions et prix anciens ; au kilo ou au litre quand la contenance se lit des deux côtés). Seuils : `app.courses.price_check_high` et `app.courses.price_check_low`. Signalement seul, jamais bloquant ; pas d'alerte à la correction d'un ticket déjà confirmé.
- *D, côté serveur (étape 7).* `/courses/barcode/{code}` retrouve la fiche d'un code-barres sans rien écrire : « sûre » si le code a été lu sur un ticket confirmé d'une seule fiche ; « proposée » si le code est seulement écrit sur une fiche, ou si Open Food Facts connaît le produit et que des fiches portent un nom proche ; sinon inconnue. Seul le code part vers Open Food Facts, et seulement s'il sert (fiche non sûre, ou sans contenance). Trois gestes complètent une fiche, chacun sur ta demande : rattacher le code (refusé si une autre fiche le porte déjà ; remplacement d'un autre code seulement si tu le confirmes), accepter la contenance d'Open Food Facts (fiche sans contenance seulement), envoyer une photo. La recherche de « Mes courses » reçoit pour chaque fiche ses autres écritures (noms d'articles, marques, libellés des tickets).
- *Limite des navigateurs, sans HTTPS.* L'appareil photo, la lecture de code-barres en direct, la liste hors ligne, l'écran maintenu allumé et l'installation sur l'écran d'accueil exigent une adresse « sûre » : `http://127.0.0.1` l'est, `http://192.168.x.x` (ton téléphone sur le réseau local) ne l'est pas. Tant que HTTPS n'est pas posé, ces fonctions ne marchent donc que sur le poste lui-même ; sur le téléphone l'écran le dit et propose la saisie à la main ou la photo. Rien à corriger dans le code : c'est la règle des navigateurs.
- *G, file de lecture (étape 4).* Un ticket envoyé est déposé dans une file gardée en base (`messenger_messages`) ; un ouvrier lancé à la demande (`php bin/console app:courses:work`) la traite puis s'arrête. Tu n'as rien à lancer. Un verrou par ticket empêche deux lectures en même temps, y compris avec « Lire maintenant ». Une lecture que l'outil ne mène pas au bout (Tesseract en panne, fichier illisible) n'est pas reprise : le ticket passe tout de suite en « Échec de l'analyse », avec le message d'erreur. Seule une erreur hors de la lecture elle-même (base occupée, ouvrier interrompu) est reprise, trois fois au plus, avant ce même état (phrase corrigée le 04/12/2026, ta réponse à la question 2 de la section 15 : le comportement est gardé). La recherche des produits et les prix du jour passent par la même file, sans jamais être rejoués après une erreur (pas de double paiement). L'écran « Tickets » dit où en est chaque ticket : dans la file, lecture en cours, nouvel essai, lecture non aboutie. Essai sur copie : ticket envoyé, lu par l'ouvrier en 30 s ; pendant ce temps les autres pages répondent en 0,3 s. Guide : `docs/courses-module-setup.md`, section 3 ter.
- *Tarifs de Claude (étape 4).* Une seule grille (`CourseAiPricing`) au lieu de trois, avec le tarif haut de Haiku au-delà de 100 000 jetons. Fable 5.2 (8 $ / 40 $) et Fable 5.1 (10 $ / 50 $) s'ajoutent aux modèles ; Opus 5.5 reste le modèle par défaut. Le prix de chaque modèle est écrit à côté de son nom dans les réglages.
- *Administrateur (étape 4).* Le rôle `ROLE_ADMIN` est donné ou retiré à chaque connexion d'après `ADMIN_ACCOUNT` (un login ou plusieurs séparés par des virgules, majuscules comprises), avant l'ouverture de la session. Essai sur copie : Lynda devient administratrice en se connectant. Sur ta vraie base, ce sera écrit à ta prochaine connexion. Le budget par palier et le panneau d'administration sont faits (voir plus bas).
- *J, mise en ligne (étape 9), hors seconde étape de connexion.* Inscription par l'écran fermée par défaut (`REGISTRATION_OPEN=1` la rouvre) ; les comptes se créent par `php bin/console app:user:create <login>`. Essais de mot de passe : 5 échecs par identifiant et par adresse en 15 minutes, puis refus jusqu'à la fin du délai. Déconnexion par lien à jeton. Cookie « rester connecté » illisible par le JavaScript, `SameSite=Lax`, réservé au HTTPS dès que le site y passe. `TRUSTED_PROXIES` pour le proxy de l'hébergeur. Politique de contenu : la page ne charge que ses propres fichiers, plus les photos de produits en HTTPS. Tout marche en HTTP. Essai sur copie : 72 pages ouvertes, aucune ressource bloquée. Guide : `docs/courses-module-setup.md`, section 3 quater. La seconde étape de connexion est faite (voir plus bas).

- **Hors ligne, rayons, origine du code-barres (côté serveur)** : réponses retenues le 03/12/2026 — conflit hors ligne : le geste le plus récent gagne ; ordre des rayons appris dès 2 passages ; colonne d'origine du code-barres (toi / Claude) ; budget dans les colonnes des réglages, palier payé valable jusqu'au retrait, l'ancien palier reste actif en attendant le paiement du nouveau ; deux colonnes pour la seconde étape de connexion ; table du journal des changements ; fichiers des tickets vers `bdd/tickets/` ; prix vu en rayon compté comme un prix de ticket ; anciens plafonds à supprimer. Migrations 20261203180000 à 180500 appliquées à la vraie base (sauvegarde `bdd/data.db.backup-20261203-164956`). Écrit et testé : `CourseShopListEditor`, `CourseShopSync` (route `/courses/shop/lists/{id}/sync`), `CourseAisles`, origine du code-barres dans `CourseBarcodeLookup` (`CourseShopTest` 13 tests, `CourseBarcodeTest` 1 test). Le reste (budget, panneau d'administration, anciens plafonds, seconde étape de connexion, journal de Claude, prix vu en rayon, fichiers des tickets) est fait : voir les points qui suivent.
- *A, D et I côté écran (second agent).* Liste hors ligne : les gestes faits sans réseau partent à la reconnexion ; ce qui n'a pas pu être appliqué (ligne retirée entre-temps par un autre appareil, geste plus ancien que celui de l'autre) est affiché jusqu'à « Compris ». Rayons : en mode « Au magasin », chaque coche dit dans quel magasin elle est faite ; après deux passages, les familles du magasin suivent l'ordre dans lequel tu les as parcourues. Lecteur de code-barres : sur un code inconnu, deux boutons, « Ajouter à la liste comme article libre » et « Créer la fiche du produit » (le code lu est déjà dans le formulaire). Essayé au navigateur sur une copie, pas sur un vrai téléphone.
- *Prix vu en rayon.* Depuis une ligne du mode « Au magasin » (bouton étiquette) ou depuis le lecteur de code-barres quand la fiche est sûre : prix, unité facultative, case « promotion » avec date de fin (7 jours par défaut). Un prix vu compte comme un prix de ticket du même jour (source « vu en rayon », affichée telle quelle dans le catalogue, la liste et le mode magasin) ; une promotion devient une offre valable jusqu'à sa date. Une seconde saisie le même jour pour le même article et le même magasin remplace la première ; à date égale, un prix du web passe devant. Une saisie erronée se retire depuis la fiche du produit.
- *Budget Claude (étape 4, fin).* Un seul budget par compte et par mois civil, tenu en dollars et affiché en euros (1 $ = 0,92 €, `app.courses.ai_euro_rate` dans `config/services.yaml`). Avant chaque appel, son coût maximal possible est **réservé** ; si ce qui reste du mois ne le couvre pas, l'appel n'a pas lieu et l'écran dit pourquoi. Après l'appel, la réservation est ramenée au coût réel ; une réservation dont l'appel n'a jamais rendu de réponse reste comptée à son montant réservé. Rien ne se reporte d'un mois sur l'autre. Compte ordinaire : tout est fermé (lecture, rangement, recherche des produits, prix du jour, à la main comme en automatique) tant qu'un palier de 5, 10 ou 15 $ n'est pas choisi puis marqué payé ; un palier payé vaut jusqu'à son retrait ; quand tu changes de palier, l'ancien reste actif jusqu'au paiement du nouveau. Administrateur : pas de palier, un garde-fou de 100 $ par mois, modifiable. Les usages automatiques peuvent consommer tout le palier ; leurs interrupteurs restent dans les réglages. Ordres de grandeur réservés : lecture d'un ticket ≈ 0,40 $ ; rangement ≈ 0,70 $ par famille ; recherche des produits ≈ 0,80 à 0,90 $ par lot de 8 ; prix du jour 2 à 3 $ par magasin avec Opus. Les deux anciens plafonds en nombre d'appels sont supprimés (migration `Version20261203190000`, répétition sur copie, sauvegarde `bdd/data.db.backup-20261203-190217`). Écran : Courses > Réglages, « Budget Claude ». Tests : `tests/Functional/CourseAiBudgetTest.php`.
- *Panneau d'administration.* `/admin`, lien « Administration » dans le menu de l'utilisateur, réservé aux administrateurs. Pour chaque compte : palier choisi, palier payé, consommé du mois, seconde étape active ou non ; gestes « marquer payé », « retirer le palier », « retirer la seconde étape » ; et ton propre garde-fou. Chaque geste demande confirmation et s'inscrit au journal d'audit. Aucun e-mail n'est envoyé.
- *Seconde étape de connexion (étape 9, fin).* Facultative, activée par chacun dans « Mon compte » : un QR code (ou une clé à recopier) pour une application d'authentification, puis un premier code et le mot de passe pour confirmer. Dix codes de secours à usage unique, montrés une seule fois, régénérables. Le code est demandé à chaque connexion par mot de passe, pas au retour par « rester connecté ». Tant que le code n'est pas donné, aucune page ne s'ouvre et « rester connecté » n'est pas posé. Cinq codes faux en 15 minutes bloquent les codes de ce compte jusqu'à la fin du délai ; un code déjà utilisé est refusé ; l'horloge du téléphone peut avoir 15 secondes d'écart. Téléphone perdu : un code de secours, sinon l'administrateur (panneau, ou `php bin/console app:user:2fa-reset <login>`). Chacun peut retirer sa seconde étape en redonnant son mot de passe et un code valide. Le secret est chiffré en base (clé de la Banque) ; les codes de secours n'y sont que sous forme d'empreintes, liées à `APP_SECRET`. Tests : `tests/Functional/SecondStepTest.php`. Sur ta vraie base, rien ne change tant que personne n'active la seconde étape.
- *L, journal de Claude (étape 10).* Écran « Journal de Claude » (Courses > Plus), et un bandeau sur les pages des Courses quand quelque chose attend. Y passent le rangement du catalogue et la recherche des produits, pas la lecture des tickets. **Attendent ton accord**, un par un ou par lot : renommer un nom usuel qui existe, réunir deux noms usuels qui existent, rattacher à un autre nom usuel un article qui en a déjà un. **Sont faits tout de suite et s'annulent depuis le journal** : le premier nom usuel d'un article qui n'en avait pas, et les compléments (sous-catégorie, contenance sûre, nombre d'unités, marque, code-barres, photo, unité de comparaison). Un complément ne s'annule que là où la fiche vaut encore ce que Claude avait posé : ce que tu as retouché depuis ne bouge pas. Une proposition refusée n'est plus présentée à l'identique, et le nom usuel concerné garde son nom aux rangements suivants. Un changement accepté peut lui aussi être annulé après coup (une réunion annulée rend au nom retiré ses articles, ses lignes de liste, ses prix relevés et sa photo). Tant qu'un renommage attend, le nom qu'il libérerait n'est donné à personne d'autre. Les fusions de fiches d'articles ne passent pas par le journal : elles restent sur la page des rapprochements et ne s'annulent pas. Le changement de famille d'un produit est noté au journal mais ne s'y annule pas (les tickets confirmés et la Banque le suivent) : il se corrige dans la fiche. Table `course_ai_change` (déjà en place), avant et après chiffrés. Tests : `tests/Functional/CourseAiJournalTest.php`.
- *Fichiers des tickets hors de la base (étape 10).* Un fichier chiffré par pièce dans `bdd/tickets/` ; la base ne garde que l'empreinte, la taille et le type. Le dossier suit la base : une copie de la base faite ailleurs a son propre dossier `tickets/` à côté d'elle et ne touche jamais aux fichiers de la vraie. Vraie base, le 03/12 à 19 h 39 : 43 fichiers écrits et vérifiés un par un (déchiffrement, empreinte, taille), colonne `content` supprimée, place rendue : **16,8 Mo → 4,2 Mo**. Migration `Version20261203200000` (elle refuse de partir tant qu'un ticket n'a pas son fichier), répétition sur copie, sauvegarde `bdd/data.db.backup-20261203-193920` (elle contient encore les fichiers). Commande `php bin/console app:courses:ticket-files` : contrôle ; `--export` avant la migration sur une autre machine ; `--prune` pour retirer les fichiers que plus rien ne désigne. `app:backup:database` copie désormais aussi ces fichiers (sous-dossier `tickets/` des sauvegardes). `bdd/tickets/` est dans `.gitignore`. Les pièces jointes de la Banque ne sont pas touchées. Tests : `tests/Functional/CourseTicketFilesTest.php`.

**Phase de test finale (03/12/2026, 19 h 40 à 20 h 05)**

| Contrôle | Résultat |
|---|---|
| Suite complète de tests | 254 tests, 2 547 vérifications, tous verts, en 3 minutes ; 628 Mo de mémoire (limite à 1 Go dans `phpunit.xml.dist`) |
| PHPStan | Sans erreur (deux erreurs trouvées et corrigées : un type dans `AdminController`, un commentaire déplacé dans un test) |
| Gabarits, configuration, conteneur, schéma | 130 gabarits et 26 fichiers YAML valides ; conteneur de services valide ; schéma de la vraie base en accord avec le code |
| Jeu des 42 tickets (`app:courses:corpus`) | 42 fichiers lus comme la référence ; 23 tickets sur 43 tombent juste, comme avant |
| Relevé des prix (`app:courses:prices`, vraie base, lecture seule) | Concorde avec les tickets confirmés et les offres |
| Fichiers des tickets (`app:courses:ticket-files`, vraie base) | 43 pièces, 43 fichiers présents et justes |
| Tour des écrans au navigateur, sur une copie fraîche avec ses fichiers | 90 pages ouvertes (ordinateur et téléphone) : aucune erreur, aucune ressource bloquée, aucun débordement sur téléphone |
| Réglages | Formulaire enregistré pour de bon (modèle, lecture automatique) |
| Envoi d'un ticket | Doublon signalé, « Envoyer quand même », lecture par la file en quelques secondes, image du ticket affichée à la relecture (fichier lu hors de la base) |
| Lecture par Claude, appels réels | Fable 5.1 : 18 s, 0,06 $. Fable 5.2 : 16 s, 0,07 $, trois lignes qui tombent juste. Chaque réservation ramenée au coût réel |
| Journal de Claude, appels réels (Haiku, 0,01 $ en tout) | Un rangement réel a noté 13 changements faits d'office et 2 renommages à valider ; à l'écran : bandeau, un accepté, un refusé, un complément annulé, le renommage accepté annulé |
| Seconde étape de connexion | QR code relu par une bibliothèque indépendante (même clé que celle affichée) ; code faux refusé ; dix codes montrés une seule fois ; après le mot de passe, aucune page ne s'ouvre sans le code ; code de secours valable une fois ; retrait par l'utilisateur ; retrait par la commande |
| Budget et administration | Compte ordinaire fermé, palier choisi, « marquer payé », ouvert, retrait avec confirmation, fermé ; garde-fou modifié ; `/admin` refusé (403) à un compte ordinaire |
| Vraie base | Inchangée par tous ces essais (même empreinte avant et après) ; elle n'a reçu aujourd'hui que les migrations |

Dépensé en appels réels : **0,14 $** sur les 15 $ accordés, tout sur la copie.

**Reste non vérifié**

- Sur un vrai téléphone : appareil photo, lecteur de code-barres, écran maintenu allumé, installation sur l'écran d'accueil, liste hors ligne (exigent HTTPS hors du poste) ; Safari sur iPhone ; une vraie application d'authentification (le calcul du code a été fait par un programme, selon la même norme).
- Derrière un vrai proxy HTTPS : limite d'essais par adresse, cookies réservés au HTTPS.
- La file : reprise réelle d'une lecture après un plantage, deux ouvriers lancés en même temps (seuls les verrous et le marquage d'échec sont testés).
- L'alerte de prix sur un vrai ticket « à relire » ; un PDF de plusieurs pages et un ticket en deux morceaux dans la visionneuse.
- L'arrêt en cours de route d'une recherche de produits quand le budget s'épuise (garde par tour) : testé avec un Claude simulé, pas contre l'API réelle.
- Après un prix vu en rayon, les cartes du catalogue de l'écran « Préparer » gardent leurs anciens prix jusqu'au rechargement de la page.
- La suite Playwright du projet (`npx playwright test`) et la liste hors ligne dans `Nounou.exe` n'ont pas été rejouées.
- La politique de contenu laisse `unsafe-inline` et `unsafe-eval` aux scripts (Alpine.js, et une dizaine de `onchange` en ligne dans les écrans Banque et Gardes) : la resserrer demande de réécrire ces listes déroulantes, non fait.

**À savoir**

- Sur ta vraie base (8080) : l'inscription par l'écran est fermée ; `ROLE_ADMIN` sera écrit à ta prochaine connexion ; la connexion ne change pas tant que tu n'actives pas la seconde étape ; pour la surbrillance des lignes à la relecture, `TESSERACT_BINARY_PATH` doit être lisible par le serveur web.
- Sauvegardes du jour dans `bdd/` : `…-190217` (avant la suppression des anciens plafonds) et `…-193920` (avant la sortie des fichiers des tickets ; c'est la dernière qui contient encore les fichiers dans la base).
- Choix faits sans te déranger, faciles à changer : 5 codes faux en 15 minutes ; mot de passe exigé aussi pour activer la seconde étape et pour créer de nouveaux codes ; un code de secours vaut « code valide » pour la retirer ou renouveler les codes ; nom affiché dans l'application d'authentification « KidCare & Bank Manager » ; au journal, un changement accepté peut être annulé après coup (c'est ce que disait la proposition L) et le changement de famille d'un produit y est noté sans pouvoir y être annulé ; sur la liste, le dernier magasin utilisé est proposé d'emblée pour un prix vu en rayon, et les messages de rejet hors ligne restent affichés jusqu'à « Compris ».

## 15. Audit complet avec corrections et réorganisation (03 et 04/12/2026)

Demande : auditer toute la partie Courses sous tous les angles (fonctionnel, code, vues, serveur, navigateur, cohérence, pertinence, organisation, optimisation), corriger en avançant, ne rien deviner. Cadre convenu : je corrige sans demander un défaut objectif ; je m'arrête et je demande pour une règle métier, une décision déjà prise, la structure de la base ou le lien avec la Banque ; je réorganise moi-même, à condition que rien de visible de l'extérieur ne change (adresses, noms des routes, noms des commandes, tables et colonnes) ; j'optimise quand la cause est claire et que rien d'affiché ne change.

### 15.1 Méthode et couverture

- **Six passes de lecture en parallèle**, en lecture seule : écrans, sécurité et accès, catalogue et prix, fonctions de Claude, lecture des tickets, relecture et lien avec la Banque. Environ 230 constats. Aucune passe n'a écrit dans le code ; j'ai relu chaque constat dans le code, ou je l'ai rejoué, avant de le corriger.
- **Périmètre** : toute la partie Courses, plus ce que le chantier a ajouté autour (budget Claude, panneau d'administration, seconde étape de connexion, lien avec la Banque vu du côté Courses). Les modules Banque et Gardes eux-mêmes sont hors audit.
- **Essais sur une copie de ta base**, servie sur le port 8095. Ta vraie base (`bdd/data.db`) et le serveur 8080 n'ont reçu aucune écriture. Aucune migration. Aucun appel payant à Claude pendant cet audit (dernier appel enregistré sur la copie : le 02/12).
- **Git** : lecture seule. La liste des fichiers modifiés est en 15.9.

### 15.2 Défauts corrigés

Chaque ligne a été vérifiée par un test, par le corpus des 42 tickets ou au navigateur sur la copie.

**Lecture des tickets**

| Défaut | Correction |
|---|---|
| Lecteur de repli : les mots à exclure étaient cherchés à l'intérieur des mots, des lignes étaient perdues | Mots entiers seulement (`GenericReader`) |
| Monnaie rendue non retirée du paiement en espèces dans sept lecteurs | `AbstractReceiptReader::changeIn` ; Auchan Drive n'est pas concerné (paiement en ligne) |
| Format défini par toi : le total était la première ligne contenant « TOTAL », même un sous-total | Total et sous-total distingués, remises entre les deux comptées (`ConfigurableReader`) |
| `app:courses:corpus --update` enregistrait un échec de lecture comme lecture attendue | Refusé en cas d'échec, copie `.bak` de la référence |
| CSV et XLSX : une colonne d'en-tête vide ou en double faisait échouer l'import avec un message anglais ; signe moins typographique non lu | En-têtes tolérés, signe lu |
| Tesseract sans délai, Ghostscript sans plafond annoncé, ligne de commande dans le message d'erreur | Délais de 120 s et 180 s, messages sans chemin de programme |
| Un PDF nommé `.jpg` partait vers le mauvais lecteur | Le type du fichier passe avant son extension |
| « Saint Avold » devenait « Saintavold » ; « Chronodrive » devenait « Chrono » | Corrigés |
| Gifi : le libellé du moyen de paiement perdait un « E » (« ESPECES », « CARTE ») | Corrigé (trouvé par un de mes tests) |
| Une archive DOCX ou XLSX très grosse une fois décompressée saturait la mémoire | Refus au-delà de 50 Mo décompressés (`CourseZipGuard`) ; même garde pour les photos de produits |

**Fonctions de Claude**

| Défaut | Correction |
|---|---|
| Le coût déjà payé était perdu quand un appel en plusieurs tours était interrompu | Le coût dépensé suit l'erreur et est compté (`CourseAiException::spent`, `CourseAiBudget::settleFailure`) |
| Une photo dont la lecture optique ne rendait aucune ligne partait sans masquage | Pas de masquage vérifié, pas d'image (question 1 pour confirmation) |
| « PAN DE MIE » masqué comme une ligne de carte bancaire | « PAN » n'est masqué que devant un numéro |
| Après une interruption, les familles changées n'étaient pas répercutées sur les tickets | Répercutées par lot |
| L'image était masquée (jusqu'à 120 s) avant de regarder s'il restait du budget | Le budget est contrôlé d'abord |

**Catalogue, prix, liste**

| Défaut | Correction |
|---|---|
| Changer le nom usuel d'un article depuis le formulaire laissait l'ancien groupe sans repère | `CourseProductManager::handOver`, l'unité de comparaison suit |
| Fusion de deux articles : les lignes de liste épinglées perdaient leur prix | Le nom usuel de la ligne suit |
| Une remise supérieure au total donnait un prix payé négatif | Borné à 0 |
| Contenance « 1.000 G » lue 1 g | Lue 1 000 g |
| Une proposition de fusion était marquée « acceptée » alors que la fusion n'avait pas lieu | Close « refusée », avec un message |
| Codes-barres : quatre règles différentes selon l'écran ; un code existant effacé par une saisie fausse ; coupe silencieuse à 14 chiffres | Une seule règle (clé de contrôle, zéros refusés), plus d'effacement, plus de coupe |
| Fusion de deux magasins : l'ordre des rayons appris restait sur l'ancien | Il suit |

**Relecture et lien avec la Banque**

| Défaut | Correction |
|---|---|
| Confirmation d'un ticket : un refus de la Banque en cours de route laissait un état à moitié écrit | La répartition est vérifiée avant toute écriture ; un ticket refusé retrouve ses lignes ; les écrans et la commande de rattachement disent ce qui n'a pas suivi |
| Le catalogue entier était reconstruit pour chaque ligne à nouveau produit ; l'alerte de prix interrogeait le relevé deux fois par ligne | Une fois par confirmation, une fois par ticket |
| Un test dépendait du jour du mois | Date fixée dans le test |

Reste connu de ce défaut : si une opération est partagée avec un autre ticket dont une famille pointe vers une catégorie archivée dans la Banque, l'erreur peut encore arriver après écriture. La racine est la question 29.

**Sécurité**

| Défaut | Correction |
|---|---|
| Un message d'information pouvait injecter du HTML dans la page | Texte échappé (`notyf_controller.js`) |
| Mot de passe redemandé (changement de mot de passe, suppression du compte, seconde étape) sans limite d'essais | Limite d'essais (`PasswordCheck`, limiteur `password_check`) |
| `/courses/stores/nearby` : une simple visite lançait une recherche extérieure et mémorisait un lieu | Seulement depuis le bouton de l'écran (jeton) ; libellé borné à 120 caractères |
| L'adresse de retour après l'ajout d'un magasin acceptait autre chose qu'une page des Courses | Limitée à `/courses/…` |
| Messages d'erreur de lecture montrant le chemin d'un programme | Première ligne de l'erreur seulement, sans chemin |
| Aucun test ne prouvait qu'un compte ne voit rien d'un autre | `tests/Functional/CourseAccessTest.php` : toutes les adresses `/courses`, `/account` et `/admin` renvoient à la connexion sans session ; un second compte ne voit aucun ticket, magasin, produit ou liste du premier (369 vérifications) |

**Écrans**

| Défaut | Correction |
|---|---|
| Relecture : « Créer une nouvelle opération » restait choisi après rechargement des opérations | Corrigé |
| Scanner : la caméra restait allumée si on fermait pendant le démarrage ; « ajouté à la liste » s'affichait même après un échec | Corrigés |
| Hors ligne : la quantité perdait son unité (« 0,75 » au lieu de « 0,75 kg ») | Corrigé |
| Comparateur : une réponse lente écrasait une plus récente | Corrigé |
| Pages gardées en cache et file locale non liées à un compte ; rien n'était vidé à la suppression du compte | Liées au compte ; vidées à la déconnexion et à la suppression |
| Fenêtres (fiche produit, scanner, recadrage, prix du jour, prix vu en rayon) : le clavier sortait de la fenêtre | Le focus reste dans la fenêtre et revient au bouton d'origine (`assets/lib/dialog.js`) |
| Prix à l'unité écrit de trois façons selon l'écran | Une seule fonction côté serveur et côté navigateur (`assets/lib/money-text.js`), parité contrôlée sur 12 valeurs |
| Confirmation : si la fenêtre de confirmation ne se chargeait pas (hors ligne), le bouton ne faisait rien | Repli sur la confirmation du navigateur |
| Recherche de la page d'un magasin et de « Produits, vue détaillée » sensible aux accents | Sans accents, comme ailleurs |
| Même magasin, deux écritures de l'enseigne ; trois textes pour « magasin inconnu » | Unifiés |
| Fautes d'accents, éléments sans nom pour les lecteurs d'écran, libellés non reliés à leur champ | Corrigés |
| Le message « … restent à relire » comptait aussi les tickets en lecture ou en échec | Limité aux tickets à relire (le compteur du bandeau : question 43) |
| Hors ligne : des fichiers de l'application sans empreinte dans leur nom restaient figés dans le cache | Demandés d'abord au réseau, la copie ne sert que sans réseau ; les anciennes versions d'un fichier sont retirées du cache (`public/sw.js`) |
| Une réponse illisible du serveur cassait l'écran de la liste | Message « rechargez la page », l'écran reste utilisable |

### 15.3 Ce qui demande ton choix

**Tes réponses sont arrivées le 04/12/2026 : leur mise en œuvre est en section 16.** Le texte ci-dessous est celui du moment où les questions ont été posées. Rien de ce qui suit n'est modifié (sauf la question 1, déjà appliquée et à confirmer). « Relevé » veut dire : lu par une passe, relu par moi dans le code, pas rejoué. Tu peux répondre « défaut partout » ou donner seulement les numéros à changer.

**Déjà posées le 03/12, sans réponse**

| N° | Sujet | Choix | Défaut |
|---|---|---|---|
| 1 | Photo illisible : plus d'envoi à Claude sans masquage vérifié (appliqué) | a) garder ; b) envoyer quand même l'image non masquée | a |
| 2 | La documentation dit « lecture reprise trois fois » ; une panne de Tesseract marque l'échec tout de suite | a) garder et corriger la documentation ; b) reprendre trois fois quand c'est l'outil qui a échoué | a |
| 3 | Après lecture, la photo est remplacée par une version grise de 2000 points ; « Relire avec Claude » lit cette version | a) laisser ; b) garder l'original | a |
| 4 | Envoi en attente : nom du fichier et numéro du compte en clair dans `var/` une heure au plus | a) les chiffrer ; b) laisser | a |
| 5 | Profil d'import CSV : « séparateur » et « format de date » enregistrés, jamais utilisés | a) les retirer du formulaire ; b) les faire servir ; c) laisser | a |
| 6 | Journal de Claude : sans case cochée, « Refuser » vaut pour tout le lot, et c'est définitif | a) confirmation quand rien n'est coché ; b) exiger une case et ajouter « Tout accepter / Tout refuser » ; c) laisser | a |
| 7 | Marque trouvée par Claude : écrite même à confiance moyenne, remplace la tienne | a) ne jamais remplacer une marque existante, ne poser qu'à confiance haute ; b) laisser | a |
| 8 | Un changement annulé est reproposé au rangement suivant | a) « annuler » vaut « ne plus proposer » ; b) laisser | a |
| 9 | Une réservation de budget restée sans suite garde son coût maximal tout le mois (0,53 $ à 2,34 $) | a) laisser ; b) la libérer après deux heures ; c) bouton « libérer » dans l'administration | a |
| 10 | Famille changée par Claude : tickets confirmés et répartition en Banque suivent d'office | a) laisser ; b) proposer dans le journal quand le produit figure dans un ticket confirmé | a |
| 11 | Non masqués avant envoi : « Client : Jean Dupont », un IBAN, une adresse seule | a) ajouter « Client : nom » et l'IBAN ; b) laisser | a |
| 12 | Prix du jour : jusqu'à 2,34 $ réservés pour dix lignes avec Opus ; sur le palier de 5 $, un second magasin est souvent refusé | a) laisser ; b) réduire les recherches permises selon le budget restant | a |
| 13 | « Marquer payé » envoyé deux fois : la date de paiement est réécrite | a) ignorer le second envoi ; b) laisser | a |

**Catalogue, prix, liste**

| N° | Sujet | Choix | Défaut |
|---|---|---|---|
| 14 | Hors ligne, « le plus récent gagne » se fie à l'heure du téléphone : un téléphone en retard perd ses gestes (relevé) | a) laisser ; b) le serveur donne son heure et corrige l'écart | a |
| 15 | Le « dernier prix » est le prix avant remise ; une offre posée sur un nom usuel seul est ignorée (relevé) | a) laisser ; b) afficher le prix payé quand il existe ; c) b + rendre ces offres utilisables | a |
| 16 | La page d'un magasin, « Produits, vue détaillée » et le panier par magasin ne lisent que les tickets ; le catalogue et la liste lisent aussi les prix vus en rayon, du web et les offres | a) tout faire passer par le même relevé (les chiffres de ces trois écrans changeront) ; b) laisser | a |
| 17 | Rayons « appris dès 2 passages » : une même liste décochée puis refaite ne compte qu'un passage (relevé) | a) compter chaque nouveau tour de coches ; b) laisser | b |
| 18 | La contenance d'Open Food Facts est écrite d'office ; celle de Claude à confiance moyenne est proposée | a) laisser ; b) passer par une proposition | a |
| 19 | Archiver une famille : ses produits passent en « Sans famille » (relevé, pas contrôlé en base) | a) laisser ; b) demander la famille de destination | a |
| 20 | Une contenance saisie dans le formulaire produit n'est pas marquée « saisie par toi », contrairement à la fiche et à « À compléter » | a) la marquer ; b) laisser | a |
| 21 | Page d'un magasin : « moins cher ailleurs » peut comparer un prix au kilo et un prix à la pièce (relevé, confiance basse) | a) ne comparer que dans la même unité ; b) laisser | a |
| 22 | Un code-barres lu sur un ticket est gardé sans contrôle de sa clé (un ticket peut imprimer un code interne) | a) laisser ; b) exiger la clé | a |
| 23 | Après la fusion de deux produits, une liste peut porter deux lignes du même produit | a) laisser ; b) réunir les lignes | a |

**Relecture et lien avec la Banque**

| N° | Sujet | Choix | Défaut |
|---|---|---|---|
| 24 | Le rapprochement des libellés tient compte des accents : « CAFE MOULU » ne retrouve pas « Café moulu ». Le corriger demande de recalculer une colonne de ta base (libellés des alias) | a) corriger, essai sur copie puis recalcul sur ta base ; b) laisser | a |
| 25 | Confirmation sans relecture : la preuve est le montant et la date, jamais le libellé ; un ticket de 1,08 € peut se rattacher au reste d'une opération de 14,36 € (relevé) | a) laisser ; b) interdire le rattachement au reste d'une opération ; c) b + exiger que le libellé évoque l'enseigne | a |
| 26 | Ticket daté avant la première opération de la Banque (ou Banque vide, ou année mal lue) : confirmé « hors Banque » d'office | a) laisser ; b) le laisser à relire | b |
| 27 | La confirmation sans relecture ignore l'alerte de prix (prix double ou moitié du dernier connu) | a) un ticket en alerte reste à relire ; b) laisser | a |
| 28 | Une opération créée par un ticket se modifie dans la Banque ; le ticket la réécrit ensuite sans prévenir (module Banque) | a) laisser ; b) l'indiquer dans la Banque ; c) verrouiller son montant | a |
| 29 | Rien n'empêche d'archiver dans la Banque une catégorie qui porte une famille des Courses ; confirmer un ticket de cette famille est alors refusé (module Banque) | a) laisser ; b) avertir à l'archivage | a |
| 30 | `app:courses:remap-categories` remet la catégorie de Banque par défaut, même sur une famille que tu avais rattachée toi-même | a) ne plus toucher une famille modifiée à la main ; b) laisser | a |
| 31 | Avoirs et remboursements : impossibles à saisir | a) laisser ; b) gérer un ticket « avoir » | a |
| 32 | Rapprochement approché présélectionné sans le dire (« Lait » pour « CHOCOLAT AU LAIT 100G »), puis appris à la confirmation | a) le marquer « à vérifier » à la relecture ; b) laisser | a |
| 33 | « Dépense de la période » des Courses (tickets entiers, espèces comprises) et total « Courses » de la Banque (opérations, part carte) diffèrent sans le dire | a) ajouter « dont hors Banque » ; b) renommer ; c) laisser | a |
| 34 | La confirmation sans relecture crée un magasin au nom lu (« L1DL ») | a) laisser à relire quand le magasin n'est pas reconnu à coup sûr ; b) laisser | a |
| 35 | Ouvrir la liste des tickets réveille la lecture en attente (voulu, 14.13 G), sur simple visite | a) laisser ; b) une fois par minute au plus | a |
| 36 | Le journal d'audit des Courses est écrit, jamais relu ni vidé (208 lignes sur la copie, depuis le 30/11) | a) laisser ; b) vider au-delà de 12 mois ; c) écran de consultation | a |
| 37 | Aucun fuseau horaire n'est fixé dans l'application : les dates suivent le réglage de PHP (« Europe/Paris » sur ce PC) | a) fixer « Europe/Paris » dans l'application (rien ne change sur ce PC) ; b) laisser | a |

**Sécurité et comptes**

| N° | Sujet | Choix | Défaut |
|---|---|---|---|
| 38 | Activer la seconde étape ne déconnecte pas les appareils « restés connectés » (une semaine) | a) les déconnecter à l'activation ; b) laisser | a |
| 39 | Changer le mot de passe quand la seconde étape est active | a) laisser (mot de passe actuel) ; b) demander aussi le code | a |
| 40 | Un identifiant listé comme administrateur mais pas encore créé peut être pris par quelqu'un d'autre (inscription, renommage), qui devient administrateur. Inscription fermée aujourd'hui | a) refuser ces identifiants à l'inscription et au renommage ; b) laisser | a |
| 41 | Cinq codes faux en 15 minutes bloquent le compte : qui connaît le mot de passe peut bloquer son propriétaire | a) laisser ; b) bloquer par compte et par adresse | a |
| 42 | Tout administrateur peut retirer la seconde étape de tout compte, administrateurs compris | a) laisser ; b) pas pour un autre administrateur | a |

**Écrans et lecture**

| N° | Sujet | Choix | Défaut |
|---|---|---|---|
| 43 | Le compteur « à relire » du bandeau compte aussi les tickets en lecture et en échec | a) laisser ; b) ne compter que les tickets à relire | a |
| 44 | Réglage « gain minimal pour un magasin de plus » : pas de 0,50 € (3,25 € refusé) | a) laisser ; b) pas de 0,05 € | a |
| 45 | Une réponse qui n'est pas celle de l'application (portail Wi-Fi d'un magasin) n'est pas traitée comme une coupure : le geste n'est pas gardé pour plus tard, l'écran demande de recharger la page | a) laisser (le renvoyer pourrait le faire deux fois) ; b) le garder et le renvoyer | a |
| 46 | PDF : aucun plafond de pages pour la lecture optique (180 s au plus) | a) laisser ; b) plafonner à 20 pages | a |
| 47 | La bibliothèque `thiagoalessio/tesseract_ocr` n'est plus appelée (Tesseract est lancé directement, avec un délai) ; elle est toujours dans `composer.json` | a) tu la retires ; b) laisser | a |

### 15.4 Réorganisation

Rien de visible ne change : mêmes adresses, mêmes noms de routes, mêmes commandes, mêmes tables. Contrôle : 11 020 adresses comparées avant et après, 0 différence, 245 routes identiques ; le rendu de 14 pages est identique avant et après le découpage du gabarit (espaces et jetons de formulaire mis à part).

| Avant | Après |
|---|---|
| `CourseController` (1 401 lignes) | `CourseReceiptController` (877), `CourseProductController` (319), `CourseStoreController` (169), `CourseController` (dépenses et listes, 83), `AbstractCourseController` (38) |
| Deux clients Anthropic avec la même construction, le même repli et la même traduction des erreurs | `AnthropicGateway` |
| « Réserver, appeler, régler » recopié dans trois classes | `CourseAiBudget::settleResponse` |
| `CourseReceiptReviewService` (962 lignes) | 678 lignes, plus `CourseBankDistribution` (répartition par catégorie, 200) et `CourseProductCategoryFollower` (familles qui suivent, 137) |
| `CourseBankBridge` (557 lignes) | `CourseBankMatcher` (recherche des opérations, 359) et `CourseBankBridge` (écriture, 226) |
| `ImageTextExtractor` (456 lignes) | 273 lignes, plus `CourseReceiptColumnSplitter` (découpage en colonnes, 194) |
| `CourseAiJournal` (652 lignes) | 534 lignes, plus `CourseAiJournalView` (affichage, 151) |
| Trois analyses de nombres différentes | `CourseNumbers` (`parse`, `tryParse`), avec son test |
| La règle « Autres » écrite à trois endroits par son nom | `CourseCategory::CATCH_ALL`, `isCatchAll()`, `CourseProduct::isUnclassified()` |
| `assets/alpine/course_shop.js` (1 091 lignes) | 165 lignes, plus `assets/alpine/shop/` : `catalogue`, `server`, `gestures`, `offline`, `routes`, `shelf`, `prices`, `shared`, `compose` ; le comparateur dans `assets/alpine/course_compare.js` |
| `templates/courses/prepare.html.twig` (495 lignes) | 127 lignes, plus cinq morceaux `_prepare_*.html.twig` |

Code mort retiré : méthodes jamais appelées des dépôts et des services (dont `CourseBackgroundReader::launch`), fonction Twig `course_receipt_of`, 19 imports inutiles, deux dépendances injectées jamais utilisées, constantes en double. `CourseReceiptImportService` : une relecture remet à vide ce que la lecture précédente avait laissé (tickets frères, issues de confirmation).

Les sections plus anciennes de ce document citent encore `CourseController` et `course_shop.js` : elles décrivent l'état du jour où elles ont été écrites, je ne les ai pas réécrites.

### 15.5 Optimisation

Mesures sur la copie, même compte, avant et après.

| Page | Requêtes avant | Requêtes après | Poids |
|---|---|---|---|
| Un ticket (`/courses/receipts/{id}`) | 87 | 12 | 229 Ko |
| Liste des tickets | 60 | 7 | 102 Ko |
| Catalogue (`/courses/products`) | 40 | 22 | 341 Ko |
| Familles | 28 | 17 | 315 Ko |
| Propositions de fusion | 26 | 5 | 148 Ko |
| Produits à classer | 24 | 6 | 91 Ko |
| Produits, vue détaillée | 23 | 5 | 1 682 Ko |
| Tableau de bord | 15 | 13 | 73 Ko |
| Relecture d'un ticket | 14 | 14 | 4 704 Ko → 625 Ko |
| Mes courses | 22 | 22 | 380 Ko |

Avec une liste de courses ouverte, « Mes courses » et le catalogue font trois requêtes de plus (lignes de la liste, ordre des rayons) : contrôlé en retirant la liste d'essai de la copie.

Mesuré, non corrigé :

- Le catalogue voyage en entier dans la page (252 Ko) sur « Mes courses », le catalogue et le comparateur. Le charger à part demanderait de revoir le fonctionnement hors ligne.
- « Produits, vue détaillée » pèse 1,7 Mo et « À compléter » 650 Ko : il faudrait une pagination, donc un changement d'écran.
- Les réglages des Courses sont lus trois ou quatre fois par page (moins d'une milliseconde chacune).
- Tri du comparateur avec déchiffrement, relevé des prix sans mémoire quand des produits sont passés, trois requêtes par coche pour l'apprentissage des rayons : relevés, non mesurés à part.

### 15.6 Choix faits sans te demander

- Prix d'Anthropic écrits dans `CourseAiPricing` : comparés à la référence de l'API dont je dispose. Concordent : les cinq modèles proposés, le seuil de 100 000 jetons de Haiku 5.5, la recherche web à 10 $ les 1 000, l'en-tête du repli côté serveur, les versions des outils web. Non contrôlé : le prix de relecture en cache de Haiku et des deux modèles de repli, quel modèle sert réellement de repli, les 5 000 jetons comptés par image.
- `CourseAiReader` n'utilise pas `settleResponse` : son déroulement passe par des exceptions, je n'ai pas voulu le changer sans essai payant.
- Tailles tactiles de 36 à 40 points et boutons « + / − » inactifs pendant un envoi : laissés, ce sont des choix de mise en page.
- Longueur des champs : déjà bornée par les entités, rien ajouté sauf le libellé d'un lieu.

### 15.7 Non fait, non vérifié

- **Non fait** : `CourseReceiptImportService` garde encore son état entre deux appels (un objet résultat demanderait de changer ses quatre appelants) ; blocs recopiés entre les lecteurs d'enseigne (chaque déplacement doit être rejoué sur le corpus) ; gabarits `analytics` et `review` laissés entiers ; logique restée dans `CourseReceiptController` (`receiptReview`, `receiptBankCandidates`) ; normalisation des libellés (question 24) ; documentation 14.13 G sur la reprise des lectures (question 2).
- **Non vérifié au navigateur** : la fenêtre « prix du jour » (elle n'existe que si le mode avancé est actif, ce qui n'est pas le cas du compte d'essai) ; l'installation hors ligne sur un vrai téléphone ; Safari.
- **Non rejoué** : les constats marqués « relevé » en 15.3 ; un appel réel à Claude après la réorganisation des deux clients (tests avec un Claude simulé seulement) ; la suite Playwright du projet (`npx playwright test`).
- Le rôle d'administrateur n'est retiré qu'à la connexion suivante (documenté) ; les points réservés au déploiement en HTTPS (cookies, en-têtes, proxy) restent ceux de 14.13.

### 15.8 Vérifications finales (04/12/2026)

- Suite complète : **273 tests, 3 115 vérifications, aucun échec**.
- PHPStan sur tout le projet : aucune erreur. Conteneur de services valide. 135 gabarits valides. Schéma de la base en accord avec le code, aucune migration.
- Corpus : **42 fichiers lus comme la référence** (43 tickets, 707 lignes).
- Relevé des prix : concorde avec les tickets confirmés et les offres (`app:courses:prices`, sur la copie).
- Navigateur, sur la copie : 52 pages en largeur de bureau et de téléphone, aucune erreur de console, aucun débordement ; gestes de la liste rejoués après le découpage du script (ajouter, augmenter, diminuer, cocher, décocher, retirer), recherche sans accents, comparateur, fenêtre « prix vu en rayon » au clavier.
- `npm run build` réussi.

### 15.9 Fichiers modifiés

**Nouveaux**

- Contrôleurs : `AbstractCourseController`, `CourseProductController`, `CourseReceiptController`, `CourseStoreController`.
- Services : `Security/PasswordCheck`, `Course/Ai/AnthropicGateway`, `Course/Ai/CourseAiJournalView`, `Course/CourseBankDistribution`, `Course/CourseBankMatcher`, `Course/CourseNumbers`, `Course/CourseProductCategoryFollower`, `Course/CourseReceiptColumnSplitter`, `Course/CourseZipGuard`.
- Navigateur : `assets/alpine/course_compare.js`, `assets/alpine/shop/` (9 fichiers), `assets/lib/dialog.js`, `assets/lib/money-text.js`.
- Gabarits : `templates/courses/_prepare_catalogue`, `_prepare_list`, `_prepare_shop`, `_prepare_price_dialog`, `_prepare_shelf_dialog`.
- Tests : `tests/Functional/CourseAccessTest.php`, `tests/Unit/Course/CourseNumbersTest.php`.

**Modifiés pendant les corrections**

- Lecture : `Reader/` (`AbstractReceiptReader`, `Action`, `AuchanDriveInvoice`, `AuchanDriveTicket`, `Auchan`, `Configurable`, `Dm`, `Generic`, `Gifi`, `Kik`, `Norma`, `Stokomani`, `SuperU`), `CourseReceiptExtractorResolver`, `CourseStructuredRowReader`, `DocxTextExtractor`, `ImageTextExtractor`, `PdfTextExtractor`, `CourseChains`, `CourseContentParser`, `CourseCorpusCommand`.
- Claude : `AnthropicProductClient`, `AnthropicReceiptClient`, `CourseAiBudget`, `CourseAiException`, `CourseAiJournal`, `CourseAiReader`, `CourseCatalogueTidier`, `CourseDayPriceFinder`, `CourseProductResearcher`, `CourseReceiptImageMasker`, `CourseReceiptRedactor`.
- Catalogue et prix : `CourseBarcodeLookup`, `CourseCatalog`, `CoursePictureService`, `CoursePriceObservationWriter`, `CourseProductManager`, `CourseProductMatcher`, `CourseProductOrganizer`, `CourseProductPriceAnalyticsService`, `CourseStoreManager`, `CourseProductType`, `CourseBarcodeController`, `CourseCardController`, `CourseShopController`, `CourseFeatureController`.
- Relecture et Banque : `CourseReceiptReviewService`, `CourseBankBridge`, `CourseReceiptAutoConfirmer`, `CourseReceiptPriceCheck`, `CourseReceiptImportService`, `CourseStatisticsService`, `CourseCategorySeeder`, `CourseCategorySuggester`, `CourseRemapCategoriesCommand`, `Twig/CourseExtension`.
- Entités et dépôts (aucune colonne changée) : `CourseCategory`, `CourseProduct`, `CourseReceiptLine`, `CourseReceiptPayment` ; dépôts `CourseCategory`, `CourseProductMergeSuggestion`, `CourseProduct`, `CourseReceiptLine`, `CourseReceiptPayment`, `CourseReceipt`.
- Sécurité et comptes : `AccountController`, `AdminController`, `SecondStepController`, `CourseExternalController`, `config/packages/framework.yaml` (limiteur `password_check`).
- Navigateur : `assets/app.js`, `assets/alpine/course_shop.js`, contrôleurs `confirm`, `course_barcode`, `course_card`, `course_receipt_capture`, `course_receipt_format`, `course_receipt_review`, `course_receipt_viewer`, `notyf`, `pwa` ; `public/sw.js`.
- Gabarits : `_pwa_body`, `account/profile`, `security/login`, et dans `courses/` : `_card`, `analytics`, `complete`, `import_profiles`, `index`, `journal`, `prepare`, `products_classify`, `products_detail`, `receipt_format`, `review`, `store_show`, `stores_nearby`.
- Tests : `CourseAiBudgetTest`, `CourseAutoConfirmTest`, `CourseBarcodeTest`, `CourseCorpusCommandTest`, `CourseProductResearchTest`, `CourseShopTest`, `SecondStepTest`, `CourseAiAndContentTest`, `CourseReadingSafeguardsTest`, `CourseReceiptParserTest`, `CourseReceiptReadersTest`, `CourseStatisticsServiceTest`.

**Modifiés pendant la réorganisation** (en plus de leurs corrections) : `CourseController`, `CourseReceiptReviewService`, `CourseBankBridge`, `ImageTextExtractor`, `CourseAiJournal`, les deux clients Anthropic, `CourseBackgroundReader`, `CourseReceiptImportService`, `assets/alpine/course_shop.js`, `assets/app.js`, `templates/courses/prepare.html.twig`.

Aucun fichier de `migrations/`, de `bdd/` ni de configuration d'environnement n'a été touché. `public/build/` a été régénéré par `npm run build`.

## 16. Mise en œuvre de tes réponses (04/12/2026)

Cadre : celui de la section 15. Essais sur une copie fraîche de ta base (port 8095), aucun appel payant à Claude, Git en lecture seule. Une seule écriture dans `bdd/data.db` : la migration de la question 24, avec ton accord, après essai sur copie et sauvegarde (16.4).

### 16.1 Tes réponses

Aux 47 questions de 15.3 : « a » partout, sauf **15 c, 17 b, 26 b, 29 b, 44 b, 47 b**.

Avant de commencer, neuf réponses ouvraient plusieurs lectures. Je t'ai posé neuf questions complémentaires ; tu as répondu « a » partout, sauf **3 b**.

| N° | Portait sur | Question complémentaire | Ta réponse |
|---|---|---|---|
| 1 | 15 | Où afficher le prix payé en promotion | a : partout où le dernier prix est affiché ; les calculs restent au prix normal |
| 2 | 15 | Offres posées sur un nom usuel seul | a : rien à faire |
| 3 | 24 | Ignorer les accents seuls, ou les accents et la ponctuation | b : accents et ponctuation |
| 4 | 24 | Deux libellés qui deviennent identiques | a : je te montre chaque cas, tu choisis avant toute écriture |
| 5 | 24 | Comment recalculer ta base | a : migration, essai sur copie fraîche, sauvegarde dans `bdd/`, puis je l'applique en te prévenant juste avant |
| 6 | 26 | Ticket daté avant la première opération de la Banque | a : à relire, sauf s'il est payé seulement en espèces, titres-restaurant ou bon d'achat |
| 7 | 30 | Ce que la commande de rattachement peut encore toucher | a : seulement une famille sans catégorie de Banque, ou dont la catégorie est archivée |
| 8 | 33 | Où écrire « dont hors Banque » | a : tableau de bord des Courses et carte « Courses » de l'accueil |
| 9 | 38 | Ce que l'activation de la seconde étape coupe | a : seulement les cookies « rester connecté », y compris au retrait et à la remise à zéro |

Trois réponses ont suivi, le 04/12 :

- **Les huit libellés de la question 24** : A partout.
- **Mes quatre choix de 16.6** (cagnotte, page d'un magasin, icône « % », seuil de l'IBAN) : gardés.
- **Deux questions avant la bascule** : ta réponse valait feu vert, sans utiliser les Courses pendant l'opération ; la nouvelle règle sert partout, y compris à la reprise d'un produit ou d'un magasin existant.

### 16.2 Rien à changer

Vingt-trois réponses gardent l'existant : 1, 3, 9, 10, 12, 14, 17, 18, 19, 22, 23, 25, 28, 31, 35, 36, 39, 41, 42, 43, 45, 46, 47. La question 2 garde le comportement et corrige seulement le texte (14.13 G de ce document et `docs/courses-module-setup.md`) : une lecture que l'outil ne mène pas au bout n'est pas reprise, seule une erreur hors de la lecture l'est.

### 16.3 Ce qui est construit

| N° | Ce qui change | Preuve |
|---|---|---|
| 4 | Le fichier d'accompagnement d'un envoi en attente (`var/course-pending-uploads/*.json`) est chiffré : nom d'origine et compte n'y sont plus lisibles. Un fichier écrit avant ce changement est encore lu | Test neuf `CoursePendingUploadStoreTest` |
| 5 | Le champ « séparateur » n'est plus dans le formulaire du profil d'import. La colonne reste en base, avec sa valeur | Test neuf dans `CourseFeaturesTest` |
| 6 | Journal de Claude : sans case cochée, « Accepter » comme « Refuser » demandent confirmation (« Accepter les 3 propositions de ce lot ? », « Tout accepter » / « Annuler »). Avec une case cochée, rien ne change | Vu au navigateur, annulé les deux fois |
| 7 | Une marque trouvée par Claude ne remplace jamais une marque existante, et n'est posée qu'à confiance haute | `CourseProductResearchTest` |
| 8 | Un changement annulé dans le journal n'est ni refait ni reproposé au rangement suivant | `CourseAiJournalTest` |
| 11 | Masquage avant envoi : une ligne « Client : nom » et une ligne portant un IBAN sont retirées | Test neuf ; sur les 43 tickets de la copie, aucune ligne de produit touchée par ces deux règles |
| 13 | Un second « Marquer payé » ne réécrit plus la date : message « Le palier de … est déjà marqué payé. » | `CourseAiBudgetTest` |
| 15 | Mention « payé X en promotion » partout où le dernier prix est affiché : cartes du catalogue (icône « % » avec infobulle), fiche d'un produit, page d'un magasin, page d'un nom usuel. Les calculs restent au prix normal | `CoursePriceBookTest` ; vu au navigateur (7 cartes sur la copie) |
| 16 | La page d'un magasin, la page d'un nom usuel et le panier par magasin lisent le même relevé que le catalogue (tickets, prix vus en rayon, prix du web, offres en cours) | `CoursePriceBookTest`, test neuf |
| 20 | Une contenance saisie dans le formulaire d'un produit est marquée « saisie par toi » | `CourseProductResearchTest` |
| 21 | Page d'un magasin : « moins cher ailleurs » ne compare que dans la même unité (au kilo ou au litre d'abord, sinon à unité de vente égale). Sinon : « Pas de prix comparable ailleurs » | `CoursePriceBookTest` |
| 24 | Les libellés sont comparés sans accents ni ponctuation ; les alias de ta base sont recalculés (16.4) | `CourseStoreAliasTest` (neuf), `CourseProductMatcherTest`, `CourseExperienceTest` ; contrôle de ta base |
| 26 | Ticket daté avant la première opération de la Banque (ou Banque vide) : il reste à relire, avec la raison. Exception : payé en entier sans carte, il est confirmé hors Banque comme avant | `CourseAutoConfirmTest` |
| 27 | Un prix lu en alerte laisse le ticket à relire (« le prix lu pour « X » (2,98 €) vaut 3,04 fois le dernier prix connu… ») | `CourseAutoConfirmTest`, test neuf |
| 29 | Archiver dans la Banque une catégorie qui porte des familles des Courses : la fenêtre de confirmation et le message nomment ces familles et disent la conséquence. L'archivage reste possible | `CourseAutoConfirmTest`, test neuf ; vu au navigateur |
| 30 | `app:courses:remap-categories` ne touche plus une famille dont la catégorie de Banque est en service | `CourseExperienceTest` |
| 32 | Relecture : un produit proposé par ressemblance porte « Rapprochement approché, à vérifier ». Il reste présélectionné. La mention disparaît dès que tu choisis un produit. Rien de nouveau en base | `CourseProductMatcherTest`, `CourseAutoConfirmTest` ; vu au navigateur |
| 33 | « dont X € hors Banque » sous la dépense de la période, sur le tableau de bord des Courses et la carte « Courses » de l'accueil, seulement quand le montant n'est pas nul | `CourseStatisticsServiceTest` ; vu au navigateur |
| 34 | Magasin non reconnu à coup sûr : le ticket reste à relire, aucun magasin n'est créé | `CourseAutoConfirmTest`, test neuf |
| 37 | Le fuseau « Europe/Paris » est fixé au démarrage de l'application | Suite complète |
| 38 | Activer, retirer ou remettre à zéro la seconde étape annule les cookies « rester connecté » du compte | `SecondStepTest`, test neuf |
| 40 | Un identifiant de la liste des administrateurs est refusé à l'inscription et au renommage (« Cet identifiant est réservé. Choisissez-en un autre. ») | `AdminAccountTest`, test neuf |
| 44 | Réglage « gain minimal » : pas de 0,05 € | Vu au navigateur |

Le texte d'aide « Un ticket est sûr quand… » des réglages dit maintenant les règles 26, 27 et 34.

### 16.4 Question 24 : appliquée à ta base le 04/12/2026 à 12 h 16

**La règle.** Deux libellés sont maintenant comparés sans accents, sans ponctuation et sans majuscules : « CAFE MOULU » retrouve « Café moulu », « CREME UHT 18 % » retrouve « Crème UHT 18% ». Tout signe qui n'est ni une lettre ni un chiffre compte comme une espace : « 1,5L » ne devient donc pas « 15L ».

**Où elle sert** (ta réponse : la même règle partout) : le rapprochement d'un libellé de ticket avec un produit, la reconnaissance du magasin, et la reprise d'un produit ou d'un magasin existant quand tu en saisis un « nouveau » à la relecture. Saisir « Pomme de terre 2.5kg » reprend la fiche « Pomme de terre 2,5kg ».

**Où elle ne sert pas** : la suggestion de famille et les noms usuels (journal de Claude compris) gardent leur comportement.

**Les huit cas où deux libellés devenaient identiques dans le même magasin** en menant à deux fiches. Ta réponse : A partout. Le libellé mène maintenant à la fiche A, la plus ancienne.

| Cas | Magasin | A, gardé | B, retiré |
|---|---|---|---|
| 1 | Lidl Haguenau | « Snack goût oignon » | « Snack goüt oignon » |
| 2 | Lidl Haguenau | « Président büche fond » | « President büche fond » |
| 3 | Lidl Haguenau | « Pomme de terre 2,5kg » | « Pomme de terre 2.5kg » |
| 4 | Lidl Haguenau | « Creme UHT 18% » | « Crème UHT 18% » |
| 5 | Auchan Schweighouse | « ST YORRE EAU GAZEU.. » | « ST YORRE EAU GAZEU » |
| 6 | Auchan Schweighouse | « AUCHAN COEUR A COE » | « AUCHAN COEUR A COE.. » |
| 7 | Auchan Schweighouse | « CDL COULOMMIER EXT » | « CDL COULOMMIER EXT.. » |
| 8 | Kaufland Rastatt | « KLC. Miwa 9/0,5l » | « KLC- Miwa 9/0,5l » |

Les huit fiches B existent toujours, avec leurs achats. Ce sont très probablement des doublons des fiches A : les réunir se fait à part, par l'écran des suggestions de fusion.

**Ce qui a été fait, dans l'ordre**

1. Essai de la migration sur une copie fraîche, avec tes huit choix.
2. Sauvegarde : `bdd/data.db.backup-20261204-121048`, identique à ta base à l'octet près.
3. Changement de la règle dans le code (`CourseStoreAlias::normalize()`), puis suite complète et PHPStan au vert.
4. Migration `Version20261204120000` rejouée sur une copie par la commande exacte, puis appliquée à ta base.
5. Contrôle de ta base, en lecture.

**Résultat dans ta base** : 562 alias de produits deviennent 554 (les 8 cas), 17 alias de magasins deviennent 16 (deux écritures du même magasin). Tous les libellés sont à la nouvelle forme, aucun doublon, aucun libellé vide. Rien d'autre n'a changé : 537 produits, 43 tickets, 701 lignes dont 680 rattachées à un produit, 958 opérations. Intégrité correcte, 41 migrations exécutées, schéma en accord avec le code.

**À savoir**

- **Pas de retour arrière par Doctrine.** Revenir en arrière, c'est remettre la sauvegarde à la place de `bdd/data.db` et annuler le changement de code. Tout ce qui aura été saisi entre-temps serait perdu.
- **Les huit choix sont écrits dans la migration.** Sur une base vide ou sur une copie de la tienne, elle passe. Sur une autre base déjà remplie, qui aurait ses propres cas, elle s'arrête avant toute écriture et les liste.
- **La règle est recopiée dans la migration** : elle donnera le même résultat même si le code change plus tard.

### 16.5 Quatre de mes questions étaient inexactes

- **Question 5.** Seul le « séparateur » était dans le formulaire ; le « format de date » n'y a jamais été. Un seul champ est donc retiré.
- **Question 15.** Une offre posée sur un nom usuel seul ne peut pas être saisie : il n'y avait rien à « rendre utilisable ». D'où la question complémentaire 2.
- **Question 16.** « Produits, vue détaillée » n'affiche aucun prix. Le troisième écran concerné est la page d'un nom usuel, dans « Dépenses ».
- **Question complémentaire 1.** La page d'un magasin affichait déjà « payé X avec remise ». Le libellé est seulement aligné sur les autres écrans : « en promotion ».

### 16.6 Choix que j'ai faits, confirmés par toi

Tu m'as demandé de ne rien supposer. Voici les quatre endroits où ta réponse laissait une marge. **Tu les as gardés tous les quatre le 04/12.**

| N° | Sujet | Ce que j'ai fait | Autre choix |
|---|---|---|---|
| A | 26 : « payé sans carte » | Les quatre moyens hors compte du code : espèces, titres-restaurant, bon d'achat **et cagnotte fidélité** | Retirer la cagnotte de l'exception |
| B | 16 : page d'un magasin | Elle liste aussi un produit jamais acheté là, dès qu'un prix y est connu (vu en rayon, web, offre) | Ne lister que les produits achetés là |
| C | 15 : cartes du catalogue | Icône « % » avec infobulle, comme les autres marques de la carte (ancien, web, rayon), et texte pour les lecteurs d'écran | Texte visible sous le prix |
| D | 11 : IBAN | Ligne retirée si elle porte le mot « IBAN », ou une suite en forme d'IBAN avec au moins dix chiffres. Sans ce seuil, « LR06 PILE ALCALINE » était masqué | Seulement le mot « IBAN » |

Autres choix, sans alternative sérieuse :

- La mention de promotion porte toujours l'unité de vente (« payé 2,69 € / pièce en promotion ») : le prix affiché à côté peut être au kilo.
- Un rapprochement est « sûr » par le code-barres, par un libellé déjà associé à ce produit dans ce magasin, ou par un nom identique : les règles de la confirmation sans relecture. La mention n'apparaît pas à la correction d'un ticket confirmé.
- « Hors Banque » additionne les paiements des tickets de la période qu'aucune opération de la Banque ne porte.
- Dans les raisons d'un ticket laissé à relire, « doublon possible » passe avant « magasin non reconnu ».
- Le panier par magasin et les pages comptent une offre en cours comme le catalogue le fait.

### 16.7 Effets à connaître

- **« Rester connecté ».** La signature du cookie a changé : chaque appareil devra se reconnecter une fois. C'est déjà le cas sur ton serveur.
- **Nouveau magasin.** Le premier ticket d'un magasin inconnu passe toujours par la relecture.
- **Ticket antérieur à la Banque, payé par carte.** Il passe par la relecture.
- **Page d'un magasin et panier par magasin.** Leurs chiffres ont changé : ils suivent maintenant le dernier prix connu, toutes sources.
- **Commande de rattachement.** Elle ne remet plus la catégorie par défaut sur une famille déjà rattachée.
- **Identifiants d'administrateur.** La comparaison se fait à l'identique, majuscules comprises.
- **Reprise à la création.** À la relecture, un « nouveau » produit ou magasin dont le nom ne diffère d'un existant que par les accents ou la ponctuation reprend l'existant.
- **Pendant le chantier**, la page de relecture a été en erreur environ deux minutes sur ton serveur (une ligne d'import oubliée dans `CourseReceiptController`, corrigée aussitôt).

### 16.8 Non fait, non vérifié

- **Question 24** : la règle est prouvée par les tests et par le contrôle de ta base ; aucun ticket réel n'a été relu ou envoyé depuis la bascule. Les huit fiches B ne sont pas réunies aux fiches A.
- **Sans appel réel à Claude** : les réponses 7, 8 et 11 sont prouvées avec un Claude simulé.
- **Sans envoi réel de ticket** : les règles 26, 27 et 34 sont prouvées par les tests, pas par un ticket envoyé au navigateur. Le corpus mesure la lecture, pas la confirmation.
- **Journal** : la fenêtre de confirmation a été vue et annulée ; « Tout accepter » et « Tout refuser » n'ont pas été cliqués au navigateur (tests seulement).
- **Rapprochement approché** : aucun des quatre tickets à relire de la copie n'en contenait. J'ai fabriqué un cas sur la copie pour voir la mention et sa disparition.
- **« Rester connecté »** : prouvé par test, pas rejoué au navigateur.
- Safari, vrai téléphone, suite Playwright du projet : comme en 15.7.

### 16.9 Vérifications finales (04/12/2026)

- Suite complète, après la bascule : **296 tests, 3 324 vérifications, aucun échec**.
- PHPStan sur tout le projet : aucune erreur. Conteneur de services valide, 135 gabarits et 26 fichiers YAML valides. Schéma de ta base en accord avec le code, 41 migrations exécutées.
- Corpus : **42 fichiers lus comme la référence** (43 tickets, 707 lignes).
- Relevé des prix : concorde avec les tickets confirmés et les offres, sur une copie fraîche, avant et après la bascule.
- Navigateur, sur la copie : 54 pages en largeur de bureau et de téléphone, aucune erreur de console, aucun débordement, avant et après la bascule ; contrôles ciblés du journal, de 12 pages de magasin, des cartes, de la relecture, des catégories de la Banque, des deux tableaux de bord et des réglages.
- Temps de réponse : 36 pages mesurées, mêmes temps qu'en 15.5 à quelques millisecondes près ; une requête de plus sur le tableau de bord (« hors Banque ») et sur la page d'un magasin.
- `npm run build` réussi. Dernier appel à Claude enregistré sur la copie : le 02/12.

### 16.10 Fichiers modifiés

**Nouveaux** : `assets/lib/confirm.js`, `assets/controllers/course_journal_lot_controller.js`, `migrations/Version20261204120000.php`, `tests/Unit/Course/CoursePendingUploadStoreTest.php`, `tests/Unit/Course/CourseStoreAliasTest.php`.

**Modifiés**

- Configuration et démarrage : `src/Kernel.php`, `config/packages/security.yaml`.
- Sécurité et comptes : `Security/AdminAccounts`, `AccountController`, `RegistrationController`, `AdminController`.
- Banque : `Bank/CategoryController`, `templates/bank/categories.html.twig`.
- Courses, contrôleurs et formulaires : `CourseReceiptController`, `CourseFeatureController`, `CourseImportProfileType`, `CourseRemapCategoriesCommand`.
- Courses, services : `CoursePendingUploadStore`, `CourseProductManager`, `CourseProductMatcher`, `CourseReceiptAutoConfirmer`, `CoursePriceBook`, `CourseProductPriceAnalyticsService`, `CourseCatalog`, `CourseCategorySeeder`, `CourseStatisticsService`, et dans `Ai/` : `CourseAiJournal`, `CourseCatalogueTidier`, `CourseProductResearcher`, `CourseReceiptRedactor`, `CourseAiBudget`.
- Entité et dépôts : `CourseStoreAlias` (règle de comparaison, aucune colonne changée), `CourseCategoryRepository`, `CourseReceiptPaymentRepository`.
- Question 24, en plus : `CourseCategorySuggester` et `CourseProductOrganizer` (ils gardent leur ancienne règle, écrite sur place).
- Navigateur : contrôleurs `confirm` et `course_product_select`.
- Gabarits : `home/index_logged`, et dans `courses/` : `_card`, `_prepare_catalogue`, `analytics`, `index`, `journal`, `review`, `settings`, `store_show`.
- Tests : `AdminAccountTest`, `CourseAiBudgetTest`, `CourseAiJournalTest`, `CourseAutoConfirmTest`, `CourseExperienceTest`, `CourseFeaturesTest`, `CoursePriceBookTest`, `CourseProductResearchTest`, `SecondStepTest`, `CourseAiAndContentTest`, `CourseProductMatcherTest`, `CourseStatisticsServiceTest`.
- Documents : ce fichier, `docs/courses-module-setup.md`.

Dans `bdd/` : la sauvegarde `data.db.backup-20261204-121048` (ignorée par Git) et ta base migrée. `public/build/` a été régénéré par `npm run build`.
