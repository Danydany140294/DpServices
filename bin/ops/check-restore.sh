#!/bin/sh
# Vérifie qu'une sauvegarde est vraiment utilisable (point E31).
#
#   bin/ops/check-restore.sh <projet-compose> <fichier.dump>
#   ex. : ENV_FILE=.env.prod.local sh bin/ops/check-restore.sh dpservices /srv/backups/dpservices/20261222-020000.dump
#
# Étapes, toutes dans une base JETABLE (jamais la base principale) :
#   1. création de la base jetable dp_verif_<date> ;
#   2. restauration de la sauvegarde (arrêt à la première erreur) ;
#   3. migrations Doctrine (comme une mise à jour réelle) ;
#   4. validation du schéma (doctrine:schema:validate) ;
#   5. quelques comptages (utilisateurs, missions, prospects) ;
#   6. suppression de la base jetable, même en cas d'échec.
# Code de sortie 0 seulement si tout a réussi. Ne modifie jamais la base principale.
set -eu

PROJECT="${1:?projet compose}"
DUMP="${2:?fichier .dump}"
export APP_TAG="${APP_TAG:-exec}" APP_ENV_FILE="${ENV_FILE:-.env.prod.local}"
COMPOSE="${COMPOSE:-docker compose -f compose.prod.yaml --env-file ${ENV_FILE:-.env.prod.local} -p $PROJECT}"
DB="${CHECK_DB:-dp_verif_$(date +%Y%m%d%H%M%S)}"
DB_HOST="${CHECK_DB_HOST:-postgres}"

[ -s "$DUMP" ] || { echo "Refusé : $DUMP est vide ou absent."; exit 1; }
case "$DB" in *[!a-zA-Z0-9_]*) echo "Refusé : nom de base invalide."; exit 1;; esac

MAIN="$($COMPOSE exec -T postgres sh -c 'printf %s "$POSTGRES_DB"')"
[ "$DB" != "$MAIN" ] || { echo "Refusé : la base de vérification ne peut pas être la base principale ($MAIN)."; exit 1; }
PGUSER_="$($COMPOSE exec -T postgres sh -c 'printf %s "$POSTGRES_USER"')"
PGPASS_="$($COMPOSE exec -T postgres sh -c 'printf %s "$POSTGRES_PASSWORD"')"
URL="postgresql://${PGUSER_}:${PGPASS_}@${DB_HOST}:5432/${DB}?serverVersion=16&charset=utf8"

CREATED=0
cleanup() {
  # Ne supprime que la base créée par CE script (jamais une base existante).
  [ "$CREATED" = "1" ] || return 0
  $COMPOSE exec -T postgres sh -c "dropdb -U \"\$POSTGRES_USER\" --if-exists \"$DB\"" >/dev/null 2>&1 || true
  echo "Base jetable $DB supprimée."
}
trap cleanup EXIT INT TERM

echo "1/5 Base jetable $DB…"
# createdb échoue si la base existe déjà : rien n'est alors supprimé.
$COMPOSE exec -T postgres sh -c "createdb -U \"\$POSTGRES_USER\" \"$DB\""
CREATED=1

echo "2/5 Restauration de $DUMP…"
$COMPOSE exec -T postgres sh -c "pg_restore -U \"\$POSTGRES_USER\" -d \"$DB\" --no-owner --exit-on-error" < "$DUMP"

echo "3/5 Migrations…"
$COMPOSE exec -T -e DATABASE_URL="$URL" php php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

echo "4/5 Validation du schéma…"
$COMPOSE exec -T -e DATABASE_URL="$URL" php php bin/console doctrine:schema:validate

echo "5/5 Contenu restauré :"
$COMPOSE exec -T postgres sh -c "psql -U \"\$POSTGRES_USER\" -d \"$DB\" -At -F ' : ' -c \"SELECT 'utilisateurs', count(*) FROM \\\"user\\\" UNION ALL SELECT 'missions', count(*) FROM cleaning_request UNION ALL SELECT 'prospects', count(*) FROM lead UNION ALL SELECT 'migrations', count(*) FROM doctrine_migration_versions\""

echo "OK : la sauvegarde $DUMP se restaure, migre et a un schéma conforme."
