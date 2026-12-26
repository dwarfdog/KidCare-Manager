#!/usr/bin/env bash
# Maisonnée : préparation du Raspberry Pi qui héberge l'application.
# Mode d'emploi complet : docs/installation-raspberry-pi.md (sections 1 à 11).
#
#   sudo bash preparer-pi.sh --essai    affiche tout ce qui serait fait, sans rien modifier
#   sudo bash preparer-pi.sh            prépare le Pi (une seule confirmation : taper OUI)
#
# Placer dans un même dossier du Pi (par exemple ~/maisonnee) : ce script, apres-copie.sh
# et le fichier .env.local du PC. Le script peut être relancé : ce qui est déjà en place est vérifié
# et laissé tel quel. Il s'arrête à la première erreur. Journal : /var/log/maisonnee-preparation.log.
#
# Une fois le Pi prêt, il ne reste qu'à copier l'application (dossier préparé sur le PC par
# deploy/pc/preparer-paquet.sh) dans /var/www/html, puis à lancer « sudo maisonnee-apres-copie ».

set -Eeuo pipefail
umask 022

# Reglages.
APP_DIR=/var/www/html
# Adresse IPv4 fixe du Pi sur le reseau local (reseau en /24), a renseigner avant le lancement.
IP_PI=""
NOM_HOTE=maisonnee
NOM_MDNS=maisonnee.local
COMPOSER_VERSION=2.9.5
ETC=/etc/maisonnee
JOURNAL=/var/log/maisonnee-preparation.log
COMPOSER_HOME_WWW=/var/lib/maisonnee/composer

if [[ ! $IP_PI =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]]; then
  printf '\nERREUR : %s\n' "IP_PI n'est pas renseignée : indiquez l'adresse du Pi en tête de ce script (docs/installation-raspberry-pi.md, section 2)." >&2
  exit 1
fi
PREFIXE_RESEAU=${IP_PI%.*}.
RESEAU=${PREFIXE_RESEAU}0/24

# Paquets: PHP 8.4 et ses extensions, serveur web, outils des tickets (fr, de, HEIC),
# pare-feu, nom maisonnee.local, mises a jour automatiques, outils de verification.
PAQUETS=(
  php8.4-cli php8.4-fpm php8.4-opcache php8.4-sqlite3 php8.4-intl php8.4-mbstring
  php8.4-gd php8.4-zip php8.4-xml php8.4-curl
  nginx openssl ufw avahi-daemon avahi-utils
  tesseract-ocr tesseract-ocr-fra tesseract-ocr-deu ghostscript libheif-examples
  sqlite3 unzip curl cron logrotate unattended-upgrades
)

# Variables reprises du .env.local du PC, telles quelles: secrets et reglages communs.
VARIABLES_REPRISES=(
  APP_SECRET BANK_ENCRYPTION_KEY DOCUMENT_ENCRYPTION_KEY CLAUDE_API_KEY ADMIN_ACCOUNT
  APP_CURRENCY CARE_DEFAULT_START CARE_DEFAULT_END CARE_DEFAULT_MEALS MAILER_FROM
  REGISTRATION_EMAIL_VERIFICATION_REQUIRED EMAIL_VERIFICATION_GRACE_DAYS MESSENGER_TRANSPORT_DSN
)
VARIABLES_OBLIGATOIRES=(APP_SECRET BANK_ENCRYPTION_KEY DOCUMENT_ENCRYPTION_KEY)
# Valeurs propres au Pi, imposees quelle que soit la valeur du PC.
VALEURS_PI=(
  'APP_ENV=prod'
  'APP_DEBUG=0'
  'DATABASE_URL="sqlite:///%kernel.project_dir%/bdd/data.db"'
  'DATABASE_SQLITE_WAL=1'
  'LOCK_DSN=flock:///var/www/html/var/lock'
  'TESSERACT_BINARY_PATH=/usr/bin/tesseract'
  'TESSERACT_LANGUAGES=fra,deu'
  'GHOSTSCRIPT_BINARY_PATH=/usr/bin/gs'
  'MAILER_DSN=null://null'
  'TRUSTED_PROXIES='
  'REGISTRATION_OPEN=0'
)

APT_OPTIONS=(-y -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)
SCRIPT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
ENV_PC=$SCRIPT_DIR/.env.local
ESSAI=0
ANCIEN=""
declare -A PC_VALEUR=()

# Affichage.
etape() { printf '\n=== %s ===\n' "$*"; }
info() { printf '      %s\n' "$*"; }
ok() { printf '  OK  %s\n' "$*"; }
attention() { printf '  !!  %s\n' "$*"; }
erreur() { printf '\nERREUR : %s\n' "$*" >&2; exit 1; }

# Execute une commande, ou l'affiche seulement en mode essai.
faire() {
  if (( ESSAI )); then
    printf '  [essai] %s\n' "$*"
  else
    "$@"
  fi
}

# ecrire CHEMIN MODE PROPRIETAIRE: ecrit l'entree standard dans le fichier (remplacement d'un bloc).
ecrire() {
  local chemin=$1 mode=$2 proprio=$3 contenu dossier
  contenu=$(cat)
  if (( ESSAI )); then
    printf '  [essai] écrirait %s (%s, %s)\n' "$chemin" "$mode" "$proprio"
    return 0
  fi
  dossier=$(dirname "$chemin")
  if [[ ! -d $dossier ]]; then
    mkdir -p -m 755 "$dossier"
  fi
  printf '%s\n' "$contenu" > "$chemin.maisonnee-tmp"
  chmod "$mode" "$chemin.maisonnee-tmp"
  chown "$proprio" "$chemin.maisonnee-tmp"
  mv -f "$chemin.maisonnee-tmp" "$chemin"
}

# Empreinte d'une valeur: 12 premiers caracteres du SHA-256, guillemets retires. Meme calcul que
# deploy/pc/preparer-paquet.sh sur le PC: les deux affichages se comparent directement.
empreinte() {
  printf '%s' "$1" | tr -d "\"'\r\n" | sha256sum | cut -c1-12
}

# Lecture du .env.local du PC (sans jamais afficher une valeur).
lire_env_pc() {
  local fichier=$1 ligne cle valeur n=0 guillemet nb
  PC_VALEUR=()
  while IFS= read -r ligne || [[ -n $ligne ]]; do
    n=$((n + 1))
    ligne=${ligne%$'\r'}
    if [[ $ligne =~ ^[[:space:]]*$ || $ligne =~ ^[[:space:]]*# ]]; then
      continue
    fi
    if [[ $ligne =~ ^[[:space:]]*export[[:space:]]+(.*)$ ]]; then
      ligne=${BASH_REMATCH[1]}
    fi
    if [[ ! $ligne =~ ^[[:space:]]*([A-Za-z_][A-Za-z0-9_]*)=(.*)$ ]]; then
      erreur "Ligne $n du .env.local du PC : ni commentaire ni NOM=valeur (son contenu n'est pas affiché)."
    fi
    cle=${BASH_REMATCH[1]}
    valeur=${BASH_REMATCH[2]}
    guillemet=${valeur:0:1}
    if [[ $guillemet == '"' || $guillemet == "'" ]]; then
      nb=$(printf '%s' "$valeur" | tr -cd "$guillemet" | wc -c)
      if (( nb % 2 != 0 )); then
        erreur "Ligne $n du .env.local du PC ($cle) : valeur sur plusieurs lignes, non prise en charge."
      fi
    fi
    PC_VALEUR[$cle]=$valeur
  done < "$fichier"
}

controler_env_pc() {
  local cle v
  for cle in "${VARIABLES_OBLIGATOIRES[@]}"; do
    v=$(printf '%s' "${PC_VALEUR[$cle]:-}" | tr -d "\"' ")
    if [[ -z $v ]]; then
      erreur "Le .env.local du PC n'a pas de valeur pour $cle : sans elle, les données du PC sont illisibles."
    fi
  done
}

# Le .env.local du Pi, ecrit sur la sortie standard.
generer_env() {
  local cle
  printf '%s\n' \
    "# .env.local du Raspberry Pi (Maisonnée), écrit par preparer-pi.sh le $(date '+%d/%m/%Y à %H:%M')." \
    "# Copie maîtresse : /etc/maisonnee/env.local. « sudo maisonnee-apres-copie » la recopie dans" \
    "# /var/www/html/.env.local à chaque passage : modifier ce fichier-ci, jamais celui de /var/www/html." \
    "" \
    "###> Repris du .env.local du PC"
  for cle in "${VARIABLES_REPRISES[@]}"; do
    if [[ -v PC_VALEUR[$cle] ]]; then
      printf '%s=%s\n' "$cle" "${PC_VALEUR[$cle]}"
    fi
  done
  printf '%s\n' "###< Repris du .env.local du PC" "" "###> Propres au Pi (docs/installation-raspberry-pi.md, section 4)"
  printf '%s\n' "${VALEURS_PI[@]}"
  printf '%s\n' "###< Propres au Pi"
}

# Noms (jamais les valeurs): ce qui est repris, remplace, laisse de cote.
rapport_env_pc() {
  local cle reprises=() absentes=() remplacees=() ignorees=() imposee connue
  for cle in "${VARIABLES_REPRISES[@]}"; do
    if [[ -v PC_VALEUR[$cle] ]]; then reprises+=("$cle"); else absentes+=("$cle"); fi
  done
  for cle in "${!PC_VALEUR[@]}"; do
    connue=0
    for imposee in "${VALEURS_PI[@]}" ; do
      if [[ ${imposee%%=*} == "$cle" ]]; then connue=1; remplacees+=("$cle"); fi
    done
    for imposee in "${VARIABLES_REPRISES[@]}"; do
      if [[ $imposee == "$cle" ]]; then connue=1; fi
    done
    if (( ! connue )); then ignorees+=("$cle"); fi
  done
  info "Reprises du PC : ${reprises[*]:-aucune}"
  if (( ${#remplacees[@]} )); then info "Valeur du PC remplacée par celle du Pi : ${remplacees[*]}"; fi
  if (( ${#absentes[@]} )); then info "Absentes du PC (valeur par défaut de l'application) : ${absentes[*]}"; fi
  if (( ${#ignorees[@]} )); then attention "Non reprises (seul leur nom est affiché) : ${ignorees[*]}"; fi
  for cle in CLAUDE_API_KEY ADMIN_ACCOUNT; do
    if [[ ! -v PC_VALEUR[$cle] ]]; then
      attention "$cle absente du .env.local du PC : sur le Pi, seule la valeur éventuelle de .env s'appliquera ; sans elle, $( [[ $cle == CLAUDE_API_KEY ]] && echo 'ni lecture des tickets ni recherche par Claude' || echo 'aucun compte administrateur (/admin fermé)' )."
    fi
  done
}

afficher_empreintes() {
  local cle
  for cle in "${VARIABLES_OBLIGATOIRES[@]}"; do
    info "$cle $(empreinte "${PC_VALEUR[$cle]:-}")"
  done
}

# Certificat HTTPS local (aussi installe seul: /usr/local/sbin/maisonnee-certificat).
#
# creer_certificats DOSSIER_TLS DOSSIER_PAGE [--renouveler]
#
# Cree l'autorite locale (une seule fois, 10 ans), limitee a maisonnee.local et a IP_PI: meme volee, sa cle ne pourrait
# signer pour aucun autre site. Cree ou renouvelle le certificat du site (2 ans). A chaque appel, le certificat du site
# est refait s'il manque, s'il lui reste moins de 60 jours ou si l'autorite ne le valide pas; --renouveler le refait
# tout de suite. Les appareils gardent l'autorite.
creer_certificats() {
  local tls=$1 page=$2 forcer=0 renouveler=0 nom=maisonnee.local ip=$IP_PI masque sha256 sha1 fin
  if [[ ${3:-} == --renouveler ]]; then forcer=1; fi
  # Dossier parent cree avant le masque 077: nginx (page du certificat) et www-data (env.local) doivent
  # pouvoir le traverser. Cree sous le masque 077, il serait en 700 et la page repondrait 404.
  install -d -m 755 "$(dirname "$tls")" "$(dirname "$page")"
  masque=$(umask)
  umask 077
  mkdir -p "$tls"
  chmod 700 "$tls"
  if [[ ! -f $tls/ca.key && ! -f $tls/ca.crt ]]; then
    printf '%s\n' '[req]' 'distinguished_name = dn' 'prompt = no' 'utf8 = yes' 'string_mask = utf8only' \
      'x509_extensions = v3_ca' '[dn]' 'CN = Maisonnée - autorité locale' 'O = Maisonnée' '[v3_ca]' \
      'basicConstraints = critical, CA:TRUE, pathlen:0' 'keyUsage = critical, keyCertSign, cRLSign' \
      'subjectKeyIdentifier = hash' \
      "nameConstraints = critical, permitted;DNS:$nom, permitted;IP:$ip/255.255.255.255" > "$tls/ca.cnf"
    openssl req -x509 -new -newkey rsa:3072 -nodes -keyout "$tls/ca.key" -out "$tls/ca.crt" \
      -days 3650 -sha256 -config "$tls/ca.cnf" 2>/dev/null
    echo "  Autorité locale créée (valable 10 ans)."
  elif [[ ! -f $tls/ca.key || ! -f $tls/ca.crt ]]; then
    echo "ERREUR : autorité incomplète dans $tls (ca.key ou ca.crt manque) : à examiner à la main." >&2
    umask "$masque"
    return 1
  fi
  if (( forcer )) || [[ ! -f $tls/site.crt || ! -f $tls/site.key ]]; then
    renouveler=1
  elif ! openssl x509 -checkend $((60 * 86400)) -noout -in "$tls/site.crt" >/dev/null; then
    renouveler=1
  elif ! openssl verify -CAfile "$tls/ca.crt" "$tls/site.crt" >/dev/null 2>&1; then
    renouveler=1
  fi
  if (( renouveler )); then
    printf '%s\n' '[req]' 'distinguished_name = dn' 'prompt = no' '[dn]' "CN = $nom" '[v3_site]' \
      'basicConstraints = critical, CA:FALSE' 'keyUsage = critical, digitalSignature, keyEncipherment' \
      'extendedKeyUsage = serverAuth' "subjectAltName = DNS:$nom, IP:$ip" 'subjectKeyIdentifier = hash' \
      'authorityKeyIdentifier = keyid:always' > "$tls/site.cnf"
    openssl req -new -newkey rsa:2048 -nodes -keyout "$tls/site.key.nouveau" -out "$tls/site.csr" \
      -config "$tls/site.cnf" 2>/dev/null
    openssl x509 -req -in "$tls/site.csr" -CA "$tls/ca.crt" -CAkey "$tls/ca.key" -CAcreateserial \
      -out "$tls/site.crt.nouveau" -days 730 -sha256 -extfile "$tls/site.cnf" -extensions v3_site 2>/dev/null
    openssl verify -CAfile "$tls/ca.crt" "$tls/site.crt.nouveau" >/dev/null
    mv -f "$tls/site.key.nouveau" "$tls/site.key"
    mv -f "$tls/site.crt.nouveau" "$tls/site.crt"
    rm -f "$tls/site.csr"
    echo "  Certificat du site créé (valable 2 ans) : $nom et $ip."
    if command -v nginx >/dev/null 2>&1 && systemctl is-active --quiet nginx && nginx -t >/dev/null 2>&1; then
      systemctl reload nginx
    fi
  else
    fin=$(openssl x509 -enddate -noout -in "$tls/site.crt" | cut -d= -f2)
    echo "  Certificat du site en place (fin : $fin)."
  fi
  chmod 600 "$tls/ca.key" "$tls/site.key"
  chmod 644 "$tls/ca.crt" "$tls/site.crt"
  # Page http: le certificat d'autorite a installer sur chaque appareil.
  umask 022
  mkdir -p "$page"
  chmod 755 "$page"
  cp -f "$tls/ca.crt" "$page/maisonnee-ca.crt"
  chmod 644 "$page/maisonnee-ca.crt"
  sha256=$(openssl x509 -noout -fingerprint -sha256 -in "$tls/ca.crt" | cut -d= -f2)
  sha1=$(openssl x509 -noout -fingerprint -sha1 -in "$tls/ca.crt" | cut -d= -f2)
  printf '%s\n' '<!doctype html>' '<html lang="fr">' '<head>' '<meta charset="utf-8">' \
    '<meta name="viewport" content="width=device-width, initial-scale=1">' '<title>Maisonnée : certificat</title>' \
    '<style>body{font-family:system-ui,sans-serif;max-width:40rem;margin:2rem auto;padding:0 1rem;line-height:1.5;color:#1e293b}a.bouton{display:inline-block;margin:.25rem .5rem .25rem 0;padding:.6rem 1rem;border-radius:.4rem;background:#1d4ed8;color:#fff;text-decoration:none}code{font-size:.8rem;word-break:break-all}</style>' \
    '</head>' '<body>' '<h1>Maisonnée</h1>' \
    "<p>Pour ouvrir Maisonnée, chaque appareil doit d'abord reconnaître l'autorité locale du Pi. Une seule fois par appareil :</p>" \
    "<p><a class=\"bouton\" href=\"/maisonnee-ca.crt\">Télécharger le certificat d'autorité</a></p>" \
    "<p>Puis l'installer. Android : Paramètres, Sécurité, Chiffrement et identifiants, Installer un certificat, Certificat CA (le chemin varie selon le téléphone). Windows : ouvrir le fichier, Installer le certificat, Utilisateur actuel, magasin « Autorités de certification racines de confiance ». Le détail est dans docs/installation-raspberry-pi.md, section 11.</p>" \
    "<p>Empreinte SHA-256 : <code>$sha256</code><br>Empreinte SHA-1 (montrée par Windows) : <code>$sha1</code></p>" \
    "<p><a class=\"bouton\" href=\"https://$nom/\">Ouvrir Maisonnée</a><a class=\"bouton\" href=\"https://$ip/\">Ouvrir par l'adresse $ip</a></p>" \
    '</body>' '</html>' > "$page/index.html"
  chmod 644 "$page/index.html"
  umask "$masque"
}

# 0. Controles (rien n'est modifie).
controles() {
  etape "0. Contrôles avant de commencer (rien n'est modifié)"
  if [[ $EUID -ne 0 ]]; then erreur "Lancez le script avec sudo : sudo bash $0"; fi
  # shellcheck disable=SC1091
  . /etc/os-release
  if [[ ${VERSION_CODENAME:-} != bookworm ]]; then erreur "Debian 12 (bookworm) attendu, trouvé : ${PRETTY_NAME:-inconnu}."; fi
  if [[ $(dpkg --print-architecture) != arm64 ]]; then erreur "Architecture arm64 attendue."; fi
  ok "Debian 12 bookworm, arm64"

  local adresses pair
  adresses=$(ip -o -4 addr show scope global | awk '{print $4}')
  if ! grep -qx "$IP_PI/24" <<<"$adresses"; then
    erreur "Adresse $IP_PI/24 introuvable sur le Pi (trouvé : $(tr '\n' ' ' <<<"$adresses")). Le certificat et le pare-feu en dépendent."
  fi
  ok "Adresse $IP_PI, réseau $RESEAU"
  # Une session SSH ouverte depuis un autre reseau serait coupee par le pare-feu.
  while read -r pair; do
    if [[ -z $pair ]]; then continue; fi
    pair=${pair%:*}
    pair=${pair#\[}
    pair=${pair%\]}
    pair=${pair#::ffff:}
    if [[ $pair != "$PREFIXE_RESEAU"* ]]; then
      erreur "Session SSH ouverte depuis $pair, hors du réseau $RESEAU : le pare-feu la couperait. Lancez le script depuis le réseau de la maison."
    fi
  done < <(ss -Htn state established '( sport = :22 )' | awk '{print $4}')
  ok "Sessions SSH : toutes depuis le réseau de la maison"

  if [[ ! -f $SCRIPT_DIR/apres-copie.sh ]]; then erreur "apres-copie.sh introuvable à côté du script ($SCRIPT_DIR)."; fi
  if grep -Uq $'\r' "$SCRIPT_DIR/apres-copie.sh"; then
    erreur "apres-copie.sh a des fins de ligne Windows. Corrigez-les : sed -i 's/\r$//' $SCRIPT_DIR/apres-copie.sh"
  fi
  if ! grep -qx 'IP_PI=""' "$SCRIPT_DIR/apres-copie.sh"; then
    erreur "apres-copie.sh : ligne IP_PI=\"\" introuvable (elle reçoit l'adresse du Pi à l'installation)."
  fi
  ok "apres-copie.sh présent"

  if [[ -f $ENV_PC ]]; then
    lire_env_pc "$ENV_PC"
    controler_env_pc
    ok ".env.local du PC lu : ${#PC_VALEUR[@]} variables, les 3 secrets présents (aucune valeur affichée)"
  elif [[ -f $ETC/env.local ]]; then
    ok "Pas de .env.local du PC à côté du script : celui du Pi ($ETC/env.local) est gardé"
  else
    erreur "Le .env.local du PC est introuvable ($ENV_PC). Copiez-le à côté du script (section 2 du document)."
  fi

  local libre
  libre=$(df --output=avail -BM / | tail -1 | tr -dc '0-9')
  if (( libre < 2048 )); then erreur "Moins de 2 Go libres sur la carte SD ($libre Mo)."; fi
  ok "Espace libre : $libre Mo"

  if ! command -v composer >/dev/null; then erreur "Composer est introuvable sur le Pi (attendu : /usr/local/bin/composer)."; fi
  ok "Composer présent : $(command -v composer)"

  # Sortie lue en entier avant la recherche: avec pipefail, « commande | grep -q » echoue quand grep
  # s'arrete avant la fin de la sortie (la commande recoit SIGPIPE).
  local politique
  politique=$(apt-cache policy php8.4-cli 2>&1 || true)
  if ! grep -Eq 'Candidate: [0-9]' <<<"$politique"; then
    erreur "PHP 8.4 n'est proposé par aucun dépôt. Réponse de « apt-cache policy php8.4-cli » :
$politique"
  fi
  ok "PHP 8.4 proposé par les dépôts"

  if [[ -f $ETC/dossier-prepare ]]; then
    ANCIEN=""
    ok "$APP_DIR déjà préparé lors d'un passage précédent : laissé tel quel"
  elif [[ -d $APP_DIR && -n $(ls -A "$APP_DIR") ]]; then
    ANCIEN=$APP_DIR.ancienne-$(date +%Y%m%d)
    if [[ -e $ANCIEN ]]; then ANCIEN=$ANCIEN-$(date +%H%M%S); fi
    ok "Ancienne application trouvée : elle sera déplacée dans $ANCIEN"
  fi
}

resume() {
  etape "Ce que le script va faire"
  cat <<EOF
   1. Mettre le système à niveau (apt full-upgrade).
   2. Installer PHP 8.4 et ses extensions, nginx, ufw, Avahi, Tesseract (fr, de), Ghostscript,
      libheif (HEIC), sqlite3 et unattended-upgrades.
   3. Faire de PHP 8.4 le « php » par défaut (PHP 8.1, s'il est installé, le reste).
   4. Régler PHP 8.4 : Europe/Paris, 256 Mo, envois de 20 Mo (25 Mo par formulaire), OPcache.
   5. Arrêter et désactiver Apache et PHP-FPM 8.1, s'ils sont présents, sans les désinstaller.
   6. Renommer le Pi « $NOM_HOTE » ($NOM_MDNS, annoncé en IPv4).
   7. Créer l'autorité locale et le certificat HTTPS ($NOM_MDNS et $IP_PI), installer la commande maisonnee-certificat.
   8. Configurer nginx seul (l'ancienne configuration est gardée dans $ETC/sauvegarde-nginx).
   9. $( if [[ -n $ANCIEN ]]; then echo "Déplacer l'ancienne application dans $ANCIEN et préparer $APP_DIR vide."; else echo "Préparer $APP_DIR."; fi )
  10. Écrire le .env.local du Pi dans $ETC/env.local$( if [[ -f $ENV_PC ]]; then echo ", puis effacer la copie du PC"; fi ).
  11. Mettre Composer en version $COMPOSER_VERSION.
  12. Préparer les tâches planifiées (activées par maisonnee-apres-copie) et la rotation de leurs journaux.
  13. Activer les mises à jour automatiques : sécurité Debian et PHP 8.4.
  14. Activer le pare-feu : réseau $RESEAU seulement (SSH, HTTP, HTTPS, mDNS).
  15. Installer la commande maisonnee-apres-copie.
EOF
}

confirmer() {
  if (( ESSAI )); then
    info "Mode essai : rien ne sera modifié. Les vérifications qui suivent une installation sont sautées."
    return 0
  fi
  local reponse
  printf '\nTapez OUI pour lancer la préparation : '
  read -r reponse
  if [[ $reponse != OUI ]]; then erreur "Préparation abandonnée : rien n'a été modifié."; fi
}

# Etapes.
etape_mise_a_niveau() {
  etape "1. Mise à niveau du système"
  faire apt-get update
  faire apt-get "${APT_OPTIONS[@]}" full-upgrade
}

etape_paquets() {
  etape "2. Paquets"
  faire apt-get "${APT_OPTIONS[@]}" install "${PAQUETS[@]}"
  if (( ESSAI )); then return 0; fi
  local m c langues modules
  modules=$(php8.4 -m)
  for m in intl pdo_sqlite sqlite3 gd zip dom mbstring curl ctype iconv fileinfo filter simplexml xmlreader xmlwriter openssl 'Zend OPcache'; do
    if ! grep -qix "$m" <<<"$modules"; then erreur "Extension absente de PHP 8.4 : $m"; fi
  done
  if ! grep -qix exif <<<"$modules"; then
    attention "Extension exif absente : les photos de tickets ne seront pas redressées selon leur orientation."
  fi
  ok "PHP $(php8.4 -r 'echo PHP_VERSION;') et ses extensions"
  langues=$(tesseract --list-langs 2>/dev/null)
  for m in fra deu; do
    if ! grep -qx "$m" <<<"$langues"; then
      erreur "Tesseract n'a pas la langue $m alors que le paquet tesseract-ocr-$m vient d'être demandé. Langues trouvées : $(tr '\n' ' ' <<<"$langues")"
    fi
  done
  for c in gs heif-convert sqlite3 ufw avahi-resolve nginx; do
    if ! command -v "$c" >/dev/null; then erreur "Commande absente : $c"; fi
  done
  ok "Tesseract (fra, deu), Ghostscript, heif-convert, sqlite3, nginx, ufw, Avahi"
}

etape_php_defaut() {
  etape "3. PHP 8.4 par défaut"
  # Indispensable: l'application lance « php » (Symfony PhpExecutableFinder) pour lire les tickets en
  # arriere-plan. Avec une version anterieure de PHP, ces travaux echoueraient.
  faire update-alternatives --set php /usr/bin/php8.4
  if (( ESSAI )); then return 0; fi
  if [[ $(readlink -f "$(command -v php)") != /usr/bin/php8.4 ]]; then erreur "« php » ne désigne pas PHP 8.4."; fi
  ok "« php » désigne PHP 8.4"
}

etape_reglages_php() {
  etape "4. Réglages de PHP 8.4"
  ecrire /etc/php/8.4/fpm/conf.d/99-maisonnee.ini 644 root:root <<'EOF'
; Maisonnée : réglages de PHP-FPM 8.4 (docs/installation-raspberry-pi.md, section 9).
date.timezone = Europe/Paris
; Photos de tickets et exports. max_execution_time reste à 30 s : l'application relève
; elle-même la limite pour la lecture et la relecture d'un ticket.
memory_limit = 256M
; Envois : 20 Mo par fichier dans l'application.
upload_max_filesize = 20M
post_max_size = 25M
; Tickets longs : nombre de champs lus par envoi (1000 par défaut).
max_input_vars = 5000
expose_php = Off
; OPcache : les fichiers ne sont pas revérifiés ; maisonnee-apres-copie recharge PHP-FPM.
opcache.enable = 1
opcache.memory_consumption = 128
opcache.max_accelerated_files = 20000
opcache.validate_timestamps = 0
EOF
  ecrire /etc/php/8.4/cli/conf.d/99-maisonnee.ini 644 root:root <<'EOF'
; Maisonnée : PHP 8.4 en ligne de commande (tâches planifiées, ouvrier des Courses).
date.timezone = Europe/Paris
EOF
  if (( ESSAI )); then return 0; fi
  local pool=/etc/php/8.4/fpm/pool.d/www.conf reglages r
  if ! grep -Eq '^pm\.max_children = 5$' "$pool"; then erreur "pm.max_children n'est pas à 5 dans $pool : à examiner."; fi
  if ! grep -Eq '^listen = /run/php/php8\.4-fpm\.sock$' "$pool"; then erreur "PHP-FPM 8.4 n'écoute pas sur /run/php/php8.4-fpm.sock ($pool)."; fi
  php-fpm8.4 -t
  systemctl enable php8.4-fpm
  systemctl restart php8.4-fpm
  reglages=$(php-fpm8.4 -i)
  for r in 'memory_limit => 256M' 'upload_max_filesize => 20M' 'post_max_size => 25M' 'date.timezone => Europe/Paris' 'opcache.validate_timestamps => Off'; do
    if ! grep -q "^$r" <<<"$reglages"; then erreur "Réglage de PHP-FPM 8.4 non appliqué : $r"; fi
  done
  if [[ $(php8.4 -r 'echo date_default_timezone_get();') != Europe/Paris ]]; then erreur "Fuseau de PHP 8.4 en ligne de commande incorrect."; fi
  ok "PHP-FPM 8.4 : 256 Mo, 20 Mo / 25 Mo, Europe/Paris, OPcache ; 5 processus au plus"
}

etape_ancien_web() {
  etape "5. Apache et PHP-FPM 8.1 arrêtés (gardés pour un retour arrière)"
  local s
  for s in apache2 php8.1-fpm; do
    if systemctl cat "$s.service" >/dev/null 2>&1; then
      faire systemctl disable --now "$s"
    else
      info "$s : absent"
    fi
  done
  if (( ESSAI )); then return 0; fi
  for s in apache2 php8.1-fpm; do
    if systemctl is-active --quiet "$s"; then erreur "$s tourne encore."; fi
  done
  ok "Apache et PHP-FPM 8.1 : arrêtés et désactivés, ou absents"
}

etape_nom() {
  etape "6. Nom du Pi : $NOM_HOTE ($NOM_MDNS)"
  if [[ $(hostname) != "$NOM_HOTE" ]]; then
    if grep -q '^127\.0\.1\.1[[:space:]]' /etc/hosts; then
      faire sed -i -E "s/^127\.0\.1\.1[[:space:]].*/127.0.1.1\t$NOM_HOTE/" /etc/hosts
    else
      faire sh -c "printf '127.0.1.1\t%s\n' $NOM_HOTE >> /etc/hosts"
    fi
    faire hostnamectl set-hostname "$NOM_HOTE"
  else
    ok "Le Pi s'appelle déjà $NOM_HOTE"
  fi
  # Annonce en IPv4 seulement: le pare-feu n'ouvre que le reseau IPv4 local.
  local conf=/etc/avahi/avahi-daemon.conf
  faire sed -i -E 's/^#?[[:space:]]*use-ipv6=.*/use-ipv6=no/; s/^#?[[:space:]]*publish-aaaa-on-ipv4=.*/publish-aaaa-on-ipv4=no/' "$conf"
  faire systemctl enable avahi-daemon
  faire systemctl restart avahi-daemon
  if (( ESSAI )); then return 0; fi
  if ! grep -qx 'use-ipv6=no' "$conf" || ! grep -qx 'publish-aaaa-on-ipv4=no' "$conf"; then
    erreur "Réglage d'Avahi non appliqué ($conf : use-ipv6, publish-aaaa-on-ipv4)."
  fi
  local i adresse=""
  for i in 1 2 3 4 5; do
    adresse=$(avahi-resolve -4 -n "$NOM_MDNS" 2>/dev/null | awk '{print $2}' || true)
    if [[ $adresse == "$IP_PI" ]]; then break; fi
    sleep 2
  done
  if [[ $adresse == "$IP_PI" ]]; then
    ok "$NOM_MDNS annonce $IP_PI"
  else
    attention "$NOM_MDNS ne répond pas encore sur le Pi lui-même ; l'adresse $IP_PI reste utilisable. À revérifier : avahi-resolve -4 -n $NOM_MDNS"
  fi
}

etape_certificat() {
  etape "7. Autorité locale et certificat HTTPS"
  if (( ESSAI )); then
    info "[essai] créerait l'autorité (si absente) et le certificat du site dans $ETC/tls, la page dans $ETC/http"
    info "[essai] écrirait /usr/local/sbin/maisonnee-certificat"
    return 0
  fi
  creer_certificats "$ETC/tls" "$ETC/http"
  {
    printf '%s\n' '#!/usr/bin/env bash' \
      "# Maisonnée : certificat HTTPS du Pi, écrit par preparer-pi.sh (docs/installation-raspberry-pi.md, section 11)." \
      '#   sudo maisonnee-certificat               crée ce qui manque, renouvelle le certificat du site à moins de 60 jours de sa fin' \
      '#   sudo maisonnee-certificat --renouveler  renouvelle le certificat du site maintenant (les appareils ne changent rien)' \
      'set -Eeuo pipefail' 'export LC_ALL=C.UTF-8' "IP_PI=$IP_PI"
    declare -f creer_certificats
    printf '%s\n' 'if [[ $EUID -ne 0 ]]; then echo "À lancer avec sudo." >&2; exit 1; fi' \
      'creer_certificats /etc/maisonnee/tls /etc/maisonnee/http "$@"'
  } > /usr/local/sbin/maisonnee-certificat
  chmod 755 /usr/local/sbin/maisonnee-certificat
  bash -n /usr/local/sbin/maisonnee-certificat
  if ! openssl verify -CAfile "$ETC/tls/ca.crt" "$ETC/tls/site.crt" >/dev/null; then erreur "Le certificat du site ne se vérifie pas avec l'autorité."; fi
  ok "Certificat du site vérifié ; commande maisonnee-certificat installée"
}

# Code HTTP d'une adresse (000: pas de reponse). Jusqu'a 5 essais, a une seconde d'intervalle, tant
# que le code attendu (premier argument) n'est pas obtenu.
code_http() {
  local attendu=$1 code="" i
  shift
  for i in 1 2 3 4 5; do
    code=$(curl -s -o /dev/null -w '%{http_code}' "$@" || true)
    if [[ $code == "$attendu" ]]; then break; fi
    sleep 1
  done
  printf '%s' "$code"
}

# Ce que nginx sert reellement, pour comprendre une reponse inattendue (configuration seulement).
diagnostic_nginx() {
  {
    printf '
Diagnostic nginx :
'
    ls -la /etc/nginx/sites-enabled/ /etc/nginx/conf.d/ || true
    nginx -T 2>/dev/null | grep -nE '^# configuration file|server_name|listen|proxy_pass|root ' || true
    systemctl --no-pager --lines=5 status nginx || true
  } >&2
}

etape_nginx() {
  etape "8. nginx seul, en HTTPS"
  if [[ ! -d $ETC/sauvegarde-nginx ]]; then
    faire mkdir -p "$ETC"
    faire cp -a /etc/nginx "$ETC/sauvegarde-nginx"
  fi
  local conf
  # @IP_PI@ est remplace par l'adresse du Pi a l'ecriture.
  IFS= read -r -d '' conf <<'EOF' || true
# Maisonnée : écrit par preparer-pi.sh (docs/installation-raspberry-pi.md, section 9).
# nginx sert seul l'application : HTTPS sur 443 ; sur 80, la page du certificat d'autorité.

# Le jeton du flux d'agenda ne doit pas finir dans le journal d'accès.
map $request_uri $maisonnee_journal {
    ~^/calendar/feed/ 0;
    default 1;
}
# Adresse écrite dans le journal : sans ce qui suit le « ? » (commune, position, recherche), sans code-barres.
map $request_uri $maisonnee_adresse {
    "~^/courses/barcode/" /courses/barcode/...;
    "~^(?<maisonnee_chemin>[^?]*)" $maisonnee_chemin;
}
# Le format « combined » de nginx, sans l'adresse complète ni la page d'où l'on vient (elle porte aussi un « ? »).
log_format maisonnee '$remote_addr - $remote_user [$time_local] "$request_method $maisonnee_adresse $server_protocol" '
                     '$status $body_bytes_sent "-" "$http_user_agent"';

# Tout autre nom que maisonnee.local et l'adresse du Pi : connexion fermée sans réponse.
server {
    listen 80 default_server;
    server_name _;
    server_tokens off;
    access_log /var/log/nginx/access.log maisonnee if=$maisonnee_journal;
    return 444;
}
server {
    listen 443 ssl http2 default_server;
    server_name _;
    server_tokens off;
    access_log /var/log/nginx/access.log maisonnee if=$maisonnee_journal;
    ssl_certificate /etc/maisonnee/tls/site.crt;
    ssl_certificate_key /etc/maisonnee/tls/site.key;
    return 444;
}

# HTTP : la page et le fichier du certificat d'autorité ; tout le reste part en HTTPS.
server {
    listen 80;
    server_name maisonnee.local @IP_PI@;
    server_tokens off;
    access_log /var/log/nginx/access.log maisonnee if=$maisonnee_journal;
    root /etc/maisonnee/http;
    location = / {
        try_files /index.html =404;
    }
    location = /maisonnee-ca.crt {
        default_type application/x-x509-ca-cert;
        add_header Content-Disposition 'attachment; filename="maisonnee-ca.crt"';
    }
    location / {
        return 301 https://$host$request_uri;
    }
}

server {
    listen 443 ssl http2;
    server_name maisonnee.local @IP_PI@;
    server_tokens off;
    root /var/www/html/public;

    ssl_certificate /etc/maisonnee/tls/site.crt;
    ssl_certificate_key /etc/maisonnee/tls/site.key;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_cache shared:maisonnee:5m;
    ssl_session_timeout 1d;

    access_log /var/log/nginx/access.log maisonnee if=$maisonnee_journal;

    # Tickets et documents : 20 Mo par fichier dans l'application.
    client_max_body_size 25m;

    # Compression du texte ; le HTML est compressé par défaut.
    gzip on;
    gzip_vary on;
    gzip_comp_level 5;
    gzip_min_length 1024;
    gzip_types text/css text/plain application/javascript application/json application/manifest+json image/svg+xml;

    # Fichiers compilés : leur nom porte une empreinte, ils sont gardés un an par le navigateur.
    location /build/ {
        add_header Cache-Control "public, max-age=31536000, immutable";
        try_files $uri =404;
    }
    # Service worker et manifeste : toujours revérifiés.
    location = /sw.js {
        add_header Cache-Control "no-cache";
        try_files $uri =404;
    }
    location = /manifest.webmanifest {
        add_header Cache-Control "no-cache";
        default_type application/manifest+json;
        try_files $uri =404;
    }
    # Fichiers commençant par un point : jamais servis.
    location ~ /\. {
        deny all;
    }

    location / {
        try_files $uri /index.php$is_args$args;
    }
    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_split_path_info ^(.+\.php)(/.*)$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        # Relecture d'un ticket : jusqu'à 360 s dans l'application.
        fastcgi_read_timeout 400s;
        internal;
    }
    # Aucun autre fichier PHP n'est exécuté.
    location ~ \.php$ {
        return 404;
    }
}
EOF
  ecrire /etc/nginx/sites-available/maisonnee 644 root:root <<<"${conf//@IP_PI@/$IP_PI}"
  local entree
  for entree in /etc/nginx/conf.d/*.conf; do
    if [[ -e $entree ]]; then attention "Configuration nginx supplémentaire laissée en place : $entree"; fi
  done
  for entree in /etc/nginx/sites-enabled/*; do
    if [[ -e $entree || -L $entree ]] && [[ $(basename "$entree") != maisonnee ]]; then
      faire rm -f "$entree"
    fi
  done
  faire ln -sfn /etc/nginx/sites-available/maisonnee /etc/nginx/sites-enabled/maisonnee
  if (( ESSAI )); then return 0; fi
  nginx -t
  systemctl enable nginx
  # Redemarrage complet: un rechargement (reload) est asynchrone, et juste apres, des processus de
  # la configuration precedente peuvent encore repondre (par exemple un renvoi vers un serveur arrete: erreur 502).
  systemctl restart nginx
  local code
  code=$(code_http 200 -H "Host: $NOM_MDNS" http://127.0.0.1/)
  if [[ $code != 200 ]]; then diagnostic_nginx; erreur "La page du certificat (http) répond $code."; fi
  code=$(code_http 301 -H "Host: $NOM_MDNS" http://127.0.0.1/login)
  if [[ $code != 301 ]]; then diagnostic_nginx; erreur "http://$NOM_MDNS/login ne renvoie pas vers HTTPS ($code)."; fi
  code=$(curl -s -o /dev/null -w '%{http_code}' --cacert "$ETC/tls/ca.crt" --resolve "$NOM_MDNS:443:127.0.0.1" "https://$NOM_MDNS/" || true)
  if [[ $code == 000 ]]; then erreur "HTTPS sur $NOM_MDNS : certificat refusé ou pas de réponse."; fi
  code=$(curl -s -o /dev/null -w '%{http_code}' --cacert "$ETC/tls/ca.crt" "https://$IP_PI/" || true)
  if [[ $code == 000 ]]; then erreur "HTTPS sur $IP_PI : certificat refusé ou pas de réponse."; fi
  code=$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: inconnu.example' http://127.0.0.1/ || true)
  if [[ $code != 000 ]]; then erreur "Un nom inconnu reçoit une réponse ($code) au lieu d'être refusé."; fi
  ok "HTTP : page du certificat et renvoi vers HTTPS ; HTTPS vérifié pour $NOM_MDNS et $IP_PI ; autres noms refusés"
  info "(L'application n'est pas encore copiée : le contenu de la réponse HTTPS n'a pas d'importance à ce stade.)"
}

etape_dossier() {
  etape "9. Dossier de l'application"
  if [[ -f $ETC/dossier-prepare ]]; then
    ok "$APP_DIR déjà préparé"
    return 0
  fi
  if [[ -n $ANCIEN ]]; then
    faire mv "$APP_DIR" "$ANCIEN"
  fi
  faire install -d -o www-data -g www-data -m 2775 "$APP_DIR"
  local d
  for d in bdd var var/lock var/log var/sessions var/backups; do
    faire install -d -o www-data -g www-data -m 2770 "$APP_DIR/$d"
  done
  faire install -d -o root -g root -m 755 /var/lib/maisonnee
  faire install -d -o www-data -g www-data -m 750 "$COMPOSER_HOME_WWW"
  faire install -d -o root -g root -m 755 "$ETC"
  faire touch "$ETC/dossier-prepare"
  if (( ESSAI )); then return 0; fi
  if [[ -n $ANCIEN ]]; then ok "Ancienne application déplacée dans $ANCIEN"; fi
  ok "$APP_DIR prêt à recevoir la copie (propriétaire www-data, groupe www-data inscriptible)"
}

# Fichier garde d'une preparation plus ancienne: la ligne des langues de lecture des tickets ecrite alors (« fra »)
# recoit l'allemand. Une autre valeur est laissee telle quelle.
completer_langues_de_lecture() {
  local actuelle
  actuelle=$(sed -n 's/^TESSERACT_LANGUAGES=//p' "$ETC/env.local" | tail -n1)
  if [[ $(tr -d "\"'" <<<"$actuelle" | tr '+;' ',,') == fra,deu ]]; then
    ok "Langues de lecture des tickets : fra,deu"
  elif [[ $actuelle == fra ]]; then
    sed 's/^TESSERACT_LANGUAGES=fra$/TESSERACT_LANGUAGES=fra,deu/' "$ETC/env.local" | ecrire "$ETC/env.local" 640 root:www-data
    if (( ! ESSAI )); then ok "Langues de lecture des tickets : fra,deu (la ligne valait fra)"; fi
  else
    attention "TESSERACT_LANGUAGES vaut « ${actuelle:-rien} » dans $ETC/env.local : valeur laissée telle quelle (ce script écrit fra,deu)."
  fi
}

etape_env() {
  etape "10. .env.local du Pi"
  if [[ -f $ENV_PC ]]; then
    lire_env_pc "$ENV_PC"
    controler_env_pc
    rapport_env_pc
    if (( ! ESSAI )); then install -d -o root -g root -m 755 "$ETC"; fi
    generer_env | ecrire "$ETC/env.local" 640 root:www-data
    info "Empreintes à comparer avec celles du PC (12 caractères) :"
    afficher_empreintes
    # Sur une carte SD, l'effacement physique n'est pas garanti: la copie est au moins retiree.
    faire shred -u "$ENV_PC"
    if (( ! ESSAI )); then ok "Écrit dans $ETC/env.local (root:www-data, 640) ; la copie du PC est effacée"; fi
  else
    lire_env_pc "$ETC/env.local"
    ok "Gardé : $ETC/env.local. Empreintes :"
    afficher_empreintes
    completer_langues_de_lecture
  fi
}

etape_composer() {
  etape "11. Composer $COMPOSER_VERSION"
  local composer version
  composer=$(command -v composer)
  if dpkg -S "$(readlink -f "$composer")" >/dev/null 2>&1; then
    erreur "$composer vient d'un paquet Debian : il ne peut pas se mettre à jour lui-même. À examiner à la main."
  fi
  version=$(COMPOSER_ALLOW_SUPERUSER=1 php "$composer" --version --no-ansi 2>/dev/null | awk '/Composer version/ {print $3}' || true)
  if [[ $version == "$COMPOSER_VERSION" ]]; then
    ok "Composer est déjà en $COMPOSER_VERSION"
    return 0
  fi
  info "Version actuelle : ${version:-inconnue}"
  faire env COMPOSER_ALLOW_SUPERUSER=1 php "$composer" self-update "$COMPOSER_VERSION" --no-interaction --no-ansi
  if (( ESSAI )); then return 0; fi
  version=$(COMPOSER_ALLOW_SUPERUSER=1 php "$composer" --version --no-ansi 2>/dev/null | awk '/Composer version/ {print $3}' || true)
  if [[ $version != "$COMPOSER_VERSION" ]]; then erreur "Composer est en ${version:-?}, $COMPOSER_VERSION attendu."; fi
  ok "Composer $version"
}

etape_taches() {
  etape "12. Tâches planifiées et rotation de leurs journaux"
  ecrire "$ETC/crontab-www-data" 644 root:root <<'EOF'
# Tâches planifiées de Maisonnée (docs/installation-raspberry-pi.md, section 10).
# Écrit par preparer-pi.sh, installé pour www-data par « sudo maisonnee-apres-copie ».
# Ne pas modifier par « crontab -e » (perdu au passage suivant) : modifier ce fichier, puis
# « sudo crontab -u www-data /etc/maisonnee/crontab-www-data ». Relancer preparer-pi.sh le réécrit.
# Chaque ligne ne tourne que si /etc/maisonnee/taches-actives existe (retiré par « --pause »).
SHELL=/bin/sh
PATH=/usr/local/bin:/usr/bin:/bin
MAILTO=""
# Sauvegarde de la base chaque nuit ; copies lisibles par www-data seul.
30 3 * * * test -e /etc/maisonnee/taches-actives && umask 077 && php8.4 /var/www/html/bin/console app:backup:database --env=prod >> /var/www/html/var/log/backup.log 2>&1
# Banque : occurrences, échéances de prêt, passage en réelles, alertes.
10 6 * * * test -e /etc/maisonnee/taches-actives && php8.4 /var/www/html/bin/console app:bank:generate --env=prod >> /var/www/html/var/log/bank-generate.log 2>&1
# Nounou : gardes réalisées, semaines fixes, notifications, calendrier scolaire.
20 6 * * * test -e /etc/maisonnee/taches-actives && php8.4 /var/www/html/bin/console app:kidcare:generate --env=prod >> /var/www/html/var/log/kidcare-generate.log 2>&1
# Courses : rattrapage des tickets restés « Lecture en cours ».
*/5 * * * * test -e /etc/maisonnee/taches-actives && php8.4 /var/www/html/bin/console app:courses:read --env=prod >> /var/www/html/var/log/courses-read.log 2>&1
# Courses : ouvrier de la file ; --quiet : seules les erreurs vont dans le journal.
* * * * * test -e /etc/maisonnee/taches-actives && php8.4 /var/www/html/bin/console app:courses:work --env=prod --quiet >> /var/www/html/var/log/courses-work.log 2>&1
EOF
  ecrire /etc/logrotate.d/maisonnee 644 root:root <<'EOF'
# Maisonnée : journaux des tâches planifiées (un fichier par mois, 6 mois gardés, compressés).
# Le journal de l'application (var/log/prod-AAAA-MM-JJ.log) tourne déjà seul (14 jours).
/var/www/html/var/log/backup.log
/var/www/html/var/log/bank-generate.log
/var/www/html/var/log/kidcare-generate.log
/var/www/html/var/log/courses-read.log
/var/www/html/var/log/courses-work.log {
    su www-data www-data
    monthly
    rotate 6
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
}
EOF
  if (( ESSAI )); then return 0; fi
  if ! logrotate -d /etc/logrotate.d/maisonnee >/dev/null 2>&1; then erreur "Configuration logrotate invalide (logrotate -d /etc/logrotate.d/maisonnee)."; fi
  ok "Tâches prêtes dans $ETC/crontab-www-data (activées par maisonnee-apres-copie) ; rotation mensuelle des journaux"
}

# Adresse et suite du depot qui fournit la version candidate (entree: apt-cache policy PAQUET).
# Sortie: « https://… bookworm/main ».
source_candidate() {
  awk '
    /Candidate:/ { candidat = $2; next }
    $1 == "***" { version = $2; next }
    NF == 2 && $1 !~ /^[0-9]+$/ { version = $1; next }
    version != "" && version == candidat && $1 ~ /^[0-9]+$/ && $2 ~ /:\/\// { print $2, $3; exit }
  '
}

# Origine (champ o= du fichier Release) d'un depot (entree: apt-cache policy sans paquet).
origine_depot() {
  awk -v url="$1" -v suite="$2" '
    $2 == url && $3 == suite { trouve = 1; next }
    trouve && /^ *release / {
      if (match($0, /[ ,]o=[^,]*/)) { print substr($0, RSTART + 3, RLENGTH - 3) }
      exit
    }
  '
}

etape_mises_a_jour_auto() {
  etape "13. Mises à jour automatiques (sécurité Debian et PHP 8.4)"
  local politique_php source url suite politique origine
  # « apt-cache policy php8.4-cli » donne l'adresse du depot de la version candidate; « apt-cache policy »
  # sans paquet donne, sous cette adresse, la ligne « release o=... » d'ou vient l'origine.
  politique_php=$(apt-cache policy php8.4-cli 2>&1 || true)
  source=$(source_candidate <<<"$politique_php")
  url=${source% *}
  suite=${source#* }
  if [[ -z $source || $url == "$source" ]]; then
    erreur "Adresse du dépôt de PHP 8.4 introuvable. Réponse de « apt-cache policy php8.4-cli » :
$politique_php"
  fi
  politique=$(apt-cache policy 2>&1 || true)
  origine=$(origine_depot "$url" "$suite" <<<"$politique")
  if [[ -z $origine ]]; then
    erreur "Origine du dépôt $url ($suite) introuvable. Lignes correspondantes de « apt-cache policy » :
$(grep -F -A2 " $url $suite " <<<"$politique" || true)"
  fi
  case $origine in
    Debian|Raspbian|'Raspberry Pi Foundation')
      erreur "PHP 8.4 viendrait du dépôt « $origine » : inattendu, à examiner à la main (rien n'est écrit)." ;;
  esac
  info "Dépôt de PHP 8.4 : $url $suite (origine : $origine)"
  ecrire /etc/apt/apt.conf.d/20auto-upgrades 644 root:root <<'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
EOF
  ecrire /etc/apt/apt.conf.d/52maisonnee-php 644 root:root <<EOF
// Maisonnée : les versions correctives de PHP 8.4 (dépôt $origine) s'installent seules, en plus des
// mises à jour de sécurité de Debian. Pas de redémarrage automatique.
Unattended-Upgrade::Origins-Pattern {
        "origin=$origine,codename=bookworm";
};
EOF
  faire systemctl enable --now apt-daily.timer apt-daily-upgrade.timer
  if (( ESSAI )); then return 0; fi
  local reglages_apt
  reglages_apt=$(apt-config dump)
  if ! grep -qF "origin=$origine,codename=bookworm" <<<"$reglages_apt"; then erreur "Le dépôt de PHP n'est pas pris par unattended-upgrades."; fi
  if ! grep -q 'Debian-Security' <<<"$reglages_apt"; then attention "Les mises à jour de sécurité Debian ne figurent pas dans la configuration d'unattended-upgrades : à examiner."; fi
  ok "unattended-upgrades actif : sécurité Debian et $origine"
}

etape_pare_feu() {
  etape "14. Pare-feu : réseau $RESEAU seulement"
  faire ufw default deny incoming
  faire ufw default allow outgoing
  local p
  for p in 22 80 443; do
    faire ufw allow from "$RESEAU" to any port "$p" proto tcp comment "Maisonnee $p"
  done
  # mDNS: sans lui, maisonnee.local ne repond pas.
  faire ufw allow from "$RESEAU" to any port 5353 proto udp comment "Maisonnee mDNS"
  faire ufw --force enable
  if (( ESSAI )); then return 0; fi
  if ! grep -q '^Status: active' <<<"$(ufw status)"; then erreur "Le pare-feu n'est pas actif."; fi
  ok "Pare-feu actif : SSH (22), HTTP (80), HTTPS (443) et mDNS (5353) depuis $RESEAU ; le reste est refusé"
}

etape_commandes() {
  etape "15. Commandes de Maisonnée"
  faire install -m 755 -o root -g root "$SCRIPT_DIR/apres-copie.sh" /usr/local/sbin/maisonnee-apres-copie
  # La commande installee recoit l'adresse du Pi (vide dans apres-copie.sh).
  faire sed -i "s/^IP_PI=\"\"\$/IP_PI=$IP_PI/" /usr/local/sbin/maisonnee-apres-copie
  if (( ESSAI )); then return 0; fi
  if ! grep -qx "IP_PI=$IP_PI" /usr/local/sbin/maisonnee-apres-copie; then erreur "L'adresse du Pi n'a pas été inscrite dans maisonnee-apres-copie."; fi
  bash -n /usr/local/sbin/maisonnee-apres-copie
  ok "maisonnee-apres-copie installée dans /usr/local/sbin"
}

bilan() {
  etape "Bilan"
  if (( ESSAI )); then
    info "Mode essai terminé : rien n'a été modifié. Pour préparer le Pi : sudo bash $0"
    return 0
  fi
  local s
  info "$(php -v | head -n1)"
  info "$(nginx -v 2>&1)"
  info "Composer $(COMPOSER_ALLOW_SUPERUSER=1 php "$(command -v composer)" --version --no-ansi 2>/dev/null | awk '/Composer version/ {print $3}')"
  for s in nginx php8.4-fpm avahi-daemon cron; do
    info "$s : $(systemctl is-active "$s" || true)"
  done
  info "Empreinte SHA-256 de l'autorité locale : $(openssl x509 -noout -fingerprint -sha256 -in "$ETC/tls/ca.crt" | cut -d= -f2)"
  info "Empreinte SHA-1 (montrée par Windows) : $(openssl x509 -noout -fingerprint -sha1 -in "$ETC/tls/ca.crt" | cut -d= -f2)"
  date '+%d/%m/%Y %H:%M' > "$ETC/preparation-terminee"
  if [[ -f /var/run/reboot-required ]]; then
    attention "La mise à niveau demande un redémarrage : sudo reboot (avant la copie de l'application)."
  fi
  cat <<EOF

Le Pi est prêt. Suite (docs/installation-raspberry-pi.md) :
  1. Sur chaque appareil, installer l'autorité locale depuis http://$IP_PI/ (section 11).
  2. Sur le PC, dans Git Bash : bash deploy/pc/preparer-paquet.sh --installation
  3. Copier le CONTENU du dossier indiqué dans $APP_DIR (FileZilla, transfert binaire).
  4. Sur le Pi : sudo maisonnee-apres-copie
EOF
}

analyser_options() {
  local option
  for option in "$@"; do
    case $option in
      --essai) ESSAI=1 ;;
      --env-pc=*) ENV_PC=${option#--env-pc=} ;;
      -h|--aide)
        sed -n '2,13p' "$0"
        exit 0
        ;;
      *) erreur "Option inconnue : $option (voir --aide)." ;;
    esac
  done
}

main() {
  export LC_ALL=C.UTF-8 DEBIAN_FRONTEND=noninteractive
  analyser_options "$@"
  trap 'printf "\nERREUR à la ligne %s : %s\n" "$LINENO" "$BASH_COMMAND" >&2' ERR
  controles
  resume
  confirmer
  if (( ! ESSAI )); then
    exec > >(tee -a "$JOURNAL") 2>&1
    printf '\n--- Préparation du %s ---\n' "$(date '+%d/%m/%Y %H:%M')"
  fi
  etape_mise_a_niveau
  etape_paquets
  etape_php_defaut
  etape_reglages_php
  etape_ancien_web
  etape_nom
  etape_certificat
  etape_nginx
  etape_dossier
  etape_env
  etape_composer
  etape_taches
  etape_mises_a_jour_auto
  etape_pare_feu
  etape_commandes
  bilan
}

if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
  main "$@"
fi
