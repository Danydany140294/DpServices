#!/bin/sh
# Sauvegarde de la base et des fichiers envoyés (photos) d'une installation.
#
#   bin/ops/backup.sh [projet-compose] [dossier-de-sortie]
#   ex. : ENV_FILE=.env.prod.local bin/ops/backup.sh dpservices /srv/backups/dpservices
#
# Produit, pour une même date <date> :
#   <date>.dump                      base (format PostgreSQL personnalisé, restaurable par restore.sh)
#   <date>-uploads.tar.gz            photos des logements
#   <date>-private-uploads.tar.gz    photos des signalements et photos de fin de ménage (var/uploads)
#   <date>.sha256                    empreintes des trois fichiers
# Ne modifie jamais la base. À lancer AVANT chaque mise en production et chaque nuit.
#
# Session 4, point B10 :
#   - contrôle de chaque archive avant de la garder (pg_restore --list, gzip -t, tar -t) ;
#   - refus si le disque n'a pas assez de place (MIN_FREE_MB, 2048 par défaut, et
#     deux fois la taille de la sauvegarde précédente) ;
#   - conservation KEEP_DAYS jours (30 par défaut) ; fichiers lisibles par leur
#     propriétaire seul (dossier 700, fichiers 600) ;
#   - copie hors du serveur, chiffrée, si BACKUP_OFFSITE_DIR est défini
#     (bin/ops/backup-offsite.sh) ;
#   - résultat signalé à l'application (app:backup:record) : visible dans
#     Diagnostic › Tâches planifiées ; alerte si échec ou si plus de 26 h sans
#     sauvegarde réussie (app:backup:check). BACKUP_RECORD=0 pour ne rien signaler.
set -eu

PROJECT="${1:-dpservices}"
# Lot 11, partie 6 : jamais dans le dossier du projet. Par défaut $BACKUP_ROOT/<projet>, /srv/backups sinon.
OUT="${2:-${BACKUP_ROOT:-/srv/backups}/$PROJECT}"
case "$(realpath -m "$OUT")/" in
  "$(realpath -m "$(pwd)")"/*) echo "Refusé : la sauvegarde ($OUT) serait dans le dossier du projet. Choisir un dossier en dehors, par exemple /srv/backups/$PROJECT."; exit 1 ;;
esac
KEEP_DAYS="${KEEP_DAYS:-30}"
MIN_FREE_MB="${MIN_FREE_MB:-2048}"
# Seul « exec » est utilisé : la version d'image n'importe pas ici.
export APP_TAG="${APP_TAG:-exec}" APP_ENV_FILE="${ENV_FILE:-.env.prod.local}"
COMPOSE="${COMPOSE:-docker compose -f compose.prod.yaml --env-file ${ENV_FILE:-.env.prod.local} -p $PROJECT}"
STAMP="$(date +%Y%m%d-%H%M%S)"
HERE="$(cd "$(dirname "$0")" && pwd)"

case "$KEEP_DAYS" in ''|*[!0-9]*) echo "Refusé : KEEP_DAYS doit être un nombre de jours."; exit 1;; esac
[ "$KEEP_DAYS" -ge 1 ] || { echo "Refusé : KEEP_DAYS doit valoir au moins 1."; exit 1; }

STEP="préparation"
DONE=0
record() {
  [ "${BACKUP_RECORD:-1}" = "1" ] || return 0
  # « failed » sort volontairement en code 1 (pour l'alerte) : on juge sur le message.
  out="$($COMPOSE exec -T php php bin/console app:backup:record "$1" --detail="$2" --no-interaction 2>/dev/null || true)"
  case "$out" in
    *enregistr*) ;;
    *) echo "ATTENTION : résultat non signalé à l'application (conteneur php arrêté ?)." ;;
  esac
}
on_exit() {
  code=$?
  if [ "$DONE" != "1" ]; then
    rm -f "$OUT/$STAMP".*.part "$OUT/$STAMP"-*.part 2>/dev/null || true
    echo "ÉCHEC de la sauvegarde ($STEP)."
    record failed "étape : $STEP"
    [ "$code" -ne 0 ] || code=1
  fi
  exit "$code"
}
trap on_exit EXIT
trap 'exit 1' INT TERM

umask 077
mkdir -p "$OUT"
chmod 700 "$OUT"

# Place libre (Mo) sur le disque du dossier de sortie.
free_mb() { df -Pk "$OUT" | awk 'NR==2 { printf "%d", $4 / 1024 }'; }

STEP="contrôle de la place disque"
PREVIOUS_MB=0
LAST_DUMP="$(ls -1t "$OUT"/*.dump 2>/dev/null | head -n 1 || true)"
if [ -n "$LAST_DUMP" ]; then
  PREFIX="${LAST_DUMP%.dump}"
  PREVIOUS_MB="$(du -ck "$PREFIX".dump "$PREFIX"-*.tar.gz 2>/dev/null | awk 'END { printf "%d", $1 / 1024 }')"
fi
NEED_MB=$(( MIN_FREE_MB > 2 * PREVIOUS_MB ? MIN_FREE_MB : 2 * PREVIOUS_MB ))
FREE_MB="$(free_mb)"
if [ "$FREE_MB" -lt "$NEED_MB" ]; then
  STEP="place disque insuffisante : $FREE_MB Mo libres, $NEED_MB Mo demandés"
  exit 1
fi

STEP="sauvegarde de la base"
echo "Sauvegarde de la base ($PROJECT)…"
$COMPOSE exec -T postgres sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --format=custom --no-owner' > "$OUT/$STAMP.dump.part"
STEP="contrôle de la sauvegarde de la base"
[ -s "$OUT/$STAMP.dump.part" ] || exit 1
$COMPOSE exec -T postgres pg_restore --list < "$OUT/$STAMP.dump.part" > /dev/null

STEP="sauvegarde des photos"
echo "Sauvegarde des fichiers envoyés…"
$COMPOSE exec -T php tar -czf - -C /var/www/html/public uploads > "$OUT/$STAMP-uploads.tar.gz.part"
# Photos des signalements (partie 2 f), rangées hors de public/.
$COMPOSE exec -T php sh -c 'mkdir -p /var/www/html/var/uploads && tar -czf - -C /var/www/html/var uploads' > "$OUT/$STAMP-private-uploads.tar.gz.part"
STEP="contrôle des archives de photos"
for f in "$OUT/$STAMP-uploads.tar.gz.part" "$OUT/$STAMP-private-uploads.tar.gz.part"; do
  gzip -t "$f"
  tar -tzf "$f" > /dev/null
done

mv "$OUT/$STAMP.dump.part" "$OUT/$STAMP.dump"
mv "$OUT/$STAMP-uploads.tar.gz.part" "$OUT/$STAMP-uploads.tar.gz"
mv "$OUT/$STAMP-private-uploads.tar.gz.part" "$OUT/$STAMP-private-uploads.tar.gz"
(cd "$OUT" && sha256sum "$STAMP.dump" "$STAMP-uploads.tar.gz" "$STAMP-private-uploads.tar.gz" > "$STAMP.sha256")
chmod 600 "$OUT/$STAMP".* "$OUT/$STAMP"-*

STEP="nettoyage des sauvegardes de plus de $KEEP_DAYS jours"
find "$OUT" -maxdepth 1 -type f \( -name '*.dump' -o -name '*-uploads.tar.gz' -o -name '*.sha256' \) -mtime +"$KEEP_DAYS" -delete
# Restes d'une sauvegarde interrompue (plus d'un jour).
find "$OUT" -maxdepth 1 -type f -name '*.part' -mtime +1 -delete

OFFSITE="non configurée"
if [ -n "${BACKUP_OFFSITE_DIR:-}" ]; then
  STEP="copie externe chiffrée"
  sh "$HERE/backup-offsite.sh" "$OUT" "$STAMP"
  OFFSITE="oui"
fi

SIZE_MB="$(du -ck "$OUT/$STAMP".dump "$OUT/$STAMP"-*.tar.gz | awk 'END { printf "%.1f", $1 / 1024 }')"
FREE_MB="$(free_mb)"
DETAIL="$SIZE_MB Mo, $FREE_MB Mo libres, copie externe : $OFFSITE"
if [ "$FREE_MB" -lt "$MIN_FREE_MB" ]; then
  DETAIL="$DETAIL (ATTENTION : moins de $MIN_FREE_MB Mo libres)"
fi
DONE=1
record ok "$DETAIL"
echo "OK : $OUT/$STAMP.dump ($DETAIL)"
