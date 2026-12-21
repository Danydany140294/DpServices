#!/bin/sh
# Restauration d'une sauvegarde faite par backup.sh.
#
#   bin/ops/restore.sh <projet-compose> <fichier.dump> <base-cible> --je-confirme
#
# La base cible est EFFACÉE puis recréée. Par sécurité :
#  - le nom de la base cible doit être donné explicitement ;
#  - --je-confirme est obligatoire ;
#  - pour écraser la base principale de l'installation, RESTORE_ALLOW_MAIN=1
#    doit en plus être défini (sinon restaurez dans une base à part, vérifiez,
#    puis basculez).
set -eu

PROJECT="${1:?projet compose}"
DUMP="${2:?fichier .dump}"
TARGET="${3:?base cible}"
CONFIRM="${4:-}"
# Seul « exec » est utilisé : la version d'image n'importe pas ici.
export APP_TAG="${APP_TAG:-exec}" APP_ENV_FILE="${ENV_FILE:-.env.prod.local}"
COMPOSE="${COMPOSE:-docker compose -f compose.prod.yaml --env-file ${ENV_FILE:-.env.prod.local} -p $PROJECT}"

[ "$CONFIRM" = "--je-confirme" ] || { echo "Refusé : ajoutez --je-confirme (la base $TARGET sera effacée)."; exit 1; }
[ -s "$DUMP" ] || { echo "Refusé : $DUMP est vide ou absent."; exit 1; }
case "$TARGET" in *[!a-zA-Z0-9_]*) echo "Refusé : nom de base invalide."; exit 1;; esac

MAIN="$($COMPOSE exec -T postgres sh -c 'printf %s "$POSTGRES_DB"')"
if [ "$TARGET" = "$MAIN" ] && [ "${RESTORE_ALLOW_MAIN:-0}" != "1" ]; then
  echo "Refusé : $TARGET est la base principale. Définissez RESTORE_ALLOW_MAIN=1 si c'est voulu (application arrêtée)."
  exit 1
fi

echo "Restauration de $DUMP dans $TARGET…"
$COMPOSE exec -T postgres sh -c "dropdb -U \"\$POSTGRES_USER\" --if-exists \"$TARGET\" && createdb -U \"\$POSTGRES_USER\" \"$TARGET\""
$COMPOSE exec -T postgres sh -c "pg_restore -U \"\$POSTGRES_USER\" -d \"$TARGET\" --no-owner --exit-on-error" < "$DUMP"
echo "OK : $TARGET restaurée. Vérifiez-la avant toute bascule."
