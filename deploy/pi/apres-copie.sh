#!/usr/bin/env bash
# Maisonnée : mise en service de l'application après une copie dans /var/www/html.
# Installé par preparer-pi.sh sous le nom /usr/local/sbin/maisonnee-apres-copie.
#
#   sudo maisonnee-apres-copie --pause   AVANT de copier une mise à jour : suspend les tâches planifiées,
#                                        attend la fin d'un travail en cours, sauvegarde la base et le code
#   sudo maisonnee-apres-copie           APRÈS chaque copie (installation ou mise à jour)
#
# Détail : docs/installation-raspberry-pi.md (sections 4 à 10, 13 et 14). S'arrête à la première erreur ;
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
JOURNAL=/var/log/maisonnee-apres-copie.log
COMPOSER_HOME_WWW=/var/lib/maisonnee/composer
NOM_MDNS=maisonnee.local
# Adresse IPv4 du Pi : inscrite par preparer-pi.sh dans la commande installée.
IP_PI=""
# Une relecture de ticket dure 6 minutes au plus : 15 minutes laissent de la marge.
ATTENTE_MAX=900
# Archives du code gardées par --pause (pour un retour arrière d'une mise à jour).
ARCHIVES_GARDEES=3
DOSSIERS_CODE=(bin config migrations public src templates translations)
FICHIERS_RACINE=(composer.json composer.lock symfony.lock .env)
INFO_PAQUET=.maisonnee-paquet

if [[ -z $IP_PI ]]; then
  printf '\nERREUR : %s\n' "IP_PI est vide : cette commande s'installe avec preparer-pi.sh, qui y inscrit l'adresse du Pi." >&2
  exit 1
fi
EMPREINTES_PAQUET=.maisonnee-empreintes
# Entrées attendues à la racine de /var/www/html (les autres sont signalées, jamais supprimées).
RACINE_CONNUE=("${DOSSIERS_CODE[@]}" "${FICHIERS_RACINE[@]}" vendor var bdd .env.local .env.local.php "$INFO_PAQUET" "$EMPREINTES_PAQUET")

COMPOSER=""
MODE_PAQUET=""
ID_PAQUET=""
TACHES_SUSPENDUES=0

etape() { printf '\n=== %s ===\n' "$*"; }
info() { printf '      %s\n' "$*"; }
ok() { printf '  OK  %s\n' "$*"; }
attention() { printf '  !!  %s\n' "$*"; }
erreur() {
  printf '\nERREUR : %s\n' "$*" >&2
  if (( TACHES_SUSPENDUES )); then
    printf 'Les tâches planifiées restent suspendues. Une fois le problème corrigé : sudo maisonnee-apres-copie\n' >&2
  fi
  exit 1
}
sur_erreur() {
  printf '\nERREUR à la ligne %s : %s\n' "$1" "$2" >&2
  if (( TACHES_SUSPENDUES )); then
    printf 'Les tâches planifiées restent suspendues. Une fois le problème corrigé : sudo maisonnee-apres-copie\n' >&2
  fi
}

# Commandes de l'application et de Composer : toujours sous www-data, pour que la base, ses fichiers
# -wal et -shm, le cache et les journaux lui appartiennent.
console() {
  runuser -u www-data -- env HOME="$COMPOSER_HOME_WWW" php "$APP_DIR/bin/console" "$@" --env=prod --no-interaction
}
composer_www() {
  runuser -u www-data -- env HOME="$COMPOSER_HOME_WWW" COMPOSER_HOME="$COMPOSER_HOME_WWW" \
    COMPOSER_CACHE_DIR="$COMPOSER_HOME_WWW/cache" php "$COMPOSER" --working-dir="$APP_DIR" --no-interaction --no-ansi "$@"
}

# Empreinte d'une valeur : même calcul que sur le PC (12 premiers caractères du SHA-256, guillemets retirés).
empreinte() {
  printf '%s' "$1" | tr -d "\"'\r\n" | sha256sum | cut -c1-12
}

valeur_env_maitre() {
  sed -n "s/^$1=//p" "$ENV_MAITRE" | tail -n1
}

# Les travaux de l'application en cours (tâches planifiées et lectures de tickets lancées en arrière-plan).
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

# Archive du code en place (avec vendor et la description du paquet) : permet de revenir à la version
# précédente si une mise à jour ne convient pas (section 13).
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
  # Seules les plus récentes sont gardées.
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

# ---------------------------------------------------------------------------------------------------
# Contrôles de la copie (rien n'est modifié)
# ---------------------------------------------------------------------------------------------------
lire_paquet() {
  if [[ ! -f $APP_DIR/$INFO_PAQUET || ! -f $APP_DIR/$EMPREINTES_PAQUET ]]; then
    erreur "$INFO_PAQUET ou $EMPREINTES_PAQUET manque dans $APP_DIR : copiez tout le contenu du dossier préparé sur le PC, fichiers commençant par un point compris."
  fi
  if grep -Uq $'\r' "$APP_DIR/$INFO_PAQUET"; then
    erreur "$INFO_PAQUET a des fins de ligne Windows : la copie n'a pas été faite en mode binaire (section 4)."
  fi
  MODE_PAQUET=$(sed -n 's/^mode=//p' "$APP_DIR/$INFO_PAQUET")
  if [[ $MODE_PAQUET != installation && $MODE_PAQUET != mise-a-jour ]]; then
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
  # La base copiée change dès la première mise en service (mode WAL, migrations) : elle n'est
  # comparée au paquet qu'avant la première mise en service réussie de ce paquet.
  if [[ -f $INSTALLATION_FAITE ]] || [[ -f $PAQUET_VERIFIE && $(cat "$PAQUET_VERIFIE") == "$ID_PAQUET" ]]; then
    verifier_base=0
  fi
  if (( verifier_base )); then
    liste=$(sed -E 's/^([0-9a-f]{64}) [ *]/\1  /' "$APP_DIR/$EMPREINTES_PAQUET")
  else
    liste=$(sed -E 's/^([0-9a-f]{64}) [ *]/\1  /' "$APP_DIR/$EMPREINTES_PAQUET" | grep -v '^[0-9a-f]\{64\}  bdd/' || true)
  fi
  if ! rapport=$(cd "$APP_DIR" && sha256sum --check --strict --quiet <<<"$liste" 2>&1); then
    manquants=$(grep -c ': FAILED' <<<"$rapport" || true)
    head -n 30 <<<"$rapport" >&2
    erreur "$manquants fichier(s) manquant(s) ou différent(s) de ceux du PC (liste ci-dessus, 30 au plus). Recopiez le dossier en mode binaire (section 4)."
  fi
  ok "Copie complète et identique au paquet du PC ($(grep -c . <<<"$liste") fichiers$( (( verifier_base )) || echo ', base non comparée : déjà mise en service'))"
}

# Fichiers du code présents sur le Pi mais absents du paquet : restes d'une version précédente.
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

# ---------------------------------------------------------------------------------------------------
# Mise en service
# ---------------------------------------------------------------------------------------------------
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
  # Code : groupe www-data inscriptible (l'utilisateur qui copie les mises à jour en fait partie), lecture pour nginx.
  find "$APP_DIR" \( -path "$APP_DIR/var" -o -path "$APP_DIR/bdd" -o -path "$APP_DIR/vendor" \) -prune \
    -o -type d -exec chmod 2775 {} +
  find "$APP_DIR" \( -path "$APP_DIR/var" -o -path "$APP_DIR/bdd" -o -path "$APP_DIR/vendor" \) -prune \
    -o -type f -exec chmod 664 {} +
  chmod 660 "$APP_DIR/.env"
  # Base, tickets et dossiers de travail : www-data et son groupe seulement.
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
  # Le cache de la version précédente peut désigner des classes disparues : il est refait.
  rm -rf "$APP_DIR/var/cache/prod"
  composer_www install --no-dev --optimize-autoloader --classmap-authoritative
  composer_www check-platform-reqs --no-dev
  ok "Dépendances installées (sans les outils de développement) ; extensions et version de PHP conformes"
  (umask 077 && composer_www dump-env prod)
  chown www-data:www-data "$APP_DIR/.env.local.php"
  chmod 600 "$APP_DIR/.env.local.php"
  ok ".env.local.php écrit (www-data, 600)"
}

migrer() {
  console doctrine:migrations:migrate --allow-no-migration
  console doctrine:migrations:up-to-date
  ok "Base à jour (migrations)"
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

  if ! grep -qx fra <<<"$(tesseract --list-langs 2>/dev/null)"; then erreur "Tesseract n'a pas la langue fra."; fi
  ok "Tesseract : langue fra présente"

  info "Empreintes des clés du Pi, à comparer avec celles affichées par le PC :"
  for cle in APP_SECRET BANK_ENCRYPTION_KEY DOCUMENT_ENCRYPTION_KEY; do
    v=$(valeur_env_maitre "$cle")
    info "$cle $(empreinte "$v")"
  done
}

mode_apres_copie() {
  controles
  # La copie est vérifiée. La base copiée va changer (mode WAL, migrations) : si la commande est
  # relancée sur le même paquet, la base n'est plus comparée à celle du PC.
  printf '%s\n' "$ID_PAQUET" > "$PAQUET_VERIFIE"
  etape "2. Suspension des tâches planifiées"
  suspendre_taches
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
  # reload : OPcache est vidé sans couper les travaux lancés en arrière-plan.
  systemctl reload-or-restart php8.4-fpm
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
