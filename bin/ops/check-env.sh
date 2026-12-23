#!/bin/sh
# Session 4, point B9 : contrôle du fichier d'environnement avant tout démarrage.
#
#   bin/ops/check-env.sh <fichier-env>
#
# - HTTP_BIND (adresse où Nginx est publié) : 127.0.0.1 par défaut. Doit être
#   une adresse IPv4 précise. Refus de 0.0.0.0, ::, * ou vide : l'application
#   serait joignable directement depuis Internet, sans HTTPS ni proxy.
# - HTTP_PORT : nombre entre 1024 et 65535.
# - DEMO_MODE=1 exige une base dont le nom contient « demo » ; le vrai site
#   (DEMO_MODE absent ou 0) refuse une telle base, pour ne jamais les mélanger.
set -eu

ENVFILE="${1:?fichier d'environnement}"
[ -r "$ENVFILE" ] || { echo "Refusé : $ENVFILE introuvable ou illisible."; exit 1; }

# Dernière valeur d'une variable dans le fichier (sans l'exécuter).
value() {
  grep -E "^$1=" "$ENVFILE" | tail -n 1 | cut -d= -f2- | sed -e 's/^["'\'']//' -e 's/["'\'']$//' -e 's/[[:space:]]*$//'
}

if grep -Eq '^HTTP_BIND=' "$ENVFILE"; then
  BIND="$(value HTTP_BIND)"
else
  BIND="127.0.0.1"
fi
case "$BIND" in
  ''|0.0.0.0|'*'|::|'[::]'|0)
    echo "Refusé : HTTP_BIND=$BIND ferait écouter l'application sur toutes les interfaces. Mettre 127.0.0.1 ou l'adresse du pont Docker (ex. 172.17.0.1)."
    exit 1 ;;
esac
echo "$BIND" | grep -Eq '^([0-9]{1,3}\.){3}[0-9]{1,3}$' || { echo "Refusé : HTTP_BIND=$BIND n'est pas une adresse IPv4."; exit 1; }

PORT="$(value HTTP_PORT)"
PORT="${PORT:-8080}"
echo "$PORT" | grep -Eq '^[0-9]+$' && [ "$PORT" -ge 1024 ] && [ "$PORT" -le 65535 ] || { echo "Refusé : HTTP_PORT=$PORT doit être un nombre entre 1024 et 65535."; exit 1; }

DEMO="$(value DEMO_MODE)"
DB="$(value POSTGRES_DB)"
case "$DEMO" in
  1|true)
    case "$DB" in *demo*) ;; *) echo "Refusé : DEMO_MODE=1 mais POSTGRES_DB=$DB ne contient pas « demo »."; exit 1 ;; esac ;;
  *)
    case "$DB" in *demo*) echo "Refusé : vrai site (DEMO_MODE≠1) avec une base « $DB » de démonstration."; exit 1 ;; esac ;;
esac

echo "Environnement $ENVFILE : publication sur $BIND:$PORT."
