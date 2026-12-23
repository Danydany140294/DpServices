#!/bin/sh
# Session 4, point B10 : copie CHIFFRÉE d'une sauvegarde hors du serveur.
# Appelé par backup.sh quand BACKUP_OFFSITE_DIR est défini ; peut aussi être
# lancé à la main :
#
#   BACKUP_OFFSITE_DIR=<destination> BACKUP_KEY_FILE=<fichier-clé> \
#     sh bin/ops/backup-offsite.sh <dossier-des-sauvegardes> <date>
#
# - Les trois fichiers de la sauvegarde <date> sont réunis puis chiffrés avec gpg
#   (AES-256, phrase de passe lue dans BACKUP_KEY_FILE) AVANT de quitter le serveur.
# - BACKUP_KEY_FILE : fichier lisible par son propriétaire seul (chmod 600),
#   sinon refus. La même clé doit être gardée AILLEURS (gestionnaire de mots
#   de passe) : sans elle, la copie externe est illisible. Voir DEPLOY.md.
# - Destination :
#     * un dossier (disque monté, partage réseau…) : copie, contrôle de
#       l'empreinte, conservation KEEP_DAYS jours (30) ;
#     * « utilisateur@hôte:chemin » : envoi par scp (clé SSH de l'hôte) ;
#       la conservation est alors à régler sur la machine distante.
# - Déchiffrer : gpg --batch --pinentry-mode loopback --passphrase-file <clé> \
#                  -d <date>.tar.gpg | tar -xf -
set -eu

SRC="${1:?dossier des sauvegardes}"
STAMP="${2:?date de la sauvegarde (AAAAMMJJ-HHMMSS)}"
DEST="${BACKUP_OFFSITE_DIR:?BACKUP_OFFSITE_DIR (destination de la copie externe)}"
KEY="${BACKUP_KEY_FILE:?BACKUP_KEY_FILE (fichier de la clé de chiffrement)}"
KEEP_DAYS="${KEEP_DAYS:-30}"

command -v gpg > /dev/null || { echo "Refusé : gpg absent (installer le paquet gnupg)."; exit 1; }
[ -f "$KEY" ] && [ -s "$KEY" ] || { echo "Refusé : clé $KEY absente ou vide."; exit 1; }
# Droits de la clé : rien pour le groupe ni les autres.
PERM="$(stat -c %a "$KEY" 2>/dev/null || stat -f %Lp "$KEY")"
case "$PERM" in
  *00) ;;
  *) echo "Refusé : la clé $KEY est lisible par d'autres (droits $PERM). Faire : chmod 600 $KEY"; exit 1 ;;
esac
[ "$(wc -c < "$KEY")" -ge 32 ] || { echo "Refusé : clé trop courte (32 caractères au moins)."; exit 1; }

for f in "$STAMP.dump" "$STAMP-uploads.tar.gz" "$STAMP-private-uploads.tar.gz" "$STAMP.sha256"; do
  [ -s "$SRC/$f" ] || { echo "Refusé : $SRC/$f absent."; exit 1; }
done

umask 077
ENC="$SRC/$STAMP.tar.gpg"
trap 'rm -f "$ENC.part"' EXIT
tar -cf - -C "$SRC" "$STAMP.dump" "$STAMP-uploads.tar.gz" "$STAMP-private-uploads.tar.gz" "$STAMP.sha256" \
  | gpg --batch --yes --quiet --pinentry-mode loopback --passphrase-file "$KEY" \
        --symmetric --cipher-algo AES256 --output "$ENC.part"
# Contrôle : le fichier chiffré se déchiffre et contient bien l'archive.
gpg --batch --quiet --pinentry-mode loopback --passphrase-file "$KEY" -d "$ENC.part" | tar -tf - > /dev/null
mv "$ENC.part" "$ENC"
SUM="$(sha256sum "$ENC" | cut -d' ' -f1)"

case "$DEST" in
  *@*:*)
    scp -q -o BatchMode=yes "$ENC" "$DEST/"
    echo "Copie externe envoyée : $DEST/$STAMP.tar.gpg"
    ;;
  *)
    mkdir -p "$DEST"
    cp "$ENC" "$DEST/$STAMP.tar.gpg.part"
    [ "$(sha256sum "$DEST/$STAMP.tar.gpg.part" | cut -d' ' -f1)" = "$SUM" ] || { echo "Échec : copie externe différente de l'original."; rm -f "$DEST/$STAMP.tar.gpg.part"; exit 1; }
    mv "$DEST/$STAMP.tar.gpg.part" "$DEST/$STAMP.tar.gpg"
    find "$DEST" -maxdepth 1 -type f -name '*.tar.gpg' -mtime +"$KEEP_DAYS" -delete
    echo "Copie externe : $DEST/$STAMP.tar.gpg"
    ;;
esac
# Le fichier chiffré local ne sert plus (les originaux restent dans $SRC).
rm -f "$ENC"
