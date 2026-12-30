# DP Services

Application web de gestion pour une conciergerie de ménage : demandes des propriétaires, planning et missions des agents, checklist et photos de fin, validation par l'administrateur, suivi des prospects et devis.

**[Voir la démo](https://demo.dpservicessud.fr)** · **[Lire l'étude de cas](https://dany-dev.fr/projets/dp-services)**

La démo : trois rôles (administrateur, propriétaire, agent) accessibles en un clic, sans mot de passe. Les données sont fictives et remises à zéro toutes les 6 heures.

[![CI](https://github.com/Danydany140294/DpServices/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Danydany140294/DpServices/actions/workflows/ci.yml)

| Tableau de bord (ordinateur) | Planning (ordinateur) |
|---|---|
| ![Tableau de bord de l'administrateur : demandes en attente, missions du jour, fins de mission à valider](docs/images/tableau-de-bord.webp) | ![Calendrier de la semaine avec les missions par logement et leur état](docs/images/planning.webp) |

| « Votre logement est prêt » (mobile) | Checklist de l'agent (mobile) |
|---|---|
| <img src="docs/images/logement-pret.webp" width="300" alt="Écran du propriétaire : ménage validé, votre logement est prêt, voir les photos"> | <img src="docs/images/checklist.webp" width="300" alt="Checklist de l'agent par pièce, avec les tâches cochées"> |

## Pourquoi ce projet

Une amie a repris une conciergerie et gérait tout par WhatsApp : les demandes des propriétaires, le planning des agents, les photos de fin de ménage. J'ai construit cette application pour réunir tout cela au même endroit, avec un espace pour chaque rôle.

Aujourd'hui, l'application tourne en version démo. Elle n'est pas utilisée au quotidien par l'entreprise.

## Ce qu'elle fait

**Administrateur**
- Tableau de bord du jour : demandes en attente, missions du jour, fins de mission à valider, problèmes signalés.
- Demandes et missions : attribution à un agent (avec une proposition selon le secteur et les disponibilités), validation de la fin.
- Calendrier des missions (mois et semaine), synchronisé avec Google Agenda.
- Utilisateurs, logements, prestations, tarifs, secteurs et fuseaux horaires.
- Rapports mensuels par propriétaire en PDF ; envoi automatique le 1er du mois (désactivé par défaut).
- Acquisition : fiches prospects, score, recherche de lieux (OpenStreetMap), import et export de fichiers, envois d'e-mails et de SMS de prospection, devis en PDF, résumé et suggestion de prestations par IA (Mistral).
- Paramètres, vitrine publique, page « Mise en ligne », historique des actions, écran de synchronisation et des tâches planifiées.

**Propriétaire**
- Demander un ménage, le modifier, l'annuler soi-même jusqu'à 24 h avant l'heure prévue.
- Voir ses logements, son calendrier et ses rapports.
- Après la validation de la fin par l'administrateur : écran « Votre logement est prêt », puis photos de fin.

**Agent**
- Missions du jour et calendrier, uniquement celles qui lui sont attribuées.
- Checklist par pièce, avec commentaire par tâche, puis photos de fin.
- Fin de mission : s'il reste des tâches non cochées ou s'il manque des photos, l'agent doit dire pourquoi ; la fin part ensuite « à valider ».
- Signaler un problème (avec photos), historique, messages.

**Visiteur**
- Vitrine publique de l'entreprise (seulement si l'administrateur l'a publiée) et formulaire de demande de devis.

## Choix techniques

- **Droits par rôle.** Trois rôles Symfony (`ROLE_ADMIN`, `ROLE_OWNER`, `ROLE_CLEANER`). Les chemins sont protégés par rôle dans `config/packages/security.yaml`, et des voters vérifient chaque objet : un propriétaire ne voit que les missions de ses logements, un agent n'agit que sur les missions qui lui sont attribuées (`src/Security/`). Les codes d'accès d'un logement ne sont montrés à l'agent que le jour d'une mission validée.
- **Synchronisation Google Agenda, dans les deux sens.** Création, déplacement et annulation d'une mission sont envoyés à Google. Dans l'autre sens, une tâche planifiée relit l'agenda toutes les 15 minutes, en plus d'un webhook. Un événement supprimé dans Google annule la mission sans la supprimer. Un nouvel événement ne devient une mission que si son logement est reconnu sans ambiguïté ; sinon il reste « non associé » (`src/Service/GoogleSyncService.php`, [docs/GOOGLE_AGENDA.md](docs/GOOGLE_AGENDA.md)).
- **File d'envoi hors connexion pour l'agent.** Les coches, commentaires et photos sont gardés dans le téléphone (IndexedDB) et renvoyés au retour du réseau. Un élément ne quitte la file que lorsque le serveur confirme l'avoir reçu ; le jeton CSRF et les codes d'accès ne sont jamais gardés (`assets/js/agent.js`). Le service worker ne met en cache que les fichiers publics, jamais une page privée (`public/sw.js`).
- **Démo isolée.** Même code que le site réel, installation et base séparées. Les facilités de la démo (entrée en un clic, remise à zéro) ne s'activent que si deux conditions sont réunies : `DEMO_MODE=1` et une base dont le nom contient « demo ». En démo, aucun SMS, e-mail ou appel externe ne part, les comptes de démo ne se modifient pas, les fichiers envoyés ne sont pas enregistrés et les pages ne sont pas indexées (`src/Service/Demo/`, `src/EventSubscriber/DemoGuardSubscriber.php`).
- **Données personnelles.** Codes d'accès des logements chiffrés en base (AES-256-GCM). Export et anonymisation des données d'une personne. Liste d'opposition à la prospection stockée sous forme d'empreintes (SHA-256) et liens de désinscription signés. Effacements automatiques désactivés par défaut et réglables : photos de fin après 90 jours, demandes de la vitrine sans suite après 12 mois, prospects après 6 à 120 mois. Les alertes d'erreur ne contiennent jamais le message d'erreur, qui pourrait contenir une donnée sensible.
- **Limites d'envoi.** Plafonds quotidiens de prospection (10 e-mails et 15 SMS par défaut) et d'appels à Mistral (50 par jour). SMS de prospection seulement de 8 h à 22 h, hors dimanches et jours fériés. Limites d'essais : connexion (5 échecs par identifiant et par adresse IP, puis 15 minutes de blocage), mot de passe oublié (par adresse IP et par e-mail), demandes de devis de la vitrine (5 par heure et par adresse IP), envois sur la démo (120 par 10 minutes). Par défaut, `EXTERNAL_SIMULATION=1` : rien ne part tant que ce n'est pas réglé explicitement.

## Technologies

Versions installées (`composer.lock`, `package-lock.json`, images Docker) :

- PHP 8.4, Symfony 7.4 (framework-bundle 7.4.27), Twig 3.32.1
- Doctrine ORM 3.6.7, DBAL 4.6.0, PostgreSQL 16
- Symfony UX Turbo 3.9.1, Stimulus bundle 3.9.0, Webpack Encore 6.0.0 (Node 22)
- Dompdf 3.1.6 (devis PDF), PhpSpreadsheet 5.13.0 (import et export), google/apiclient 2.19.3 (Google Agenda), Brevo (e-mails et SMS), Mistral (IA), OpenStreetMap Nominatim (recherche de lieux)
- Docker Compose en production : PHP-FPM, Nginx 1.27, cron, PostgreSQL 16, Redis 7 (présent dans les conteneurs, non utilisé par le code actuel)
- Outils : PHPUnit 13.1.13, PHPStan 2.4.1, PHP-CS-Fixer 3.95.33, DAMA Doctrine Test Bundle 8.8.0

## Qualité

- **Tests** : 867 tests PHPUnit (9 297 assertions) dans 156 fichiers (`tests/Functional` et `tests/Unit`), dont 19 fichiers sur la sécurité et les droits. Chaque test tourne dans une transaction annulée à la fin, sur une base PostgreSQL séparée (suffixe `_test`). Les services externes sont simulés.
- **PHPStan** niveau 5, avec les extensions Doctrine et Symfony, et une liste d'erreurs connues (`phpstan-baseline.neon`, 13 entrées) à réduire progressivement.
- **PHP-CS-Fixer** : règles `@Symfony`, vérifiées sans modification.
- **composer audit** : aucune vulnérabilité connue dans les dépendances.
- **Intégration continue** (GitHub Actions, `.github/workflows/ci.yml`) à chaque push et pull request : construction du front, `composer audit`, migrations depuis une base vide et validation du schéma, contrôle du conteneur, des modèles Twig et des fichiers YAML, PHP-CS-Fixer, PHPStan, puis les tests.

## Installation en local

Prérequis : PHP 8.4 avec les extensions `pdo_pgsql`, `intl`, `zip` et `gd`, Composer 2, Node 22, Docker (pour PostgreSQL).

```sh
# Sous Windows, garder les fins de ligne du dépôt (sinon PHP-CS-Fixer signale tous les fichiers) :
git clone -c core.autocrlf=false https://github.com/Danydany140294/DpServices.git
cd DpServices

cp .env.example .env.local        # réglages locaux, sans aucune vraie valeur
docker compose up -d postgres     # PostgreSQL 16 sur le port 5432

composer install
npm ci
npm run build

php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:tarifs:install
php bin/console app:create-admin  # e-mail, nom, mot de passe de 12 caractères ou plus

php -S 127.0.0.1:8000 -t public
```

L'application répond alors sur http://127.0.0.1:8000. Par défaut, aucun SMS, e-mail ou appel externe ne part.

Dans Docker, `docker compose up -d --build` puis `docker compose exec -e COMPOSER_PROCESS_TIMEOUT=0 php composer install` fonctionnent, mais lentement sous Windows (14 min pour `composer install`) ; seule cette étape a été essayée dans le conteneur.

**Retrouver la démo en local** (données inventées, entrée en un clic) : dans `.env.local`, décommenter les trois lignes de la partie « Démonstration », choisir un `DEMO_PASSWORD`, puis :

```sh
php bin/console doctrine:database:create
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:demo:reset
```

### Tests et contrôles

```sh
php bin/console doctrine:database:create --env=test
php bin/console doctrine:migrations:migrate --no-interaction --env=test

php bin/phpunit
php -d memory_limit=1G vendor/bin/phpstan analyse
vendor/bin/php-cs-fixer check --diff
composer audit
```

## Déploiement

Prévu pour deux installations Docker séparées (site réel et démo), chacune avec sa base ; aujourd'hui, seule la démo est en ligne. Sauvegardes, restauration et retour arrière : voir [DEPLOY.md](DEPLOY.md).

## Auteur

Conçu et développé par Dany Dauberton, avec Claude Code comme assistant. — [dany-dev.fr](https://dany-dev.fr)

© Dany Dauberton. Tous droits réservés.
