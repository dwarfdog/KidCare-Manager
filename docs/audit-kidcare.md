# Audit de la partie Nounou

Audit du 29 novembre 2026, fait sur le code, sur tes données réelles (en lecture seule) et sur les écrans. Les défauts certains ont été corrigés au fil de l'eau ; tout ce qui relève d'un choix est posé en question (section 5) ou en proposition (section 6). Tes réponses et ce qui a été réalisé ensuite sont en section 8.

## 1. Périmètre et cadre

Planning des gardes, nounous et tarifs, templates de semaine, indisponibilités, documents, calendrier à partager, paiements mensuels, rapports, notifications de garde, bloc de l'accueil et report d'un paiement vers la banque.

Cadre retenu d'après tes réponses : plusieurs nounous possibles en parallèle, accord privé avec un proche (ni contrat ni déclaration), usage surtout sur ordinateur.

## 2. Ce que contient ta base

| Élément | Constat |
|---|---|
| Gardes | 689 lignes, dont 75 archivées (traces des modifications et suppressions). 600 réalisées, 14 prévues, aucune annulée. Du 02/09/2024 au 18/12/2026 |
| Qualité | Aucun chevauchement, aucune garde sans tarif, aucune durée incohérente avec ses horaires, aucune garde à cheval sur deux jours |
| Nounou et tarif | 1 nounou, 1 tarif : 2,50 l'heure et 2,50 le repas depuis le 02/09/2024 |
| Paiements | 27, tous payés. Heures et repas enregistrés identiques au recalcul |
| Montants | 18 mois payés sur 27 diffèrent de 1 à 7 centimes du calcul actuel (2 228,51 enregistrés contre 2 228,33 recalculés). Tous les mois depuis juin 2026 sont exacts : ce sont des valeurs anciennes, figées par le paiement |
| Report dans la banque | 6 paiements reportés (juin à novembre 2026), montants identiques |
| Templates | 5, dont 1 archivé |
| Jamais utilisés | Indisponibilités (0), documents (0) |
| Usage | 57 modifications, 49 créations et 36 suppressions de gardes, 21 applications de template |

Une garde reste « prévue (verrou manuel) » dans le passé : le 03/11/2026 de 06:45 à 08:05. Elle n'est pas comptée dans le paiement de novembre (question Q11).

## 3. Défauts corrigés

| N° | Défaut | Correction |
|---|---|---|
| C1 | Une garde annulée non rémunérée d'un ancien mois empêchait pour toujours de détacher une nounou | Seules bloquent une garde à venir non annulée ou une garde facturable d'un mois non payé |
| C2 | Le rapport affichait 0 pour les gardes d'une nounou détachée | Le tarif est retrouvé par la clé mémorisée sur la garde |
| C3 | Le planning lançait une requête par garde pour chercher les chevauchements (614 requêtes à chaque ouverture) | Une seule requête, calcul en mémoire, même résultat |
| C4 | Au chargement, une garde annulée pouvait s'afficher « en conflit » alors qu'elle ne l'était plus après une modification | Même règle partout : une garde annulée n'est jamais en conflit |
| C5 | Une erreur technique sur une garde renvoyait son message brut au navigateur | Message générique, erreur journalisée ; les refus de règle restent expliqués |
| C6 | Un template supprimé restait affiché dans la liste, et son ouverture donnait une page introuvable (cas réel : « Ouverture ») | La liste ne montre plus les archivés ; tri par nom |
| C7 | Reprendre le nom d'un template archivé, ou recréer un tarif à la date d'un tarif supprimé, provoquait une erreur | Les contraintes d'unicité en base comptaient les archivés : remplacées par de simples index (migration) |
| C8 | Archiver une indisponibilité ou un document, et révoquer l'adresse du calendrier, se faisaient sans confirmation (le dialogue n'était pas branché) | Confirmations rétablies |
| C9 | « Remettre en impayé » ne disait pas que l'opération créée dans la banque serait supprimée | Le dialogue le précise quand un report existe |
| C10 | Marquer payé un mois sans tarif applicable donnait une page d'erreur | Message expliqué sur la page du paiement |
| C11 | Mois affichés bruts (« 2026-10 ») sur l'accueil, la page d'un paiement et les notifications | « octobre 2026 » |
| C12 | Semaine invalide à l'application d'un template : page d'erreur | Requête refusée proprement |
| C13 | Accents manquants dans les derniers messages de cette partie | Rétablis |

## 4. Réorganisation des menus

- **Barre du haut** : Accueil, Nounou, Banque, Courses. À droite, la cloche des notifications et un menu à ton nom (Compte, Archives, Thème, Déconnexion).
- **Espace Nounou** : une rangée d'onglets sur tous ses écrans, comme dans la banque : Planning, Paiements, Nounous, Templates, et un menu Outils (Indisponibilités, Documents, Calendrier à partager, Rapports et exports).
- **Nounou courante** : les outils portent sur une nounou. L'application retient la dernière ouverte ; un sélecteur à droite des onglets permet d'en changer dès qu'il y en a plusieurs. Le planning s'ouvre directement sur elle.
- **Page Paiements (nouvelle)** : tous les paiements par année, avec les totaux de l'année, l'état et la date de paiement, un filtre par état et par nounou, et en tête ce qui reste à payer (mois terminés seulement).
- Les liens « ← Planning » et la colonne d'outils du planning disparaissent, remplacés par les onglets.

## 5. Règles à trancher

| N° | Question | Situation actuelle | Recommandation |
|---|---|---|---|
| Q1 | Deux gardes qui se chevauchent pour la même nounou | Acceptées à la saisie, affichées en rouge | Demander confirmation avant d'enregistrer |
| Q2 | Template appliqué deux fois sur la même semaine | Les créneaux déjà occupés sont signalés « conflit » mais créés quand même : les gardes sont doublées | Refuser un créneau qui chevauche une garde existante |
| Q3 | Notifications de garde | « Paiement en retard », « document à échéance » et « conflit » sont recréées chaque jour ; « garde imminente » à 48 h ; rien n'est créé tant que la page Notifications n'est pas ouverte | Une seule fois par événement, créées par la tâche quotidienne ; « garde imminente » à supprimer ou à garder selon ton usage |
| Q4 | Exports d'un paiement | Refusés tant que le mois n'est pas payé | Autoriser un relevé provisoire, marqué comme tel |
| Q5 | Arrondi des heures | Chaque garde est arrondie au centième d'heure (55 min = 0,92 h) puis multipliée par le tarif ; écart d'environ 13 centimes en deux ans par rapport à un calcul à la minute | Garder : ce qui est affiché est ce qui est payé |
| Q6 | Devise | « EUR » dans cette partie, « € » dans la banque | Afficher « € » partout |
| Q7 | Indisponibilités | Purement informatives ; la case « période rémunérée » n'agit sur aucun calcul ; les gardes couvertes restent à annuler une par une | À toi de dire : les laisser, ou qu'une indisponibilité propose d'annuler les gardes qu'elle couvre |
| Q8 | Fonctions pensées pour plusieurs familles | Recherche d'une nounou créée par un autre compte, code de rattachement, transfert de propriété | Les garder repliées si tu n'utilises qu'un compte |
| Q9 | Montants anciens | 18 mois payés avec 1 à 7 centimes d'écart | Ne rien toucher : ils reflètent ce qui a été payé |
| Q10 | Nounou détachée | Le rattachement ne peut pas être rétabli | À confirmer |
| Q11 | Garde du 03/11/2026 restée « prévue » | Non comptée dans novembre, déjà payé | À toi de dire : réalisée, annulée, ou à laisser |

## 6. Propositions

### Dispositions et navigation

| N° | Proposition | Intérêt |
|---|---|---|
| E-01 | Planning : ne charger que la période affichée (aujourd'hui les 614 gardes sont envoyées à chaque ouverture) et paginer la vue Liste par mois | Rapidité qui ne se dégrade pas avec les années |
| E-02 | Planning : bandeau du mois affiché (heures, repas, montant estimé, état du paiement, lien vers le paiement) | Voir où en est le mois sans changer d'écran |
| E-03 | Planning : légende des couleurs (réalisée, prévue, annulée, conflit, indisponibilité) | Lecture immédiate |
| E-04 | Saisie rapide : bouton « Garde » avec date et horaires, duplication d'une garde, saisie sur plusieurs jours | Moins de clics que la grille pour rattraper une semaine |
| E-05 | Page d'un paiement : montant et tarif par garde, sous-totaux heures et repas, date de paiement, lien vers l'opération de banque, mois précédent et suivant | Un relevé qui se suffit |
| E-06 | Nounous : une fiche par nounou (coordonnées, tarifs, totaux de l'année, documents) au lieu d'une carte unique | Tient la route avec plusieurs nounous |
| E-07 | Templates : total d'heures et coût estimé de la semaine ; application sur plusieurs semaines d'un coup | Préparer un mois en une fois |
| E-08 | Accueil : bloc Nounou resserré (prochaine garde, mois en cours, reste à payer) | Cohérent avec le bloc Banque |

### Nouvelles fonctions

| N° | Proposition | Intérêt |
|---|---|---|
| F-01 | Montant attendu du mois : gardes prévues multipliées par le tarif, repris dans la trésorerie à venir de la banque | La dépense de garde entre dans tes prévisions |
| F-02 | Paiement : mode de paiement, note, paiement en plusieurs fois | Coller à la réalité d'un accord entre proches |
| F-03 | Garde attribuée à un enfant, à partir des personnes du foyer créées dans la banque | Utile si plusieurs enfants sont gardés |
| F-04 | Semaine type automatique : un template appliqué chaque semaine, avec des exceptions | Plus besoin d'appliquer le template à la main (21 fois à ce jour) |
| F-05 | Jours fériés et vacances scolaires affichés dans le planning | Anticiper les semaines atypiques |
| F-06 | Bilan annuel par nounou, comparé à l'année précédente | Suivre l'évolution du coût de garde |

Non proposé, d'après le cadre que tu as donné : aide à la déclaration, contrat, congés payés, indemnités.

## 7. Vérifications

| Contrôle | Résultat |
|---|---|
| Tests PHPUnit | 132 tests, 671 assertions, verts ; 11 nouveaux pour cette partie |
| Tests navigateur | 5 sur 5 |
| PHPStan | Aucune erreur |
| Migration | Essayée sur une copie, puis appliquée à la vraie base après sauvegarde (`bdd/data.db.backup-20261129-203247`) ; 689 gardes, 27 paiements, 5 templates et 1 tarif avant comme après ; schéma en phase |
| Écrans | Planning, Paiements, détail d'un paiement, Nounous vus en clair ; Paiements en sombre ; Planning et Paiements en largeur téléphone. Les autres écrans ont été contrôlés par leur réponse, pas à l'œil |
| Serveur 8080 | 10 pages contrôlées après la mise à jour |

Non vérifié : le glisser-déposer du calendrier dans un test automatique, l'abonnement au calendrier depuis un vrai agenda, l'exécution sous PHP 8.1.

## 8. Réalisation

Tout ce que tu as validé a été réalisé le 29 novembre 2026. Les sections 5 à 7 décrivent la situation au moment de l'audit ; celle-ci décrit l'application telle qu'elle est maintenant.

### 8.1 Tes réponses

| N° | Décision | Ce que fait l'application |
|---|---|---|
| Q1 | Demander | Une garde qui en chevauche une autre demande ton accord avant d'être enregistrée (saisie, déplacement, vignette glissée) |
| Q2 | Faire au mieux | Un template ne crée jamais un créneau déjà occupé par une garde : appliqué deux fois, il ne double rien |
| Q3 | Garder | Une notification par événement, jamais répétée ; « garde imminente » conservée ; créées par la tâche quotidienne (et, en secours, à la connexion) |
| Q4 | Non | Pas de relevé d'un mois non soldé |
| Q5 | Garder | Chaque garde reste arrondie au centième d'heure |
| Q6 | € | « € » partout |
| Q7 | Proposer | Une indisponibilité qui couvre des gardes propose de les annuler d'un geste, avec son motif ; elles restent comptées si la période est rémunérée |
| Q8 | Garder, repliées | Rattachement d'une nounou créée par un autre compte et code de partage : repliés en bas de la liste et de la fiche |
| Q9 | Reliquats | Les écarts des 18 anciens mois sont devenus des reliquats (voir 8.3) |
| Q10 | Rattachable | Une nounou détachée peut être rattachée à nouveau : ses gardes, ses tarifs et ses paiements lui sont rendus |
| Q11 | Réalisée | Garde du 03/11/2026 passée en « réalisée » ; novembre étant soldé, 3,32 € sont reportés sur le prochain mois |

### 8.2 Ce qui a été construit

| Sujet | Réalisation |
|---|---|
| Planning (E-01 à E-04) | Seule la période affichée est chargée ; bandeau du mois (réalisé, encore prévu, attendu, paiement) ; légende ; bouton « Garde » avec répétition sur plusieurs jours, duplication ; vue Liste par mois ; sur téléphone le calendrier passe avant les outils |
| Vignettes | Horaires prêts à l'emploi (06:45 - 08:05…) à glisser sur un jour ; depuis le 30/11, leur gestion est dans l'onglet Templates (voir la section 9) |
| Sélecteur d'heures | Saisie libre (« 645 », « 6h45 », « 18 »), raccourcis des horaires les plus utilisés, boutons −5 / +5 minutes, grille heure puis minutes. En place dans le planning, les templates et les indisponibilités |
| Paiement (E-05, F-02) | Plusieurs versements par mois (date, montant, espèces / virement / chèque / autre, note), chacun reportable dans la banque ; reste à verser ; montant exact de chaque garde ; mois précédent et suivant ; relevé CSV et PDF avec versements et reliquats |
| Fiche nounou (E-06) | Une page par nounou : tarifs, réglages, totaux par année ; liste des nounous allégée |
| Templates (E-07) | Heures et coût par semaine au tarif en vigueur ; application de plusieurs templates sur 1 à 8 semaines d'un coup |
| Accueil (E-08) | Prochaine garde, mois en cours (réalisé, encore prévu, attendu, déjà versé), mois terminés à solder |
| Prévision (F-01) | Ce qui reste à verser de chaque mois non soldé apparaît dans la trésorerie à venir de la banque, sur le compte et au jour réglés sur la fiche (le mois suivant). En retard : ramené à aujourd'hui |
| Enfant (F-03) | Case « Enfant gardé » sur les personnes du foyer ; enfant par défaut par nounou ; colonne et filtre dans les rapports |
| Semaines (F-04) | Au choix par nounou : semaines flexibles (vignettes, templates à la main) ou semaines fixes (cycle de une ou plusieurs semaines, chacune faite d'un ou plusieurs templates), créées quelques semaines à l'avance |
| Fériés et vacances (F-05) | Jours fériés calculés sur place, Vendredi saint et 26 décembre en Alsace-Moselle ; vacances de la zone choisie, copiées depuis le calendrier public de l'Éducation nationale (seule la zone est transmise) ; réglage sur la page Compte |
| Bilan annuel (F-06) | Par nounou et par année, comparé à l'année précédente à période égale |

Semaines fixes, dans le détail : une semaine n'est préparée qu'une fois. Ne sont jamais créés un créneau déjà passé, déjà occupé, couvert par une indisponibilité et, si la case est cochée, tombant un jour férié ou pendant les vacances. Une garde retirée à la main ne revient pas.

### 8.3 Versements et reliquats

Règle : pour chaque mois soldé, **dû − versé − reporté = 0**. Les paiements finissent donc toujours par correspondre aux gardes réalisées.

- Le dû d'un mois = ses gardes (montants exacts, arrondis une seule fois au centime) + les reliquats reçus des mois précédents.
- Solder un mois reporte toujours l'écart entre dû et versé sur le mois suivant, en plus ou en moins.
- Un mois soldé reste modifiable : ajouter, changer, retirer une garde ou changer son état demande ton accord, en annonçant le montant ; le mois garde ce qui a été versé et l'écart part en reliquat sur le prochain mois non soldé.
- Une régularisation à la main est possible (ligne libre, en plus ou en moins).
- Un mois soldé peut être rouvert, sauf si son report est déjà pris dans un mois lui-même soldé.

### 8.4 Données mises en place

Chaque écriture a été essayée sur une copie, puis faite sur la vraie base après sauvegarde.

| Opération | Résultat | Sauvegarde préalable |
|---|---|---|
| Structure (versements, reliquats, vignettes, vacances, réglages) | 27 versements repris des 27 mois payés : 2 228,51 € | `bdd/data.db.backup-20261129-212011` |
| Écarts de calcul des anciens mois | 18 reliquats, −0,18 € au total (2 228,51 € versés pour 2 228,33 € dus) | `bdd/data.db.backup-20261129-212239` |
| Emeulynn « enfant gardé » ; zone B et Alsace-Moselle (17 périodes de vacances, connues jusqu'au 31/08/2028) ; paiement sur Crédit Mutuel, le 5 du mois suivant ; garde du 03/11 réalisée | Reliquat de +3,32 € | `bdd/data.db.backup-20261129-222045` |

Reliquat en attente : **+3,14 €** (3,32 − 0,18), ajouté au paiement de décembre dès sa première garde réalisée. Les opérations de banque n'ont pas été touchées (941 avant comme après, même total).

Laissé tel quel, à régler par toi sur la fiche de la nounou : l'organisation des semaines (flexibles). L'enfant par défaut a été réglé le 30/11 (voir la section 9).

### 8.5 Vérifications

| Contrôle | Résultat |
|---|---|
| Tests PHPUnit | 153 tests, 849 assertions, verts ; 21 nouveaux pour cette évolution |
| Tests navigateur | 5 sur 5 |
| PHPStan | Aucune erreur, sur les deux configurations |
| Compatibilité PHP 8.1 | 325 fichiers contrôlés, aucune erreur |
| Règle dû − versé − reporté | Vérifiée sur les 27 mois de la vraie base |
| Écrans | Planning, paiement, fiche, liste, templates, indisponibilités, rapports, Compte et accueil vus en clair, en sombre et en largeur téléphone |
| Scénarios au navigateur, sur une copie | Saisie libre de l'heure, vignette glissée, saisie rapide, accord sur chevauchement, cycle de semaines (12 gardes créées, 0 au second passage), annulation des gardes d'une indisponibilité, paiement attendu dans le calendrier de la banque |
| Tâche quotidienne | Deux passages de suite sur une copie : rien n'est créé en double |

Non vérifié : l'exécution réelle sous PHP 8.1 (seule la syntaxe l'est), la tâche quotidienne lancée par cron sur le Raspberry Pi, le glisser-déposer au doigt sur un téléphone, l'abonnement au calendrier depuis un vrai agenda.

À faire de ton côté sur le Raspberry Pi : ajouter la tâche quotidienne à cron (voir `docs/commands.md`). Le Raspberry Pi doit pouvoir joindre `data.education.gouv.fr` pour tenir les vacances scolaires à jour ; sans connexion, la copie déjà enregistrée continue de servir.

## 9. Retouches du 30/11/2026

Demandes : toutes les gardes enregistrées sont pour Emeulynn ; Anne-Marie André garde Emeulynn ; la gestion des vignettes quitte le planning (liste sans fin dans la colonne) pour l'onglet Templates, réorganisé.

### 9.1 Tes réponses

| Sujet | Réponse | Ce qui a été fait |
|---|---|---|
| Gardes archivées | Oui, les 691 | Emeulynn sur les 614 gardes visibles et sur les 77 gardes des Archives |
| Disposition de la page | Sous-onglets | Vignettes, Semaines types, Appliquer en lot ; l'adresse retient l'onglet (`?tab=`) |
| Modification des vignettes | Tableau modifiable | Une ligne par vignette, un seul bouton Enregistrer, « Ajouter une ligne » ; la croix marque une ligne à retirer, appliquée à l'enregistrement |
| Planning | Lien + ajout rapide | Les vignettes restent à glisser ; « Gérer » mène à l'onglet Templates ; le « + » ouvre une petite fenêtre de création |
| Ordre des vignettes | Par heure de début | Heure de début puis heure de fin, partout |
| Vocabulaire | Garder « Templates » | L'onglet garde son nom ; à l'intérieur, « Vignettes » et « Semaines types » |
| Périmètre | Formulaire et détail aussi | La semaine type se compose dans une seule grille de sept jours ; la page de détail montre la même grille et ses chiffres |

### 9.2 Ce qui a changé

- **Page Templates** : trois sous-onglets. Les semaines types affichent la semaine en un coup d'œil (jours avec garde, heures par jour), le nombre de créneaux, les heures, les repas et le coût par semaine au tarif en vigueur.
- **Tableau des vignettes** : début, fin, durée (« 1 h 20 (1,33 h) »), repas, nom. La colonne « Pour » (toutes les nounous ou une seule) n'apparaît qu'avec plusieurs nounous ; avec une seule, une nouvelle vignette vaut pour toutes. Une ligne dont l'horaire est illisible n'est pas enregistrée et est signalée ; les autres le sont.
- **Champ d'heure compact** : dans le tableau, les outils (−5, +5, grille, horaires fréquents) apparaissent dans une bulle sous le champ pendant la saisie.
- **Formulaire d'une semaine type** : les vignettes se posent d'un clic (vignette, puis jours) ou en les glissant sur un jour ; « + Créneau » ajoute un horaire libre, réglé dans un panneau sous la grille. Un jour est actif dès qu'il porte un créneau : la case « jour actif » a disparu. Un chevauchement est signalé à la pose et refusé à l'enregistrement ; un horaire illisible est refusé avec un message.
- **Planning** : le nom de l'enfant tient désormais dans les gardes courtes (lignes resserrées).

### 9.3 Données

| Opération | Résultat | Sauvegarde préalable |
|---|---|---|
| Emeulynn sur toutes les gardes sans enfant d'Anne-Marie André ; Emeulynn enfant par défaut de sa fiche | 691 gardes (601 + 13 visibles, 59 + 18 archivées), 1 fiche | `bdd/data.db.backup-20261130-085525` |

Aucun montant n'a changé (27 mois, 2 231,65 € dus, 2 228,51 € versés, avant comme après) : l'enfant n'entre pas dans le calcul. Les nouvelles gardes (vignette glissée, template, saisie) reçoivent Emeulynn d'office. Les 5 vignettes existantes n'ont pas été touchées.

### 9.4 Vérifications

| Contrôle | Résultat |
|---|---|
| Tests PHPUnit | 157 tests, 902 assertions, verts ; 4 nouveaux (`tests/Functional/KidCareTemplatesTest.php`) |
| Tests navigateur | 5 sur 5 |
| PHPStan | Aucune erreur, sur les deux configurations |
| Compatibilité PHP 8.1 | 326 fichiers contrôlés, aucune erreur |
| Scénarios au navigateur, sur une copie | Tableau des vignettes (modifier, retirer, ajouter, ligne illisible), semaine type composée à la grille (clic, glisser, créneau libre, chevauchement refusé), ajout rapide et vignette glissée sur le planning (garde créée avec Emeulynn) |
| Écrans | Vus en clair, en sombre et en largeur téléphone |

Non vérifié : le glisser-déposer au doigt sur un téléphone (le clic « vignette puis jour » ne dépend pas du glisser).

### 9.5 Alerte « Garde imminente » en double

**Constat** : deux alertes identiques pour la garde du 01/12/2026 à 07:00, alors qu'il n'y a qu'une garde.

**Cause** : jusqu'au 29/11/2026, l'alerte était recréée chaque jour ; son identifiant interne contenait la date du jour. La règle « une alerte par événement » a retiré cette date de l'identifiant. La garde du 01/12 avait été signalée à 20:33 avec l'ancien identifiant ; à 21:58, le nouveau code ne l'a pas reconnue et a créé une seconde alerte. Seule cette garde était à moins de 48 heures au moment du changement.

**Cas voisin trouvé en vérifiant** : modifier une garde l'archive et en crée une nouvelle, avec un autre identifiant. Rien ne reliait l'alerte déjà créée à la nouvelle garde : une garde modifiée, ou supprimée puis recréée, pouvait recevoir une seconde alerte, et l'ancienne restait avec l'ancien horaire.

**Tes réponses** : supprimer le doublon ; l'alerte suit sa garde.

**Ce qui a changé** (`CareUpcomingAlerts`, appelé par `CareManager`) :

| Geste sur la garde | Alerte non lue | Alerte déjà lue |
|---|---|---|
| Supprimée ou annulée | Disparaît | Reste dans l'historique |
| Date ou heure de début modifiée | Passe à la garde modifiée, texte mis à jour | Inchangée ; une nouvelle alerte annonce le nouvel horaire à l'approche de la garde |
| Autre modification (fin, repas, enfant) | Passe à la garde modifiée | Vaut aussi pour la garde modifiée : pas de nouvelle alerte |
| Annulée puis remise à « prévue » | Recréée à l'approche de la garde | Sans objet |

**Données** : l'alerte créée à 20:33 a été supprimée (153 alertes avant, 152 après ; il reste une alerte non lue, celle de 21:58). Sauvegarde préalable : `bdd/data.db.backup-20261130-122202`.

**Vérifications** : 160 tests PHPUnit, 923 assertions, verts ; 3 nouveaux (`tests/Functional/KidCareAlertsTest.php`). PHPStan sans erreur sur les deux configurations. Compatibilité PHP 8.1 : 328 fichiers, aucune erreur.

Non traité : l'alerte « Garde pendant une indisponibilité » est elle aussi liée à l'identifiant de la garde et ne suit pas encore une garde modifiée ou supprimée.
