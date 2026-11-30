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
