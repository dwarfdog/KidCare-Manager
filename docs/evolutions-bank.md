# Module Bank : ce qu'on peut encore faire, améliorer ou retirer

*Audit du 29 novembre 2026, après la mise à jour décrite dans `docs/audit-bank.md`. Aucun code n'a été modifié pour ce rapport.*

## 1. Réponse courte

Oui, on peut aller nettement plus loin, et tes données montrent où. Trois constats dominent :

1. **Tu saisis et tu vérifies tout à la main.** 406 opérations tapées en cinq mois, 662 vérifications une par une avec une confirmation à chaque fois. C'est là que l'application peut te faire gagner le plus de temps.
2. **Plusieurs chiffres sont faussés par la nature des mouvements.** L'argent emprunté (20 150 €) et les retraits d'épargne (3 275 €) sont comptés comme des revenus. Le taux d'épargne et les moyennes en deviennent inexploitables.
3. **Un tiers des écrans ne sert pas.** Dix fonctions n'ont aucune donnée. Certaines dépendent du chantier tickets et factures, d'autres font doublon.

Ce rapport liste d'abord sept défauts à corriger dans ce que je viens de livrer (section 4), puis 32 évolutions possibles (section 5), 12 pistes de design (section 6) et 15 éléments peu ou pas utiles (section 7). Dix décisions t'attendent en section 9.

## 2. Méthode et limites

**Ce que j'ai fait**

- Parcouru 28 écrans du module sur ton serveur (port 8080) avec tes données, en 1 440 px de large ; 11 d'entre eux en 390 px pour vérifier le téléphone. Consultation seule : aucune saisie.
- Mesuré l'usage réel de chaque fonction dans ta base (requêtes en lecture).
- Cherché sur le web l'état des services de synchronisation bancaire ouverts à un particulier.

**Ce que je n'ai pas fait**

- Je ne sais pas comment vous utilisez l'application à deux au quotidien : les propositions de la section 5.6 reposent sur le nom des comptes, pas sur un échange avec vous.
- Je n'ai pas mesuré la vitesse en production (le serveur local tourne en mode développement).
- Je n'ai testé aucun service externe : la section 5.7 rapporte ce que disent leurs sites, pas un essai.

**Lecture des tableaux**

- Preuve : **[base]** mesuré dans ta base, **[écran]** vu à l'écran, **[code]** lu dans le code, **[web]** trouvé en ligne, **[estimation]** calcul approché.
- Taille : **Petit** (un écran, pas de changement de données), **Moyen** (plusieurs écrans ou un changement de données simple), **Gros** (changement de modèle ou nouveau sous-module).

## 3. Ce que tes données disent de ton usage

| Constat | Chiffre | Preuve |
|---|---|---|
| Opérations saisies à la main | 406 en cinq mois, environ 80 par mois | [base] |
| Libellés répétés | 168 opérations portent un libellé déjà utilisé au moins trois fois (péage 18 fois, pharmacie 18, Auchan 15) | [base] |
| Vérifications | 662 faites en 21 jours distincts, soit une trentaine par séance, chacune confirmée par une fenêtre | [base] [écran] |
| Virements internes | 94 lignes, tous libellés « Cpt à Cpt » ou proche | [base] |
| Comptes | 3 comptes courants, 12 prêts en cours ; aucun compte d'épargne, de carte différée ou d'espèces | [base] |
| Récurrences | 27 actives, toutes mensuelles, sans date de fin, aucune « réservée à la période suivante » | [base] |
| Prêts | Aucun taux saisi ; une seule date de fin saisie | [base] |
| Catégories | Aucune classée en besoins, envies ou épargne ; 9 dépenses rangées dans « A déterminer » | [base] |
| Objectifs | 2 actifs, jamais alimentés (0 € sur 400 € et 0 € sur 2 000 €) | [base] |
| Fonctions sans aucune donnée | Budgets, import, rapprochement, simulations, patrimoine, règles, ventilation, pièces jointes, vues favorites, tickets de courses | [base] |
| Journal d'audit | 1 950 lignes écrites, aucun écran pour les lire | [base] [code] |
| Comptes d'utilisateur | Un seul (Lynda), pour des comptes nommés Lynda, Nico et un compte commun | [base] |

## 4. À corriger d'abord : défauts de ce qui vient d'être livré

Ces points sont des erreurs ou des oublis de ma mise à jour, trouvés en relisant les écrans avec tes vraies données.

| ID | Défaut | Effet | Preuve | Taille |
|---|---|---|---|---|
| C-01 | Les analyses divisent les totaux par le nombre de mois de la période, y compris les mois d'avant le début du suivi | « 4 238,23 € par mois en moyenne » est faux : c'est 50 858,74 € divisés par 12, alors que le suivi couvre cinq mois et quelques jours | [écran] [code] | Petit |
| C-02 | La période par défaut (12 mois) affiche six mois vides avant juin 2026 dans les graphiques et les tableaux | Moitié de l'écran sans information | [écran] | Petit |
| C-03 | Les graduations des graphiques se répètent (« 1 k € » deux fois, « 4 k € » deux fois) | Axe illisible sur les petits montants | [écran] | Petit |
| C-04 | « Besoins, envies, épargne » annonce « 6 mois terminés, du 01/05/2026 » alors que le suivi démarre fin juin | Période affichée inexacte | [écran] | Petit |
| C-05 | Le bilan mensuel compare à une moyenne qui inclut juin 2026, mois de démarrage avec 4 opérations | Écarts « vs moyenne » surestimés | [code] | Petit |
| C-06 | Sur l'accueil, le bloc Banque garde des textes sans accents (« Situation financiere », « + Operation ») | Deux orthographes sur la même page | [écran] | Petit |
| C-07 | Page Objectifs : l'aide s'affiche au-dessus du titre, et le champ « Montant » pour alimenter n'a pas de bordure | Mise en page bancale | [écran] | Petit |

## 5. Fonctionnalités possibles

### 5.1 Saisir et pointer plus vite

| ID | Proposition | Pourquoi | Taille |
|---|---|---|---|
| F-01 | **Saisie assistée** : en tapant le libellé, proposer les libellés déjà utilisés et préremplir catégorie, compte et sens d'après la dernière fois | 168 opérations reprennent un libellé déjà tapé au moins trois fois [base] | Moyen |
| F-02 | **« Enregistrer et saisir une autre »**, avec la date et le compte conservés | Une trentaine d'opérations par séance [base] | Petit |
| F-03 | **Dupliquer une opération** depuis sa fiche ou depuis la liste | Même raison | Petit |
| F-04 | **Vérifier par lot** : cases à cocher dans les listes, bouton « Vérifier la sélection », et « Tout vérifier jusqu'au… » | 662 vérifications faites une par une [base] | Moyen |
| F-05 | **Vérifier sans fenêtre de confirmation** ; la confirmation reste pour retirer une vérification | Deux clics par opération aujourd'hui. Revient sur ta décision du 5 juillet : voir Q2 | Petit |
| F-06 | **Recherche par libellé et par montant** dans la page Opérations | Aucune recherche n'existe aujourd'hui [écran]. Les libellés étant chiffrés, la recherche se fait en mémoire : sans difficulté à ton volume | Moyen |
| F-07 | **Virement en un geste** : bouton « Virement » avec le dernier couple de comptes et un libellé par défaut | 94 lignes de virements, presque toutes « Cpt à Cpt » [base] | Petit |
| F-08 | **Contrôle du solde** : tu saisis le solde affiché par ta banque à une date, l'application montre l'écart et les opérations non vérifiées qui peuvent l'expliquer | Donne le même résultat que le rapprochement par fichier, sans fichier. Remplacerait U-04 | Moyen |
| F-09 | **Catégoriser en série** : liste des opérations sans catégorie ou en « A déterminer », avec la catégorie suggérée d'après l'historique | 9 dépenses en « A déterminer » [base] | Petit |

### 5.2 Rendre les chiffres justes

| ID | Proposition | Pourquoi | Taille |
|---|---|---|---|
| F-10 | **Nature des entrées** : distinguer un revenu d'un emprunt reçu, d'un retrait d'épargne et d'un remboursement. Seuls les revenus comptent dans les revenus | Sont aujourd'hui comptés comme revenus : 20 150 € de prêts reçus, 3 275 € de retraits d'épargne, 163,16 € de remboursements de santé [base] | Moyen |
| F-11 | **Remboursements déduits de la dépense** : un remboursement de santé diminue les dépenses de santé au lieu de s'afficher en revenu | Même cause | Moyen |
| F-12 | **Opération exceptionnelle** : une case à cocher qui sort l'opération des moyennes et des comparaisons, sans la cacher | L'achat de 14 848,76 € du 26 août écrase l'échelle de tous les graphiques et fausse les moyennes [base] [écran] | Petit |
| F-13 | **Analyses par période de vie** (d'une paie à la suivante) en plus du mois civil | Ton reste à vivre raisonne déjà de paie à paie ; les analyses, elles, coupent au mois civil. Voir Q9 | Moyen |
| F-14 | **Deux salaires de référence** : la période de vie ne suit que « Salaire » (le 25) ; « Salaire Lynda » (le 26) n'est pas un repère | Un seul repère de salaire coché [base]. À confirmer : est-ce voulu ? | Petit |

### 5.3 Prévisions et budget

| ID | Proposition | Pourquoi | Taille |
|---|---|---|---|
| F-15 | **Trésorerie réaliste** : ajouter à la projection les dépenses variables moyennes et les entrées irrégulières moyennes, sur une ligne séparée et réglable | La projection annonce +19 638,60 € en douze mois [écran] alors que tes cinq mois de suivi se soldent à +221,99 € [base]. Elle ignore environ 3 865 € par mois de dépenses variables et 1 936 € d'entrées non récurrentes (moyennes de septembre à novembre) [base] | Moyen |
| F-16 | **Budgets proposés** : un clic crée un budget par catégorie à partir de la moyenne des derniers mois | Aucun budget créé [base] ; partir de zéro est fastidieux | Petit |
| F-17 | **Rythme de dépense** : sur le tableau de bord, « tu peux dépenser X € par jour, tu en dépenses Y » | Le reste à vivre par jour existe déjà ; il manque la comparaison au réel | Petit |
| F-18 | **Fusionner Simulations dans Trésorerie à venir** : ajouter des hypothèses directement sur la projection | Deux écrans font le même calcul [code] ; l'un n'a jamais servi [base] | Moyen |
| F-19 | **Charges annuelles lissées** : pour une récurrence annuelle, montrer la somme à mettre de côté chaque mois | Sans objet aujourd'hui (aucune récurrence annuelle) [base] ; utile si tu ajoutes taxe foncière ou assurances annuelles | Petit |
| F-20 | **Avertissement de solde bas à l'écran** : bandeau sur le tableau de bord quand la projection passe sous un seuil dans les trente jours | Ce n'est pas une notification : l'information n'apparaît que sur la page | Petit |

### 5.4 Prêts

| ID | Proposition | Pourquoi | Taille |
|---|---|---|---|
| F-21 | **Taux estimé d'après tes relevés** : avec deux capitaux constatés, l'application déduit le taux et propose de l'enregistrer | Aucun taux n'est saisi [base]. Exemple : sur « Immo - Principal », 3 212,05 € payés pour 1 937,06 € de capital amorti, soit environ 2,3 % l'an, assurance comprise [estimation] | Moyen |
| F-22 | **Historique des recalages** : garder chaque capital constaté et tracer la courbe réelle du capital | Aujourd'hui un recalage remplace le précédent [code] | Moyen |
| F-23 | **Assurance séparée de la mensualité** | Sans elle, le taux estimé mélange intérêts et assurance | Moyen |
| F-24 | **Réaffecter une mensualité libérée** : à la fin d'un prêt, simuler son report sur un autre prêt ou sur l'épargne | Complète le calendrier de libération existant | Moyen |
| F-25 | **Saisie groupée des dates de fin** sur une seule page | Une seule date de fin saisie sur douze prêts [base] ; les fins calculées sans taux sont trop optimistes | Petit |

### 5.5 Épargne et objectifs

| ID | Proposition | Pourquoi | Taille |
|---|---|---|---|
| F-26 | **Suivre l'épargne comme des comptes** : créer les livrets, et transformer les « dépenses » d'épargne en virements | 120 € par mois partent en « Epargne » comme des dépenses, vers des comptes que l'application ne connaît pas [base]. Le matelas de sécurité et le patrimoine restent donc vides [écran] | Moyen |
| F-27 | **Objectif alimenté par une récurrence** : relier un objectif à un virement mensuel, la progression devient automatique | Les deux objectifs sont à 0 € : l'alimentation manuelle n'est pas utilisée [base] | Moyen |

### 5.6 Usage à deux

| ID | Proposition | Pourquoi | Taille |
|---|---|---|---|
| F-28 | **« À qui est-ce ? »** : une étiquette Lynda, Nico ou Foyer sur chaque compte, récurrence et prêt ; filtres et totaux par personne | Les comptes portent déjà les prénoms [base] | Moyen |
| F-29 | **Équilibre des contributions** : part de chacun dans les charges communes, comparée à une clé choisie (moitié-moitié ou au prorata des salaires, ici environ 55 % et 45 %) | Répond à « qui doit combien à qui » sans tableur [estimation sur les deux salaires récurrents] | Moyen |
| F-30 | **Deuxième connexion sur les mêmes données** : chacun son identifiant, un seul foyer | Un seul compte d'utilisateur existe [base]. Touche à la façon dont toutes les données sont rattachées : c'est le plus gros chantier de cette liste | Gros |

### 5.7 Services externes

| ID | Proposition | Ce que j'ai trouvé | Taille |
|---|---|---|---|
| F-31 | **Synchronisation bancaire automatique** : les opérations arrivent seules, tu n'as plus qu'à les catégoriser et les vérifier | Enable Banking annonce un mode restreint gratuit pour accéder à ses propres comptes [web]. Je n'ai pas pu confirmer que BoursoBank et le Crédit Mutuel y sont pris en charge. GoCardless (ex-Nordigen) n'accepte plus de nouvelles inscriptions d'après les sources trouvées [web]. Powens et Bridge n'affichent pas de tarif pour un particulier [web]. Tes opérations transitent alors par le prestataire | Gros |
| F-32 | **Import de fichiers bancaires préréglé** : un réglage par banque, sans avoir à nommer les colonnes | BoursoBank exporte en CSV d'après son aide en ligne [web] ; non vérifié pour le Crédit Mutuel. Aucun service tiers : le fichier reste chez toi | Moyen |

Une précaution s'ajoute, qui n'est pas une fonction : **sauvegarder la base automatiquement** sur le Raspberry Pi (copie quotidienne datée, avec rotation). Rien n'est en place d'après le dépôt [code] ; toute ta comptabilité tient dans un seul fichier.

## 6. Design

| ID | Proposition | Constat | Taille |
|---|---|---|---|
| D-01 | **Page Opérations ouverte sur le mois en cours**, avec des raccourcis (ce mois, mois dernier, 3 mois, tout) | Par défaut, les totaux portent sur tout l'historique : +50 858,74 € et −50 636,75 €, sans utilité [écran] | Petit |
| D-02 | **Une seule pastille d'état par ligne** | Dans l'onglet « Réalisées », l'icône « réelle » est identique sur chaque ligne [écran] | Petit |
| D-03 | **Saisie d'une opération dans un panneau latéral**, sans quitter la liste | Chaque saisie change de page puis revient [écran] | Moyen |
| D-04 | **Dépense / Revenu / Virement en trois boutons** au lieu d'une liste déroulante | Le libellé actuel, « Dépense / virement externe sortant », est long et s'ouvre à chaque saisie [écran] | Petit |
| D-05 | **Tableau des récurrences resserré** : une ligne par récurrence, le détail au survol | Chaque ligne occupe quatre lignes de texte, soit cinq récurrences par écran sur 27 [écran] | Petit |
| D-06 | **Tableau de bord recentré** : masquer les blocs vides (budgets, objectifs à 0 €) et remonter « À vérifier » et « 7 prochains jours » | Deux blocs sur huit n'apportent rien aujourd'hui [écran] | Petit |
| D-07 | **Bloc « Le mois en cours » adapté à la fin du mois** | Le 29, les barres sont pleines et les trois totaux identiques : le bloc n'apprend plus rien [écran] | Petit |
| D-08 | **Sélecteurs de comptes et de catégories en cases à cocher** dans les analyses | Les listes à sélection multiple imposent Ctrl + clic et masquent le choix en cours [écran] | Moyen |
| D-09 | **IBAN masqué par défaut** sur la page d'un compte, visible sur demande | Il s'affiche en entier sous le nom du compte [écran] | Petit |
| D-10 | **États vides utiles** : sur une page sans donnée, dire en une phrase à quoi elle sert et proposer la première action | Patrimoine, simulations, règles, budgets : cinq écrans s'ouvrent sur un formulaire nu [écran] | Petit |
| D-11 | **Thème sombre** | Absent. Les graphiques ont été faits pour le fond clair : le thème sombre demande de revalider leurs couleurs | Moyen |
| D-12 | **Impression propre** du bilan mensuel et de la fiche d'un prêt | Rien n'est prévu pour l'impression [code] | Petit |

Sur téléphone, aucun des 11 écrans vérifiés ne déborde en largeur. Les onglets du module passent sur trois lignes : acceptable pour un usage d'appoint, conforme à ta réponse « surtout ordinateur ».

## 7. Ce qui n'est pas utile aujourd'hui

Rien n'est retiré par ce rapport : la colonne « Avis » est ma recommandation, la décision t'appartient.

| ID | Élément | Constat | Lié aux tickets, aux biens ou à la ventilation ? | Avis |
|---|---|---|---|---|
| U-01 | Ventilation d'une opération | Jamais utilisée [base] | Oui | Garder |
| U-02 | Patrimoine (biens et dettes) | Aucun bien saisi [base] | Oui | Garder ; ne prend son sens qu'avec F-26 |
| U-03 | Pièces jointes | Aucune [base] | Probablement (factures) : à confirmer, Q8 | Garder si confirmé |
| U-04 | Rapprochement par fichier CSV | Jamais utilisé [base]. Fait doublon avec ta vérification à la main | Non | Retirer, et faire F-08 à la place |
| U-05 | Simulations « et si » | Jamais utilisées [base]. Même calcul que « Trésorerie à venir » | Non | Fusionner (F-18) |
| U-06 | Vues favorites des analyses | Aucune [base]. Quatre vues et peu de filtres : rien à mémoriser | Non | Retirer |
| U-07 | Import CSV | Jamais utilisé [base] | Non | Dépend de Q1 |
| U-08 | Règles de catégorisation | Aucune [base]. Ne servent qu'à l'import ou à la synchronisation | Peut-être (ventilation automatique) : à confirmer, Q8 | Dépend de Q1 et Q8 |
| U-09 | Budgets | Aucun [base] | Les tickets de courses les alimentent d'après le README | Garder, avec F-16 |
| U-10 | Types de compte « Carte différée » et « Espèces » | Aucun compte [base]. Ce sont de simples étiquettes : aucun comportement propre [code] | Non | Retirer, ou leur donner un vrai comportement |
| U-11 | Fréquences « Hebdomadaire » et « Tous les X jours » | Jamais utilisées : 27 récurrences mensuelles [base] | Non | Retirer ; garder « Annuelle » |
| U-12 | Rattachement « réservée à la période suivante » | Jamais utilisé [base] ; présent à huit endroits du code [code] | Non | À décider, Q7 : c'est toi qui l'avais demandé le 5 juillet |
| U-13 | Catégorie « A déterminer » | 9 opérations [base]. Équivaut à « sans catégorie » | Non | Remplacer par F-09 |
| U-14 | Alimentation manuelle d'un objectif | Jamais utilisée [base] | Non | Remplacer par F-27 |
| U-15 | Journal d'audit | 1 950 lignes, dont 292 générations automatiques, sans écran de lecture [base] [code] | Non | Soit l'afficher (« historique » sur la fiche d'une opération), soit ne plus journaliser les générations automatiques |

Je n'ai pas pu mesurer l'usage des exports (CSV, Excel, PDF) : ils ne laissent aucune trace. Voir Q6.

## 8. Ordre conseillé

1. **Corriger** : C-01 à C-07. Tout est petit, et C-01 affiche un chiffre faux.
2. **Gagner du temps chaque semaine** : F-01, F-02, F-04, F-06, F-07, D-01, D-02. C'est là que se trouve ton usage réel.
3. **Rendre les chiffres justes** : F-10, F-11, F-12, F-26. Sans cela, le taux d'épargne, les moyennes et la répartition besoins / envies / épargne restent faux.
4. **Rendre les prévisions crédibles** : F-15, F-16, F-21, F-25.
5. **Alléger** : U-04, U-05, U-06, U-10, U-11, selon tes réponses.
6. **Chantiers de fond**, à décider à part : F-28 à F-30 (usage à deux), F-31 ou F-32 (alimentation automatique).

## 9. Décisions à prendre

| N° | Question | Conditionne |
|---|---|---|
| Q1 | Comment veux-tu alimenter les opérations à l'avenir : saisie à la main assistée, import de fichiers de la banque, ou synchronisation automatique par un prestataire ? | F-01, F-31, F-32, U-07, U-08 |
| Q2 | Acceptes-tu de vérifier une opération sans fenêtre de confirmation, et par lot ? | F-04, F-05 |
| Q3 | Les prêts reçus, les retraits d'épargne et les remboursements doivent-ils sortir des « revenus » ? | F-10, F-11 |
| Q4 | Veux-tu suivre tes livrets comme des comptes, avec leur solde ? | F-26, F-27, U-02 |
| Q5 | Usage à deux : une simple étiquette « à qui » dans un seul identifiant, ou deux identifiants sur le même foyer ? | F-28, F-29, F-30 |
| Q6 | Utilises-tu les exports CSV, Excel ou PDF ? Lesquels ? | Retrait éventuel |
| Q7 | Puis-je retirer les types « Carte différée » et « Espèces », les fréquences hebdomadaire et « tous les X jours », et le rattachement « période suivante » ? | U-10, U-11, U-12 |
| Q8 | Les pièces jointes et les règles de catégorisation font-elles partie du chantier tickets, biens et ventilation automatique ? | U-03, U-08 |
| Q9 | Les analyses doivent-elles pouvoir se lire de paie à paie, en plus du mois civil ? Et le salaire de Lynda doit-il être un second repère ? | F-13, F-14 |
| Q10 | Parmi les propositions des sections 5 et 6, lesquelles retiens-tu ? | Tout le reste |

## 10. Réalisation (29 novembre 2026)

Tes réponses du 29 novembre ont validé l'ensemble des sections 4, 5 et 6. Tout a été réalisé d'un bloc, sur une copie de la base, puis appliqué à la vraie base locale après sauvegarde. Aucun commit n'a été fait.

### 10.1 Décisions prises avant de commencer

| Sujet | Décision |
|---|---|
| Alimentation des opérations (Q1) | Les trois : saisie assistée, import de fichier, synchronisation |
| Synchronisation (F-31) | Connecteur Enable Banking livré, non essayé avec de vraies banques |
| Import (F-32) | Détection automatique du fichier, aperçu à confirmer, réglage mémorisé par compte |
| Garde-fous de vérification (Q2) | Les quatre : annulation immédiate, récapitulatif avant un lot, verrou après vérification, solde exigé pour « tout vérifier » |
| Nature des entrées déjà saisies (Q3) | Reclassées d'après leur catégorie |
| Livrets (Q4) | Suivis comme des comptes ; outil de conversion, sans toucher seul à l'historique |
| Usage à deux (Q5) | Attribution par personne, un seul identifiant (F-30 écarté) |
| Exports (Q6) | Complétés maintenant |
| Retraits (Q7) | Types « Carte différée » et « Espèces », fréquences hebdomadaire et « tous les X jours » retirés ; « période suivante » gardée |
| Tickets, biens, ventilation (Q8) | Pièces jointes et règles de catégorisation gardées |
| Période de paie (Q9) | Elle commence au premier salaire, le 25 : un seul repère (F-14 écarté) |
| Section 7 | Vues favorites, catégorie « A déterminer » et alimentation manuelle des objectifs retirées ; historique affiché sur la fiche d'une opération |
| Thème sombre (D-11) | Pages Bank et barre du haut |

### 10.2 Ce qui a été fait

| ID | Réalisation |
|---|---|
| C-01, C-02 | Moyennes calculées sur les périodes terminées seulement, mois de début de suivi exclu ; les analyses ne remontent plus avant la première opération |
| C-03 | Graduations en euros entiers sous 10 000 €, abrégées avec une décimale au-delà |
| C-04, C-05 | « Besoins, envies, épargne » et bilan mensuel ne retiennent que des mois entièrement suivis |
| C-06, C-07 | Accents du bloc Banque de l'accueil ; page Objectifs remise en ordre |
| F-01 à F-03 | Suggestions de libellé (catégorie, sens, nature, personne et compte repris), « enregistrer et saisir une autre », duplication |
| F-04, F-05 | Cases à cocher et barre d'actions (vérifier, ranger, attribuer) ; vérification en un clic avec « Annuler » ; verrou |
| F-06 | Recherche par libellé (sans accents ni casse) ou par montant exact |
| F-07 | Le virement reprend les comptes et le libellé du dernier |
| F-08 | Contrôle du solde, avec historique des contrôles (remplace le rapprochement par fichier) |
| F-09 | Catégorisation en série avec proposition tirée de l'historique |
| F-10, F-11 | Nature des entrées ; remboursements déduits des dépenses de leur catégorie |
| F-12 | Opération exceptionnelle, écartée des moyennes |
| F-13 | Découpage « de paie à paie » dans les vues Revenus et dépenses et Catégories |
| F-15, F-18 | Scénario de trésorerie : dépenses courantes et entrées non récurrentes moyennes, modifiables, plus les hypothèses « et si » (l'écran Simulations disparaît) |
| F-16, F-17 | Budgets proposés ; rythme de dépense depuis la paie sur le tableau de bord |
| F-19 | Récurrence annuelle : somme à mettre de côté chaque mois |
| F-20 | Seuil de solde bas par compte, avertissement sur le tableau de bord |
| F-21 à F-25 | Historique des constats et courbe du capital, taux estimé, assurance, report d'une mensualité libérée, saisie groupée des taux et dates de fin |
| F-26, F-27 | Conversion de l'épargne en virements, récurrence « virement vers un compte », objectif alimenté par une récurrence |
| F-28, F-29 | Personnes du foyer, attribution, dépenses par personne, contributions aux charges communes |
| F-31, F-32 | Synchronisation Enable Banking ; import avec détection automatique. Les deux passent par le même aperçu |
| Sauvegarde | Commande `app:backup:database` (voir `docs/commands.md`) |
| D-01 à D-12 | Opérations ouvertes sur le mois en cours, une pastille par ligne, panneau de saisie, type en trois boutons, récurrences sur une ligne, tableau de bord recentré, sélecteurs à cocher, IBAN masqué, états vides, thème sombre, impression |
| U-04 à U-06, U-10, U-11, U-13 à U-15 | Retirés ou remplacés comme décidé |

Non réalisés, par décision : F-14 (second repère de salaire) et F-30 (deuxième identifiant). U-01, U-02, U-03, U-08, U-09 et U-12 sont gardés.

### 10.3 Règles à connaître

- **Verrou** : une opération vérifiée garde son compte, sa date, son montant et son statut, et ne s'archive pas. Son libellé, sa catégorie, sa nature, la personne et ses pièces jointes restent modifiables. Retirer la vérification demande une confirmation.
- **Lignes venues de la banque** (fichier ou synchronisation) : une ligne déjà intégrée est ignorée ; une ligne du même montant qu'une opération connue, à 4 jours près (10 pour une opération prévue), la rapproche ; les autres sont créées. Tout ce qui vient de la banque est marqué vérifié. Une ligne antérieure au solde initial du compte est ignorée par défaut.
- **Scénario de trésorerie** : la moyenne porte sur les trois derniers mois terminés. Les entrées non récurrentes y comprennent les emprunts reçus et les retraits d'épargne, puisque c'est avec eux que les dépenses ont été payées ; la page en indique la part.
- **Contribution d'une personne** = charges communes payées depuis ses comptes + virements de ses comptes vers les comptes communs + revenus à son nom arrivés sur un compte commun.
- **Analyses de paie à paie** : seules les vues Revenus et dépenses et Catégories les proposent ; les comparaisons et les budgets restent en mois civils.

### 10.4 Vérifications

| Contrôle | Résultat |
|---|---|
| Tests PHPUnit | 121 tests, 583 assertions, tous verts |
| Tests navigateur (Playwright) | 5 sur 5 |
| PHPStan | Aucune erreur (niveau 2 sur le projet, niveau 5 sur Bank) |
| Gabarits et conteneur | 103 gabarits valides, conteneur valide |
| Revue visuelle | 45 écrans sur la copie de travail, en 1 440 px ; 17 en 390 px, sans débordement ; thème sombre sur 3 écrans |
| Couleurs des graphiques en thème sombre | Validées par l'outil de contrôle (daltonisme, contraste) sur le fond sombre retenu |
| Migration | Jouée sur la copie, puis sur la vraie base ; schéma synchronisé |
| Serveur du port 8080 après migration | 10 pages contrôlées, toutes en 200 |

Non vérifié : l'exécution sous PHP 8.1 (le poste est en 8.4), la synchronisation avec de vraies banques, l'installation sur le Raspberry Pi.

### 10.5 Ce qui a changé dans tes données

Sauvegarde préalable : `bdd/data.db.backup-20261129-143255`. Le nombre d'opérations (897, dont 798 non archivées) et la somme des opérations réalisées (221,99 €) sont identiques avant et après.

| Changement | Détail |
|---|---|
| Nature des entrées réalisées | 22 revenus (25 813,98 €), 14 remboursements (1 619,76 €), 4 emprunts reçus (20 150,00 €), 17 retraits d'épargne (3 275,00 €) |
| Catégorie « A déterminer » supprimée | 9 opérations réalisées, 6 opérations archivées et 1 récurrence inactive (« CTLM Orange ») passent en « sans catégorie » |
| Constats de prêt | 13 constats créés, un par prêt, à partir du capital déjà enregistré |
| Tables retirées | Rapprochements et vues favorites (elles étaient vides) |

Effet visible : sur douze mois, les analyses affichent 25 813,98 € de revenus et 49 016,99 € de dépenses, contre 50 858,74 € et 50 636,75 € auparavant.

### 10.6 Ce qu'il te reste à faire

Les points 1 à 4 de la première liste (classement des entrées « Virement interne », opérations exceptionnelles, livrets, personnes du foyer) ont été faits le soir du 29 novembre : voir 10.7.

1. **Vérifier 6 lignes** : les trois virements du Livret d'Épargne Populaire vers Crédit Mutuel des 19/08, 14/09 et 18/09 ont été créés « non vérifiés ».
2. **Classer la catégorie « Épargne retraite »** dans une famille (Besoins, envies, épargne) si tu utilises cette page.
3. **Relier tes deux objectifs** à un compte ou à une récurrence, quand tu le décideras : ils sont restés hors chantier.
4. **Saisir taux, assurance et dates de fin** des prêts (Prêts > Taux, assurance et dates de fin), ou ajouter un second constat pour obtenir un taux estimé.
5. **Synchronisation** : créer ton compte et ton application chez Enable Banking, puis coller les clés dans Outils > Synchronisation bancaire. C'est à ce moment que tu sauras si tes deux banques sont proposées.
6. **Raspberry Pi** : copier `bdd/data.db`, reconstruire les ressources (`npm run build`), ajouter la ligne cron de sauvegarde.
7. Relire et committer.

### 10.7 Mise en données du 29 novembre (soir)

Faite avec tes réponses, après répétition sur une copie. Sauvegarde préalable : `bdd/data.db.backup-20261129-190018`. Les soldes des trois comptes courants sont identiques avant et après (1 690,02 €, 564,52 € et 1 201,02 €).

| Sujet | Ce qui a été fait |
|---|---|
| Catégorie « Virement interne » | Les deux lignes de 500 € du 05/07 forment un seul virement ; le −150 € du 14/09 (Bourso Nico) est relié au +150 € du 07/09 (Bourso Lynda), chaque ligne gardant sa date ; « Alfredo » (25 €) devient un remboursement en « Restaurants » ; les 400 € de Bryan deviennent un emprunt reçu ; les 40 € du 05/07 deviennent un retrait du Livret d'Épargne Populaire |
| Opérations exceptionnelles | L'achat et le prêt Zoé du 26/08, les déblocages de 2 500 € du 21/07 et du 31/10 |
| Livrets | Cinq comptes créés au solde réel du 29/11 : Livret d'Épargne Populaire Lynda (1 251,26 €), Livret A Lynda (19,07 €), Livret Bleu Emeulynn (63,25 €), Livret Enfant Emeulynn (20,00 €), Livret A Nicolas (12,37 €) |
| Épargne déjà saisie | 28 opérations réalisées transformées en virements vers ou depuis leur livret ; les trois retraits arrivés sur Bourso Lynda passent par Crédit Mutuel (deux virements chacun) ; soldes de départ recalculés au 27/06/2026 (16,26 €, 83,25 € et 0 €) |
| Récurrences d'épargne | « Epargne Lynda » verse sur le Livret d'Épargne Populaire, « Epargne Emeulynn » sur le Livret Enfant à partir du 24/12 |
| « Prévoyance Mer » | Dépense de la nouvelle catégorie « Épargne retraite » (5 échéances réalisées, 3 prévues, la récurrence) |
| Foyer | Nicolas 50 %, Lynda 50 %, Emeulynn 0 % ; Crédit Mutuel commun, les autres comptes et les livrets à leur titulaire ; aucune personne par défaut sur les comptes |
| Attribution | 14 récurrences et 4 prêts attribués d'après leur libellé et tes précisions, échéances réalisées et prévues comprises ; tout le reste au foyer |

Effet sur les analyses depuis juin : 24 848,98 € de revenus et 43 920,39 € de dépenses, contre 25 813,98 € et 48 995,39 €. La base passe de 897 à 940 opérations.

Deux changements de code ce soir-là : les livrets ne comptent plus dans la contribution aux charges communes (page Foyer), et la page d'un compte affiche « Charges restantes d'ici le salaire » (sorties prévues, avec les entrées prévues à part) à la place de « Prévu d'ici le salaire ».
