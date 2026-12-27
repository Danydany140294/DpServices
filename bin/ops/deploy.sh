#!/bin/sh
# Mise en production d'une version (à lancer sur le serveur, dans le dépôt).
#
#   bin/ops/deploy.sh <projet-compose> <fichier-env>
#   ex. : bin/ops/deploy.sh dpservices .env.prod.local
#
# Étapes : sauvegarde (obligatoire, sinon arrêt) → construction des images
# étiquetées par le commit → migrations → redémarrage → vérification.
# La version précédente reste disponible pour rollback.sh.
set -eu

PROJECT="${1:?projet compose}"
ENVFILE="${2:?fichier d'environnement}"
# Lot 11, partie 6 : sauvegardes hors du dossier du projet (/srv/backups par défaut).
BACKUP_ROOT="${BACKUP_ROOT:-/srv/backups}"
TAG="$(git rev-parse --short HEAD)"
export APP_TAG="$TAG" APP_ENV_FILE="$ENVFILE"
COMPOSE="docker compose -f compose.prod.yaml --env-file $ENVFILE -p $PROJECT"

[ -z "$(git status --porcelain)" ] || { echo "Refusé : le dépôt contient des modifications locales."; exit 1; }
sh bin/ops/check-env.sh "$ENVFILE"

# D21 : sans ligne EXTERNAL_SIMULATION, la valeur par défaut (1) s'applique : rien ne part.
if ! grep -Eq '^EXTERNAL_SIMULATION=' "$ENVFILE"; then
  echo "ATTENTION : EXTERNAL_SIMULATION absent de $ENVFILE → simulation active (aucun SMS, e-mail ni appel Google)."
  echo "           Mettre EXTERNAL_SIMULATION=0 pour le vrai site."
fi

PREVIOUS="$($COMPOSE ps -q php 2>/dev/null | xargs -r docker inspect --format '{{index .Config.Labels "dpservices.tag"}}' 2>/dev/null || true)"
echo "Version en service : ${PREVIOUS:-aucune} → nouvelle version : $TAG"

if [ -n "$PREVIOUS" ]; then
  echo "1/5 Sauvegarde avant mise à jour…"
  ENV_FILE="$ENVFILE" sh bin/ops/backup.sh "$PROJECT" "$BACKUP_ROOT/$PROJECT"
  echo "$PREVIOUS" > "$BACKUP_ROOT/$PROJECT/previous-tag"
fi

# Session 4, point B12 : la démo et le vrai site partagent les images d'un même
# commit (une seule construction). FORCE_BUILD=1 pour reconstruire quand même.
if [ "${FORCE_BUILD:-0}" != "1" ] && docker image inspect "dpservices:$TAG" > /dev/null 2>&1 && docker image inspect "dpservices-web:$TAG" > /dev/null 2>&1; then
  echo "2/5 Images $TAG déjà construites : réutilisées."
else
  echo "2/5 Construction des images $TAG…"
  docker build -f docker/prod/Dockerfile --target app --label dpservices.tag="$TAG" -t "dpservices:$TAG" .
  docker build -f docker/prod/Dockerfile --target web -t "dpservices-web:$TAG" .
fi

echo "3/5 Base de données…"
$COMPOSE up -d postgres redis
$COMPOSE run --rm php php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

echo "4/5 Redémarrage…"
$COMPOSE up -d --remove-orphans

echo "5/5 Vérification…"
$COMPOSE exec -T php php bin/console about --env=prod > /dev/null
echo "OK : version $TAG en service. Retour arrière : bin/ops/rollback.sh $PROJECT $ENVFILE"
