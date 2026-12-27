# Architecture — Scout Market

> Organisation du projet, stack technique, commandes et gestion des données.
> Versions exactes : `app/composer.json`, `composer.lock`, Dockerfiles et fichiers Compose.

## 01 Vue d'ensemble

```text
Navigateur ──HTTPS──▶ Nginx ──FastCGI──▶ PHP-FPM (Symfony)
                                            │
                                            ├──▶ PostgreSQL 18   (schéma : Liquibase)
                                            └──▶ SMTP            (invitations, mots de passe)

Service maintenance : purge des données expirées et des jetons de réinitialisation (tâches planifiées)
Service backup      : sauvegardes chiffrées de la base
```

## 02 Stack

| Couche | Technologie |
|---|---|
| Langage | PHP 8.4 |
| Framework | Symfony 8.1, Doctrine ORM (mapping et requêtes) |
| Interface | Twig, AssetMapper, Symfony UX (Turbo, Stimulus), Dompdf (PDF), export Excel |
| Base de données | PostgreSQL 18 |
| Migrations | Liquibase (seule source du schéma) |
| Tests | PHPUnit, Playwright + Axe |
| Qualité | PHP-CS-Fixer (`make style`), PHPStan (`make analyse-statique`) |
| Exécution | Docker Compose : `php`, `nginx`, `database`, `liquibase`, `maintenance`, `backup` |

## 03 Commandes `make`

| Usage | Commandes |
|---|---|
| Inventaire | `make help` |
| Installation | `make install`, `make build`, `make rebuild`, `make composer-install` |
| Environnement | `make up`, `make down`, `make restart`, `make ps`, `make logs SERVICE=php`, `make shell` |
| Symfony | `make console ARGS="about"`, `make composer ARGS="…"`, `make cache-clear`, `make assets-compile` |
| Base | `make db-validate`, `make db-status`, `make db-sql`, `make db-update`, `make db-update-dev`, `make dev-data`, `make db-history`, `make db-shell` |
| Qualité | `make style`, `make style-fix`, `make analyse-statique`, `make doctrine-validate` |
| Tests | `make test`, `make test-db-reset`, `make test-accessibility`, `make test-e2e`, `make test-recette` (recette déployée, hors CI), `make production-smoke` |
| Livraison | `make prod-config`, `make release-config`, `make release-verify`, `make release-db-status` |
| Exploitation | `make backup-now`, `make backup-restore-test`, `make maintenance-now`, `make db-performance-report` |
| Destructif (accord requis) | `make reset`, `make prod-db-roles-finalize` |

## 04 Structure du projet

```text
scout-market/
├─ app/                      application Symfony
│  ├─ src/
│  │  ├─ Controller/         orchestration HTTP, aucune règle métier
│  │  ├─ Service/            règles métier (calculs de commande, stock, distribution, PDF, Excel…)
│  │  ├─ Entity/ Repository/ Enum/   modèle Doctrine et requêtes
│  │  ├─ Security/           contrôle des comptes, CSP
│  │  ├─ Command/            purges, jeu de données de développement
│  │  └─ Twig/ Logging/ Doctrine/
│  ├─ templates/             gabarits par domaine (denree, menu, commande, distribution…) + components/
│  ├─ assets/                CSS, contrôleurs Stimulus, images, polices
│  ├─ config/                configuration Symfony
│  └─ tests/                 PHPUnit
├─ database/changelog/       Liquibase : V001…V009 à la racine + master
├─ docker/                   images php, nginx, postgres, liquibase (+ maintenance.sh)
├─ tests/                    Playwright : accessibility/, e2e/, recette/, infrastructure/
├─ scripts/                  CI, smoke test, jeu de données de recette, vérification des images
├─ compose*.yaml             dev, production, livraison par images (release)
└─ Makefile                  point d'entrée des commandes
```

## 05 Configuration importante

- Modèles : `.env.example` (Compose) et `app/.env.example` (Symfony) ; valeurs réelles hors Git.
- Variables clés : `APP_ENV`, `APP_SECRET`, `APP_PUBLIC_URL`, `DEFAULT_URI`, `MAILER_DSN`, `MESSENGER_TRANSPORT_DSN`,
  `POSTGRES_*` (rôles admin, application, migrateur, sauvegarde, healthcheck), `TRUSTED_PROXIES`, `TRUSTED_HOST_PATTERN`,
  `BACKUP_AGE_RECIPIENT` (clé publique de chiffrement des sauvegardes).
- Images : versions et digests épinglés (`*_VERSION`, `*_IMAGE_DIGEST`) ; la livraison utilise des images GHCR par digest.
- Sécurité : `app/config/packages/security.yaml`, CSP dans `Security/ContentSecurityPolicySubscriber.php`.
  La session est revérifiée à chaque requête (`Utilisateur::isEqualTo`) : compte actif, identifiant, mot de passe et rôles inchangés.
- Journaux de production : JSON sur la sortie d'erreur (`config/packages/monolog.yaml`), collectés et tournés par le pilote
  `json-file` de Docker (`compose.prod.yaml`) ; `docker/php/php-fpm.conf` évite la coupure des lignes longues.
  `var/log` reste un tmpfs de taille bornée, sans journal attendu. Le canal `securite` a son propre gestionnaire,
  au niveau `info` (`securite.md` A09).

## 06 Données

### Règles communes

- Liquibase possède le schéma ; Doctrine ne génère jamais de migration (`doctrine-validate` utilise `--skip-sync`).
- Changesets `Vxxx__description.sql` dans `database/changelog/`, immuables une fois appliqués ; toute évolution = nouveau fichier.
- Migrations par étapes réversibles : ajouter, migrer les données, puis supprimer l'ancien élément dans une version ultérieure.
- Rôles PostgreSQL limités : l'application n'a pas les droits de modifier le schéma.
- Identifiants en UUID v7 (`Entity/EntityIdTrait.php`) ; aucun entier auto-incrémenté exposé.
- Dates et heures en `TIMESTAMPTZ`, stockées en UTC, affichées en `Europe/Paris` (`docker/php/php.ini`).
- Chaque table portant une donnée personnelle a sa règle de purge dans `confidentialite.md`.

### Propre au projet

- Chaque nouveau changeset est inclus explicitement dans `db.changelog-master.yaml` (pas d'`includeAll`).
- Données de développement : `make dev-data` (commande `ChargerJeuDonneesDeveloppementCommand`), jamais hors local.
- Vérifier avec `make db-validate` et `make db-sql` ; sauvegarde restaurable avant toute migration durable.

## 07 Conventions de code

- Code, tables et colonnes en français (exception à la règle commune, `decisions.md`) ; textes d'interface en français.
- Style : PHP-CS-Fixer (`make style`) ; analyse statique : PHPStan (`make analyse-statique`).
- Une fonctionnalité = contrôleur + service + dossier de gabarits dédié.

## 08 Tests

| Type | Outil | Commande | Obligatoire quand |
|---|---|---|---|
| Unitaires et métier | PHPUnit | `make test` | Toujours |
| Cloisonnement | PHPUnit (tests fonctionnels) | `make test` | L'accès aux données change |
| Accessibilité | Playwright + Axe | `make test-accessibility` | L'interface change |
| Parcours | Playwright | `make test-e2e` | Un parcours change |
| Parcours sur la recette déployée | Playwright | `make test-recette` | Avant promotion en production (par `controleur` mode recette, jamais en CI) |
| Configuration de production | Compose | `make production-smoke` | Compose ou images changent |

- `tests/Functional/Securite/MatriceAccesTest.php` fixe le code HTTP de chaque route pour chaque profil (anonyme,
  unité, gestionnaire, administrateur) : une route ajoutée sans ligne dans la matrice fait échouer la suite.
- Couverture : la CI installe PCOV (version et empreinte fixées) dans le seul conteneur de test, jamais dans les
  images livrées, puis échoue si la couverture des lignes de `app/src` passe sous le seuil donné à
  `scripts/verifier-couverture.py` dans `.github/workflows/ci.yaml` (76 %).

## 09 Flux et frontières de sécurité

| Frontière | Contrôle |
|---|---|
| Navigateur → Nginx | HTTPS, en-têtes de sécurité (HSTS, CSP, `X-Content-Type-Options`, `Referrer-Policy`, `frame-ancestors`) |
| Nginx → Symfony | Proxies de confiance (`TRUSTED_PROXIES`), hôtes autorisés (`TRUSTED_HOST_PATTERN`) |
| Symfony → données | Pare-feu `security.yaml` (refus par défaut), contrôle par unité, requêtes Doctrine paramétrées |
| Écran de distribution public | Jeton dans l'URL (`/distribution/{jeton}`), valable un an, compte `ROLE_TECHNIQUE` sans connexion |
| Symfony → SMTP | Identifiants côté serveur uniquement |

## 10 Performance et scalabilité

| Sujet | Règle |
|---|---|
| Cache | Pas de cache applicatif aujourd'hui. Si un calcul coûteux est réutilisé (besoins par grille, stock dynamique) : pool Symfony `cache.app`, invalidé à l'écriture. Assets compilés et servis par Nginx. |
| Tâches longues | Hors requête : commande Symfony lancée par le service `maintenance`, ou message Messenger `async`. Aujourd'hui `MESSENGER_TRANSPORT_DSN=sync://` : prévoir un worker avant de passer en asynchrone. |
| Requêtes | Index et observabilité ajoutés en V005 ; `make db-performance-report` liste les requêtes coûteuses. Éviter les N+1. |
| PDF et exports | Générés à la demande (fiches recettes, listes de courses, Excel) ; surveiller le volume avant d'ajouter un export lourd. |
| Modularité | Une fonctionnalité = contrôleur + service + dossier de gabarits dédié. |
