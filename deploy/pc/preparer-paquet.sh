#!/usr/bin/env bash
# Maisonnée : prépare sur le PC (dans Git Bash) le dossier à copier sur le Raspberry Pi.
#
#   bash deploy/pc/preparer-paquet.sh --installation   première installation : code, base et tickets du PC
#   bash deploy/pc/preparer-paquet.sh --mise-a-jour    mise à jour : le code seulement (la référence est la base du Pi)
#
# Le dossier produit est var/deploiement/maisonnee-AAAAMMJJ-HHMM-<mode>/. Tout son contenu, fichiers
# commençant par un point compris, se copie dans /var/www/html du Pi ; ensuite : sudo maisonnee-apres-copie.
# Détail : docs/installation-raspberry-pi.md (sections 4 et 14). S'arrête à la première erreur.

set -Eeuo pipefail
export MSYS_NO_PATHCONV=1

RACINE=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
# Liste d'inclusion : rien d'autre ne part sur le Pi (ni tests, ni .env.local, ni node_modules, ni
# vendor : Composer l'installe sur le Pi).
DOSSIERS=(config migrations src templates translations)
FICHIERS=(composer.json composer.lock symfony.lock .env)
SECRETS=(APP_SECRET BANK_ENCRYPTION_KEY DOCUMENT_ENCRYPTION_KEY)
MODE=""
PAQUET=""
TERMINE=0

etape() { printf '\n=== %s ===\n' "$*"; }
info() { printf '      %s\n' "$*"; }
ok() { printf '  OK  %s\n' "$*"; }
attention() { printf '  !!  %s\n' "$*"; }
erreur() { printf '\nERREUR : %s\n' "$*" >&2; exit 1; }

# Un paquet inachevé est retiré, pour ne jamais être copié par erreur.
nettoyer() {
  if (( ! TERMINE )) && [[ -n $PAQUET && $PAQUET == var/deploiement/maisonnee-* && -d $RACINE/$PAQUET ]]; then
    rm -rf "${RACINE:?}/$PAQUET"
    printf 'Paquet inachevé retiré : %s\n' "$PAQUET" >&2
  fi
}

# Empreinte d'une variable de .env.local : 12 premiers caractères du SHA-256, guillemets retirés
# (même calcul que sur le Pi). La valeur elle-même n'est jamais affichée.
empreinte_variable() {
  local v
  v=$(grep -E "^$1=" .env.local | tail -n1 | cut -d= -f2- | tr -d "\"'\r\n" || true)
  if [[ -z $v ]]; then
    printf '(absente)'
  else
    printf '%s' "$v" | sha256sum | cut -c1-12
  fi
}

console() {
  php bin/console "$@" --no-interaction
}

controles() {
  etape "1. Contrôles"
  # Depuis PowerShell, « bash » lance WSL (C:\Windows\System32\bash.exe), où ni PHP ni npm du PC ne sont visibles.
  case $(uname -s) in
    MINGW*|MSYS*) ;;
    *) erreur "Ce script se lance dans Git Bash, pas dans WSL. Depuis PowerShell :
  & 'C:\Program Files\Git\bin\bash.exe' deploy/pc/preparer-paquet.sh ${MODE:+--$MODE}" ;;
  esac
  if [[ ! -f bin/console || ! -f composer.json || ! -f package.json ]]; then
    erreur "Ce script doit rester dans deploy/pc/ du dépôt Maisonnée ($RACINE)."
  fi
  local version processus
  version=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' || true)
  if [[ $version != 8.4 ]]; then erreur "PHP 8.4 attendu dans Git Bash, trouvé : ${version:-aucun}."; fi
  if ! command -v npm >/dev/null; then erreur "npm est introuvable."; fi
  ok "PHP 8.4 et npm présents"
  # Une compilation Encore en surveillance (encore dev --watch, dev-server) écraserait public/build
  # pendant ou après la compilation de production.
  processus=$(powershell.exe -NoProfile -NonInteractive -Command \
    "Get-CimInstance Win32_Process -Filter \"Name = 'node.exe'\" | ForEach-Object { \$_.CommandLine }" | tr -d '\r') \
    || erreur "Impossible de lister les processus node (powershell.exe)."
  if grep -qi 'encore' <<<"$processus"; then
    erreur "Encore tourne déjà (arrêtez-le, puis relancez) :
$(grep -i 'encore' <<<"$processus")"
  fi
  ok "Aucun processus Encore en cours"
  if [[ ! -f .env.local ]]; then erreur ".env.local est introuvable à la racine du dépôt."; fi
  local cle
  for cle in "${SECRETS[@]}"; do
    if [[ $(empreinte_variable "$cle") == '(absente)' ]]; then erreur "$cle n'a pas de valeur dans .env.local."; fi
  done
  ok ".env.local présent, avec les 3 secrets (aucune valeur affichée)"
}

compiler() {
  etape "2. Compilation du front (npm run build)"
  local repere
  repere=$(mktemp)
  npm run build
  if [[ ! public/build/manifest.json -nt $repere || ! -f public/build/entrypoints.json ]]; then
    rm -f "$repere"
    erreur "public/build/manifest.json n'a pas été réécrit par la compilation."
  fi
  rm -f "$repere"
  ok "public/build compilé en production"
}

preparer_base() {
  etape "3. Base du PC (installation seulement)"
  local sortie a_chiffrer reponse
  info "Sauvegarde de sécurité de la base du PC, avant tout :"
  console app:backup:database --dir=var/deploiement/sauvegardes-pc
  # Pièces jointes de la Banque encore en clair : chiffrées avant de quitter le PC.
  sortie=$(console app:bank:encrypt-attachments --dry-run)
  a_chiffrer=$(sed -n 's/^Essai : \([0-9][0-9]*\) .*/\1/p' <<<"$sortie")
  if [[ -z $a_chiffrer ]]; then erreur "Résultat inattendu de app:bank:encrypt-attachments --dry-run : $sortie"; fi
  info "$sortie"
  if (( a_chiffrer > 0 )); then
    printf '\nTapez OUI pour chiffrer ces %s pièce(s) jointe(s) dans la base du PC (sauvegarde faite ci-dessus) : ' "$a_chiffrer"
    read -r reponse
    if [[ $reponse != OUI ]]; then erreur "Abandon : rien n'a été chiffré, aucun paquet n'est produit."; fi
    console app:bank:encrypt-attachments
    sortie=$(console app:bank:encrypt-attachments --dry-run)
    if [[ $(sed -n 's/^Essai : \([0-9][0-9]*\) .*/\1/p' <<<"$sortie") != 0 ]]; then
      erreur "Des pièces jointes restent en clair : $sortie"
    fi
    ok "Pièces jointes de la Banque chiffrées : $sortie"
  else
    ok "Aucune pièce jointe de la Banque à chiffrer"
  fi
  # Copie cohérente de la base (VACUUM INTO) et des fichiers des tickets, dans le paquet.
  console app:backup:database --dir="$PAQUET/bdd"
  local copies=("$PAQUET"/bdd/data-*.db)
  if (( ${#copies[@]} != 1 )) || [[ ! -f ${copies[0]} ]]; then erreur "La copie de la base est introuvable dans $PAQUET/bdd."; fi
  mv "${copies[0]}" "$PAQUET/bdd/data.db"
  local integrite
  integrite=$(php -r '$base = new PDO("sqlite:" . $argv[1]); echo $base->query("PRAGMA integrity_check")->fetchColumn();' "$PAQUET/bdd/data.db")
  if [[ $integrite != ok ]]; then erreur "Contrôle d'intégrité de la copie de la base : $integrite"; fi
  ok "Base copiée dans le paquet (bdd/data.db, intègre) avec $(find "$PAQUET/bdd/tickets" -type f 2>/dev/null | wc -l) fichier(s) de tickets"
}

assembler() {
  etape "$( [[ $MODE == installation ]] && echo 4 || echo 3 ). Code"
  local d f e
  mkdir -p "$PAQUET/bin" "$PAQUET/public"
  cp bin/console "$PAQUET/bin/console"
  for d in "${DOSSIERS[@]}"; do cp -R "$d" "$PAQUET/$d"; done
  for f in "${FICHIERS[@]}"; do cp "$f" "$PAQUET/$f"; done
  # public/ sans public/bundles, refait sur le Pi par Composer.
  shopt -s dotglob nullglob
  for e in public/*; do
    if [[ $(basename "$e") != bundles ]]; then cp -R "$e" "$PAQUET/public/"; fi
  done
  shopt -u dotglob nullglob
  ok "Code copié : bin/console, ${DOSSIERS[*]}, public (avec build), ${FICHIERS[*]}"
}

decrire() {
  local entrees=() e nombre
  for e in bin config migrations public src templates translations bdd "${FICHIERS[@]}"; do
    if [[ -e $PAQUET/$e ]]; then entrees+=("$e"); fi
  done
  # Empreinte de chaque fichier : le Pi vérifie que la copie est complète et identique, et met de côté
  # les fichiers d'une version précédente qui ne font plus partie du code.
  (cd "$PAQUET" && find "${entrees[@]}" -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum) \
    | sed -E 's/^([0-9a-f]{64}) \*/\1  /' > "$PAQUET/.maisonnee-empreintes"
  nombre=$(grep -c . "$PAQUET/.maisonnee-empreintes")
  {
    printf 'nom=%s\n' "$(basename "$PAQUET")"
    printf 'mode=%s\n' "$MODE"
    printf 'date=%s\n' "$(date '+%d/%m/%Y %H:%M')"
    printf 'commit=%s\n' "$(git rev-parse --short HEAD 2>/dev/null || echo inconnu)"
    printf 'modifications_non_commitees=%s\n' "$( [[ -n $(git status --porcelain 2>/dev/null | head -n1) ]] && echo oui || echo non )"
    printf 'fichiers=%s\n' "$nombre"
  } > "$PAQUET/.maisonnee-paquet"
  ok "Description du paquet : $nombre fichiers et leurs empreintes"
}

bilan() {
  local chemin cle
  chemin=$(cygpath -w "$RACINE/$PAQUET" 2>/dev/null || echo "$RACINE/$PAQUET")
  etape "Paquet prêt"
  info "$chemin ($(du -sh "$PAQUET" | cut -f1))"
  info "Empreintes des clés du PC, à comparer avec celles qu'affiche le Pi :"
  for cle in "${SECRETS[@]}"; do
    info "$cle $(empreinte_variable "$cle")"
  done
  if [[ $MODE == installation ]]; then
    cat <<EOF

Première installation (docs/installation-raspberry-pi.md) :
  1. Le Pi doit être préparé (section 2 : preparer-pi.sh, avec le .env.local du PC).
  2. FileZilla, en transfert BINAIRE : copier tout le CONTENU du dossier ci-dessus dans /var/www/html
     (fichiers commençant par un point compris : .env, .maisonnee-paquet, .maisonnee-empreintes).
  3. Sur le Pi : sudo maisonnee-apres-copie
  4. À partir de maintenant, n'utilisez plus l'application du PC : la base de référence est celle du Pi.
     Toute saisie faite ici après ce paquet ne sera pas sur le Pi.
EOF
  else
    cat <<EOF

Mise à jour (docs/installation-raspberry-pi.md, section 14) :
  1. Sur le Pi : sudo maisonnee-apres-copie --pause
  2. FileZilla, en transfert BINAIRE : copier tout le CONTENU du dossier ci-dessus dans /var/www/html,
     en écrasant les fichiers existants (fichiers commençant par un point compris).
  3. Sur le Pi : sudo maisonnee-apres-copie
EOF
  fi
}

main() {
  local option
  for option in "$@"; do
    case $option in
      --installation) MODE=installation ;;
      --mise-a-jour) MODE=mise-a-jour ;;
      -h|--aide) sed -n '2,9p' "$0"; exit 0 ;;
      *) erreur "Option inconnue : $option (voir --aide)." ;;
    esac
  done
  if [[ -z $MODE ]]; then erreur "Précisez --installation ou --mise-a-jour (voir --aide)."; fi
  cd "$RACINE"
  trap 'printf "\nERREUR à la ligne %s : %s\n" "$LINENO" "$BASH_COMMAND" >&2' ERR
  trap nettoyer EXIT
  PAQUET=var/deploiement/maisonnee-$(date +%Y%m%d-%H%M)-$MODE
  if [[ -e $PAQUET ]]; then erreur "$PAQUET existe déjà : attendez une minute ou retirez-le."; fi
  controles
  compiler
  mkdir -p "$PAQUET"
  if [[ $MODE == installation ]]; then
    preparer_base
  fi
  assembler
  decrire
  TERMINE=1
  bilan
}

if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
  main "$@"
fi
