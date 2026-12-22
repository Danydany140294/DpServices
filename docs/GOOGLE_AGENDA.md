# Google Agenda — document de référence

C'est le seul document sur Google Agenda. Il remplace l'ancien `CRON_GOOGLE_SYNC.md`, qui décrivait une installation sans Docker.
Mise à jour : décembre 2026 (session 2, points B16, E27, E28).

## 1. Ce qui est synchronisé

Un seul agenda Google, celui de `GOOGLE_CALENDAR_ID`, et les missions de l'application.

### Application → Google
Ces envois sont immédiats, à chaque action :
- **création ou validation** d'une mission : un événement « Ménage <logement> » est créé ;
- **changement de date, d'heure ou d'agent** : l'événement est mis à jour ;
- **annulation** : l'événement est **conservé** et son titre devient « ANNULÉ - Ménage <logement> » (décision B16).
  - Il n'est jamais réimporté.
  - Il ne réactive jamais la mission.
  - Le préfixe n'est jamais doublé.

Si Google ne répond pas, la mission est marquée « à renvoyer ». Elle repart au passage suivant de la synchronisation.

### Google → application
Ces changements arrivent par le webhook et par le passage automatique toutes les 15 minutes.
- **Déplacement dans Google** :
  - il s'applique à la mission ;
  - l'admin et l'agent sont prévenus, avec l'ancienne et la nouvelle valeur ;
  - si les deux côtés ont changé, la modification la plus récente l'emporte.
- **Événement supprimé dans Google** : la mission est **annulée**, jamais supprimée, et l'admin est prévenu.
  - Un événement qui manque simplement dans une liste n'est **pas** une suppression. Il faut une confirmation de Google : statut « cancelled », ou réponse 404/410.
- **Mission terminée ou « fin à valider »** : elle n'est jamais modifiée depuis Google.
- **Nouvel événement** : il devient une mission seulement si son logement est reconnu sans ambiguïté. Sinon, il apparaît dans « Événements non associés » sur la page de diagnostic.
  - Une mission créée ainsi prend la prestation par défaut **« Ménage Standard  T1/T2 »**, avec deux espaces. Elle doit exister, sinon la synchronisation s'arrête en erreur.
- **Événement titré « ANNULÉ - … »** (ou « ANNULE », quelle que soit la casse) : il est ignoré s'il est inconnu.

## 2. Mise en place (site réel uniquement, jamais en démo)

1. **Console Google Cloud**, projet de l'entreprise :
   - activer l'API Google Calendar ;
   - créer un identifiant OAuth de type « Application Web » ;
   - ajouter `https://dpservicessud.fr/google/callback` dans les URI de redirection autorisées ;
   - sur l'écran de consentement OAuth, **passer l'application « En production »**. En mode « Test », Google retire l'accès au bout de **7 jours** (erreur `invalid_grant`, voir la section 5).
2. Remplir `GOOGLE_CALENDAR_CLIENT_ID`, `GOOGLE_CALENDAR_CLIENT_SECRET`, `GOOGLE_CALENDAR_REDIRECT_URI` et `GOOGLE_CALENDAR_ID` dans `.env.prod.local` (voir `docs/VARIABLES.md`).
3. **Obtenir le jeton**, sur le serveur :
   ```sh
   APP_TAG=$(git rev-parse --short HEAD) APP_ENV_FILE=.env.prod.local \
     docker compose -f compose.prod.yaml --env-file .env.prod.local -p dpservices exec php php bin/console app:google-auth
   ```
   - Ouvrir le lien affiché, en étant connecté avec le compte Google de l'agenda, et accepter.
   - Google redirige vers `/google/callback?code=…`. Cette page n'existe pas : c'est normal. Copier la valeur de `code` dans l'adresse, puis la coller dans la commande.
   - Mettre le jeton affiché dans `GOOGLE_CALENDAR_REFRESH_TOKEN`, puis redémarrer : `sh bin/ops/deploy.sh dpservices .env.prod.local`.
   - « Aucun refresh_token reçu » : retirer l'accès de l'application sur https://myaccount.google.com/permissions, puis relancer.
4. **Webhook**, optionnel mais recommandé :
   - remplir `GOOGLE_WEBHOOK_URL=https://dpservicessud.fr/webhook/google-calendar` et `GOOGLE_WEBHOOK_CHANNEL_TOKEN` (32 caractères aléatoires ou plus) ;
   - puis lancer `… exec php php bin/console app:google-watch`.
   - Le canal expire de lui-même. Le cron le renouvelle chaque nuit (`--force` pour forcer).
   - Sans adresse de webhook, `app:google-watch` s'arrête en erreur chaque nuit : commenter sa ligne dans `docker/prod/crontab`.
5. Créer la prestation « Ménage Standard  T1/T2 » si la base est neuve.
6. Lancer une première synchronisation à la main, puis ouvrir `/admin/sync-status` :
   ```sh
   … exec php php bin/console app:sync-google-pull
   ```

## 3. Tâches planifiées (conteneur `cron`, heure de Paris)

| Tâche | Quand | Rôle |
|---|---|---|
| `app:sync-google-pull` | toutes les 15 min | Lit Google, applique les changements, renvoie les envois en échec. Verrou : deux passages ne se chevauchent jamais. |
| `app:google-watch` | 3 h 30 | Renouvelle le canal du webhook. |
| `app:sync-log-purge` | dimanche 4 h 15 | Efface le journal de synchronisation de plus de 30 jours. |

Le webhook déclenche la même synchronisation que la tâche des 15 minutes. La tâche des 15 minutes reste le filet de sécurité.

## 4. Diagnostic : `/admin/sync-status`

La page montre :
- la dernière synchronisation réussie ;
- les erreurs des dernières 24 h ;
- les 50 dernières lignes du journal ;
- les événements Google non associés à un logement ;
- les missions en attente de renvoi vers Google ;
- et, si la connexion Google est perdue, un encadré rouge avec les étapes de reconnexion (section 5).

## 5. « Google Agenda est déconnecté » (invalid_grant)

**Causes** :
- application restée en mode « Test » dans la console Google (expiration au bout de 7 jours) ;
- accès retiré depuis le compte Google ;
- mot de passe du compte changé ;
- jeton inutilisé pendant 6 mois.

**Ce que fait l'application** (point E27) :
- la synchronisation s'arrête **avant toute modification** ;
- les missions continuent de fonctionner dans l'application ;
- les envois vers Google sont gardés et repartiront après la reconnexion ;
- les administrateurs reçoivent **une seule** notification, pas une toutes les 15 minutes ;
- `/admin/sync-status` affiche l'encadré rouge ;
- l'alerte disparaît d'elle-même à la première synchronisation réussie, et une nouvelle panne sera de nouveau signalée.

**Reconnexion** :
1. Relancer `app:google-auth` (section 2, étape 3).
2. Remplacer `GOOGLE_CALENDAR_REFRESH_TOKEN` dans `.env.prod.local`.
3. Redémarrer (`deploy.sh` ou `docker compose … up -d php cron`).
4. Lancer `app:sync-google-pull`, ou attendre 15 minutes.

## 6. Simulation et démo

- Avec `EXTERNAL_SIMULATION=1`, la valeur par défaut, ou `DEMO_MODE=1` : **aucun appel à Google**. Un agenda simulé en mémoire remplace Google (`SimulatedCalendarGateway`).
- En démo, le webhook est désactivé.
- Les tests automatiques utilisent cet agenda simulé : `tests/Functional/Google/`.

## 7. Ce qui n'a pas été essayé avec le vrai Google

Tout ce document a été vérifié avec l'agenda simulé et les tests automatiques, **pas avec un vrai compte Google**. Aucun appel réel n'a été fait pendant les sessions de correction.

À faire une fois, sur le vrai site, avec une mission de test :
- créer ;
- déplacer dans l'application, puis dans Google ;
- annuler ;
- supprimer dans Google.
