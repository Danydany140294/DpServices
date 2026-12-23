# Variables d'environnement — DP Services

Les valeurs par défaut, **sans aucun secret**, sont dans `.env` (versionné).
Les vraies valeurs vont :

- en développement : dans `.env.local` (jamais versionné) ;
- en production : dans `.env.prod.local` (installation réelle) et `.env.demo.local` (démonstration), sur le serveur uniquement, droits `600`, jamais dans le dépôt ni dans l'image Docker (`.dockerignore`).

Obligatoire = l'application ne démarre pas ou une fonction est inutilisable sans elle.

## Socle

| Variable | Obligatoire | Rôle | Réel | Démo |
|---|---|---|---|---|
| `APP_ENV` | oui | `prod` en production (forcé par `compose.prod.yaml`) | `prod` | `prod` |
| `APP_SECRET` | oui | Clé de signature (CSRF, liens de désinscription, « se souvenir de moi »). 32 caractères aléatoires ou plus, **différente** entre réel et démo. La changer invalide les liens de désinscription déjà envoyés. | secret | secret |
| `DEFAULT_URI` | oui | Adresse publique, utilisée pour les liens dans les e-mails/SMS envoyés par les commandes | `https://dpservicessud.fr` | `https://demo.dpservicessud.fr` |
| `TRUSTED_PROXIES` | `private_ranges` en production | IP du proxy HTTPS placé devant l'application, séparées par des virgules, ou `private_ranges` (toutes les adresses privées : PHP voit toujours la passerelle du réseau Docker). Vide = pas de proxy. Session 4 (`TrustedProxyTest`) : avec `private_ranges`, HTTPS, l'IP du visiteur et la connexion (protection CSRF par l'en-tête Origin) fonctionnent derrière un proxy en conteneur ; vide, la connexion est **refusée** derrière un proxy HTTPS. Mal réglée : l'application se croit en HTTP (pas de HSTS, cookie non « secure ») et la limitation des tentatives de connexion vise l'IP du proxy. | à fournir | à fournir |
| `DATABASE_URL` | oui | Connexion PostgreSQL, ex. `postgresql://USER:MDP@postgres:5432/BASE?serverVersion=16&charset=utf8`. En démo, le nom de base **doit contenir `demo`** (garde-fou de `app:demo:reset`). | base réelle | ex. `dp_demo` |
| `ACCESS_CODES_KEY` | oui pour les codes d'accès | Clé de chiffrement des codes d'accès des logements (partie 2 c). 32 octets en base64 : `openssl rand -base64 32`. **Différente** entre réel et démo. Vide : les codes ne peuvent pas être enregistrés (message clair dans le formulaire). **À sauvegarder hors du serveur** (gestionnaire de mots de passe) : sans elle, les codes déjà enregistrés sont illisibles, la sauvegarde de la base ne suffit pas. Ne jamais la changer sans avoir d'abord recopié les codes. | secret | secret |
| `POSTGRES_DB`, `POSTGRES_USER`, `POSTGRES_PASSWORD` | oui (Docker) | Création du conteneur PostgreSQL ; doivent correspondre à `DATABASE_URL` | secret | secret |
| `REDIS_URL` | non | Présent dans `.env`, non utilisé par le code actuel | — | — |
| `MESSENGER_TRANSPORT_DSN` | oui | File de messages (Doctrine par défaut) ; les e-mails sont envoyés en direct (`sync`) | défaut | défaut |
| `MAILER_DSN` | oui pour envoyer | Fournisseur d'e-mails, ex. `brevo+api://CLE@default`. `null://null` = aucun envoi. L'expéditeur est fixé dans `config/packages/mailer.yaml`. | secret | sans effet (simulé) |

## Modes

| Variable | Valeurs | Rôle |
|---|---|---|
| `DEMO_MODE` | `0` / `1` | `1` = installation de démonstration : bandeau, statistiques fictives autorisées, `app:demo:reset` autorisé, **tous** les services externes simulés même si de vraies clés sont présentes (décisions 1 et 2), webhook Google désactivé. **Jamais `1` sur le vrai site.** |
| `DEMO_PASSWORD` | 8 caractères ou plus | Mot de passe commun des comptes inventés recréés par `app:demo:reset`. Démo uniquement. |
| `DEMO_URL` | adresse `https://…` | Session 4 : sur le **vrai site**, ajoute le lien « Voir la démonstration » sous le formulaire de connexion. Vide = pas de lien. Toute valeur qui n'est pas une adresse http(s) complète est ignorée ; jamais affiché sur la démo elle-même. |
| `DEMO_EMAIL_DOMAIN` | nom de domaine | Session 4 : domaine des identifiants de démo `admin@`, `proprietaire1@` à `proprietaire3@`, `menage1@` et `menage2@` (mêmes noms que l'ancienne démo). Vide = `demo.test`. Démo uniquement ; aucun e-mail ne part en démo. |
| `EXTERNAL_SIMULATION` | `0` / `1` | `1` = aucun SMS, e-mail, appel Google, Mistral ou Nominatim réel, hors démo (recette). **Vaut `1` par défaut** (`.env`) : le vrai site doit mettre **explicitement** `0` dans `.env.prod.local`, sinon rien ne part (et un bandeau « Mode simulation » s'affiche pour l'admin). `deploy.sh` prévient si la ligne manque. |
| `HTTP_BIND` | adresse IPv4, défaut `127.0.0.1` | Session 4 : adresse où Nginx est publié. `127.0.0.1` si le proxy HTTPS tourne sur l'hôte ; adresse du pont Docker (souvent `172.17.0.1`) s'il tourne lui-même dans un conteneur et passe par `host.docker.internal`. `0.0.0.0`, `::` ou vide sont **refusés** par `bin/ops/check-env.sh` (lancé par `deploy.sh` et `rollback.sh`). |
| `PHP_MEM_LIMIT`, `CRON_MEM_LIMIT`, `POSTGRES_MEM_LIMIT` | défaut `512m`, `384m`, `256m` | Session 4 : limites de mémoire des conteneurs PHP, cron et PostgreSQL (Nginx 64 Mo et Redis 128 Mo, fixes). Mesuré en répétition : PHP 213 Mo au plus fort sous 10 requêtes simultanées, PostgreSQL 45 Mo, une installation au repos environ 120 Mo. Au-delà de la limite, Docker arrête le processus fautif (un processus PHP est relancé par PHP-FPM). |
| `HTTP_PORT` | ex. `8080` / `8081` | Port de Nginx sur `HTTP_BIND`, différent pour chaque installation sur le même serveur (1024 à 65535). |
| `CRONTAB` | `crontab` / `crontab.demo` | Tâches planifiées du conteneur `cron` (`docker/prod/`). |
| `APP_TAG`, `APP_ENV_FILE` | — | Fixées par `bin/ops/deploy.sh` (version déployée, fichier d'environnement). |

## Prospection (décision 5)

| Variable | Défaut | Rôle |
|---|---|---|
| `PROSPECTION_MAX_EMAILS_PER_DAY` | `10` | Plafond quotidien d'e-mails de prospection (manuels, groupés et planifiés confondus ; les envois simulés comptent). |
| `PROSPECTION_MAX_SMS_PER_DAY` | `15` | Idem pour les SMS. |
| `PROSPECTION_SIMULATION` | `1` | `1` = rien ne part, chaque envoi est tracé « simulé ». Passer à `0` sur le vrai site seulement quand les fiches prospects ont un type renseigné. Toujours simulé en démo. |

## Services externes

| Variable | Rôle |
|---|---|
| `BREVO_API_KEY`, `SMS_SENDER_NAME` | Envoi de SMS (Brevo) ; nom d'expéditeur affiché (11 caractères max). |
| `BREVO_SMS_WEBHOOK_SECRET` | Session 4 : jeton du webhook SMS de Brevo (réponses STOP, désinscriptions → liste d'opposition). Vide = webhook désactivé (404) ; 24 caractères au moins (ex. `openssl rand -hex 32`). Brevo doit l'envoyer dans l'en-tête `X-Webhook-Token` (champ `headers` à la création du webhook). Toujours désactivé en démonstration. |
| `MISTRAL_API_KEY` | Génération de textes (résumés, propositions de messages). |
| `MISTRAL_MAX_CALLS_PER_DAY` | Plafond d'appels réels à Mistral par jour (heure de Paris). 50 par défaut, 0 = aucun. |
| `GOOGLE_CALENDAR_CLIENT_ID`, `GOOGLE_CALENDAR_CLIENT_SECRET`, `GOOGLE_CALENDAR_REDIRECT_URI`, `GOOGLE_CALENDAR_REFRESH_TOKEN`, `GOOGLE_CALENDAR_ID` | Accès à l'agenda Google synchronisé. Le jeton se génère avec `app:google-auth`. `GOOGLE_CALENDAR_REDIRECT_URI` doit être déclarée dans la console Google. |
| `GOOGLE_WEBHOOK_URL` | Adresse **https** publique du webhook, ex. `https://dpservicessud.fr/webhook/google-calendar` (décision 6). Vide = pas de webhook, seul le cron des 15 minutes synchronise. |
| `GOOGLE_WEBHOOK_CHANNEL_TOKEN` | Jeton partagé avec Google (32 caractères aléatoires ou plus), vérifié à chaque notification. |
| `GOOGLE_PLACES_API_KEY` | Présente dans `.env`, non utilisée (la recherche de prospects passe par Nominatim). |
| `GOOGLE_API_KEY`, `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_AUTH_CONFIG` | Lues par `config/packages/google_apiclient.yaml` (recette du paquet), service non utilisé par le code : à laisser non définies. |

## Scripts de l'hôte (sauvegarde, session 4)

Ces variables ne vont pas dans `.env.prod.local` : elles sont données sur la ligne de la crontab de l'hôte (voir DEPLOY.md, section 5).

| Variable | Défaut | Rôle |
|---|---|---|
| `KEEP_DAYS` | `30` | Jours de conservation des sauvegardes (locales et copie externe en dossier). |
| `MIN_FREE_MB` | `2048` | Place libre minimale ; la sauvegarde refuse de commencer en dessous (ou sous deux fois la taille de la précédente). |
| `BACKUP_OFFSITE_DIR` | vide | Destination de la copie chiffrée hors du serveur : dossier, ou `utilisateur@hôte:chemin`. Vide = pas de copie externe (signalé « copie externe : non configurée »). |
| `BACKUP_KEY_FILE` | — | Fichier de la phrase de passe de chiffrement (droits 600, 32 caractères au moins). Copie à garder hors du serveur. |
| `BACKUP_RECORD` | `1` | `0` : ne pas signaler le résultat à l'application. |

## Production : exemple de `.env.prod.local` (valeurs à remplacer)

```dotenv
APP_SECRET=<32+ caractères aléatoires>
DEFAULT_URI=https://dpservicessud.fr
TRUSTED_PROXIES=private_ranges
POSTGRES_DB=dp_services
POSTGRES_USER=dp_services
POSTGRES_PASSWORD=<mot de passe long>
DATABASE_URL=postgresql://dp_services:<mot de passe>@postgres:5432/dp_services?serverVersion=16&charset=utf8
MAILER_DSN=brevo+api://<clé>@default
BREVO_API_KEY=<clé>
MISTRAL_API_KEY=<clé>
GOOGLE_CALENDAR_CLIENT_ID=<…>
GOOGLE_CALENDAR_CLIENT_SECRET=<…>
GOOGLE_CALENDAR_REDIRECT_URI=https://dpservicessud.fr/google/callback
GOOGLE_CALENDAR_REFRESH_TOKEN=<…>
GOOGLE_WEBHOOK_URL=https://dpservicessud.fr/webhook/google-calendar
GOOGLE_WEBHOOK_CHANNEL_TOKEN=<32+ caractères aléatoires>
DEMO_MODE=0
EXTERNAL_SIMULATION=0
PROSPECTION_SIMULATION=1
HTTP_BIND=127.0.0.1
HTTP_PORT=8080
CRONTAB=crontab
```

Pour la démo (`.env.demo.local`) : autre `APP_SECRET`, base dont le nom contient `demo`, `DEFAULT_URI=https://demo.dpservicessud.fr`, `DEMO_MODE=1`, `DEMO_PASSWORD=<…>`, `HTTP_PORT=8081`, `CRONTAB=crontab.demo`, et **aucune vraie clé** (elles seraient de toute façon ignorées).
