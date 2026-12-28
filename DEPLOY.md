# Déploiement de DP Services (Docker)

Deux installations sur le même serveur, deux bases séparées (décision 1) :

| | Réel | Démonstration |
|---|---|---|
| Adresse | `https://dpservicessud.fr` | `https://demo.dpservicessud.fr` |
| Projet compose | `dpservices` | `dpdemo` |
| Fichier d'environnement | `.env.prod.local` | `.env.demo.local` |
| Données | réelles, **jamais remises à zéro** | inventées, remises à zéro toutes les 6 h |
| `DEMO_MODE` | `0` | `1` |

Chaque installation a ses propres conteneurs : PHP-FPM, Nginx, cron, PostgreSQL, Redis. Aucun port de base de données n'est publié ; Nginx n'écoute que sur `127.0.0.1` ; le HTTPS est assuré par un proxy de l'hôte.

Les variables sont décrites dans [docs/VARIABLES.md](docs/VARIABLES.md).

## Informations serveur manquantes

Ce document ne suppose rien qui n'ait été fourni. À compléter avant la mise en production :

- système du serveur, accès SSH (utilisateur, clé), pare-feu ;
- proxy HTTPS de l'hôte (Caddy, Nginx + Certbot, Traefik…) et son IP vue par les conteneurs (pour `TRUSTED_PROXIES`) ;
- DNS de `dpservicessud.fr` et `demo.dpservicessud.fr` ;
- emplacement des sauvegardes hors serveur (autre machine, stockage objet) et leur durée de conservation ;
- fournisseur d'e-mails retenu (`MAILER_DSN`) et domaine expéditeur vérifié (SPF, DKIM) ;
- emplacement actuel de la base réelle si elle existe déjà ailleurs (migration des données) ;
- versions de Docker et de Docker Compose installées sur le serveur ;
- place disque disponible pour les photos de problèmes (`var/uploads/incidents`) et photos de fin de ménage (`var/uploads/missions`, lot 3), à inclure dans les sauvegardes ;
- plafond quotidien d'appels Mistral voulu pour le site réel (`MISTRAL_MAX_CALLS_PER_DAY`, 50 par défaut) ;
- clé `ACCESS_CODES_KEY` du site réel : à générer sur le serveur et à sauvegarder hors serveur (section 6 ter).

## 0. AVANT toute saisie d'un vrai client (obligatoire)

1. **Trouver et arrêter l'ancienne remise à zéro toutes les 6 heures du serveur actuel.**
   - Elle existait avant ces images Docker. Elle effacerait les vraies données.
   - Où chercher, sur le serveur :
     - `crontab -l` de chaque utilisateur ;
     - `sudo crontab -l` ;
     - `ls /etc/cron.d /etc/cron.hourly` ;
     - `systemctl list-timers` ;
     - toute tâche qui lance `doctrine:fixtures:load`, `doctrine:schema:drop`, `doctrine:database:drop` ou un script « reset ».
   - La désactiver, puis noter où elle était et ce qu'elle lançait.
   - Vérifier six heures plus tard que les données sont toujours là.
2. **La base actuellement en ligne contient des données de démonstration.**
   - Elle ne doit **pas** devenir la base réelle.
   - Le site réel démarre sur une base neuve, créée par `deploy.sh` (projet `dpservices`), puis le premier admin est créé avec `app:create-admin`.
   - Si des vraies données existent déjà quelque part, les reprendre à part. Ne jamais recopier la base de démo.
3. Dans `.env.prod.local`, mettre explicitement `EXTERNAL_SIMULATION=0` et `DEMO_MODE=0`. Par défaut, la simulation est active et rien ne part.
4. Lancer le contrôle de sauvegarde, section 6 bis : `bin/ops/check-restore.sh`.
5. Une fois connecté en admin, créer au moins une prestation, puis la choisir dans **Paramètres → Prestation par défaut des missions Google** (session 4, point B5).
   - Sans elle, la synchronisation ne s'arrête plus : les nouveaux événements Google restent « non rattachés » avec un message qui renvoie vers Paramètres, et un avertissement s'affiche sur le tableau de bord.
   - Installer aussi la grille tarifaire (sinon aucun devis possible) : `docker compose … exec php php bin/console app:tarifs:install`. Ne fait rien si des tarifs existent.
6. `TRUSTED_PROXIES=private_ranges`, réglage vérifié au point D23.
   - Le proxy de l'hôte parle à Nginx, qui parle à PHP par le réseau Docker interne. PHP voit donc une adresse privée.
   - Avec ce réglage, HSTS et le cookie « secure » s'activent derrière le proxy HTTPS. **Sans lui, la connexion est refusée** (jeton CSRF invalide : la page se croit en http).
   - Nginx écoute sur `HTTP_BIND` : 127.0.0.1, ou l'adresse du pont Docker si le proxy HTTPS est lui-même un conteneur. Jamais 0.0.0.0 (refusé par `bin/ops/check-env.sh`). Sur le pont Docker, seuls l'hôte et ses conteneurs peuvent joindre Nginx.
7. Tant que `GOOGLE_WEBHOOK_URL` n'est pas rempli, `app:google-watch` est marquée « non configurée » (pas une erreur, pas d'alerte : session 4, point B6).

## 1. Prérequis sur le serveur

- Docker Engine et le plugin `docker compose` ;
- Git ; le dépôt cloné, par exemple dans `/srv/dpservices` ;
- un proxy HTTPS qui relaie :
  - `dpservicessud.fr` → `http://127.0.0.1:8080`
  - `demo.dpservicessud.fr` → `http://127.0.0.1:8081`
  en transmettant `X-Forwarded-For`, `X-Forwarded-Proto` et `X-Forwarded-Host`.

Exemple avec Caddy (certificats automatiques) :

```
dpservicessud.fr {
    reverse_proxy 127.0.0.1:8080
}
demo.dpservicessud.fr {
    reverse_proxy 127.0.0.1:8081
}
```

## 2. Première installation

### 2 a. Remplacer une ancienne installation sans la toucher (session 4, point B13)

Si une ancienne version tourne déjà sur le serveur (autre dossier, autres conteneurs), **ne pas la modifier** :

1. cloner la branche à déployer dans un **dossier neuf** (ex. `/srv/dpservices`), jamais dans le dossier de l'ancienne ;
2. choisir des **noms de projet compose** (`-p dpservices`, `-p dpdemo`) et des **ports** (`HTTP_PORT`) différents de ceux de l'ancienne. Les volumes, réseaux et conteneurs portent le nom du projet : rien n'est partagé avec l'ancienne ;
3. installer, vérifier, sauvegarder et restaurer la nouvelle version **à côté** : l'ancienne reste en service ;
4. la seule action qui change ce que voient les visiteurs est la **bascule du proxy HTTPS** : le bloc du nom de domaine pointe vers le nouveau port. Elle se fait en une commande, après une copie du fichier de configuration et `nginx -t`. Elle s'annule en remettant la copie ;
5. arrêter l'ancienne installation seulement quelques semaines plus tard, après une sauvegarde de sa base (`docker compose stop`, puis `down` sans `-v`).

Essayé en entier en local (session 4, point B12) : faux ancien site, proxy Nginx en conteneur, démo et site réel depuis une seule construction d'image, bascule puis retour.

### 2 b. Commandes

```sh
cd /srv/dpservices
nano .env.prod.local             # remplir (voir l'exemple dans docs/VARIABLES.md)
nano .env.demo.local
chmod 600 .env.prod.local .env.demo.local

sh bin/ops/deploy.sh dpservices .env.prod.local
sh bin/ops/deploy.sh dpdemo .env.demo.local

# Premier compte administrateur du site réel (mot de passe saisi au clavier) :
APP_TAG=$(git rev-parse --short HEAD) APP_ENV_FILE=.env.prod.local \
  docker compose -f compose.prod.yaml --env-file .env.prod.local -p dpservices exec php php bin/console app:create-admin

# Données inventées de la démo (refusé si DEMO_MODE n'est pas activé) :
APP_TAG=$(git rev-parse --short HEAD) APP_ENV_FILE=.env.demo.local \
  docker compose -f compose.prod.yaml --env-file .env.demo.local -p dpdemo exec php php bin/console app:demo:reset
```

`deploy.sh` refuse de travailler si le dépôt contient des modifications locales, construit les images étiquetées par le commit, applique les migrations, redémarre et vérifie.

## 3. Google Agenda (site réel uniquement)

Document complet : [docs/GOOGLE_AGENDA.md](docs/GOOGLE_AGENDA.md) (mise en place, règles, diagnostic, reconnexion après `invalid_grant`). En bref :

1. Dans la console Google, déclarer `https://dpservicessud.fr/google/callback` comme URI de redirection.
2. Générer le jeton : `… exec php php bin/console app:google-auth`, puis le mettre dans `GOOGLE_CALENDAR_REFRESH_TOKEN`.
3. Webhook (décision 6) : renseigner `GOOGLE_WEBHOOK_URL` et `GOOGLE_WEBHOOK_CHANNEL_TOKEN`, puis `… exec php php bin/console app:google-watch`. Le cron le renouvelle chaque nuit (`--force` pour forcer). Il est désactivé en démo.
4. Le cron `app:sync-google-pull` toutes les 15 minutes reste le filet de sécurité.
5. Écran de contrôle : `/admin/sync-status` (erreurs, événements non associés, envois en attente).

## 4. Tâches planifiées

Le conteneur `cron` exécute `docker/prod/crontab` (réel) ou `docker/prod/crontab.demo` (démo), selon la variable `CRONTAB`.

| Tâche | Fréquence | Installation |
|---|---|---|
| `app:sync-google-pull` | toutes les 15 min | réel |
| `app:google-watch` | chaque nuit | réel |
| `app:notify-pending-missions` | chaque soir | réel |
| `app:sync-log-purge` | chaque semaine | réel |
| `app:monthly-follow-up` | **désactivée** (à décommenter si voulu) ; sans `--envoyer`, simple aperçu (SUITE B8) | réel |
| `app:owner-reports:send-monthly` | le 1er du mois à 7 h ; sans effet tant que l'option des Paramètres est décochée (session 4) | réel |
| `app:quote-reminders:send` | chaque jour à 9 h 30 ; sans effet tant que l'option des Paramètres est décochée (session 4) | réel |
| `app:incident-photos:purge-orphans` | **à la main** (ligne commentée dans la crontab) | réel |
| `app:demo:reset` | toutes les 6 h | démo |
| `app:backup:record` | appelée par `bin/ops/backup.sh` (crontab de l'hôte, chaque nuit) ; un échec alerte (session 4) | réel |
| `app:backup:check` | chaque heure à :40 ; alerte si la dernière sauvegarde réussie a plus de 26 h (session 4) | réel |

Une fonction non configurée (webhook Google sans adresse, Google sans identifiants, option décochée dans Paramètres) n'est pas une panne : la tâche se termine proprement et l'écran `/admin/sync-status` affiche « Non configurée : raison », sans alerte (session 4, point B6).

Photos de problèmes orphelines (session 3, point 32) : `php bin/console app:incident-photos:purge-orphans` affiche seulement ce qui serait supprimé. Ajouter `--force` pour supprimer. Seuls les fichiers de plus de 24 h (`--min-age-hours`), au format des noms créés par le site et liés à aucun problème sont concernés.

## 5. Sauvegardes

```sh
ENV_FILE=.env.prod.local sh bin/ops/backup.sh dpservices /srv/backups/dpservices
```

Sans dossier donné, la sauvegarde va dans `$BACKUP_ROOT/<projet>` (par défaut `/srv/backups/<projet>`). Un dossier situé dans le projet est **refusé** : une sauvegarde contient des données personnelles et ne doit jamais se retrouver dans Git. `deploy.sh` et `rollback.sh` utilisent le même `BACKUP_ROOT`.

- base : `pg_dump` au format personnalisé, vérifié par `pg_restore --list` avant d'être gardé ;
- photos des logements : archive `uploads.tar.gz` ;
- photos des problèmes signalés (partie 2 f) et photos de fin de ménage (lot 3, `var/uploads/missions`), rangées hors de la partie publique, volume `private_uploads` : archive `private-uploads.tar.gz` ;
- chaque archive est contrôlée (`gzip -t`, `tar -t`) avant d'être gardée, et un fichier `<date>.sha256` garde les empreintes ;
- conservation : `KEEP_DAYS` jours (**30** par défaut, session 4) ; dossier `700`, fichiers `600` (lisibles par leur propriétaire seul) ;
- refus avant de commencer si le disque n'a pas assez de place : `MIN_FREE_MB` (2048 Mo par défaut) **et** deux fois la taille de la sauvegarde précédente. Le résumé indique la place restante ; il ajoute « ATTENTION » sous `MIN_FREE_MB` ;
- résultat signalé à l'application (`app:backup:record`) : visible dans **Diagnostic › Tâches planifiées**. Un échec alerte les administrateurs. La tâche `app:backup:check` (chaque heure, conteneur `cron` du vrai site) alerte aussi si la dernière sauvegarde **réussie** a plus de **26 h**, par exemple si la crontab de l'hôte ne tourne plus. Une alerte par série, pas une par heure.

Planifier une sauvegarde quotidienne dans la crontab de l'hôte :

```
0 2 * * * cd /srv/dpservices && ENV_FILE=.env.prod.local BACKUP_OFFSITE_DIR=<destination> BACKUP_KEY_FILE=<fichier-clé> sh bin/ops/backup.sh dpservices /srv/backups/dpservices >> /var/log/dp-backup.log 2>&1
```

### Copie hors du serveur, chiffrée (session 4, point B10)

Si `BACKUP_OFFSITE_DIR` est défini, `backup.sh` appelle `bin/ops/backup-offsite.sh` :

1. les trois fichiers et leurs empreintes sont réunis puis **chiffrés sur le serveur** avec `gpg` (AES-256), avant tout envoi ;
2. le fichier chiffré est relu (déchiffrement de contrôle) ;
3. il est copié vers la destination :
   - un **dossier** (disque monté, partage réseau) : l'empreinte de la copie est comparée, et les copies de plus de `KEEP_DAYS` jours sont supprimées ;
   - **`utilisateur@hôte:chemin`** : envoi par `scp` avec la clé SSH de l'hôte. La conservation est alors à régler sur la machine distante. Ce mode n'a pas été essayé sur un vrai serveur distant.
4. un échec de la copie externe fait échouer la sauvegarde, donc alerte.

Prérequis : `gpg` sur l'hôte (`gpg --version` ; sinon paquet `gnupg`).

**La clé de chiffrement** (`BACKUP_KEY_FILE`) :

- la créer une fois : `umask 077 && openssl rand -base64 48 > <fichier-clé>` (ou `head -c 48 /dev/urandom | base64`) ;
- droits `600`, propriétaire `root`, **hors du dépôt** et hors du dossier des sauvegardes. Le script refuse une clé lisible par d'autres ou de moins de 32 caractères ;
- **en garder une copie ailleurs que sur le serveur** : gestionnaire de mots de passe, et idéalement une copie papier rangée. Si le serveur est perdu, c'est la seule façon de relire les copies externes ;
- ne jamais l'envoyer avec les sauvegardes, ni par e-mail.

Relire une copie externe :

```sh
gpg --batch --pinentry-mode loopback --passphrase-file <fichier-clé> -d <date>.tar.gpg | tar -xf -
sha256sum -c <date>.sha256
```

## 6. Restauration

```sh
# 1. Restaurer dans une base À PART et la vérifier :
ENV_FILE=.env.prod.local sh bin/ops/restore.sh dpservices /srv/backups/dpservices/AAAAMMJJ-HHMMSS.dump dp_verif --je-confirme

# 2. Seulement si c'est voulu, application arrêtée, écraser la base principale :
docker compose -f compose.prod.yaml --env-file .env.prod.local -p dpservices stop php cron web
ENV_FILE=.env.prod.local RESTORE_ALLOW_MAIN=1 sh bin/ops/restore.sh dpservices <fichier.dump> dp_services --je-confirme
docker compose -f compose.prod.yaml --env-file .env.prod.local -p dpservices up -d
```

Photos : `docker compose … exec -T php tar -xzf - -C /var/www/html/public < AAAAMMJJ-HHMMSS-uploads.tar.gz`.
Photos des problèmes signalés et photos de fin de ménage : `docker compose … exec -T php tar -xzf - -C /var/www/html/var < AAAAMMJJ-HHMMSS-private-uploads.tar.gz`.

Procédure testée le 22/12/2026 sur des bases jetables : sauvegarde, refus sans confirmation, refus sur la base principale, restauration, puis contenu identique (utilisateurs, missions, prospects, migrations) et schéma conforme.

## 6 ter. Clé des codes d'accès (partie 2 c)

Les codes d'accès des logements (digicode, boîte à clés) sont chiffrés en base avec `ACCESS_CODES_KEY`.

- Générer la clé une fois : `openssl rand -base64 32`, puis la mettre dans `.env.prod.local` (une clé différente pour la démo).
- **La recopier hors du serveur**, dans un gestionnaire de mots de passe. La sauvegarde de la base (`backup.sh`) ne contient **pas** la clé, et une sauvegarde restaurée sans la clé ne permet pas de relire les codes.
- Ne jamais changer la clé sans avoir recopié les codes : avec une autre clé, les codes existants deviennent illisibles. L'écran de modification du logement le signale, et il suffit alors de ressaisir les codes.
- Qui les voit : l'admin, le propriétaire du logement, et l'agent seulement le jour d'une mission validée sur ce logement. Les pages qui les affichent ne sont jamais mises en cache. Les codes n'apparaissent jamais dans les journaux, seulement la mention « Codes d'accès modifiés ».

## 6 bis. Vérifier qu'une sauvegarde est utilisable (point E31)

Une sauvegarde n'a de valeur que si elle se restaure. À faire une première fois avant le premier vrai client, puis une fois par mois, et après chaque changement de serveur :

```sh
ENV_FILE=.env.prod.local sh bin/ops/check-restore.sh dpservices /srv/backups/dpservices/AAAAMMJJ-HHMMSS.dump
```

Le script :
- crée une base **jetable** `dp_verif_<date>` (il refuse la base principale) ;
- y restaure la sauvegarde, en s'arrêtant à la première erreur ;
- applique les migrations ;
- valide le schéma ;
- affiche le nombre d'utilisateurs, de missions, de prospects et de migrations ;
- puis **supprime la base jetable, même en cas d'échec**. Il ne supprime jamais une base qu'il n'a pas créée lui-même.

Code de sortie 0 seulement si tout a réussi. Comparer les nombres affichés avec ceux du site.

Essayé le 22/12/2026, en local, avec une vraie sauvegarde (données de démonstration, 25 migrations) :
- restauration, migration vers 26, schéma conforme, base supprimée ;
- refus d'un fichier absent ;
- refus de la base principale ;
- arrêt sur une sauvegarde tronquée, base supprimée quand même.

## 7. Mise à jour

**Migrations de cette version** (branche `correction-backend` par rapport à `main`) : **5 nouvelles migrations**, appliquées automatiquement par `deploy.sh`, après une sauvegarde :

- `Version20261221215430` (comptes actifs ou désactivés) ;
- `Version20261221223351` (activation des comptes) ;
- `Version20261221224314` (Google) ;
- `Version20261221225506` (prospection) ;
- `Version20261222223445` (suivi des tâches planifiées, session 2, point E30).

Branche `nouveautes-backend` (partie 2), **6 de plus**, soit 11 en tout par rapport à `main` :

- `Version20261222230139` (heures réelles des missions) ;
- `Version20261222231139` (mot de passe oublié) ;
- `Version20261222231716` (paramètres de l'entreprise) ;
- `Version20261222232612` (consignes et codes d'accès chiffrés) ;
- `Version20261222233248` (problèmes signalés) ;
- `Version20261222234107` (historique : objet, avant / après).

Avant la première mise en ligne de la partie 2 : régler `ACCESS_CODES_KEY` (section 6 ter).

Session 3 (même branche) : **aucune nouvelle migration**, toujours 11 par rapport à `main`. Nouvelle variable : `MISTRAL_MAX_CALLS_PER_DAY` (plafond d'appels réels à Mistral par jour, heure de Paris ; 50 si absente ; 0 = aucun appel), décrite dans `docs/VARIABLES.md`.

Branche `nouveau-front` (lot 2 de l'interface) : **1 nouvelle migration**, `Version20261224130000` (secteurs et fuseaux horaires), appliquée par `deploy.sh` comme les autres. Rien d'autre à lancer à la main :

- les 3 tailles nettes du logo (`public/assets/images/logo-ovale-80.png`, `-160` et `-240`) sont **dans Git** ; le grand fichier d'origine `logologo.png` reste hors de Git. La commande `app:logo:tailles` ne sert plus que si le logo change : on la relance en local, puis on enregistre les 3 fichiers produits ;
- les photos d'ambiance libres de droits (série « sud ») sont dans Git, avec leurs crédits dans `public/images/ambiance/CREDITS.md` ; les photos choisies dans Paramètres vont dans `public/uploads/site/`, hors de Git, comme les photos des logements ;
- les styles sont construits par `npm run build` pendant la construction de l'image (`public/build/` reste hors de Git).

LOT 3 (espace agent), **2 nouvelles migrations** : `Version20261225120000` (checklist et photos de fin) et `Version20261226090000` (date de validation de la fin, réglage d'effacement des photos). À vérifier à la mise en ligne :

- l'effacement des photos de fin après 90 jours reste **désactivé** tant que la case n'est pas cochée dans Paramètres (la tâche de nuit ne fait alors rien) ;
- `docker/prod/php.ini` et `nginx.conf` acceptent désormais des envois de 14 Mo (photos de 12 Mo au plus) ;
- **à décider plus tard, rien changé** : `config/packages/mailer.yaml` contient encore l'adresse d'expéditeur technique écrite en dur. La passer en variable d'environnement voudra dire la renseigner dans `.env.local` et dans le `.env` du serveur avant de déployer.

Le compte-rendu de la session 1 en annonçait 5 alors qu'il y en avait 4 à ce moment-là. La session 2 en ajoute une, d'où 5. Liste à jour : `git diff main --name-only -- migrations`.

```sh
cd /srv/dpservices
git fetch && git checkout <commit ou étiquette validé>
sh bin/ops/deploy.sh dpservices .env.prod.local    # sauvegarde automatique AVANT migration
sh bin/ops/deploy.sh dpdemo .env.demo.local
```

## 8. Retour arrière

```sh
sh bin/ops/rollback.sh dpservices .env.prod.local          # version précédente
sh bin/ops/rollback.sh dpservices .env.prod.local <tag>    # version précise
```

Si la version annulée contenait des **migrations**, l'ancien code peut ne pas fonctionner avec la nouvelle structure. Dans ce cas :

1. arrêter `php`, `cron` et `web` ;
2. restaurer la sauvegarde prise par `deploy.sh` (dernier fichier de `/srv/backups/dpservices`, ou de `$BACKUP_ROOT/dpservices`, section 6) ;
3. lancer `rollback.sh`.

Les données saisies entre la mise à jour et le retour arrière sont alors perdues : noter l'heure de la sauvegarde.

## 9. Journaux

- Les journaux de l'application, de PHP et de Nginx partent vers la sortie des conteneurs.
- Docker les fait tourner : 5 fichiers de 10 Mo par conteneur (`logging` dans `compose.prod.yaml`).
- Consultation : `docker compose -f compose.prod.yaml -p dpservices logs --since 1h php`.
- Seules les erreurs sont écrites en production, avec les 50 messages qui les précèdent.

## 9 bis. Surveillance (point E30)

Tout est dans l'application ; aucun service extérieur n'est nécessaire.

- **Tâches planifiées** : `/admin/sync-status`, section « Tâches planifiées ».
  - Pour chaque tâche : dernière exécution (heure de Paris), résultat, durée et nombre d'échecs de suite.
  - « En retard » s'affiche quand une tâche n'a pas tourné depuis plus de deux fois son intervalle. Exemple : le cron est arrêté.
  - Deux exécutions de la même tâche ne se chevauchent jamais : la seconde est notée « ignorée ».
- **Alertes aux administrateurs**, dans la cloche et dans le bloc « À traiter » du tableau de bord :
  - tâche en échec : une alerte par série d'échecs, après 3 échecs de suite pour la synchronisation Google (lancée toutes les 15 minutes) et dès le premier échec pour les tâches quotidiennes ;
  - Google déconnecté (`invalid_grant`) : une alerte (voir docs/GOOGLE_AGENDA.md) ;
  - erreur critique, par exemple une page en erreur 500 :
    - une alerte par erreur et par heure, et au plus 5 par heure en tout ;
    - le texte de l'alerte donne la classe d'erreur, le fichier et la ligne, jamais le message, qui peut contenir un secret ;
    - le détail est dans les journaux (section 9).
- Les exécutions de plus de 30 jours sont effacées par `app:sync-log-purge`.

### Surveillance depuis l'extérieur : `/health` (session 4, point B7)

- `GET https://<domaine>/health` répond `200` et `OK` si l'application et la base répondent, sinon `503` et `KO`. Aucune autre information, aucune session, pas de cache.
- Limite : 30 requêtes par minute et par adresse IP (au-delà : `429`). Une vérification par minute suffit largement.
- À brancher sur un service de surveillance extérieur gratuit (par exemple UptimeRobot, Better Stack ou Uptime Kuma installé ailleurs) :
  - type « HTTP(s) », adresse `https://<domaine>/health`, toutes les 1 à 5 minutes ;
  - alerte si le code n'est pas `200` deux fois de suite ;
  - e-mail ou SMS vers l'administrateur.
- Ce contrôle voit aussi les pannes que l'application ne peut pas signaler elle-même (serveur arrêté, proxy, certificat expiré, base arrêtée).
- Essai à la main : `curl -fsS https://<domaine>/health` doit afficher `OK`.
## 10. Vérifications après mise en service

- [ ] `https://dpservicessud.fr/login` répond ; `curl -I` montre `Strict-Transport-Security`, `X-Frame-Options: DENY` et `X-Content-Type-Options: nosniff`.
- [ ] Le cookie de session est `Secure; HttpOnly; SameSite=Lax`. Sinon, `TRUSTED_PROXIES` est mal réglé.
- [ ] `docker compose … ps` : aucun port publié pour `postgres` et `redis`.
- [ ] `/admin/sync-status` : dernière synchronisation récente, pas d'erreur.
- [ ] La démo affiche le bandeau « Démonstration ».
- [ ] Sur la démo, `app:demo:reset` fonctionne.
- [ ] Sur le site réel, `app:demo:reset` est **refusé**.
- [ ] Une sauvegarde est restaurée dans une base à part, puis vérifiée.
