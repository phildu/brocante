#!/bin/bash
# ─────────────────────────────────────────────────────────────────────────────
# deploy-brocante.sh — Déploiement local vers OVH d'un commerce (marque blanche)
#
# Commerce déployé : --tenant <slug>, sinon variable TENANT. Les commerces locaux (LOCAL_ONLY_TENANTS) ne partent jamais.
# Identifiants FTP : .env.deploy.<slug> (ou .env.deploy pour petit-chalet).
# Seuls le code, la config de ce commerce (tenants/<slug>, assets/tenants/<slug>)
# et sa base sont envoyés ; un fichier .tenant indique au serveur quel commerce servir.
#
# Mode portail (--portail) : déploie TOUS les commerces et le portail de
# gestion dans un même dossier (ex. bricbrok.com, chaque commerce sur
# <slug>.bricbrok.com). Identifiants dans .env.deploy.portail :
#   FTP_SERVER, FTP_USER, FTP_PASS, FTP_PATH_FRONT (ex. /www/pre-bricbrok/ en préprod, /www/bricbrok/ en prod),
#   URL_FRONT (ex. https://bricbrok.com),
#   PORTAIL_USER, PORTAIL_PASSWORD (compte de connexion au portail en ligne).
#
# Usage :
#   ./deploy-brocante.sh --portail --dry-run  → essai à blanc : liste ce qui partirait, n'écrit rien
#   ./deploy-brocante.sh --portail            → portail + tous les commerces (bases non touchées)
#   ./deploy-brocante.sh --portail --with-db  → idem + envoie les bases locales (1er déploiement)
#   ./deploy-brocante.sh           → code uniquement (brocante.db JAMAIS touché,
#                                     pour ne pas écraser les commandes/données
#                                     réelles accumulées en ligne depuis le
#                                     dernier déploiement)
#   ./deploy-brocante.sh --tenant exemple-librairie → déploie un autre commerce
#   ./deploy-brocante.sh --with-db → envoie EN PLUS la base (brocante.db) telle quelle en
#                                     local, en écrasant celui du serveur.
#                                     À utiliser UNIQUEMENT pour le tout premier
#                                     déploiement (base vide côté serveur), ou
#                                     si vous voulez délibérément resynchroniser
#                                     le serveur depuis le local.
#
# Environnements (workflow local → preprod → prod, voir DEPLOIEMENT.md) :
#   --env preprod  (défaut) → fichiers d'accès inchangés : .env.deploy.portail, .env.deploy.<slug>, .env.deploy
#   --env prod              → .env.deploy.portail.prod, .env.deploy.<slug>.prod, .env.deploy.prod
#                             Garde-fous : arbre git propre, HEAD déjà déployé en préprod (tag preprod-*),
#                             serveur différent de la préprod, base JAMAIS envoyée (sauf --first-install),
#                             confirmation tapée « PROD » (ou --confirm-prod, voir DEPLOIEMENT.md). --skip-preprod-check = correctif urgent, à justifier.
#   Le script dépose .app-env sur le serveur (preprod|prod) ; en préprod, aussi un robots.txt « Disallow: / ».
#   Modèles des fichiers d'accès : deploy/env.preprod.example et deploy/env.prod.example.
#   Orchestration complète (pré-vol, sauvegarde, déploiement, vérification, tag) : scripts/release.sh.
#
# Prérequis : lftp installé (brew install lftp), .env.deploy rempli
# (même compte FTP OVH que louxor/electroboy80 — voir ces projets)
# ─────────────────────────────────────────────────────────────────────────────

set -e
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
cd "$SCRIPT_DIR"

# ── Couleurs ──────────────────────────────────────────────────────────────────
RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'
BLUE='\033[0;34m'; BOLD='\033[1m'; NC='\033[0m'

log()  { echo -e "${BLUE}▶${NC} $1"; }
ok()   { echo -e "${GREEN}✅${NC} $1"; }
warn() { echo -e "${YELLOW}⚠️ ${NC} $1"; }
err()  { echo -e "${RED}❌${NC} $1"; exit 1; }

# Exclusions : un motif --exclude-glob sans chemin (« plugin/ ») vaut pour tout dossier de ce nom, à toutes les profondeurs ;
# le prototype plugin/ de la racine est donc exclu par une expression ancrée (« ^plugin/ »), pour ne pas écarter
# packs/communication/assets/eb80/plugin/ (sources.js de l'éditeur).
# Documents Markdown de la racine (README.md, notes _*.md) : jamais en ligne (fonctionnement interne de la plateforme).
# Commerces d'essai purement locaux : jamais envoyés, quel que soit le mode (dossiers tenants/<slug>/ et assets/tenants/<slug>/).
LOCAL_ONLY_TENANTS="kllklmk zz-sandbox-revolut librairie-des-quais la-fripe-a-naty exemple-librairie _modele mes-livres petit-chalet"
# Code purement local (tests, outillage, notes Markdown du centre d'aide (aide/**/*.md : fiches de capture, README), pages de test), bases SQLite locales,
# sauvegardes *.bak-*, fichiers de développement (docs, phpunit, composer, dépendances de dev de vendor/) : jamais envoyé.
LOCAL_ONLY_EXCLUDES="--exclude '^tests/' --exclude '^scripts/' --exclude '^aide/.*\\.md\$' --exclude '^admin/sms-test\\.php\$' --exclude '^portail/journal-local\\.php\$' --exclude '^assets/autofeed/.*\\.lock\$' --exclude-glob '*.sqlite' --exclude-glob '*.bak-*' --exclude '^docs/' --exclude '^deploy/' --exclude '^\\.gitignore\$' --exclude '^\\.phpunit\\.result\\.cache\$' --exclude '^phpunit\\.xml\$' --exclude '^composer\\.(json|lock)\$' --exclude '^vendor/(bin|composer|phpunit|nikic|sebastian|phar-io|myclabs|staabm|theseer)/' --exclude '^vendor/autoload\\.php\$'"

WITH_DB=0
PORTAIL=0
DRY_RUN=0
DEPLOY_ENV="preprod"
FIRST_INSTALL=0
SKIP_PREPROD_CHECK=0
CONFIRM_PROD=0
TENANT="${TENANT:-petit-chalet}"
while [ $# -gt 0 ]; do
    case "$1" in
        --with-db) WITH_DB=1 ;;
        --portail) PORTAIL=1 ;;
        --dry-run) DRY_RUN=1 ;;
        --tenant) TENANT="$2"; shift ;;
        --env) DEPLOY_ENV="$2"; shift ;;
        --first-install) FIRST_INSTALL=1 ;;
        --skip-preprod-check) SKIP_PREPROD_CHECK=1 ;;
        --confirm-prod) CONFIRM_PROD=1 ;;
        *) err "Option inconnue : $1" ;;
    esac
    shift
done
case "$DEPLOY_ENV" in
    preprod|prod) ;;
    *) err "--env doit valoir preprod ou prod (reçu : $DEPLOY_ENV). Le local se teste sur *.test, il ne se déploie pas." ;;
esac
ENV_LABEL="$(printf '%s' "$DEPLOY_ENV" | tr '[:lower:]' '[:upper:]')"
# La base de la production n'est envoyée que par --first-install (1re installation, base vide côté serveur).
if [ "$DEPLOY_ENV" = "prod" ]; then
    [ "$WITH_DB" = "1" ] && err "--with-db est interdit en prod : il écraserait les commandes et données réelles. Première installation uniquement : --first-install."
    [ "$FIRST_INSTALL" = "1" ] && [ "$PORTAIL" = "1" ] && err "--first-install est inutile avec --portail : les bases absentes du serveur sont créées à la première visite (et l'envoi des bases locales y est exclu en prod)."
    [ "$FIRST_INSTALL" = "1" ] && WITH_DB=1
else
    [ "$FIRST_INSTALL" = "1" ] && err "--first-install ne concerne que --env prod (utilisez --with-db en préprod)."
fi
# Essai à blanc : mirror --dry-run liste les envois sans rien écrire ; put/mkdir/chmod sont retirés des scripts lftp.
DRY_FLAG=""
[ "$DRY_RUN" = "1" ] && DRY_FLAG="--dry-run"
[ "$DRY_RUN" = "1" ] && [ "$WITH_DB" = "1" ] && { echo "--dry-run et --with-db sont incompatibles" >&2; exit 1; }
lftp_run() {
    if [ "$DRY_RUN" = "1" ]; then
        lftp -c "$(printf '%s\n' "$1" | grep -vE '^[[:space:]]*(put|mkdir|chmod|rm|mv) ')"
    else
        lftp -c "$1"
    fi
}
[ -f "tenants/$TENANT/tenant.php" ] || err "Commerce introuvable : tenants/$TENANT/tenant.php"
# Un commerce d'essai local ne part jamais, même demandé explicitement avec --tenant (le mode --portail les écarte déjà).
for t in $LOCAL_ONLY_TENANTS; do
    [ "$TENANT" = "$t" ] && [ "$PORTAIL" = "0" ] && err "« $TENANT » est un commerce d'essai local (LOCAL_ONLY_TENANTS) : il n'est jamais déployé."
done
export TENANT

# Base et envoi des photos : lus dans la config du commerce.
DB_REL="$(php -r 'require "config.php"; echo substr(DB_PATH, strlen(__DIR__) + 1);')"
DEPLOY_UPLOADS="$(php -r 'require "config.php"; echo tenant("deploy_uploads") ? 1 : 0;')"

# ── Charger les credentials ───────────────────────────────────────────────────
# Fichier d'accès selon l'environnement. Préprod : noms historiques conservés. Prod : suffixe .prod.
env_file_for() {
    local env="$1" f
    if [ "$PORTAIL" = "1" ]; then
        f=".env.deploy.portail"
        [ "$env" = "prod" ] && f=".env.deploy.portail.prod"
    else
        f=".env.deploy.$TENANT"
        [ "$env" = "prod" ] && f=".env.deploy.$TENANT.prod"
        if [ ! -f "$f" ] && [ "$TENANT" = "petit-chalet" ]; then
            [ "$env" = "prod" ] && f=".env.deploy.prod" || f=".env.deploy"
        fi
    fi
    printf '%s' "$f"
}
ENV_FILE="$(env_file_for "$DEPLOY_ENV")"
if [ ! -f "$ENV_FILE" ]; then
    err "$ENV_FILE introuvable (environnement $DEPLOY_ENV). Modèle : deploy/env.$DEPLOY_ENV.example — voir DEPLOIEMENT.md."
fi
source "$ENV_FILE"

[ -z "$FTP_SERVER"     ] && err "FTP_SERVER manquant dans .env.deploy"
[ -z "$FTP_USER"       ] && err "FTP_USER manquant dans .env.deploy"
[ -z "$FTP_PASS"       ] && err "FTP_PASS manquant dans .env.deploy"
[ -z "$FTP_PATH_FRONT" ] && err "FTP_PATH_FRONT manquant dans .env.deploy"

command -v lftp >/dev/null 2>&1 || err "lftp non installé. Lance : brew install lftp"
if [ "$PORTAIL" = "1" ]; then
    [ -z "$PORTAIL_USER" ] && err "PORTAIL_USER manquant dans $ENV_FILE"
    [ ${#PORTAIL_PASSWORD} -lt 10 ] && err "PORTAIL_PASSWORD manquant ou trop court (10 caractères minimum) dans $ENV_FILE"
fi

# ── Garde-fous de la production ───────────────────────────────────────────────
if [ "$DEPLOY_ENV" = "prod" ]; then
    # 1. La prod ne doit jamais pointer sur le serveur/dossier de la préprod (fichier recopié par erreur).
    PREPROD_FILE="$(env_file_for preprod)"
    if [ -f "$PREPROD_FILE" ]; then
        PREPROD_TARGET="$( (source "$PREPROD_FILE" >/dev/null 2>&1; printf '%s|%s' "$FTP_SERVER" "$FTP_PATH_FRONT") )"
        [ "$PREPROD_TARGET" = "${FTP_SERVER}|${FTP_PATH_FRONT}" ] && err "$ENV_FILE vise le même serveur et le même dossier que $PREPROD_FILE : la prod doit avoir son propre dossier (FTP_PATH_FRONT)."
    fi
    # 2. Code versionné, arbre propre, et déjà passé par la préprod (tag preprod-* sur HEAD).
    if [ "$DRY_RUN" = "0" ]; then
        git rev-parse --git-dir >/dev/null 2>&1 || err "Déploiement en prod : dépôt git requis."
        [ -z "$(git status --porcelain --untracked-files=no)" ] || err "Déploiement en prod : fichiers suivis modifiés et non commités. Commitez d'abord."
        if [ "$SKIP_PREPROD_CHECK" = "1" ]; then
            warn "--skip-preprod-check : le contrôle « déjà en préprod » est ignoré (correctif urgent)."
        elif [ -z "$(git tag --points-at HEAD 'preprod-*')" ]; then
            err "HEAD ($(git rev-parse --short HEAD)) n'a pas été déployé en préprod (aucun tag preprod-* dessus). Déployez-le d'abord en préprod : scripts/release.sh preprod"
        fi
    fi
fi

# Fichier « accès interdit » déposé dans les dossiers sensibles du serveur.
DENY_FILE="$(mktemp)"
printf 'Require all denied\n' > "$DENY_FILE"
trap 'rm -f "$DENY_FILE"' EXIT

# Marqueur d'environnement lu par includes/app-env.php (.app-env) ; en préprod, robots.txt interdisant l'indexation.
APPENV_FILE="$(mktemp)"
printf '%s\n' "$DEPLOY_ENV" > "$APPENV_FILE"
ROBOTS_FILE=""
if [ "$DEPLOY_ENV" = "preprod" ]; then
    ROBOTS_FILE="$(mktemp)"
    printf 'User-agent: *\nDisallow: /\n' > "$ROBOTS_FILE"
fi
trap 'rm -f "$DENY_FILE" "$APPENV_FILE" "$ROBOTS_FILE"' EXIT
env_marker_cmds() {
    echo "put $APPENV_FILE -o ${FTP_PATH_FRONT}.app-env"
    [ -n "$ROBOTS_FILE" ] && echo "put $ROBOTS_FILE -o ${FTP_PATH_FRONT}robots.txt"
    return 0
}

echo ""
echo -e "${BOLD}════════════════════════════════════════════════${NC}"
[ "$DRY_RUN" = "1" ] && echo -e "${YELLOW}${BOLD}  ESSAI À BLANC (--dry-run) : rien ne sera écrit sur le serveur${NC}"
if [ "$PORTAIL" = "1" ]; then
    echo -e "${BOLD}  DÉPLOIEMENT ${ENV_LABEL} — OVH — portail + tous les commerces${NC}"
else
    echo -e "${BOLD}  DÉPLOIEMENT ${ENV_LABEL} — OVH — commerce : ${TENANT}${NC}"
fi
echo -e "${BOLD}  Front : ${URL_FRONT}${NC}"
if [ "$WITH_DB" = "1" ]; then
    echo -e "${YELLOW}  ⚠️  --with-db : ${DB_REL} du serveur va être ÉCRASÉ par la version locale${NC}"
else
    echo -e "${BLUE}  ${DB_REL} non touché sur le serveur (utilisez --with-db pour l'envoyer)${NC}"
fi
echo -e "${BOLD}════════════════════════════════════════════════${NC}"
echo ""

# Production : confirmation tapée au clavier (pas d'option pour la contourner).
if [ "$DEPLOY_ENV" = "prod" ] && [ "$DRY_RUN" = "0" ]; then
    echo -e "${RED}${BOLD}  PRODUCTION : ${URL_FRONT} — commit $(git rev-parse --short HEAD 2>/dev/null)${NC}"
    [ "$FIRST_INSTALL" = "1" ] && echo -e "${RED}${BOLD}  --first-install : la base du serveur sera ÉCRASÉE${NC}"
    if [ "$CONFIRM_PROD" = "1" ]; then
        # La confirmation est donnée par l'option : elle remplace la saisie « PROD » quand un humain a déjà validé
        # la commande exacte (carte d'approbation de l'application, règle « ask » sur release.sh prod).
        warn "--confirm-prod : confirmation donnée par l'option, sans saisie."
    else
        [ -t 0 ] || err "Confirmation impossible : la prod se déploie depuis un terminal interactif (ou avec --confirm-prod après validation humaine)."
        read -r -p "  Tapez PROD pour confirmer : " confirm_prod
        [ "$confirm_prod" = "PROD" ] || err "Confirmation refusée : rien n'a été envoyé."
    fi
    echo ""
fi

# ─────────────────────────────────────────────────────────────────────────────
# DÉPLOYER LE FRONTEND (PHP + SQLite)
# ─────────────────────────────────────────────────────────────────────────────
deploy_front() {
    log "Déploiement vers ${FTP_PATH_FRONT}..."

    local uploads_exclude=""
    [ "$DEPLOY_UPLOADS" = "1" ] || uploads_exclude="--exclude-glob uploads/"
    local tenant_file
    tenant_file="$(mktemp)"
    printf '%s\n' "$TENANT" > "$tenant_file"
    # Lecture des clés partagées d'un autre déploiement (SHARED_SECRETS_FROM=../brocs dans le fichier .env.deploy du commerce).
    local shared_link_cmd=""
    if [ -n "$SHARED_SECRETS_FROM" ]; then
        local shared_link
        shared_link="$(mktemp)"
        printf '%s\n' "$SHARED_SECRETS_FROM" > "$shared_link"
        shared_link_cmd="put $shared_link -o ${FTP_PATH_FRONT}.shared-secrets-from"
    fi

    lftp_run "
set ftp:ssl-allow yes
set ftp:ssl-force no
set net:timeout 30
set net:max-retries 3
set mirror:parallel-directories yes
open ftp://$FTP_USER:$FTP_PASS@$FTP_SERVER

mirror --reverse --no-perms --no-umask \
  --exclude-glob .git/ \
  --exclude-glob .github/ \
  --exclude-glob .claude/ \
  --exclude-glob modal/ \
  --exclude-glob LocalValetDriver.php \
  --exclude-glob .venv/ \
  --exclude-glob .secrets/ \
  --exclude-glob var/log/ \
  --exclude-glob uploads/import/ \
  --exclude-glob uploads/batch-import/ \
  --exclude-glob node_modules/ \
  --exclude-glob db-backup/ \
  --exclude '^backups/' \
  --exclude-glob '*.log' \
  --exclude-glob .env* \
  --exclude-glob config.local.php \
  --exclude-glob deploy-brocante.sh \
  --exclude '^plugin/' \
  --exclude-glob plugin-mediatheque.php \
  --exclude-glob .plugin_enabled \
  --exclude-glob '_*.md' \
  --exclude '^[^/]+\.md$' \
  --exclude '^[^/]+\.sql$' \
  --include '^schema\.sql$' \
  --exclude-glob '*.bak' \
  --exclude-glob '*.db' \
  --exclude-glob '*.db.bak-*' \
  --exclude-glob .DS_Store \
  --exclude-glob .tenant \
  --exclude-glob .app-env \
  --exclude-glob .shared-secrets-from \
  --exclude-glob portail/ \
  --exclude-glob accueil/ \
  --exclude-glob annuaire/ \
  --exclude-glob grand-bazar/ \
  --exclude-glob inscription/ \
  --exclude-glob galerie/ \
  --exclude-glob data/ \
  --exclude-glob tenants/ \
  --exclude-glob assets/tenants/ \
  $uploads_exclude \
  $LOCAL_ONLY_EXCLUDES $DRY_FLAG \
  --verbose \
  . ${FTP_PATH_FRONT}
mirror --reverse --no-perms --no-umask --exclude-glob *.sqlite --exclude-glob *.db --exclude-glob *.bak-* $DRY_FLAG --verbose tenants/$TENANT${FTP_PATH_FRONT}tenants/$TENANT
put tenants/.htaccess -o ${FTP_PATH_FRONT}tenants/.htaccess
$( [ -d "assets/tenants/$TENANT" ] && echo "mirror --reverse --no-perms --no-umask $DRY_FLAG --verbose assets/tenants/$TENANT ${FTP_PATH_FRONT}assets/tenants/$TENANT" )
put $tenant_file -o ${FTP_PATH_FRONT}.tenant
$(env_marker_cmds)
$shared_link_cmd
mkdir -p -f ${FTP_PATH_FRONT}.secrets
put $DENY_FILE -o ${FTP_PATH_FRONT}.secrets/.htaccess
mkdir -p -f ${FTP_PATH_FRONT}data
put $DENY_FILE -o ${FTP_PATH_FRONT}data/.htaccess

quit
" 2>&1 | grep -v "^$" | while read line; do
        echo -e "  ${BLUE}→${NC} $line"
    done

    # Permissions uploads/ et var/ (écriture nécessaire : photos, logs de génération)
    # — non bloquant : lftp continue même si chmod échoue (droits déjà bons par défaut sur OVH).
    lftp_run "
open ftp://$FTP_USER:$FTP_PASS@$FTP_SERVER
chmod 755 ${FTP_PATH_FRONT}uploads
chmod 755 ${FTP_PATH_FRONT}var
quit
" 2>/dev/null || true

    rm -f "$tenant_file"
    ok "Frontend déployé → ${URL_FRONT}"
}

# ─────────────────────────────────────────────────────────────────────────────
# DÉPLOYER LE PORTAIL (tous les commerces + portail/, compte de connexion)
# ─────────────────────────────────────────────────────────────────────────────
deploy_portail() {
    log "Déploiement du portail et de tous les commerces vers ${FTP_PATH_FRONT}..."

    local db_exclude="--exclude-glob data/ --exclude-glob *.db"
    # Fichiers envoyés (uploads/) : jamais en mode portail (chaque serveur garde les siens ; les essais locaux ne partent pas).
    # Commerces d'essai locaux (LOCAL_ONLY_TENANTS) : ni leur configuration, ni leurs ressources.
    local local_tenants_exclude=""
    for t in $LOCAL_ONLY_TENANTS; do local_tenants_exclude="$local_tenants_exclude --exclude-glob tenants/$t/ --exclude-glob assets/tenants/$t/ --exclude-glob data/$t.*"; done
    [ "$WITH_DB" = "1" ] && db_exclude=""
    local account_file
    account_file="$(mktemp)"
    PORTAIL_USER="$PORTAIL_USER" PORTAIL_PASSWORD="$PORTAIL_PASSWORD" php -r '
        echo json_encode(["user" => getenv("PORTAIL_USER"), "password_hash" => password_hash(getenv("PORTAIL_PASSWORD"), PASSWORD_DEFAULT)]);
    ' > "$account_file"

    lftp_run "
set ftp:ssl-allow yes
set ftp:ssl-force no
set net:timeout 30
set net:max-retries 3
set mirror:parallel-directories yes
open ftp://$FTP_USER:$FTP_PASS@$FTP_SERVER

mirror --reverse --no-perms --no-umask \
  --exclude-glob .git/ \
  --exclude-glob .github/ \
  --exclude-glob .claude/ \
  --exclude-glob modal/ \
  --exclude-glob LocalValetDriver.php \
  --exclude-glob .venv/ \
  --exclude-glob .secrets/ \
  --exclude-glob var/log/ \
  --exclude-glob uploads/import/ \
  --exclude-glob uploads/batch-import/ \
  --exclude-glob node_modules/ \
  --exclude-glob db-backup/ \
  --exclude '^backups/' \
  --exclude-glob data/backups/ \
  --exclude-glob '*.log' \
  --exclude-glob .env* \
  --exclude-glob config.local.php \
  --exclude-glob deploy-brocante.sh \
  --exclude '^plugin/' \
  --exclude-glob plugin-mediatheque.php \
  --exclude-glob .plugin_enabled \
  --exclude-glob '_*.md' \
  --exclude '^[^/]+\.md$' \
  --exclude-glob '*.bak' \
  --exclude-glob '*.db.bak-*' \
  --exclude-glob .DS_Store \
  --exclude-glob .tenant \
  --exclude-glob .app-env \
  --exclude-glob uploads/ \
  $local_tenants_exclude \
  $db_exclude \
  $LOCAL_ONLY_EXCLUDES $DRY_FLAG \
  --verbose \
  . ${FTP_PATH_FRONT}
mkdir -p -f ${FTP_PATH_FRONT}.secrets
put $account_file -o ${FTP_PATH_FRONT}.secrets/portail.json
put $DENY_FILE -o ${FTP_PATH_FRONT}.secrets/.htaccess
mkdir -p -f ${FTP_PATH_FRONT}data
put $DENY_FILE -o ${FTP_PATH_FRONT}data/.htaccess
put tenants/.htaccess -o ${FTP_PATH_FRONT}tenants/.htaccess
$(env_marker_cmds)

quit
" 2>&1 | grep -v "^$" | while read line; do
        echo -e "  ${BLUE}→${NC} $line"
    done

    lftp_run "
open ftp://$FTP_USER:$FTP_PASS@$FTP_SERVER
chmod 600 ${FTP_PATH_FRONT}.secrets/portail.json
chmod 755 ${FTP_PATH_FRONT}uploads
chmod 755 ${FTP_PATH_FRONT}data
chmod 755 ${FTP_PATH_FRONT}tenants
chmod 755 ${FTP_PATH_FRONT}assets/tenants
quit
" 2>/dev/null || true

    rm -f "$account_file"
    ok "Portail déployé → ${URL_FRONT}/portail/"
}

# ─────────────────────────────────────────────────────────────────────────────
# ENVOYER la base (uniquement avec --with-db — écrase la base du serveur)
# ─────────────────────────────────────────────────────────────────────────────
deploy_db() {
    [ ! -f "$DB_REL" ] && err "$DB_REL introuvable en local."
    warn "Envoi de $DB_REL — la base du serveur va être remplacée par celle-ci."
    lftp_run "
set ftp:ssl-allow yes
set ftp:ssl-force no
open ftp://$FTP_USER:$FTP_PASS@$FTP_SERVER
mkdir -p -f ${FTP_PATH_FRONT}$(dirname "$DB_REL")
put $DB_REL -o ${FTP_PATH_FRONT}$DB_REL
chmod 664 ${FTP_PATH_FRONT}$DB_REL
quit
" 2>/dev/null || true
    ok "$DB_REL envoyé → ${FTP_PATH_FRONT}$DB_REL"
}

# ─────────────────────────────────────────────────────────────────────────────
# ÉTAT GIT — simple avertissement. Le script ne commite et ne pousse plus rien :
# le dossier de travail contient aussi des essais locaux (uploads/, commerce
# kllklmk, prototype plugin/ et fichiers _*.md, exclus ci-dessus de l'envoi)
# qui ne doivent jamais partir dans un commit. Le commit du seul code se fait
# à la main ; il indique ce qui est en ligne.
# ─────────────────────────────────────────────────────────────────────────────
git_status_warning() {
    if ! git rev-parse --git-dir > /dev/null 2>&1; then return; fi
    local count
    count=$(git status --porcelain --untracked-files=no 2>/dev/null | wc -l | tr -d ' ')
    if [ "$count" = "0" ]; then
        log "Git : code envoyé = commit $(git rev-parse --short HEAD) ($(git rev-parse --abbrev-ref HEAD))"
    else
        warn "Git : $count fichier(s) suivi(s) modifié(s) et non commité(s) partent aussi en ligne — pensez au commit du code"
    fi
}

# ─────────────────────────────────────────────────────────────────────────────
# LANCEMENT
# ─────────────────────────────────────────────────────────────────────────────
START=$(date +%s)

git_status_warning
if [ "$PORTAIL" = "1" ]; then
    deploy_portail
else
    deploy_front
    [ "$WITH_DB" = "1" ] && deploy_db
fi
if [ "$DRY_RUN" = "1" ]; then
    echo ""
    echo -e "${YELLOW}${BOLD}Essai à blanc terminé : les lignes « put » ci-dessus sont les fichiers qui partiraient. Rien n'a été envoyé.${NC}"
    exit 0
fi

END=$(date +%s)
ELAPSED=$((END - START))

echo ""
echo -e "${GREEN}${BOLD}════════════════════════════════════════════════${NC}"
echo -e "${GREEN}${BOLD}  ✅ DÉPLOIEMENT TERMINÉ en ${ELAPSED}s${NC}"
echo -e "${GREEN}${BOLD}  🌐 Front : ${URL_FRONT}${NC}"
echo -e "${GREEN}${BOLD}════════════════════════════════════════════════${NC}"
echo ""
if [ "$PORTAIL" = "1" ]; then
    echo "Portail : ${URL_FRONT}/portail/ (identifiant ${PORTAIL_USER})"
    echo "Chaque commerce : ${URL_FRONT}/<identifiant>/ — aucun domaine ni sous-domaine à ajouter chez OVH"
    echo "  (seul ${URL_FRONT#*://} doit exister : Hébergement → Multisite, dossier racine ${FTP_PATH_FRONT#/}, SSL activé)."
    echo "Les bases absentes du serveur sont créées automatiquement à la première visite."
    echo ""
elif [ "$WITH_DB" = "0" ]; then
    echo -e "${YELLOW}Rappel : ${DB_REL} n'a pas été envoyé (défaut). Pour le tout premier${NC}"
    echo -e "${YELLOW}déploiement, relancez avec : ./deploy-brocante.sh --tenant ${TENANT} --with-db${NC}"
    echo ""
fi
echo "À vérifier côté serveur si ce n'est pas déjà fait :"
echo "  1. Le dossier ${FTP_PATH_FRONT} et son sous-dossier uploads/ sont inscriptibles"
echo "     par PHP (chmod 755 ou 775 selon l'hébergement)."
echo "  2. Clés Stripe/Gemini renseignées via Administration → Réglages Stripe,"
echo "     ou déposées à la main dans .secrets/ sur le serveur."
