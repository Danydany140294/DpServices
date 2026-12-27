#!/bin/sh
# Retour à la version précédente (images conservées par deploy.sh).
#
#   bin/ops/rollback.sh <projet-compose> <fichier-env> [tag]
#
# Si la version annulée contenait des migrations, l'ancien code peut ne pas
# fonctionner avec la nouvelle structure de base : restaurez alors la
# sauvegarde prise par deploy.sh (voir DEPLOY.md, « Retour arrière »).
set -eu

PROJECT="${1:?projet compose}"
ENVFILE="${2:?fichier d'environnement}"
TAG="${3:-$(cat "${BACKUP_ROOT:-/srv/backups}/$PROJECT/previous-tag" 2>/dev/null || true)}"
[ -n "$TAG" ] || { echo "Aucune version précédente connue : indiquez le tag."; exit 1; }
docker image inspect "dpservices:$TAG" > /dev/null || { echo "Image dpservices:$TAG introuvable."; exit 1; }

sh bin/ops/check-env.sh "$ENVFILE"
export APP_TAG="$TAG" APP_ENV_FILE="$ENVFILE"
docker compose -f compose.prod.yaml --env-file "$ENVFILE" -p "$PROJECT" up -d --remove-orphans
echo "Version $TAG remise en service."
