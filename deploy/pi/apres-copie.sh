#!/usr/bin/env bash
# Maisonnée : mise en service de l'application après une copie dans /var/www/html.
# Installé par preparer-pi.sh sous le nom /usr/local/sbin/maisonnee-apres-copie.
#
#   sudo maisonnee-apres-copie --pause   AVANT de copier une mise à jour : suspend les tâches planifiées,
#                                        attend la fin d'un travail en cours, sauvegarde la base et le code
#   sudo maisonnee-apres-copie           APRÈS chaque copie (installation, mise à jour, remplacement de la base)
#
# Détail : docs/installation-raspberry-pi.md (sections 4 à 10, 13 à 15). S'arrête à la première erreur ;
# peut être relancé. Journal : /var/log/maisonnee-apres-copie.log.

set -Eeuo pipefail
umask 022

APP_DIR=/var/www/html
ETC=/etc/maisonnee
ENV_MAITRE=$ETC/env.local
TACHES=$ETC/taches-actives
CRONTAB_SOURCE=$ETC/crontab-www-data
INSTALLATION_FAITE=$ETC/installation-faite
PAQUET_VERIFIE=$ETC/paquet-verifie
# Etapes faites du remplacement de la base par celle du PC, une par ligne: « paquet etape ».
REMPLACEMENT=$ETC/remplacement-de-base
# Dossier du paquet « remplacement-base »: la base du PC et ses tickets, hors de bdd/ tant que la base du Pi sert.
BASE_DU_PC=base-du-pc
JOURNAL=/var/log/maisonnee-apres-copie.log
COMPOSER_HOME_WWW=/var/lib/maisonnee/composer
NOM_MDNS=maisonnee.local
# Adresse IPv4 du Pi: inscrite par preparer-pi.sh dans la commande installee.
IP_PI=""
# Une relecture de ticket dure 6 minutes au plus: 15 minutes laissent de la marge.
ATTENTE_MAX=900
# Archives du code gardees par --pause (pour un retour arriere d'une mise a jour).
ARCHIVES_GARDEES=3
DOSSIERS_CODE=(bin config migrations public src templates translations)
FICHIERS_RACINE=(composer.json composer.lock symfony.lock .env)
INFO_PAQUET=.maisonnee-paquet

if [[ -z $IP_PI ]]; then
  printf '\nERREUR : %s\n' "IP_PI est vide : cette commande s'installe avec preparer-pi.sh, qui y inscrit l'adresse du Pi." >&2
  exit 1
fi
EMPREINTES_PAQUET=.maisonnee-empreintes
# Entrees attendues a la racine de /var/www/html (les autres sont signalees, jamais supprimees).
RACINE_CONNUE=("${DOSSIERS_CODE[@]}" "${FICHIERS_RACINE[@]}" vendor var bdd "$BASE_DU_PC" .env.local .env.local.php "$INFO_PAQUET" "$EMPREINTES_PAQUET")

COMPOSER=""
MODE_PAQUET=""
ID_PAQUET=""
TACHES_SUSPENDUES=0
FPM_ARRETE=0

etape() { printf '\n=== %s ===\n' "$*"; }
info() { printf '      %s\n' "$*"; }
ok() { printf '  OK  %s\n' "$*"; }
attention() { printf '  !!  %s\n' "$*"; }
erreur() {
  printf '\nERREUR : %s\n' "$*" >&2
  if (( TACHES_SUSPENDUES )); then
    printf 'Les tâches planifiées restent suspendues. Une fois le problème corrigé : sudo maisonnee-apres-copie\n' >&2
  fi
  if (( FPM_ARRETE )); then
    printf "PHP-FPM est arrêté : l'application ne répond pas tant que cette commande n'a pas abouti.\n" >&2
  fi
  exit 1
}
sur_erreur() {
  printf '\nERREUR à la ligne %s : %s\n' "$1" "$2" >&2
  if (( TACHES_SUSPENDUES )); then
    printf 'Les tâches planifiées restent suspendues. Une fois le problème corrigé : sudo maisonnee-apres-copie\n' >&2
  fi
  if (( FPM_ARRETE )); then
    printf "PHP-FPM est arrêté : l'application ne répond pas tant que cette commande n'a pas abouti.\n" >&2
  fi
}

# Commandes de l'application et de Composer: toujours sous www-data, pour que la base, ses fichiers
# -wal et -shm, le cache et les journaux lui appartiennent.
console() {
  runuser -u www-data -- env HOME="$COMPOSER_HOME_WWW" php "$APP_DIR/bin/console" "$@" --env=prod --no-interaction
}
composer_www() {
  runuser -u www-data -- env HOME="$COMPOSER_HOME_WWW" COMPOSER_HOME="$COMPOSER_HOME_WWW" \
    COMPOSER_CACHE_DIR="$COMPOSER_HOME_WWW/cache" php "$COMPOSER" --working-dir="$APP_DIR" --no-interaction --no-ansi "$@"
}

# Empreinte d'une valeur: meme calcul que sur le PC (12 premiers caracteres du SHA-256, guillemets retires).
empreinte() {
  printf '%s' "$1" | tr -d "\"'\r\n" | sha256sum | cut -c1-12
}

valeur_env_maitre() {
  sed -n "s/^$1=//p" "$ENV_MAITRE" | tail -n1
}

# Langues de lecture des tickets (TESSERACT_LANGUAGES): chacune doit etre installee, et l'allemand en faire partie.
verifier_langues_de_lecture() {
  local installees demandees langue
  installees=$(tesseract --list-langs 2>/dev/null || true)
  demandees=$(valeur_env_maitre TESSERACT_LANGUAGES | tr -d "\"'\r" | tr '+,;' '   ')
  if [[ -z ${demandees// /} ]]; then
    attention "TESSERACT_LANGUAGES n'est pas dans $ENV_MAITRE : la valeur du fichier .env de l'application s'applique."
    return 0
  fi
  for langue in $demandees; do
    if ! grep -qx "$langue" <<<"$installees"; then
      erreur "Tesseract n'a pas la langue $langue, demandée par TESSERACT_LANGUAGES : sudo apt-get install tesseract-ocr-$langue, puis relancez cette commande."
    fi
  done
  ok "Tesseract : langues de lecture des tickets installées (${demandees// /, })"
  if [[ " $demandees " != *" deu "* ]]; then
    attention "Les tickets ne sont pas lus en allemand (TESSERACT_LANGUAGES sans deu) : relancez preparer-pi.sh, qui écrit fra,deu."
  fi
  if ! grep -qx deu <<<"$installees"; then
    attention "Tesseract n'a pas l'allemand : l'étiquette d'un magasin en Allemagne ne sera pas lue (sudo apt-get install tesseract-ocr-deu)."
  fi
}

# Une etape du remplacement de la base deja faite avec ce paquet.
etape_remplacement_faite() {
  [[ -f $REMPLACEMENT ]] && grep -qxF "$ID_PAQUET $1" "$REMPLACEMENT"
}

noter_remplacement() {
  printf '%s %s\n' "$ID_PAQUET" "$1" >> "$REMPLACEMENT"
}

# Dernieres traces d'usage d'une base: derniere connexion et derniere action journalisee de la Banque. Une table ou
# une colonne absente d'une ancienne version donne « inconnue ». $1: base; $2: compte qui la lit.
derniers_usages() {
  local connexion action
  connexion=$(runuser -u "$2" -- sqlite3 -readonly "$1" 'SELECT MAX(last_login_at) FROM user;' 2>/dev/null || true)
  action=$(runuser -u "$2" -- sqlite3 -readonly "$1" 'SELECT MAX(created_at) FROM bank_audit_log;' 2>/dev/null || true)
  printf 'dernière connexion %s, dernière action de Banque journalisée %s' "${connexion:-inconnue}" "${action:-inconnue}"
}

# Les travaux de l'application en cours (taches planifiees et lectures de tickets lancees en arriere-plan).
travaux_en_cours() {
  pgrep -u www-data -a -f 'bin/console app:' || true
}

attendre_travaux() {
  local debut=$SECONDS liste dernier=-30
  while liste=$(travaux_en_cours); [[ -n $liste ]]; do
    if (( SECONDS - debut >= ATTENTE_MAX )); then
      erreur "Des travaux tournent encore après $((ATTENTE_MAX / 60)) minutes :
$liste
Attendez leur fin (ou arrêtez-les : sudo pkill -u www-data -f 'bin/console app:'), puis relancez la commande."
    fi
    if (( SECONDS - dernier >= 30 )); then
      info "Attente de la fin de : $(grep -o 'app:[a-z:-]*' <<<"$liste" | sort -u | tr '\n' ' ')"
      dernier=$SECONDS
    fi
    sleep 5
  done
}

suspendre_taches() {
  if [[ -f $TACHES ]]; then
    rm -f "$TACHES"
    info "Tâches planifiées suspendues."
  fi
  TACHES_SUSPENDUES=1
  attendre_travaux
  ok "Aucun travail de l'application en cours"
}

sauvegarder_base() {
  local sortie chemin tickets
  if [[ ! -f $APP_DIR/bdd/data.db ]]; then
    info "Pas encore de base à sauvegarder."
    return 0
  fi
  sortie=$(umask 077 && console app:backup:database 2>&1) || { printf '%s\n' "$sortie" >&2; erreur "La sauvegarde de la base a échoué."; }
  chemin=$(grep -o '/[^ ]*/data-[0-9]*-[0-9]*\.db' <<<"$sortie" | head -n1 || true)
  ok "Base sauvegardée : ${chemin:-voir $APP_DIR/var/backups}"
  tickets=$(grep -o 'Fichiers des tickets: [^.]*' <<<"$sortie" || true)
  if [[ -n $tickets ]]; then info "$tickets"; fi
}

# Archive du code en place (avec vendor et la description du paquet): permet de revenir a la version
# precedente si une mise a jour ne convient pas (section 13).
archiver_code() {
  local archive entrees=() e
  for e in "${DOSSIERS_CODE[@]}" "${FICHIERS_RACINE[@]}" vendor "$INFO_PAQUET" "$EMPREINTES_PAQUET"; do
    if [[ -e $APP_DIR/$e ]]; then entrees+=("$e"); fi
  done
  if (( ! ${#entrees[@]} )); then
    info "Pas de code en place à archiver."
    return 0
  fi
  archive=$APP_DIR/var/backups/code-$(date +%Y%m%d-%H%M%S).tar.gz
  install -d -o www-data -g www-data -m 700 "$APP_DIR/var/backups"
  runuser -u www-data -- sh -c 'umask 077 && cd "$1" && shift && archive=$1 && shift && tar -czf "$archive" "$@"' \
    sh "$APP_DIR" "$archive" "${entrees[@]}"
  ok "Code archivé : $archive"
  # Seules les plus recentes sont gardees.
  ls -1 "$APP_DIR"/var/backups/code-*.tar.gz | sort | head -n -"$ARCHIVES_GARDEES" | xargs -r rm -f
}

mode_pause() {
  etape "Avant la copie : pause"
  suspendre_taches
  sauvegarder_base
  archiver_code
  cat <<EOF

Vous pouvez copier la mise à jour dans $APP_DIR (FileZilla, transfert binaire), puis lancer :
  sudo maisonnee-apres-copie
Les tâches planifiées restent suspendues jusque-là.
EOF
}

# Controles de la copie (rien n'est modifie).
lire_paquet() {
  if [[ ! -f $APP_DIR/$INFO_PAQUET || ! -f $APP_DIR/$EMPREINTES_PAQUET ]]; then
    erreur "$INFO_PAQUET ou $EMPREINTES_PAQUET manque dans $APP_DIR : copiez tout le contenu du dossier préparé sur le PC, fichiers commençant par un point compris."
  fi
  if grep -Uq $'\r' "$APP_DIR/$INFO_PAQUET"; then
    erreur "$INFO_PAQUET a des fins de ligne Windows : la copie n'a pas été faite en mode binaire (section 4)."
  fi
  MODE_PAQUET=$(sed -n 's/^mode=//p' "$APP_DIR/$INFO_PAQUET")
  if [[ $MODE_PAQUET != installation && $MODE_PAQUET != mise-a-jour && $MODE_PAQUET != remplacement-base ]]; then
    erreur "Mode du paquet inconnu dans $INFO_PAQUET : « $MODE_PAQUET »."
  fi
  ID_PAQUET=$(cat "$APP_DIR/$INFO_PAQUET" "$APP_DIR/$EMPREINTES_PAQUET" | sha256sum | cut -c1-16)
  info "Paquet : $(sed -n 's/^nom=//p' "$APP_DIR/$INFO_PAQUET") ($MODE_PAQUET)"
}

chemins_paquet() {
  sed -E 's/^[0-9a-f]{64} [ *]//' "$APP_DIR/$EMPREINTES_PAQUET"
}

verifier_copie() {
  local liste rapport verifier_base=1 manquants
  # La base copiee change des la premiere mise en service (mode WAL, migrations): elle n'est
  # comparee au paquet qu'avant la premiere mise en service reussie de ce paquet.
  if [[ -f $INSTALLATION_FAITE ]] || [[ -f $PAQUET_VERIFIE && $(cat "$PAQUET_VERIFIE") == "$ID_PAQUET" ]]; then
    verifier_base=0
  fi
  if (( verifier_base )); then
    liste=$(sed -E 's/^([0-9a-f]{64}) [ *]/\1  /' "$APP_DIR/$EMPREINTES_PAQUET")
  else
    liste=$(sed -E 's/^([0-9a-f]{64}) [ *]/\1  /' "$APP_DIR/$EMPREINTES_PAQUET" | grep -v '^[0-9a-f]\{64\}  bdd/' || true)
  fi
  # La base du PC et ses tickets quittent leur dossier des que le remplacement commence.
  if etape_remplacement_faite sauvegarde; then
    liste=$(grep -v "^[0-9a-f]\{64\}  $BASE_DU_PC/" <<<"$liste" || true)
  fi
  if ! rapport=$(cd "$APP_DIR" && sha256sum --check --strict --quiet <<<"$liste" 2>&1); then
    manquants=$(grep -c ': FAILED' <<<"$rapport" || true)
    head -n 30 <<<"$rapport" >&2
    erreur "$manquants fichier(s) manquant(s) ou différent(s) de ceux du PC (liste ci-dessus, 30 au plus). Recopiez le dossier en mode binaire (section 4)."
  fi
  local note=""
  if [[ $MODE_PAQUET == remplacement-base ]]; then
    note=$(etape_remplacement_faite sauvegarde && echo ', base du PC déjà sortie de son dossier' || echo ', base du PC comprise')
  elif (( ! verifier_base )); then
    note=', base non comparée : déjà mise en service'
  fi
  ok "Copie complète et identique au paquet du PC ($(grep -c . <<<"$liste") fichiers$note)"
}

# Fichiers du code presents sur le Pi mais absents du paquet: restes d'une version precedente.
fichiers_perimes() {
  local dossiers=() d
  for d in "${DOSSIERS_CODE[@]}"; do
    if [[ -d $APP_DIR/$d ]]; then dossiers+=("$d"); fi
  done
  comm -23 \
    <(cd "$APP_DIR" && find "${dossiers[@]}" -path public/bundles -prune -o -type f -print | LC_ALL=C sort) \
    <(chemins_paquet | LC_ALL=C sort)
}

controles() {
  etape "1. Contrôles de la copie (rien n'est modifié)"
  if [[ ! -f $ETC/preparation-terminee ]]; then
    erreur "Le Pi n'a pas été préparé jusqu'au bout : lancez d'abord preparer-pi.sh (section 2)."
  fi
  if [[ ! -f $ENV_MAITRE ]]; then erreur "$ENV_MAITRE manque : relancez preparer-pi.sh avec le .env.local du PC (section 4)."; fi
  if [[ $(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;') != 8.4 ]]; then
    erreur "« php » n'est pas PHP 8.4 : sudo update-alternatives --set php /usr/bin/php8.4"
  fi
  COMPOSER=$(command -v composer || true)
  if [[ -z $COMPOSER ]]; then erreur "Composer est introuvable."; fi
  ok "Pi préparé, PHP 8.4, $ENV_MAITRE présent"

  lire_paquet
  local f
  for f in bin/console public/index.php public/build/manifest.json public/build/entrypoints.json config/bundles.php src/Kernel.php "${FICHIERS_RACINE[@]}"; do
    if [[ ! -f $APP_DIR/$f ]]; then erreur "$APP_DIR/$f manque."; fi
  done
  verifier_copie

  if [[ ! -f $APP_DIR/bdd/data.db ]]; then
    erreur "Aucune base dans $APP_DIR/bdd/data.db : la première copie doit venir d'un paquet « --installation »."
  fi
  if [[ $MODE_PAQUET == installation && -f $INSTALLATION_FAITE && $(cat "$INSTALLATION_FAITE") != "$ID_PAQUET" ]]; then
    erreur "Ce paquet est un paquet d'INSTALLATION, alors que le Pi est déjà en service : sa base a remplacé celle du Pi.
Rien d'autre n'a été modifié. Remettez la base du Pi depuis la dernière sauvegarde (section 13, « Restaurer une sauvegarde ») :
  $(ls -1 "$APP_DIR"/var/backups/data-*.db 2>/dev/null | sort | tail -n1 || echo 'aucune sauvegarde trouvée')
puis préparez sur le PC un paquet « --mise-a-jour » et recommencez."
  fi
  if [[ $MODE_PAQUET == remplacement-base ]]; then
    controler_remplacement
  fi
  if [[ $MODE_PAQUET == mise-a-jour && ! -f $INSTALLATION_FAITE ]]; then
    attention "Paquet de mise à jour alors que la première installation n'a jamais abouti : la base en place est gardée."
  fi
  if [[ $MODE_PAQUET == mise-a-jour && -f $TACHES ]]; then
    attention "« sudo maisonnee-apres-copie --pause » n'a pas été lancé avant la copie : la base est sauvegardée plus loin, avant les migrations."
  fi

  local perimes inattendus=() e connu k
  perimes=$(fichiers_perimes)
  if [[ -n $perimes ]]; then
    info "Fichiers de l'ancienne version absents du paquet (ils seront mis de côté dans var/ancien-code) : $(grep -c . <<<"$perimes")"
    head -n 15 <<<"$perimes" | sed 's/^/        /'
  fi
  for e in "$APP_DIR"/* "$APP_DIR"/.[!.]*; do
    if [[ ! -e $e ]]; then continue; fi
    connu=0
    for k in "${RACINE_CONNUE[@]}"; do
      if [[ $(basename "$e") == "$k" ]]; then connu=1; fi
    done
    if (( ! connu )); then inattendus+=("$(basename "$e")"); fi
  done
  if (( ${#inattendus[@]} )); then
    attention "Entrées inattendues dans $APP_DIR (laissées en place, à retirer à la main si elles viennent d'une erreur de copie) : ${inattendus[*]}"
  fi
}

# Paquet « remplacement-base »: controles propres a ce mode (rien n'est modifie).
controler_remplacement() {
  local cle attendue trouvee controle
  if [[ ! -f $INSTALLATION_FAITE ]]; then
    erreur "Ce paquet remplace la base d'un Pi déjà en service, alors que la première installation n'a jamais abouti ici : préparez sur le PC un paquet « --installation »."
  fi
  if etape_remplacement_faite sauvegarde; then
    info "Remplacement de la base déjà commencé avec ce paquet : il reprend où il s'était arrêté."
    return 0
  fi
  # Une base chiffree avec d'autres cles serait illisible ici.
  for cle in BANK_ENCRYPTION_KEY DOCUMENT_ENCRYPTION_KEY; do
    attendue=$(sed -n "s/^empreinte_$cle=//p" "$APP_DIR/$INFO_PAQUET")
    trouvee=$(empreinte "$(valeur_env_maitre "$cle")")
    if [[ -z $attendue ]]; then erreur "L'empreinte de $cle manque dans $INFO_PAQUET : refaites le paquet sur le PC avec « --remplacement-base »."; fi
    if [[ $attendue != "$trouvee" ]]; then
      erreur "$cle n'est pas la même sur le Pi ($trouvee) et sur le PC ($attendue) : la base du PC serait illisible ici.
Relancez preparer-pi.sh avec le .env.local du PC à côté de lui (section 2), puis cette commande. La base du Pi est inchangée."
    fi
  done
  ok "Clés de chiffrement du Pi identiques à celles du PC"
  controle=$(sqlite3 -readonly "$APP_DIR/$BASE_DU_PC/data.db" 'PRAGMA integrity_check;' 2>&1 || true)
  if [[ $controle != ok ]]; then erreur "La base du PC copiée dans $APP_DIR/$BASE_DU_PC n'est pas intègre : $controle"; fi
  ok "Base du PC intègre, avec $(find "$APP_DIR/$BASE_DU_PC/tickets" -type f 2>/dev/null | wc -l) fichier(s) de tickets"
}

confirmer_remplacement() {
  local reponse
  etape "Remplacement de la base du Pi par celle du PC"
  info "Base du Pi : $(derniers_usages "$APP_DIR/bdd/data.db" www-data)"
  info "Base du PC : $(derniers_usages "$APP_DIR/$BASE_DU_PC/data.db" root)"
  cat <<EOF
Ce qui a été saisi sur le Pi et qui n'est pas dans la base du PC ne sera plus dans l'application.
La base du Pi et ses fichiers de tickets sont d'abord copiés dans $APP_DIR/var/backups : rien n'est supprimé.
EOF
  if [[ ! -t 0 ]]; then erreur "Cette confirmation se tape au clavier : lancez la commande dans un terminal. La base du Pi est inchangée."; fi
  printf '\nTapez OUI pour remplacer la base du Pi par celle du PC : '
  read -r reponse
  if [[ $reponse != OUI ]]; then erreur "Abandon : la base du Pi est inchangée. Relancez la commande pour reprendre."; fi
}

# Remplacement de la base du Pi par celle du PC. Chaque etape faite est inscrite dans $REMPLACEMENT: une commande
# coupee reprend a l'etape suivante, sans refaire les precedentes. PHP-FPM est arrete: plus rien n'ecrit dans la base.
remplacer_base() {
  local horodatage copie controle ecartes d
  if etape_remplacement_faite tickets; then
    info "Base du PC déjà en place (remplacement fait avec ce paquet)."
    return 0
  fi
  etape "Remplacement de la base"
  systemctl stop php8.4-fpm
  FPM_ARRETE=1
  ok "PHP-FPM 8.4 arrêté"
  horodatage=$(date +%Y%m%d-%H%M%S)
  install -d -o www-data -g www-data -m 700 "$APP_DIR/var/backups"
  if ! etape_remplacement_faite sauvegarde; then
    # Hors de la rotation des sauvegardes de chaque nuit (data-*.db): cette copie n'est jamais retiree.
    copie=$APP_DIR/var/backups/base-du-pi-avant-remplacement-$horodatage.db
    (umask 077 && runuser -u www-data -- sqlite3 -cmd '.timeout 10000' "$APP_DIR/bdd/data.db" "VACUUM INTO '$copie';")
    controle=$(runuser -u www-data -- sqlite3 -readonly "$copie" 'PRAGMA integrity_check;')
    if [[ $controle != ok ]]; then erreur "La copie de la base du Pi n'est pas intègre ($controle) : rien n'a été remplacé."; fi
    noter_remplacement sauvegarde
    ok "Base du Pi copiée : $copie"
  fi
  if ! etape_remplacement_faite base; then
    if [[ -f $APP_DIR/$BASE_DU_PC/data.db ]]; then
      # Les fichiers -wal et -shm de la base remplacee seraient appliques a la nouvelle.
      runuser -u www-data -- sqlite3 -cmd '.timeout 10000' "$APP_DIR/bdd/data.db" 'PRAGMA wal_checkpoint(TRUNCATE);' >/dev/null
      rm -f "$APP_DIR/bdd/data.db-wal" "$APP_DIR/bdd/data.db-shm"
      mv -f "$APP_DIR/$BASE_DU_PC/data.db" "$APP_DIR/bdd/data.db"
    fi
    noter_remplacement base
    ok "Base du PC mise à la place de celle du Pi"
  fi
  if ! etape_remplacement_faite fichiers-ecartes; then
    ecartes=$APP_DIR/var/backups/fichiers-du-pi-avant-remplacement-$horodatage
    for d in tickets etiquettes; do
      if [[ -d $APP_DIR/bdd/$d ]]; then
        install -d -o www-data -g www-data -m 700 "$ecartes"
        mv "$APP_DIR/bdd/$d" "$ecartes/$d"
        info "Fichiers du Pi mis de côté : $ecartes/$d"
      fi
    done
    noter_remplacement fichiers-ecartes
  fi
  if ! etape_remplacement_faite tickets; then
    if [[ -d $APP_DIR/$BASE_DU_PC/tickets ]]; then
      mv "$APP_DIR/$BASE_DU_PC/tickets" "$APP_DIR/bdd/tickets"
    else
      install -d -o www-data -g www-data "$APP_DIR/bdd/tickets"
    fi
    rmdir "$APP_DIR/$BASE_DU_PC" 2>/dev/null || true
    noter_remplacement tickets
    ok "Fichiers des tickets du PC en place : $(find "$APP_DIR/bdd/tickets" -type f | wc -l)"
  fi
}

# Mise en service.
mettre_de_cote_perimes() {
  local perimes dest chemin
  perimes=$(fichiers_perimes)
  if [[ -z $perimes ]]; then return 0; fi
  dest=$APP_DIR/var/ancien-code/$(date +%Y%m%d-%H%M%S)
  while IFS= read -r chemin; do
    install -d -o www-data -g www-data -m 2770 "$dest/$(dirname "$chemin")"
    mv "$APP_DIR/$chemin" "$dest/$chemin"
  done <<<"$perimes"
  chown -R www-data:www-data "$APP_DIR/var/ancien-code"
  ok "$(grep -c . <<<"$perimes") fichier(s) de l'ancienne version mis de côté dans $dest"
}

droits() {
  local d
  chown -R www-data:www-data "$APP_DIR"
  # Code: groupe www-data inscriptible (l'utilisateur qui copie les mises a jour en fait partie), lecture pour nginx.
  find "$APP_DIR" \( -path "$APP_DIR/var" -o -path "$APP_DIR/bdd" -o -path "$APP_DIR/vendor" \) -prune \
    -o -type d -exec chmod 2775 {} +
  find "$APP_DIR" \( -path "$APP_DIR/var" -o -path "$APP_DIR/bdd" -o -path "$APP_DIR/vendor" \) -prune \
    -o -type f -exec chmod 664 {} +
  chmod 660 "$APP_DIR/.env"
  # Base, tickets et dossiers de travail: www-data et son groupe seulement.
  for d in bdd var var/lock var/log var/sessions var/backups; do
    install -d -o www-data -g www-data "$APP_DIR/$d"
  done
  chmod 2770 "$APP_DIR/var" "$APP_DIR/var/lock" "$APP_DIR/var/log" "$APP_DIR/var/sessions"
  chmod 700 "$APP_DIR/var/backups"
  find "$APP_DIR/bdd" -type d -exec chmod 2770 {} +
  find "$APP_DIR/bdd" -type f -exec chmod 660 {} +
  ok "Propriétaire www-data ; code 2775/664, base et var/ 2770/660, sauvegardes 700"
}

installer_env() {
  install -o www-data -g www-data -m 600 "$ENV_MAITRE" "$APP_DIR/.env.local"
  rm -f "$APP_DIR/.env.local.php"
  ok ".env.local installé depuis $ENV_MAITRE (www-data, 600)"
}

installer_dependances() {
  # Le cache de la version precedente peut designer des classes disparues: il est refait.
  rm -rf "$APP_DIR/var/cache/prod"
  composer_www install --no-dev --optimize-autoloader --classmap-authoritative
  composer_www check-platform-reqs --no-dev
  ok "Dépendances installées (sans les outils de développement) ; extensions et version de PHP conformes"
  (umask 077 && composer_www dump-env prod)
  chown www-data:www-data "$APP_DIR/.env.local.php"
  chmod 600 "$APP_DIR/.env.local.php"
  ok ".env.local.php écrit (www-data, 600)"
}

colonnes_lisibles() {
  runuser -u www-data -- sqlite3 "$APP_DIR/bdd/data.db" "SELECT (SELECT COUNT(*) FROM pragma_table_info('course_store') WHERE name = 'chain') + (SELECT COUNT(*) FROM pragma_table_info('user_notification') WHERE name = 'title');"
}

# Reecrit tout le fichier de la base: ce qui a ete efface ou remplace reste sinon lisible dans ses pages libres.
# Echoue aussi quand un lecteur retenait encore l'ancien contenu (premier nombre rendu par le point de controle).
reecrire_base() {
  local reste
  console dbal:run-sql 'VACUUM' >/dev/null || return 1
  reste=$(runuser -u www-data -- sqlite3 -cmd '.timeout 10000' "$APP_DIR/bdd/data.db" 'PRAGMA wal_checkpoint(TRUNCATE);') || return 1
  [[ $reste == 0\|* ]]
}

# Textes des Courses et des notifications: la migration qui retire les anciennes colonnes lisibles refuse de passer tant
# que leur contenu n'est pas chiffre. Dans ce cas seulement, il est chiffre, relu et vide, puis les migrations
# reprennent.
migrer() {
  local sortie avant essai
  avant=$(colonnes_lisibles)
  # Deux refus attendus au plus: les textes des Courses, puis les notifications, dont les colonnes chiffrees viennent
  # apres.
  for essai in 1 2 3; do
    if sortie=$(console doctrine:migrations:migrate --allow-no-migration 2>&1); then
      printf '%s\n' "$sortie"
      break
    fi
    printf '%s\n' "$sortie"
    if [[ $essai == 3 ]] || ! grep -q 'app:courses:encrypt-texts' <<<"$(tr -s '[:space:]' ' ' <<<"$sortie")"; then
      erreur "Une migration a échoué (message ci-dessus)."
    fi
    info "Refus attendu : des textes des Courses ou des notifications sont encore lisibles dans cette base. Chiffrement, relecture, puis reprise."
    console app:courses:encrypt-texts --clear-readable
  done
  console doctrine:migrations:up-to-date
  ok "Base à jour (migrations)"
  # A chaque passage, et pas seulement apres une conversion: une mise a jour coupee juste avant cette etape
  # laisserait sinon les anciens textes dans le fichier, sans que rien ne le dise ensuite.
  if reecrire_base; then
    ok "Fichier de la base réécrit, sans reste de ce qui en a été effacé"
  else
    attention "Le fichier de la base n'a pas pu être réécrit : d'anciens textes des Courses ou des notifications peuvent y rester lisibles (section 7 du guide, « VACUUM »)."
  fi
  if [[ $avant != 0 && $(colonnes_lisibles) == 0 ]]; then
    attention "Les sauvegardes faites avant aujourd'hui, et celle de cette mise à jour, contiennent encore ces textes lisibles."
  fi
}

verifier_base() {
  local mode controle
  mode=$(runuser -u www-data -- sqlite3 "$APP_DIR/bdd/data.db" 'PRAGMA journal_mode;')
  if [[ $mode != wal ]]; then erreur "La base n'est pas en mode WAL (mode : $mode). Vérifiez DATABASE_SQLITE_WAL=1 dans $ENV_MAITRE."; fi
  controle=$(runuser -u www-data -- sqlite3 "$APP_DIR/bdd/data.db" 'PRAGMA quick_check;')
  if [[ $controle != ok ]]; then erreur "Contrôle d'intégrité de la base : $controle"; fi
  ok "Base intègre, en mode WAL"
}

reprendre_taches() {
  crontab -u www-data "$CRONTAB_SOURCE"
  touch "$TACHES"
  TACHES_SUSPENDUES=0
  ok "Tâches planifiées installées et reprises"
}

verifications() {
  etape "Vérifications"
  local a_propos code entetes cle v
  a_propos=$(console about)
  if ! grep -Eq 'Environment +prod' <<<"$a_propos" || ! grep -Eq 'Debug +false' <<<"$a_propos"; then
    erreur "L'application ne tourne pas en production sans débogage (bin/console about)."
  fi
  ok "Application en production, sans débogage"

  entetes=$(mktemp)
  code=$(curl -s -o /dev/null -D "$entetes" -w '%{http_code}' --cacert "$ETC/tls/ca.crt" \
    --resolve "$NOM_MDNS:443:127.0.0.1" "https://$NOM_MDNS/login" || true)
  if [[ $code != 200 ]]; then rm -f "$entetes"; erreur "https://$NOM_MDNS/login répond $code au lieu de 200 (journal : $APP_DIR/var/log/)."; fi
  if grep -qi '^set-cookie:' "$entetes"; then
    if grep -vqi 'secure' <<<"$(grep -i '^set-cookie:' "$entetes")"; then
      rm -f "$entetes"
      erreur "Un cookie de la page de connexion n'est pas marqué Secure."
    fi
    ok "https://$NOM_MDNS/login : 200, cookies Secure"
  else
    ok "https://$NOM_MDNS/login : 200"
  fi
  rm -f "$entetes"
  code=$(curl -s -o /dev/null -w '%{http_code}' --cacert "$ETC/tls/ca.crt" "https://$IP_PI/login" || true)
  if [[ $code != 200 ]]; then erreur "https://$IP_PI/login répond $code au lieu de 200."; fi
  code=$(curl -s -o /dev/null -w '%{http_code}' "http://$IP_PI/" || true)
  if [[ $code != 200 ]]; then erreur "La page du certificat (http://$IP_PI/) répond $code."; fi
  ok "https://$IP_PI/login : 200 ; page du certificat : 200"

  verifier_langues_de_lecture

  info "Empreintes des clés du Pi, à comparer avec celles affichées par le PC :"
  for cle in APP_SECRET BANK_ENCRYPTION_KEY DOCUMENT_ENCRYPTION_KEY; do
    v=$(valeur_env_maitre "$cle")
    info "$cle $(empreinte "$v")"
  done
}

mode_apres_copie() {
  controles
  # La copie est verifiee. La base copiee va changer (mode WAL, migrations): si la commande est
  # relancee sur le meme paquet, la base n'est plus comparee a celle du PC.
  if [[ $MODE_PAQUET == remplacement-base ]] && ! etape_remplacement_faite sauvegarde; then
    confirmer_remplacement
  fi
  printf '%s\n' "$ID_PAQUET" > "$PAQUET_VERIFIE"
  etape "2. Suspension des tâches planifiées"
  suspendre_taches
  if [[ $MODE_PAQUET == remplacement-base ]]; then
    remplacer_base
  fi
  etape "3. Fichiers et droits"
  mettre_de_cote_perimes
  droits
  installer_env
  etape "4. Dépendances (Composer)"
  installer_dependances
  etape "5. Sauvegarde de la base, puis migrations"
  sauvegarder_base
  migrer
  etape "6. Cache de production"
  console cache:clear
  ok "Cache refait"
  verifier_base
  etape "7. PHP-FPM et tâches planifiées"
  # reload: OPcache est vide sans couper les travaux lances en arriere-plan.
  systemctl reload-or-restart php8.4-fpm
  FPM_ARRETE=0
  ok "PHP-FPM 8.4 rechargé"
  reprendre_taches
  verifications
  if [[ $MODE_PAQUET == installation ]]; then
    printf '%s\n' "$ID_PAQUET" > "$INSTALLATION_FAITE"
  fi
  printf '%s %s\n' "$(date '+%d/%m/%Y %H:%M')" "$(sed -n 's/^nom=//p' "$APP_DIR/$INFO_PAQUET")" >> "$ETC/historique-mises-en-service"
  etape "Terminé"
  if [[ $MODE_PAQUET == installation ]]; then
    cat <<EOF
Maisonnée est en service : https://$NOM_MDNS/ ou https://$IP_PI/
À faire maintenant (section 12) : comparer les empreintes ci-dessus avec celles du PC, activer la
seconde étape de connexion, et ne plus utiliser l'application du PC (la référence est le Pi).
EOF
  elif [[ $MODE_PAQUET == remplacement-base ]]; then
    cat <<EOF
La base du PC est en service sur le Pi : https://$NOM_MDNS/ ou https://$IP_PI/
La base du Pi d'avant et ses fichiers restent dans $APP_DIR/var/backups
(base-du-pi-avant-remplacement-*.db, fichiers-du-pi-avant-remplacement-*).
À faire maintenant : comparer les empreintes ci-dessus avec celles du PC, et ne plus utiliser
l'application du PC (la référence est le Pi).
EOF
  else
    echo "Mise à jour en service : https://$NOM_MDNS/ ou https://$IP_PI/"
  fi
}

main() {
  export LC_ALL=C.UTF-8
  local mode=apres-copie option
  for option in "$@"; do
    case $option in
      --pause) mode=pause ;;
      -h|--aide) sed -n '2,10p' "$0"; exit 0 ;;
      *) erreur "Option inconnue : $option (voir --aide)." ;;
    esac
  done
  if [[ $EUID -ne 0 ]]; then erreur "À lancer avec sudo : sudo maisonnee-apres-copie"; fi
  if [[ ! -d $APP_DIR ]]; then erreur "$APP_DIR n'existe pas : lancez d'abord preparer-pi.sh."; fi
  exec 9>/run/maisonnee-apres-copie.lock
  if ! flock -n 9; then erreur "maisonnee-apres-copie tourne déjà."; fi
  exec > >(tee -a "$JOURNAL") 2>&1
  printf '\n--- maisonnee-apres-copie %s, %s ---\n' "${1:-}" "$(date '+%d/%m/%Y %H:%M')"
  trap 'sur_erreur "$LINENO" "$BASH_COMMAND"' ERR
  cd "$APP_DIR"
  if [[ $mode == pause ]]; then
    mode_pause
  else
    mode_apres_copie
  fi
}

if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
  main "$@"
fi
