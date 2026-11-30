# Audit du module Bank — rapport de mise à jour

Audit réalisé les 28 et 29 novembre 2026 sur la branche `application-upgrade` (commit `7974b4fb`).
Aucun fichier de code n'a été modifié. Ce document est le seul fichier créé.

## 1. Synthèse

Le module fonctionne, mais quatre défauts de conception expliquent la plupart des problèmes que tu as constatés :

1. **Une occurrence de récurrence ou une échéance de prêt n'a pas d'identité propre.** Le code la reconnaît uniquement par « même règle + même date ». Dès que tu changes sa date ou que tu l'archives, il la croit manquante et la recrée. C'est la cause de tes arbitrages manuels (REC-01, PRET-04).
2. **Le capital restant d'un prêt est un compteur modifié à un seul endroit.** Toute correction faite ailleurs (montant d'une échéance, archivage, passage manuel en réelle) le désynchronise. Quatre prêts en cours sur douze ont aujourd'hui un capital restant qui ne correspond plus à leurs échéances (PRET-02).
3. **Les totaux des prêts additionnent tous les comptes de type Prêt**, y compris un prêt soldé et un prêt jamais démarré : 2 357,84 €/mois affichés contre 1 987,00 € pour les prêts réellement en cours (PRET-01).
4. **Les alertes se recréent chaque jour ou à chaque occurrence** : 140 notifications bancaires en moins de quatre mois, dont 39 « Solde faible » et 82 « Récurrence prochaine » (ALR-01, ALR-02).

S'y ajoutent des listes mal triées (sélecteurs de catégories, opérations, récurrences, prêts), une page d'analyse limitée à une catégorie et très coûteuse en requêtes, et une dette de code concentrée dans quelques fichiers écrits en lignes compactées.

Le rapport compte 71 constats : 6 bloquants, 26 majeurs, 39 mineurs. La section 12 propose un ordre de correction en sept lots. La section 13 liste les 16 décisions que je ne peux pas prendre à ta place.

## 2. Périmètre et méthode

### Ce qui a été fait

- Lecture du code Bank : contrôleurs, services, dépôts, formulaires, contrôleurs JavaScript, et les gabarits principaux.
- Lecture des points de contact avec les autres modules : `KidCareBankBridge`, `CourseBankBridge`, `InternalNotificationGenerator`, `HomeDashboardService`, `ArchiveController`.
- Tests unitaires Bank : 14 tests, 41 assertions, tous verts.
- PHPStan (niveau 2, `src` et `tests`) : aucune erreur.
- Base locale en lecture seule (requêtes `SELECT` uniquement) : 895 opérations, 18 comptes dont 14 prêts actifs, 36 récurrences dont 27 actives.

### Ce qui n'a pas été fait

- L'application n'a pas été lancée dans un navigateur. Les constats d'affichage viennent de la lecture des gabarits, pas d'un rendu réel.
- Les 4 tests fonctionnels et le test de bout en bout Playwright n'ont pas été exécutés.
- Lus partiellement ou seulement par recherche : gabarits `import`, `reconciliation`, `split`, `category_rules`, `export_pdf`, `archives` ; entités secondaires (budget, objectif, pièce jointe, import) ; `BankAttachmentManager`, `BankEncryptionService`, `CourseReceiptReviewService`, `MonthlyPaiementController`.
- Les chiffres de performance sont des estimations déduites du code et des volumes en base, pas des mesures.

### Lecture des constats

Chaque constat indique sa gravité et son niveau de preuve :

- **[code]** : démontré par la lecture du code, avec fichier et ligne.
- **[base]** : confirmé par un cas réel dans ta base.
- **[estimation]** : ordre de grandeur calculé, non mesuré.

Gravité : **Bloquant** (résultat faux ou perte de confiance dans les chiffres), **Majeur** (comportement incorrect ou fonction manquante), **Mineur** (gêne, incohérence, dette).

Les prêts et récurrences sont désignés par leur identifiant interne (`#4`, `#20`), les libellés étant chiffrés. Ce rapport contient quelques montants réels issus de ta base : à garder en tête avant de le pousser sur un dépôt partagé.

## 3. Décisions déjà validées

| Sujet | Décision |
|---|---|
| Livrable | Ce rapport, sans modification de code avant ta validation |
| Suppression d'un prêt | Deux actions : « Clôturer » (archive, historique gardé, possible à tout moment) et « Supprimer » (efface le prêt et toutes ses échéances, réalisées comprises) |
| Calcul des prêts | Modèle simple : capital restant = capital moins mensualités payées |
| Prêt soldé non clôturé | Bloc « Terminés » séparé, hors totaux |
| Page Prêts | Cartes améliorées |
| Passage en réelle | Automatique à la date, comme aujourd'hui |
| Date d'une occurrence modifiée | Seule cette occurrence bouge, aucune nouvelle création |
| Récurrence à début passé | Le formulaire demande s'il faut créer les occurrences passées |
| Alertes | Seule la famille Récurrences est conservée ; une alerte par situation ; le réglage individuel remplace le global |
| Capacité d'endettement | Taux d'endettement, reste à vivre après charges fixes, simulateur de nouveau prêt, calendrier de libération |
| Analyses | Période contre période, catégories entre elles, réel contre budget, revenus contre dépenses |
| Autres modules | Seuls les liens avec Bank sont audités |

## 4. Récurrences

### REC-01 — Une occurrence modifiée ou archivée est recréée (Bloquant) [code] [base]

**Constat.** Le générateur décide de créer une occurrence en cherchant une opération non archivée de la même règle à la date théorique exacte (`src/Service/BankRecurringTransactionGenerator.php:63`, `src/Repository/BankTransactionRepository.php:414`). Trois conséquences :

- Tu avances ou retardes la date d'une occurrence : la date théorique redevient « vide », une nouvelle occurrence est créée à la synchronisation suivante.
- Tu archives une occurrence prévue : elle est ignorée par la recherche, donc recréée.
- Le mécanisme d'exception prévu pour ces cas (`BankRecurringException` : sauter ou décaler une occurrence) n'est écrit nulle part : aucun écran, aucun service, 0 ligne en base. S'il était branché, le décalage de date produirait le même doublon (lignes 63-64 : recherche à la date théorique, création à la date décalée).

**Preuve en base.** Récurrence #20 : l'opération réalisée le 31/10 a été créée le 02/08, jour où l'occurrence du 01/11 a été générée ; c'est cette occurrence, avancée d'un jour. Le 31/10, deux nouvelles occurrences du 01/11 ont été créées : l'une a été archivée le jour même, l'autre a été réalisée puis archivée le 02/11. Récurrence #17 : l'occurrence déplacée au 05/07 a été recréée au 06/07, réalisée, puis archivée. Au total, 22 occurrences archivées se trouvent à moins de dix jours d'une occurrence vivante de la même règle.

**Correction proposée.** Ajouter à `BankTransaction` une date d'occurrence théorique, renseignée à la génération et jamais modifiée ensuite. Le générateur cherche sur cette date, archives comprises : une occurrence archivée devient une occurrence volontairement sautée. Poser une contrainte d'unicité (règle, date d'occurrence). Supprimer `BankRecurringException`, devenue inutile. Une migration doit rattacher les opérations existantes à leur occurrence (voir question Q1).

### REC-02 — Modifier une opération efface son origine (Majeur) [code] [base]

**Constat.** `BankTransactionManager::save()` réécrit la source avec la valeur du formulaire, qui n'en a pas, donc « manuelle » (`src/Service/BankTransactionManager.php:49`).

**Preuve en base.** 42 opérations réelles rattachées à une récurrence et 10 échéances de prêt sont marquées « manual ».

**Effets.** L'export et la simulation affichent une origine fausse. Le lien KidCare repose sur cette source (voir INT-01).

**Correction proposée.** Ne jamais modifier la source lors d'une édition.

### REC-03 — Modifier une récurrence écrase les occurrences futures retouchées (Majeur) [code]

**Constat.** L'enregistrement d'une récurrence archive toutes ses occurrences prévues puis les régénère (`src/Controller/BankController.php:527` et `540`). Un montant ou une date ajusté à la main sur une occurrence future est perdu sans avertissement. Les archives gonflent : 63 occurrences prévues archivées en base.

**Correction proposée.** Mettre à jour sur place les occurrences prévues non retouchées. Le sort des occurrences retouchées dépend de la question Q3.

### REC-04 — Occurrences perdues avant aujourd'hui (Majeur) [code]

**Constat.** La génération part toujours d'aujourd'hui (`BankRecurringTransactionGenerator.php:29`, `46`, `52`).

- Une récurrence créée avec un début passé ne produit rien avant aujourd'hui. La décision est prise : le formulaire le demandera.
- Si personne n'ouvre le tableau de bord pendant plus de trois mois, les occurrences comprises entre la dernière générée et aujourd'hui ne sont jamais créées, sans message.

**Correction proposée.** Générer à partir de la dernière occurrence connue de chaque règle, pas d'aujourd'hui.

### REC-05 — Aucune exécution planifiée (Majeur) [code]

**Constat.** La commande `app:bank:generate` existe mais rien ne la lance : aucune tâche planifiée trouvée dans la configuration. La génération et le passage en réelle n'ont lieu que sur le tableau de bord, l'accueil et la page Prêts (`BankController.php:69`, `234` ; `HomeDashboardService.php:36`). Ouvrir directement un compte, la liste des opérations ou les récurrences montre un état non synchronisé.

**Correction proposée.** Planifier la commande une fois par jour (voir question Q6) et ne plus dépendre de l'ouverture d'une page.

### REC-06 — Constats mineurs

| ID | Constat | Preuve | Correction |
|---|---|---|---|
| REC-06a | Créer une récurrence ne génère aucune occurrence : il faut repasser par le tableau de bord | [code] `BankController.php:471` | Générer à la création |
| REC-06b | La liste des récurrences n'affiche ni la prochaine date ni le total mensuel | [code] `templates/bank/recurring.html.twig:54` | Afficher prochaine échéance et totaux revenus/dépenses |
| REC-06c | La fin de période (veille du salaire) est calculée sur le calendrier théorique de la règle, pas sur la date réelle de l'occurrence de salaire | [code] `BankStatisticsService.php:228` | Dépend de Q4 |
| REC-06d | Deux boucles de parcours sans garde-fou ; une troisième s'arrête à 600 itérations et renvoie alors « aucun salaire » | [code] générateur `:52`, alertes `:50`, statistiques `:261` | Un seul parcours partagé et borné |

## 5. Prêts

### PRET-01 — Les totaux comptent les prêts soldés et non démarrés (Bloquant) [code] [base]

**Constat.** `BankLoanCalculator::overview()` additionne le capital initial et la mensualité de tous les comptes de type Prêt (`src/Service/BankLoanCalculator.php:42-43`).

**Preuve en base.** Le prêt #5 a un capital restant de 0 : sa mensualité de 284,56 € reste dans « Mensualités cumulées ». Le prêt #16 n'a pas de capital restant saisi et ne génère aucune échéance : ses 86,28 € sont comptés aussi. Total affiché : 2 357,84 €/mois. Total des prêts en cours : 1 987,00 €/mois.

**Correction proposée.** Totaux calculés sur les seuls prêts en cours. Les prêts soldés passent dans le bloc « Terminés ».

### PRET-02 — Le capital restant se désynchronise des échéances (Bloquant) [code] [base]

**Constat.** Le capital restant est stocké et diminué à un seul endroit, lors du passage automatique en réelle (`src/Service/BankTransactionManager.php:157`). Il n'est pas corrigé quand :

- tu modifies le montant d'une échéance déjà réalisée ;
- tu archives une échéance réalisée ;
- tu passes toi-même une échéance en « réelle » par le formulaire, ou tu la repasses en « prévue ».

**Preuve en base.** Écart entre le capital restant stocké et « capital initial moins échéances réalisées » :

| Prêt | Écart |
|---|---|
| #4 | 63,00 € |
| #8 | 2,31 € |
| #13 | 32,61 € |
| #14 | 4,10 € |

Les huit autres prêts en cours tombent juste, dont deux qui n'ont encore aucune échéance réalisée. Un écart peut aussi venir d'une saisie manuelle du capital restant dans le formulaire du prêt : la base ne permet pas de distinguer les deux causes.

**Correction proposée.** Ne plus stocker de compteur : calculer le capital restant à partir d'un capital de référence et de la somme des échéances réalisées non archivées. Les quatre écarts existants doivent être tranchés avant migration (question Q2).

### PRET-03 — Modifier un prêt ne met pas à jour ses échéances prévues (Majeur) [code] [base]

**Constat.** À l'enregistrement d'un prêt, seule la catégorie est reportée sur les échéances (`src/Service/BankAccountManager.php:67-73`). Mensualité, jour de prélèvement et compte débité ne le sont pas.

- Mensualité modifiée : les échéances déjà planifiées gardent l'ancien montant.
- Jour modifié : de nouvelles échéances sont créées au nouveau jour, les anciennes restent, soit deux prélèvements le même mois.
- Capital restant mis à 0 à la main : les échéances prévues restent et seront débitées.

**Preuve en base.** Prêt #13 : mensualité de 53,47 €, trois échéances prévues à 42,60 €. Prêt #4 : mensualité de 65 €, une échéance prévue à 62 €. Aucun doublon mensuel n'existe aujourd'hui ; le code le permet.

**Correction proposée.** À l'enregistrement, recalculer les échéances prévues non retouchées.

### PRET-04 — Une échéance déplacée ou archivée est recréée (Majeur) [code]

**Constat.** Même défaut que REC-01 : une échéance est reconnue par « même prêt + même date », archives exclues (`BankTransactionRepository.php:402`, `BankLoanScheduleGenerator.php:77`).

**Correction proposée.** Même date d'occurrence et même contrainte d'unicité que pour les récurrences.

### PRET-05 — Impossible de clôturer ou de supprimer un prêt (Majeur) [code]

**Constat.** La page Prêts n'a aucune action : ni modifier, ni clôturer, ni supprimer (`templates/bank/loans.html.twig` ; le seul lien d'édition, ligne 44, n'apparaît que si le prêt est incomplet). La seule voie est Comptes → Archiver, irréversible.

**Correction proposée.** Les deux actions décidées :

- **Clôturer** : possible à tout moment ; archive le prêt, retire ses échéances prévues, garde les réalisées.
- **Supprimer** : efface le prêt et toutes ses échéances. Le solde du compte débité change, ce qui doit être annoncé dans la confirmation. La suppression doit être faite explicitement par le code : je n'ai pas vérifié que les suppressions en cascade sont actives côté SQLite.

La page Archives affirme qu'aucun élément ne peut être supprimé définitivement : ce texte devra être ajusté.

### PRET-06 — Un prêt sans capital restant s'affiche comme remboursé (Majeur) [code] [base]

**Constat.** Un capital restant vide est traité comme 0 (`BankLoanCalculator.php:64`), d'où « 0,00 € » et une barre « Remboursé 100 % » (ligne 94).

**Preuve en base.** Prêt #16 : capital initial de 1 000 €, capital restant vide, aucune échéance.

**Correction proposée.** Capital restant obligatoire pour un prêt, prérempli avec le capital initial. Statut « Incomplet » tant qu'il manque une donnée.

### PRET-07 — Le « solde » d'un prêt n'a pas de sens et s'affiche partout (Majeur) [code] [base]

**Constat.** Le solde d'un compte est « solde initial + opérations du compte » (`BankAccountManager.php:102`). Les échéances étant portées par le compte débité, un prêt affiche indéfiniment son solde initial.

**Preuve en base.** Les prêts #4 à #14 ont un solde initial égal au capital emprunté : ils apparaissent avec un solde positif (le montant emprunté) dans la page Comptes (`accounts.html.twig:31`), dans « Autres comptes » du tableau de bord (`index.html.twig:72`) et sur leur propre page (`account_show.html.twig:33`, « Solde disponible »). Les prêts #15 à #18 affichent 0,00 €. C'est l'incohérence du « capital initial » que tu as relevée.

**Correction proposée.** Pour un prêt, afficher partout le capital restant, présenté comme une dette. Masquer « Solde initial », « Date du solde initial » et « IBAN » dans le formulaire d'un prêt. La page d'un prêt montre son échéancier (échéances réalisées et prévues), aujourd'hui visible nulle part.

### PRET-08 — Constats mineurs

| ID | Constat | Preuve | Correction |
|---|---|---|---|
| PRET-08a | La date de fin saisie est ignorée dès qu'une date est calculable ; les deux peuvent diverger sans signalement | [code] `BankLoanCalculator.php:88` | Dépend de Q12 |
| PRET-08b | Avec le modèle simple, saisir le capital restant dû de la banque (hors intérêts) sous-estime le nombre de mensualités et la date de fin | [code] `BankLoanCalculator.php:75` | Renommer le champ « Total restant à rembourser » et l'expliquer |
| PRET-08c | Liste triée par date de création du compte | [code] `BankAccountRepository.php:36` | Dépend de Q9 |
| PRET-08d | Un compte Prêt peut être choisi comme compte d'une opération, d'une récurrence, d'un virement, d'un import ou d'un report KidCare | [code] `BankController.php:1089` ; 0 cas en base | Exclure les prêts de ces listes |
| PRET-08e | Deux types voisins, « Crédit » et « Prêt » ; seul « Prêt » a un suivi. En base, un compte « Crédit » archivé (#17) a été recréé en « Prêt » (#18) pour le même montant | [code] [base] | Dépend de Q7 |

## 6. Cumuls, tableau de bord et projections

### CUM-01 — Réel et prévu mélangés sans le dire (Majeur) [code]

**Constat.** « Bilan du mois », « Revenus du mois » et « Dépenses du mois » additionnent les opérations réelles et prévues du mois entier (`BankStatisticsService.php:48`). C'est conforme à ta décision de juin, mais aucun libellé ne le dit. Le graphique « Dépenses par catégorie » fait de même et annonce « dépenses ce mois ». Les budgets, eux, ne comptent que le réel (`BankBudgetCalculator.php:104`). Deux blocs de la même page appliquent donc deux règles.

**Correction proposée.** Dépend de Q11.

### CUM-02 — La simulation oublie les mensualités de prêt au-delà de trois mois (Majeur) [code] [estimation]

**Constat.** Les échéances de prêt ne sont générées que trois mois à l'avance (`BankLoanScheduleGenerator.php:32`) et la simulation ne projette que les récurrences (`BankSimulationService.php:94-123`).

**Effet.** Sur l'horizon 12 mois, environ neuf mensualités de chaque prêt manquent, soit un résultat surestimé de l'ordre de 17 000 € avec tes prêts actuels.

**Autres défauts de la simulation.** Le solde de départ additionne tous les comptes hors prêts, épargne comprise, alors que le tableau de bord ne retient que les comptes courants (ligne 69). Les occurrences déplacées sont comptées deux fois (ligne 109, même cause que REC-01). Le détail ligne à ligne est calculé mais jamais affiché (ligne 149).

**Correction proposée.** Projeter les échéances de prêt jusqu'à l'horizon, aligner le solde de départ sur le tableau de bord, afficher le détail. La fonction n'est pas utilisée aujourd'hui (0 simulation en base) : voir Q15.

### CUM-03 — Constats mineurs

| ID | Constat | Preuve | Correction |
|---|---|---|---|
| CUM-03a | Une opération « réelle » datée dans le futur compte dans le solde du jour ; le formulaire l'autorise | [code] `BankTransactionRepository.php:210` ; 0 cas en base | Refuser « réelle » pour une date future |
| CUM-03b | Modifier le montant d'une opération ventilée ne revérifie pas la ventilation | [code] `BankTransactionManager.php:34` ; 0 ventilation en base | Bloquer ou recalculer |
| CUM-03c | Le tableau de bord calcule revenus, dépenses et prévisionnel pour chacun des 14 prêts, sans les afficher | [code] `BankStatisticsService.php:89` | Sortir les prêts de ce calcul |

## 7. Graphiques et analyses

### GRA-01 — L'évolution par catégorie est peu informative (Majeur) [code]

**Constat.** La page n'affiche qu'une catégorie à la fois, avec trois courbes : gains, dépenses, solde (`assets/controllers/bank_category_evolution_controller.js:79-81`). Pour une catégorie de dépense, les gains valent 0 et le solde est l'opposé des dépenses : deux courbes sur trois n'apportent rien. Le mois en cours, incomplet, est comparé à des mois complets (`BankAnalyticsController.php:131-134`). Aucune comparaison, aucun cumul, aucun rapprochement avec les budgets.

**Correction proposée.** Voir la section 11.2.

### GRA-02 — La page d'analyse lance environ 20 000 requêtes (Bloquant) [code] [estimation]

**Constat.** Pour savoir quelles catégories proposer, le contrôleur recalcule pour chacune l'historique complet sur vingt ans (`BankAnalyticsController.php:64`, `BankCategoryAnalyticsService.php:73`). Ce calcul charge toutes les opérations réelles et interroge la ventilation de chacune (lignes 28-31). Le même travail est refait à chaque changement de filtre.

**Ordre de grandeur.** 29 catégories actives × 676 opérations réelles ≈ 19 600 requêtes par affichage. Ce chiffre grandit avec l'historique.

**Correction proposée.** Une requête agrégée par mois et par catégorie. Deux méthodes existent déjà et ne sont pas utilisées ici : `findActiveWithRealDataForUser` (`BankCategoryRepository.php:45`) et `monthlyEvolutionForCategory` (`BankTransactionRepository.php:270`, appelée seulement par un test).

### GRA-03 — Le graphique du patrimoine est faux (Majeur) [code]

**Constat.** La courbe additionne les valorisations saisies mois par mois (`BankNetWorthService.php:43-54`). Un actif réévalué deux fois dans le mois est compté deux fois. Un actif sans nouvelle saisie un mois donné disparaît du total de ce mois. Les comptes et les prêts n'y figurent pas.

**Correction proposée.** Reporter la dernière valeur connue de chaque actif, et inclure comptes et prêts. La fonction n'est pas utilisée aujourd'hui (0 actif en base) : voir Q15.

### GRA-04 — Graphiques absents (Mineur)

Aucun graphique ne montre l'évolution des revenus face aux dépenses, celle du solde, ni l'endettement. Ils sont couverts par les sections 11.2 et 11.3.

## 8. Listes et ordre d'affichage

### LST-01 — Sélecteurs de catégories mal ordonnés (Majeur) [code] [base]

**Constat.** Toutes les listes de catégories viennent de la même requête, triée par type puis par nom (`BankCategoryRepository.php:38-39`).

- Les types sont enchaînés dans une liste plate, dans l'ordre de leur code interne : dépenses, revenus, « Neutre », « Virement ». Rien ne sépare les groupes.
- Le tri par nom est un tri binaire : les lettres accentuées passent après toutes les autres. En base, « Téléphone » est classé après « Transport » et « Vélo » après « Voitures ».
- Aucun filtrage par sens : une dépense propose « Salaire », un revenu propose toutes les dépenses, « Virement interne » est proposé partout.
- Dans les formulaires, les choix sont indexés par nom (`BankController.php:1139-1147`) : deux catégories de même nom s'écraseraient. Aucun cas aujourd'hui.

**Écrans touchés.** Opération, récurrence, budget, règles de catégorisation, ventilation, filtres d'un compte, filtres des récurrences, analyses, catégorie d'un prêt, report KidCare.

**Correction proposée.** Un seul fournisseur de choix : catégories groupées par type, triées selon l'alphabet français, filtrées selon le sens de l'opération.

### LST-02 — Page Opérations (Majeur) [code]

**Constat.** La liste est triée de la plus ancienne à la plus récente (`BankTransactionRepository.php:199`), à l'inverse des pages de compte et du tableau de bord. Elle mélange réel et prévu du mois entier, sans colonne Compte, sans total, sans filtre par compte, catégorie ou statut, sans pagination (`BankController.php:294-306`).

**Correction proposée.** Reprendre la liste paginée et filtrable des pages de compte, avec une colonne Compte.

### LST-03 — Constats mineurs

| ID | Liste | Ordre actuel | Preuve |
|---|---|---|---|
| LST-03a | Récurrences | Date de début, donc ordre de création | [code] `BankRecurringRuleRepository.php:51` |
| LST-03b | Prêts | Date de création du compte | [code] `BankAccountRepository.php:36` |
| LST-03c | Comptes (page, sélecteurs, tableau de bord) | Date de création ; 14 prêts mêlés à 3 comptes courants | [code] [base] |
| LST-03d | Budgets | Date de début, sans signification pour un budget permanent | [code] `BankBudgetRepository.php:36` |
| LST-03e | Opérations prévues d'un compte | Limitées à la période en cours : impossible de voir le mois suivant | [code] `BankController.php:891` |

Les ordres souhaités sont à confirmer (question Q9).

## 9. Alertes

Le système actuel est à refondre. Constats sur l'existant :

### ALR-01 — Une alerte par jour tant que la situation dure (Bloquant) [code] [base]

**Constat.** La clé anti-doublon des alertes de solde et de budget contient la date du jour (`src/Service/BankAlertService.php:35` et `43`).

**Preuve en base.** 39 notifications « Solde faible » du 7 août au 26 novembre ; le même message revient jusqu'à quatre fois.

### ALR-02 — « Récurrence prochaine » est du bruit (Bloquant) [code] [base]

**Constat.** Une notification est créée pour chaque récurrence à chaque occurrence, trois jours avant (ligne 52).

**Preuve en base.** 82 notifications en moins de quatre mois pour 27 récurrences actives.

### ALR-03 — « Récurrence attendue absente » se déclenche à tort (Majeur) [code] [base]

**Constat.** L'alerte cherche une opération à la date théorique exacte (ligne 54). Toute occurrence dont tu as modifié la date est déclarée absente. La date de fin de la récurrence n'est pas vérifiée.

**Preuve en base.** 19 notifications de ce type ; 11 occurrences réelles ne sont pas à leur jour théorique.

### ALR-04 — Global et individuel se cumulent (Majeur) [code]

**Constat.** Un réglage global s'applique à toutes les cibles, y compris celles qui ont un réglage individuel (boucle lignes 30-36). La page annonce l'inverse (`templates/bank/alerts.html.twig:19`).

### ALR-05 — Écran de réglage inutilisable (Majeur) [code]

**Constat.**

- La liste des cibles mélange comptes, budgets et récurrences quel que soit le type d'alerte (`alerts.html.twig:34`).
- Les récurrences y sont affichées par leur identifiant technique (ligne 39).
- Pour modifier un réglage, la cible se saisit à la main dans un champ « ID cible » (ligne 65).
- Un seul champ « Seuil (€, %, ou jours) » sert à tout (ligne 42).
- Aucune suppression possible.
- Le serveur ne valide ni le type, ni la portée, ni la cible (`BankFeatureController.php:60`) : une combinaison incohérente est enregistrée et ne se déclenche jamais.

### ALR-06 — Constats mineurs

| ID | Constat | Preuve |
|---|---|---|
| ALR-06a | Au seuil 0, un compte à 0,00 € exactement déclenche l'alerte ; l'alerte vise aussi épargne, espèces et crédit | [code] `BankAlertService.php:33-35` |
| ALR-06b | Liens écrits en dur (`/bank/accounts/…`) au lieu de passer par le routeur | [code] `BankAlertService.php:35` |
| ALR-06c | Les alertes ne sont calculées qu'à la connexion et à l'ouverture de la page Notifications | [code] `LoginActivitySubscriber.php:38`, `NotificationController.php:19` |

**Correction proposée.** Voir la section 11.4.

## 10. Affichage, liens entre modules, sécurité, performances, qualité

### 10.1 Affichage et ergonomie

| ID | Gravité | Constat | Preuve |
|---|---|---|---|
| AFF-01 | Mineur | 13 gabarits Bank contiennent des mots sans accents (« Operation », « Prets », « Categorie »), 5 des mots accentués : deux orthographes cohabitent | [code] |
| AFF-02 | Mineur | Archiver une catégorie, une simulation, une règle ou un actif ne demande aucune confirmation, alors que l'action est irréversible | [code] `categories.html.twig:26` |
| AFF-03 | Mineur | Après l'archivage d'une opération, retour au tableau de bord au lieu du compte | [code] `BankController.php:393` |
| AFF-04 | Majeur | Une opération ou un compte archivé reste modifiable par son adresse | [code] `BankController.php:1061-1079` |
| AFF-05 | Mineur | L'export n'a pas de colonne Compte et écrit les codes internes (`real`, `planned`, `manual`) | [code] `BankExportService.php:89` |
| AFF-06 | Mineur | Archiver un compte ne désactive ni ses récurrences ni les prêts qui le débitent ; la génération continue sur un compte archivé | [code] `BankAccountManager.php:83` ; 0 cas en base |
| AFF-07 | Mineur | Un budget peut porter sur une catégorie de revenu ou de virement ; la projection « à ce rythme » est linéaire, donc fausse pour une dépense ponctuelle de début de mois | [code] `BankController.php:637`, `BankBudgetCalculator.php:125` ; 0 budget en base |

### 10.2 Liens avec KidCare, Courses et l'accueil

| ID | Gravité | Constat | Preuve |
|---|---|---|---|
| INT-01 | Majeur | KidCare retrouve son opération par « paiement + source kidcare ». Une simple modification dans Bank remet la source à « manuelle » (REC-02) : KidCare croit le paiement non reporté, un second report crée un doublon, et l'annulation du paiement ne retire plus l'opération | [code] `BankTransactionRepository.php:347-359` ; les 5 opérations KidCare en base sont intactes, le défaut est latent |
| INT-02 | Majeur | KidCare supprime définitivement l'opération liée, même vérifiée ou rapprochée, alors que Bank archive tout | [code] `KidCareBankBridge.php:59-73` ; voir Q8 |
| INT-03 | Mineur | KidCare et Courses créent toujours une opération « réelle », quelle que soit la date, sur n'importe quel compte actif, prêt compris | [code] `KidCareBankBridge.php:46`, `CourseBankBridge.php:47` |
| INT-04 | Mineur | Courses n'écrit rien dans le journal d'audit Bank, contrairement à KidCare | [code] `CourseBankBridge.php` |
| INT-05 | Mineur | La page d'accueil lance la synchronisation Bank et recalcule tout le tableau de bord Bank à chaque affichage | [code] `HomeDashboardService.php:36`, `46` |

### 10.3 Sécurité

Points vérifiés et corrects : toutes les routes exigent une session ; chaque lecture est filtrée par utilisateur ; les actions POST sont protégées par un jeton CSRF ; les pièces jointes sont servies en téléchargement ; libellés, noms de compte et IBAN sont chiffrés.

| ID | Gravité | Constat | Preuve |
|---|---|---|---|
| SEC-01 | Majeur | Des pages en lecture écrivent en base : tableau de bord, accueil, Prêts, Objectifs, Alertes. Deux chargements simultanés peuvent générer deux fois la même occurrence, aucune contrainte d'unicité ne l'empêchant | [code] `BankController.php:69`, `234`, `704` ; `BankFeatureController.php:60` |
| SEC-02 | Mineur | Quatre écrans interceptent toute erreur et affichent son message brut à l'écran, ce qui peut exposer des détails internes et masque les bugs | [code] `BankFeatureController.php:41`, `43`, `46`, `56` |
| SEC-03 | Mineur | Une expression régulière saisie dans une règle de catégorisation est exécutée telle quelle ; un motif pathologique bloque l'enregistrement des opérations | [code] `BankCategoryRuleMatcher.php:48` |
| SEC-04 | Mineur | Le rapprochement garde le fichier CSV entier (jusqu'à 5 Mo) en session | [code] `BankFeatureController.php:64` |
| SEC-05 | Mineur | Les données financières sont accessibles avec le seul cookie « se souvenir de moi » | [code] `BankController.php:54` ; voir Q16 |

### 10.4 Performances

| ID | Gravité | Constat | Preuve |
|---|---|---|---|
| PERF-01 | Bloquant | Page d'analyse : voir GRA-02 | [estimation] |
| PERF-02 | Majeur | Tableau de bord : une requête de ventilation par opération du mois, plus trois lectures et deux sommes par compte, pour 17 comptes | [code] `BankStatisticsService.php:135`, `89` |
| PERF-03 | Mineur | Budgets : une requête de ventilation par opération de la période | [code] `BankBudgetCalculator.php:105` |
| PERF-04 | Mineur | Alertes : chaque récurrence est reparcourue depuis sa date de début à chaque connexion | [code] `BankAlertService.php:50` |

### 10.5 Qualité du code

| ID | Gravité | Constat | Preuve |
|---|---|---|---|
| QUA-01 | Majeur | Code écrit en lignes compactées, illisible et non relisible : `BankFeatureController` (14 actions en 79 lignes), `BankAlertService`, `BankNetWorthService`, `BankTransactionSplitManager`, `BankReconciliationService`, `BankImportUndoService`, `ArchiveController`, gabarits `simulations`, `net_worth`, `category_rules`. Ces écrans lisent la requête à la main, sans formulaire ni validation | [code] |
| QUA-02 | Mineur | `BankController` : 1 187 lignes et 32 actions | [code] |
| QUA-03 | Majeur | Le parcours des occurrences d'une récurrence est réécrit six fois (générateur, alertes deux fois, statistiques deux fois, simulation), avec des règles légèrement différentes | [code] |
| QUA-04 | Mineur | Code mort : `BankRecurringException` et son dépôt ; `findForAccount`, `findPlannedForAccountUntil`, `sumRealForUser`, `monthlyEvolutionForCategory` ; `deleteKidCareTransaction` ; le détail de simulation | [code] |
| QUA-05 | Majeur | Aucun test sur les parties qui posent problème : génération des récurrences, échéancier, passage en réelle, calcul des prêts, alertes, budgets, simulation | [code] |
| QUA-06 | Mineur | PHPStan réglé au niveau 2, un niveau bas | [code] `phpstan.neon` |

## 11. Évolutions demandées

### 11.1 Page Prêts en cartes améliorées

- Trois blocs : **En cours**, **Incomplets** (donnée manquante), **Terminés** (capital à 0, non clôturés).
- Totaux calculés sur les prêts en cours uniquement.
- Sur chaque carte : capital restant, mensualité, jour et compte débités, mensualités restantes, date de fin, barre de progression.
- Actions sur chaque carte : Modifier, Voir l'échéancier, Clôturer, Supprimer.
- Signalement quand une échéance prévue ne correspond plus à la mensualité du prêt.

### 11.2 Analyses par catégorie

Quatre vues, toutes alimentées par une requête agrégée (GRA-02) :

1. **Période contre période** : une ou plusieurs catégories, deux périodes côte à côte.
2. **Catégories entre elles** : barres empilées par mois, avec le cumul.
3. **Réel contre budget** : dépense réelle et plafond de chaque catégorie budgétée.
4. **Revenus contre dépenses** : barres mensuelles et courbe du solde.

Le mois en cours, incomplet, doit être signalé comme tel. Le découpage exact reste à préciser avant développement.

### 11.3 Capacité à ajouter une mensualité

- **Taux d'endettement** : mensualités des prêts en cours rapportées aux revenus mensuels, avec le repère de 35 %. La définition des revenus est à trancher (Q10).
- **Reste à vivre après charges fixes** : revenus récurrents moins dépenses récurrentes et mensualités.
- **Simulateur de nouveau prêt** : mensualité et durée saisies, effet sur les deux indicateurs.
- **Calendrier de libération** : date de fin de chaque prêt et mensualité libérée.

### 11.4 Refonte des alertes

- Seule la famille Récurrences est conservée ; solde, budget et prêt sont retirés.
- Une alerte par situation : elle ne revient que si la situation cesse puis se reproduit.
- Un réglage individuel remplace le réglage global pour sa récurrence.
- L'alerte « absente » s'appuie sur la date d'occurrence (REC-01), donc ne se déclenche plus pour une occurrence déplacée ou volontairement sautée.
- Écran de réglage : une ligne par type, récurrence choisie par son libellé, suppression possible, validation côté serveur.

Le contenu exact de la famille Récurrences reste à définir (Q5).

## 12. Plan de mise à jour proposé

| Lot | Contenu | Constats traités | Dépend de |
|---|---|---|---|
| 0 | Socle de données : date d'occurrence, contrainte d'unicité, reprise des données existantes ; source conservée à l'édition | REC-01, REC-02, PRET-04, INT-01, SEC-01 | Q1 |
| 1 | Récurrences : génération depuis la dernière occurrence, rattrapage à la création, édition sans écrasement, exécution quotidienne | REC-03 à REC-06 | Q3, Q4, Q6 |
| 2 | Prêts : capital restant calculé, totaux, échéances recalculées, clôturer et supprimer, nouvelle page, affichage du capital restant partout | PRET-01 à PRET-08, CUM-03c | Q2, Q7, Q12, Q13 |
| 3 | Alertes : refonte | ALR-01 à ALR-06 | Q5 |
| 4 | Listes et affichage : sélecteurs de catégories, page Opérations, ordres de tri, accents, confirmations | LST-01 à LST-03, AFF-01 à AFF-07, CUM-01 | Q9, Q11 |
| 5 | Analyses et capacité d'endettement | GRA-01, GRA-02, GRA-04, sections 11.2 et 11.3 | Q10 |
| 6 | Fonctions secondaires, sécurité, performances, réécriture du code compacté, tests | CUM-02, GRA-03, INT-02 à INT-05, SEC-02 à SEC-05, PERF-02 à PERF-04, QUA-01 à QUA-06 | Q8, Q15, Q16 |

Le lot 0 doit passer en premier : les lots 1, 2 et 3 reposent sur la date d'occurrence. Chaque lot doit être livré avec ses tests, les parties concernées n'en ayant aucun aujourd'hui.

## 13. Décisions à prendre

| N° | Question | Bloque |
|---|---|---|
| Q1 | Reprise de l'existant : pour les opérations déjà déplacées, puis-je les rattacher à l'occurrence théorique la plus proche de la même règle, et te soumettre la liste des cas ambigus ? | Lot 0 |
| Q2 | Prêts #4, #8, #13 et #14 : quelle valeur est juste, le capital restant affiché aujourd'hui ou « capital initial moins échéances réalisées » ? | Lot 2 |
| Q3 | Quand tu modifies une récurrence, les occurrences futures que tu avais retouchées à la main doivent-elles être écrasées ou conservées ? | Lot 1 |
| Q4 | Si tu déplaces l'occurrence de salaire, la période de vie doit-elle suivre la date réelle ou rester sur la date théorique ? | Lot 1 |
| Q5 | Alertes Récurrences : gardes-tu « prochaine » (aujourd'hui source de bruit) ? Que signifie « absente » pour toi : opération non générée, ou non pointée après N jours ? | Lot 3 |
| Q6 | Où tourne l'application (poste Windows, serveur) ? Puis-je prévoir une tâche quotidienne pour la génération ? | Lot 1 |
| Q7 | Le type de compte « Crédit » a-t-il un usage distinct de « Prêt », ou faut-il le retirer ? | Lot 2 |
| Q8 | KidCare supprime définitivement l'opération Bank liée quand un paiement est annulé : est-ce voulu, ou faut-il archiver comme partout ailleurs ? | Lot 6 |
| Q9 | Ordres de tri voulus pour : prêts, récurrences, comptes, page Opérations. | Lot 4 |
| Q10 | Taux d'endettement : les revenus sont-ils la somme des récurrences de revenu, ou la moyenne des revenus réels sur une période ? | Lot 5 |
| Q11 | Bilan du mois : faut-il afficher séparément le réel et le prévu ? | Lot 4 |
| Q12 | Date de fin d'un prêt : la date saisie ou la date calculée fait-elle foi ? | Lot 2 |
| Q13 | Clôturer un prêt dont le capital n'est pas à 0 : garde-t-on le capital restant pour mémoire dans les archives ? | Lot 2 |
| Q14 | Supprimer un prêt : son historique dans le journal d'audit est-il conservé ? | Lot 2 |
| Q15 | Neuf fonctions n'ont aucune donnée en base : budgets, import, rapprochement, simulations, patrimoine, règles de catégorisation, ventilation, pièces jointes, vues favorites. Faut-il les corriger, les laisser en l'état, ou les retirer ? | Lot 6 |
| Q16 | L'accès aux finances avec le seul cookie « se souvenir de moi » te convient-il, ou faut-il redemander le mot de passe ? | Lot 6 |

## 14. Réalisation (29 novembre 2026)

Les seize décisions de la section 13 ont été tranchées le 29/11/2026, puis tout le plan a été réalisé. Cette section dit ce qui a changé, comment c'est vérifié et ce qu'il te reste à faire.

### 14.1 Décisions prises

| N° | Décision |
|---|---|
| Q1 | Reprise automatique des opérations déplacées. Un seul cas ambigu (« Lynda Téléphone », 27/07) : l'opération est détachée de la récurrence |
| Q2 | Tes relevés font foi : capital restant, mensualité et jour de douze prêts saisis à la date du 29/11/2026 |
| Q3 | Une prévision retouchée à la main est conservée quand la récurrence est modifiée |
| Q4 | La période de vie suit la date réelle (choisie) de l'occurrence de salaire |
| Q5 | Plus d'alerte « prochaine » ni « absente ». Une seule alerte : « opération à vérifier », une fois par opération |
| Q6 | Tâche quotidienne à planifier sur le Raspberry Pi (ligne cron dans `docs/commands.md`) ; l'ouverture du tableau de bord reste en secours |
| Q7 | Type de compte « Crédit » retiré |
| Q8 | La suppression définitive par KidCare est voulue : inchangée |
| Q9 | Noms par ordre alphabétique naturel ; opérations de la plus récente à la plus ancienne (prévues : de la plus proche à la plus lointaine) |
| Q10 | Revenus du taux d'endettement = somme des récurrences de revenu |
| Q11 | Tableau de bord refait : réalisé et prévu séparés |
| Q12 | La date de fin saisie fait foi ; sinon elle est calculée |
| Q13 | Le capital restant est conservé à la clôture d'un prêt |
| Q14 | Le journal d'audit est conservé à la suppression d'un prêt |
| Q15 | Les neuf fonctions sans données sont conservées et leurs défauts corrigés |
| Q16 | L'accès par « se souvenir de moi » est conservé |
| — | Modèle de prêt : taux facultatif (intérêts payés avant le capital) et bouton « Recaler » sur le relevé |

### 14.2 Ce qui a changé

- **Socle (lot 0).** Chaque occurrence porte sa date théorique (`occurrence_date`) et un marqueur de retouche manuelle. Unicité en base par récurrence et par prêt. L'origine d'une opération n'est plus effacée à l'édition. Migration `Version20261129100000` : reprise des 897 opérations existantes.
- **Récurrences (lot 1).** Déplacer ou archiver une occurrence ne la recrée plus. La génération reprend après la dernière occurrence connue. Le formulaire propose de créer les occurrences passées. Modifier une récurrence ne touche ni au passé ni aux prévisions retouchées.
- **Prêts (lot 2).** Capital restant recalculé à chaque lecture (capital constaté + échéances réalisées depuis). Page en cartes : en cours, à compléter, terminés. Totaux sur les seuls prêts en cours. Actions Échéancier, Modifier, Recaler, Clôturer, Supprimer. Les échéances prévues suivent le prêt.
- **Alertes (lot 3).** Une seule alerte, réglage général et réglages individuels qui le remplacent.
- **Listes et affichage (lot 4).** Catégories groupées par type et filtrées selon le sens de l'opération. Page Opérations paginée et filtrable, avec compte et totaux. Accents, confirmations, tutoiement uniforme.
- **Analyses et capacité (lot 5).** Quatre vues d'analyse sur une requête agrégée, taux d'endettement, reste à vivre après charges fixes, simulateur de prêt, calendrier de libération.
- **Fonctions secondaires, sécurité, qualité (lot 6).** Simulation, patrimoine, import, rapprochement, règles et ventilation corrigés. Contrôleurs éclatés dans `src/Controller/Bank/`. Code compacté réécrit.
- **Nouvelles fonctions.** Calendrier des échéances, charges fixes et abonnements, bilan mensuel, besoins / envies / épargne, trésorerie sur 6 à 24 mois, remboursement anticipé, trajectoire de désendettement, épargne et objectifs.

### 14.3 Vérifications faites

| Contrôle | Résultat |
|---|---|
| Tests PHPUnit (unitaires et fonctionnels) | 87 tests, 381 assertions, tous réussis |
| Tests de bout en bout Playwright | 3 sur 3 réussis |
| PHPStan, niveau 2 sur tout le projet | aucune erreur |
| PHPStan, niveau 5 sur le module Bank (`phpstan-bank.neon`) | aucune erreur |
| Parcours réels dans le navigateur, sur une copie de ta base | 17 parcours sur 18 réussis ; le 18e (réglage général de l'alerte) a échoué sur une erreur de mon script et a été vérifié ensuite par un test fonctionnel dédié |
| Occurrence prévue avancée à aujourd'hui puis synchronisation | 120 opérations prévues avant, 119 après : aucune recréée |

Non vérifié : l'exécution sous PHP 8.1 (version du Raspberry Pi) ; le code a été écrit pour cette version mais n'a tourné que sous PHP 8.4. La tâche cron n'a pas été installée : je n'ai pas accès au Pi.

### 14.4 Données modifiées dans ta base locale

Sauvegarde faite avant toute écriture : `bdd/data.db.backup-20261129-104556`.

- Migration appliquée ; schéma conforme au code.
- Douze prêts mis à jour avec tes relevés au 29/11/2026. Total : 230 169,04 € de capital restant dû, 1 987,00 € de mensualités.
- « Carrefour - PC Bryan » : prélèvement passé du 5 au 9, échéances prévues déplacées.
- « Crédit Vélo » renommé « Crédit Vélo Electrique Lynda » ; « Opération Lynda » renommé « Opération médicale Lynda ».
- « Crédit Golf 6 » clôturé ; « Vélo Décathlon Gravel » et l'ancien compte Crédit « Gravel Nico » supprimés (aucune échéance).
- Anciens réglages d'alerte supprimés ; quatre notifications bancaires non lues retirées.

### 14.5 Ce qu'il te reste à faire

1. Relire les écrans avec tes données, puis commiter : rien n'a été commité.
2. Copier `bdd/data.db` vers le Raspberry Pi après la mise à jour du code, puis lancer la migration (elle sera sans effet si la base copiée est déjà migrée).
3. Installer la ligne cron de `docs/commands.md` sur le Pi.
4. Saisir le taux de tes prêts à intérêts si tu veux que le capital suive ton tableau d'amortissement. Sans taux, chaque mensualité est déduite en entier et « Recaler » corrige l'écart.
5. Classer tes catégories en besoins, envies ou épargne (page « Besoins, envies, épargne ») : la répartition 50/30/20 en dépend.
