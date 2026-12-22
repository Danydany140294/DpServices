#!/bin/sh
# Sauvegarde de la base et des fichiers envoyés (photos) d'une installation.
#
#   bin/ops/backup.sh [projet-compose] [dossier-de-sortie]
#   ex. : bin/ops/backup.sh dpservices /srv/backups/dpservices
#
# Produit <date>.dump (format PostgreSQL personnalisé, restaurable par
# restore.sh) et <date>-uploads.tar.gz ; garde KEEP_DAYS jours (14 par défaut).
# Ne modifie jamais la base. À lancer AVANT chaque mise en production.
set -eu

PROJECT="${1:-dpservices}"
OUT="${2:-./backups/$PROJECT}"
KEEP_DAYS="${KEEP_DAYS:-14}"
# Seul « exec » est utilisé : la version d'image n'importe pas ici.
export APP_TAG="${APP_TAG:-exec}" APP_ENV_FILE="${ENV_FILE:-.env.prod.local}"
COMPOSE="${COMPOSE:-docker compose -f compose.prod.yaml --env-file ${ENV_FILE:-.env.prod.local} -p $PROJECT}"
STAMP="$(date +%Y%m%d-%H%M%S)"

mkdir -p "$OUT"
umask 077

echo "Sauvegarde de la base ($PROJECT)…"
$COMPOSE exec -T postgres sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --format=custom --no-owner' > "$OUT/$STAMP.dump.part"
# Vérifie que l'archive est lisible avant de la garder.
$COMPOSE exec -T postgres pg_restore --list < "$OUT/$STAMP.dump.part" > /dev/null
mv "$OUT/$STAMP.dump.part" "$OUT/$STAMP.dump"

echo "Sauvegarde des fichiers envoyés…"
$COMPOSE exec -T php tar -czf - -C /var/www/html/public uploads > "$OUT/$STAMP-uploads.tar.gz"
# Photos des signalements (partie 2 f), rangées hors de public/.
$COMPOSE exec -T php sh -c 'mkdir -p /var/www/html/var/uploads && tar -czf - -C /var/www/html/var uploads' > "$OUT/$STAMP-private-uploads.tar.gz"

find "$OUT" -name '*.dump' -mtime +"$KEEP_DAYS" -delete
find "$OUT" -name '*-uploads.tar.gz' -mtime +"$KEEP_DAYS" -delete

echo "OK : $OUT/$STAMP.dump"
