#!/bin/sh

set -eu

case "${COMPOSE_PROJECT_NAME:-}" in
    *-ci-*|*-smoke-*) ;;
    *)
        echo "Le smoke test refuse un projet Compose non dédié (suffixe -ci- ou -smoke- requis)." >&2
        exit 2
        ;;
esac

compose() {
    if [ "${USE_RELEASE_IMAGES:-0}" = "1" ]; then
        docker compose -f compose.yaml -f compose.prod.yaml -f compose.release.yaml "$@"
    else
        docker compose -f compose.yaml -f compose.prod.yaml "$@"
    fi
}

lire_variable_env() {
    variable=$1
    fichier=${2:-.env}
    valeur=$(sed -n "s/^${variable}=//p" "$fichier" | tail -n 1)
    if [ -z "$valeur" ] && [ "$fichier" = ".env" ]; then
        valeur=$(sed -n "s/^${variable}=//p" .env.example | tail -n 1)
    fi
    printf '%s\n' "$valeur"
}

: "${APP_SECRET:=$(lire_variable_env APP_SECRET)}"
: "${POSTGRES_USER:=$(lire_variable_env POSTGRES_USER)}"
: "${POSTGRES_DB:=$(lire_variable_env POSTGRES_DB)}"
: "${POSTGRES_APP_USER:=$(lire_variable_env POSTGRES_APP_USER)}"
: "${POSTGRES_MIGRATOR_USER:=$(lire_variable_env POSTGRES_MIGRATOR_USER)}"
: "${POSTGRES_BACKUP_USER:=$(lire_variable_env POSTGRES_BACKUP_USER)}"
: "${POSTGRES_ADMIN_USER:=$(lire_variable_env POSTGRES_ADMIN_USER)}"
: "${POSTGRES_HEALTHCHECK_USER:=$(lire_variable_env POSTGRES_HEALTHCHECK_USER)}"
: "${POSTGRES_USER:?POSTGRES_USER doit etre renseigne pour le smoke test}"
: "${POSTGRES_DB:?POSTGRES_DB doit etre renseigne pour le smoke test}"
: "${POSTGRES_APP_USER:?POSTGRES_APP_USER doit etre renseigne pour le smoke test}"
: "${POSTGRES_MIGRATOR_USER:?POSTGRES_MIGRATOR_USER doit etre renseigne pour le smoke test}"
: "${POSTGRES_BACKUP_USER:?POSTGRES_BACKUP_USER doit etre renseigne pour le smoke test}"
: "${POSTGRES_ADMIN_USER:?POSTGRES_ADMIN_USER doit etre renseigne pour le smoke test}"
: "${POSTGRES_HEALTHCHECK_USER:?POSTGRES_HEALTHCHECK_USER doit etre renseigne pour le smoke test}"
: "${APP_SECRET:?APP_SECRET doit etre renseigne pour le smoke test}"
: "${POSTGRES_PASSWORD:?POSTGRES_PASSWORD doit etre renseigne pour le smoke test}"
: "${POSTGRES_APP_PASSWORD:?POSTGRES_APP_PASSWORD doit etre renseigne pour le smoke test}"
: "${POSTGRES_MIGRATOR_PASSWORD:?POSTGRES_MIGRATOR_PASSWORD doit etre renseigne pour le smoke test}"
: "${POSTGRES_BACKUP_PASSWORD:?POSTGRES_BACKUP_PASSWORD doit etre renseigne pour le smoke test}"
: "${POSTGRES_ADMIN_PASSWORD:?POSTGRES_ADMIN_PASSWORD doit etre renseigne pour le smoke test}"
: "${POSTGRES_HEALTHCHECK_PASSWORD:?POSTGRES_HEALTHCHECK_PASSWORD doit etre renseigne pour le smoke test}"
export POSTGRES_USER POSTGRES_DB POSTGRES_PASSWORD
export POSTGRES_APP_USER POSTGRES_APP_PASSWORD
export POSTGRES_MIGRATOR_USER POSTGRES_MIGRATOR_PASSWORD
export POSTGRES_BACKUP_USER POSTGRES_BACKUP_PASSWORD
export POSTGRES_ADMIN_USER POSTGRES_ADMIN_PASSWORD
export POSTGRES_HEALTHCHECK_USER POSTGRES_HEALTHCHECK_PASSWORD
export APP_SECRET

for role in \
    "$POSTGRES_USER" \
    "$POSTGRES_APP_USER" \
    "$POSTGRES_MIGRATOR_USER" \
    "$POSTGRES_BACKUP_USER" \
    "$POSTGRES_ADMIN_USER" \
    "$POSTGRES_HEALTHCHECK_USER"; do
    case "$role" in
        ''|*[!a-zA-Z0-9_]*)
            echo "Nom de rôle PostgreSQL invalide pour le smoke test : $role" >&2
            exit 2
            ;;
    esac
done

for commande in docker jq; do
    if ! command -v "$commande" >/dev/null 2>&1; then
        echo "Commande requise absente : ${commande}" >&2
        exit 1
    fi
done

repertoire_temporaire=$(mktemp -d)
export BACKUP_AGE_RECIPIENT=age1configuration-temporaire-remplacee-avant-sauvegarde

nettoyer() {
    statut=$?
    trap - EXIT INT TERM
    if [ "$statut" -ne 0 ]; then
        compose ps >&2 || true
        compose logs --no-color --tail=200 database php nginx maintenance backup >&2 || true
    fi
    compose down --volumes --remove-orphans >/dev/null 2>&1 || true
    rm -rf "$repertoire_temporaire"
    exit "$statut"
}
trap nettoyer EXIT INT TERM

assert_container_hardened() {
    service=$1
    expected_user=$2
    expected_memory=$3
    expected_nano_cpus=$4
    expected_pids=$5
    container_id=$(compose ps --quiet --all "$service")

    test -n "$container_id"
    test "$(docker inspect --format '{{.Config.User}}' "$container_id")" = "$expected_user"
    test "$(docker inspect --format '{{.HostConfig.ReadonlyRootfs}}' "$container_id")" = "true"
    docker inspect --format '{{json .HostConfig.CapDrop}}' "$container_id" | grep -q 'ALL'
    docker inspect --format '{{json .HostConfig.SecurityOpt}}' "$container_id" | grep -q 'no-new-privileges:true'
    test "$(docker inspect --format '{{.HostConfig.Memory}}' "$container_id")" = "$expected_memory"
    test "$(docker inspect --format '{{.HostConfig.NanoCpus}}' "$container_id")" = "$expected_nano_cpus"
    test "$(docker inspect --format '{{.HostConfig.PidsLimit}}' "$container_id")" = "$expected_pids"
}

export BACKUP_DIR="${BACKUP_DIR:-$repertoire_temporaire/backups}"
mkdir -p "$BACKUP_DIR"
chmod 0777 "$BACKUP_DIR"

compose config --quiet
if [ "${USE_RELEASE_IMAGES:-0}" = "1" ]; then
    compose --profile backup pull php nginx database liquibase backup
else
    compose --profile backup build php nginx database liquibase backup
fi

fichier_identite="$repertoire_temporaire/identity.txt"
backup_image=${SMOKE_BACKUP_IMAGE:-scout-market-backup:${APP_IMAGE_TAG:-local}}
postgres_image=${SMOKE_POSTGRES_IMAGE:-scout-market-postgres-production:${APP_IMAGE_TAG:-local}}
docker run --rm --user root --entrypoint age-keygen \
    "$backup_image" >"$fichier_identite"
BACKUP_AGE_RECIPIENT=$(docker run --rm --user root \
    --volume "$fichier_identite:/run/identity.txt:ro" \
    --entrypoint age-keygen "$backup_image" \
    -y /run/identity.txt)
export BACKUP_AGE_RECIPIENT

compose up --detach --wait --wait-timeout 60 database
compose --profile tools run --rm \
    --env LIQUIBASE_COMMAND_USERNAME="$POSTGRES_USER" \
    --env LIQUIBASE_COMMAND_PASSWORD="$POSTGRES_PASSWORD" \
    liquibase update
compose exec --no-TTY database scout-market-harden-roles prepare
compose --profile tools run --rm liquibase update
compose exec --no-TTY database sh -ec '
    observabilite=$(PGPASSWORD="$POSTGRES_ADMIN_PASSWORD" psql --host=127.0.0.1 \
        --username="$POSTGRES_ADMIN_USER" --dbname="$POSTGRES_DB" \
        --tuples-only --no-align --set=ON_ERROR_STOP=1 \
        --command="SELECT
            current_setting('\''shared_preload_libraries'\'') LIKE '\''%pg_stat_statements%'\'',
            EXISTS (SELECT 1 FROM pg_extension WHERE extname = '\''pg_stat_statements'\''),
            (SELECT count(*) >= 0 FROM pg_stat_statements)")
    test "$observabilite" = "t|t|t"

    index_count=$(PGPASSWORD="$POSTGRES_ADMIN_PASSWORD" psql --host=127.0.0.1 \
        --username="$POSTGRES_ADMIN_USER" --dbname="$POSTGRES_DB" \
        --tuples-only --no-align --set=ON_ERROR_STOP=1 \
        --command="SELECT count(*) FROM pg_indexes
            WHERE schemaname = '\''scout_market'\''
              AND indexname IN (
                '\''idx_recette_denree_recette_ordre'\'',
                '\''idx_recette_denree_denree_recette'\'',
                '\''idx_menu_denree_menu_ordre'\'',
                '\''idx_menu_denree_denree_menu_ordre'\'',
                '\''idx_mouvement_ligne_denree_mouvement'\'',
                '\''idx_groupe_grille_nom_actif'\''
              )")
    test "$index_count" = "6"
'
compose exec --no-TTY database sh -ec '
    PGPASSWORD="$POSTGRES_ADMIN_PASSWORD" psql --host=127.0.0.1 \
        --username="$POSTGRES_ADMIN_USER" --dbname="$POSTGRES_DB" \
        --set=ON_ERROR_STOP=1
' < database/performance/top_requetes.sql >/dev/null
compose exec --no-TTY database sh -ec '
    admin=$(PGPASSWORD="$POSTGRES_ADMIN_PASSWORD" psql --host=127.0.0.1 \
        --username="$POSTGRES_ADMIN_USER" --dbname="$POSTGRES_DB" \
        --tuples-only --no-align --set=ON_ERROR_STOP=1 \
        --command="SELECT
            rolsuper,
            rolcanlogin
            FROM pg_roles WHERE rolname = current_user")
    health=$(PGPASSWORD="$POSTGRES_HEALTHCHECK_PASSWORD" psql --host=127.0.0.1 \
        --username="$POSTGRES_HEALTHCHECK_USER" --dbname="$POSTGRES_DB" \
        --tuples-only --no-align --set=ON_ERROR_STOP=1 \
        --command="SELECT
            1,
            NOT rolsuper,
            NOT rolinherit,
            rolconnlimit = 3
            FROM pg_roles WHERE rolname = current_user")
    test "$admin" = "t|t"
    test "$health" = "1|t|t|t"
    if PGPASSWORD="$POSTGRES_HEALTHCHECK_PASSWORD" psql --host=127.0.0.1 \
        --username="$POSTGRES_HEALTHCHECK_USER" --dbname="$POSTGRES_DB" \
        --set=ON_ERROR_STOP=1 \
        --command="SELECT 1 FROM scout_market.utilisateur LIMIT 1" \
        >/dev/null 2>&1; then
        echo "Le rôle de contrôle de santé peut lire une table applicative." >&2
        exit 1
    fi
'
compose exec --no-TTY database sh -ec '
    resultat=$(PGPASSWORD="$POSTGRES_PASSWORD" psql --host=127.0.0.1 \
        --username="$POSTGRES_USER" --dbname="$POSTGRES_DB" \
        --tuples-only --no-align --set=ON_ERROR_STOP=1 \
        --command="SELECT
            count(*) FILTER (WHERE email = '\''saisie-consommation@scout-market.local'\''),
            count(*) FILTER (WHERE email = '\''admin@scout-market.local'\'')
            FROM scout_market.utilisateur")
    test "$resultat" = "1|0"
'
compose exec --no-TTY database sh -ec '
    PGPASSWORD="$POSTGRES_MIGRATOR_PASSWORD" psql --host=127.0.0.1 \
        --username="$POSTGRES_MIGRATOR_USER" --dbname="$POSTGRES_DB" \
        --set=ON_ERROR_STOP=1 \
        --command="CREATE TABLE scout_market.ci_migrator_privilege_check (id integer); DROP TABLE scout_market.ci_migrator_privilege_check"
'
compose up --detach --wait --wait-timeout 60 php nginx

database_container=$(compose ps --quiet database)
php_container=$(compose ps --quiet php)
nginx_container=$(compose ps --quiet nginx)
test "$(docker inspect --format '{{.State.Health.Status}}' "$database_container")" = healthy
test "$(docker inspect --format '{{.State.Health.Status}}' "$php_container")" = healthy
test "$(docker inspect --format '{{.State.Health.Status}}' "$nginx_container")" = healthy
if docker inspect --format '{{json .HostConfig.PortBindings}}' "$database_container" \
    | grep -q '"HostPort"'; then
    echo "Le port PostgreSQL ne doit pas être publié en production." >&2
    exit 1
fi
docker inspect --format '{{json .HostConfig.PortBindings}}' "$nginx_container" \
    | grep -q '"HostIp":"127.0.0.1"'

curl --fail --silent --show-error --retry 30 --retry-delay 2 --retry-all-errors \
    --output /dev/null \
    "http://127.0.0.1:${NGINX_HOST_PORT:-8080}/login"

entetes_connexion=$(curl --silent --show-error --dump-header - --output /dev/null \
    "http://127.0.0.1:${NGINX_HOST_PORT:-8080}/login" | tr -d '\r')
printf '%s\n' "$entetes_connexion" | grep -Eiq '^Cross-Origin-Opener-Policy:[[:space:]]*same-origin$'
printf '%s\n' "$entetes_connexion" | grep -Eiq '^Cross-Origin-Resource-Policy:[[:space:]]*same-origin$'
printf '%s\n' "$entetes_connexion" | grep -Eiq '^X-Permitted-Cross-Domain-Policies:[[:space:]]*none$'

for route_sensible in \
    /reinitialiser-mot-de-passe/0000000000000000000000000000000000000000000000000000000000000000 \
    /distribution/0000000000000000000000000000000000000000000000000000000000000000 \
    /distribution/00000000-0000-0000-0000-000000000000; do
    entetes_sensibles=$(curl --silent --show-error --dump-header - --output /dev/null \
        "http://127.0.0.1:${NGINX_HOST_PORT:-8080}${route_sensible}" | tr -d '\r')
    printf '%s\n' "$entetes_sensibles" | grep -Eiq '^Cache-Control:[[:space:]]*no-store$'
    printf '%s\n' "$entetes_sensibles" | grep -Eiq '^Referrer-Policy:[[:space:]]*no-referrer$'
done

test "$(curl --silent --output /dev/null --write-out '%{http_code}' \
    --header 'Host: attaquant.example' \
    "http://127.0.0.1:${NGINX_HOST_PORT:-8080}/login")" = "400"
test "$(curl --silent --output /dev/null --write-out '%{http_code}' \
    --header 'Host: attaquant.example' \
    --header 'X-Forwarded-Host: localhost' \
    "http://127.0.0.1:${NGINX_HOST_PORT:-8080}/login")" = "400"

compose exec --no-TTY php php bin/console about --env=prod --no-debug
compose exec --no-TTY php php bin/console cache:warmup --env=prod --no-debug
compose exec --no-TTY php php bin/console dbal:run-sql \
    "SELECT current_database(), current_user, current_schema()"

compose --profile backup --profile maintenance --profile tools create maintenance backup liquibase
assert_container_hardened php www-data 536870912 1000000000 128
assert_container_hardened nginx nginx 134217728 500000000 64
assert_container_hardened database postgres 1073741824 2000000000 256
assert_container_hardened maintenance www-data 268435456 500000000 64
test "$(docker inspect --format '{{.HostConfig.RestartPolicy.Name}}' "$(compose ps --quiet --all maintenance)")" = "no"
assert_container_hardened backup postgres 536870912 1000000000 128
test "$(docker inspect --format '{{.HostConfig.RestartPolicy.Name}}' "$(compose --profile backup ps --quiet --all backup)")" = "no"
assert_container_hardened liquibase liquibase 536870912 1000000000 128

compose exec --no-TTY database sh -ec '
    hba_file=$(PGPASSWORD="$POSTGRES_PASSWORD" psql --host=127.0.0.1 \
        --username="$POSTGRES_USER" --dbname="$POSTGRES_DB" \
        --tuples-only --no-align --command="SHOW hba_file")
    if grep -Ev "^[[:space:]]*(#|$)" "$hba_file" | grep -q "[[:space:]]trust\([[:space:]]\|$\)"; then
        echo "Une règle trust subsiste dans pg_hba.conf." >&2
        exit 1
    fi
    grep -Ev "^[[:space:]]*(#|$)" "$hba_file" | grep -q "scram-sha-256"
    grep -Ev "^[[:space:]]*(#|$)" "$hba_file" | grep -Eq "host[[:space:]]+${POSTGRES_DB}[[:space:]]+${POSTGRES_APP_USER}[[:space:]]+172[.]30[.]0[.]0/16[[:space:]]+scram-sha-256"
    grep -Ev "^[[:space:]]*(#|$)" "$hba_file" | grep -Eq "host[[:space:]]+${POSTGRES_DB}[[:space:]]+${POSTGRES_MIGRATOR_USER}[[:space:]]+172[.]30[.]0[.]0/16[[:space:]]+scram-sha-256"
    grep -Ev "^[[:space:]]*(#|$)" "$hba_file" | grep -Eq "host[[:space:]]+${POSTGRES_DB}[[:space:]]+${POSTGRES_BACKUP_USER}[[:space:]]+172[.]30[.]0[.]0/16[[:space:]]+scram-sha-256"
    grep -Ev "^[[:space:]]*(#|$)" "$hba_file" | grep -Eq "host[[:space:]]+all[[:space:]]+${POSTGRES_ADMIN_USER}[[:space:]]+172[.]30[.]0[.]0/16[[:space:]]+scram-sha-256"
    grep -Ev "^[[:space:]]*(#|$)" "$hba_file" | grep -Eq "host[[:space:]]+all[[:space:]]+${POSTGRES_HEALTHCHECK_USER}[[:space:]]+172[.]30[.]0[.]0/16[[:space:]]+scram-sha-256"
    grep -Ev "^[[:space:]]*(#|$)" "$hba_file" | grep -Eq "host[[:space:]]+all[[:space:]]+all[[:space:]]+0[.]0[.]0[.]0/0[[:space:]]+reject"

    app=$(PGPASSWORD="$POSTGRES_APP_PASSWORD" psql --host=127.0.0.1 --username="$POSTGRES_APP_USER" --dbname="$POSTGRES_DB" \
        --tuples-only --no-align --set=ON_ERROR_STOP=1 \
        --command="SELECT
            has_schema_privilege(current_user, '"'"'scout_market'"'"', '"'"'USAGE'"'"'),
            NOT has_schema_privilege(current_user, '"'"'scout_market'"'"', '"'"'CREATE'"'"'),
            has_table_privilege(current_user, '"'"'scout_market.utilisateur'"'"', '"'"'SELECT'"'"')")
    migrator=$(PGPASSWORD="$POSTGRES_MIGRATOR_PASSWORD" psql --host=127.0.0.1 --username="$POSTGRES_MIGRATOR_USER" --dbname="$POSTGRES_DB" \
        --tuples-only --no-align --set=ON_ERROR_STOP=1 \
        --command="SELECT has_schema_privilege(current_user, '"'"'scout_market'"'"', '"'"'CREATE'"'"')")
    backup=$(PGPASSWORD="$POSTGRES_BACKUP_PASSWORD" psql --host=127.0.0.1 --username="$POSTGRES_BACKUP_USER" --dbname="$POSTGRES_DB" \
        --tuples-only --no-align --set=ON_ERROR_STOP=1 \
        --command="SELECT
            has_table_privilege(current_user, '"'"'scout_market.utilisateur'"'"', '"'"'SELECT'"'"'),
            NOT has_table_privilege(current_user, '"'"'scout_market.utilisateur'"'"', '"'"'INSERT'"'"')")
    test "$app" = "t|t|t"
    test "$migrator" = "t"
    test "$backup" = "t|t"
'

compose exec --no-TTY --env PGPASSWORD="$POSTGRES_PASSWORD" database \
    psql --host=127.0.0.1 --username="$POSTGRES_USER" --dbname="$POSTGRES_DB" \
    --set=ON_ERROR_STOP=1 \
    --command="CREATE ROLE role_interdit LOGIN PASSWORD 'mot-de-passe'"
network_name=$(compose config --format json | jq -er '.networks.scout_market.name')
if docker run --rm --network "$network_name" \
    --entrypoint psql "$postgres_image" \
    "postgresql://role_interdit:mot-de-passe@database:5432/${POSTGRES_DB}" \
    --command='SELECT 1'; then
    echo "Le HBA accepte un rôle PostgreSQL non autorisé." >&2
    exit 1
fi

backup_output=$(compose --profile backup run --rm backup)
printf '%s\n' "$backup_output" | grep -q '"event":"backup_started"'
printf '%s\n' "$backup_output" | grep -q '"event":"backup_succeeded"'
archive_base=$(find "$BACKUP_DIR" -type f -name 'scout-market-*.dump.age' -size +0c -print -quit)
test -n "$archive_base"
if find "$BACKUP_DIR" -type f \
    \( -name '*.dump' -o -name '*.tmp' \) -print -quit | grep -q .; then
    echo "Un fichier de sauvegarde en clair ou temporaire subsiste." >&2
    exit 1
fi

compose run --rm --no-deps \
    --env BACKUP_AGE_IDENTITY_FILE=/run/identity.txt \
    --env POSTGRES_USER="$POSTGRES_ADMIN_USER" \
    --env POSTGRES_DB="$POSTGRES_DB" \
    --env PGPASSWORD="$POSTGRES_ADMIN_PASSWORD" \
    --env RESTORE_DATABASE_NAME="${POSTGRES_DB}_production_restore_check" \
    --volume "$fichier_identite:/run/identity.txt:ro" \
    --entrypoint /usr/local/bin/scout-market-verify-backup \
    backup "/backups/$(basename "$archive_base")"

compose exec --no-TTY database sh -ec '
    PGPASSWORD="$POSTGRES_APP_PASSWORD" psql --host=127.0.0.1 \
        --username="$POSTGRES_APP_USER" --dbname="$POSTGRES_DB" \
        --set=ON_ERROR_STOP=1 \
        --command="UPDATE scout_market.utilisateur
            SET jeton_reinitialisation = repeat('\''a'\'', 64),
                expiration_jeton_reinitialisation = CURRENT_TIMESTAMP - INTERVAL '\''1 hour'\''
            WHERE email = '\''saisie-consommation@scout-market.local'\''"
'
maintenance_output=$(compose --profile maintenance run --rm maintenance)
printf '%s\n' "$maintenance_output" | grep -q '"event":"maintenance_started"'
printf '%s\n' "$maintenance_output" | grep -q '"event":"maintenance_succeeded"'
compose exec --no-TTY database sh -ec '
    resultat=$(PGPASSWORD="$POSTGRES_APP_PASSWORD" psql --host=127.0.0.1 \
        --username="$POSTGRES_APP_USER" --dbname="$POSTGRES_DB" \
        --tuples-only --no-align --set=ON_ERROR_STOP=1 \
        --command="SELECT count(*) FROM scout_market.utilisateur
            WHERE expiration_jeton_reinitialisation < CURRENT_TIMESTAMP
              AND jeton_reinitialisation IS NOT NULL")
    test "$resultat" = "0"
'

compose exec --no-TTY database scout-market-harden-roles finalize

compose exec --no-TTY database sh -ec '
    resultat=$(PGPASSWORD="$POSTGRES_ADMIN_PASSWORD" psql --host=127.0.0.1 --username="$POSTGRES_ADMIN_USER" --dbname="$POSTGRES_DB" \
        --tuples-only --no-align --set=ON_ERROR_STOP=1 \
        --command="SELECT NOT rolcanlogin FROM pg_roles WHERE rolname = '"'"'$POSTGRES_USER'"'"'")
    test "$resultat" = "t"
'

curl --fail --silent --show-error --retry 10 --retry-delay 2 --retry-all-errors \
    --output /dev/null \
    "http://127.0.0.1:${NGINX_HOST_PORT:-8080}/login"
