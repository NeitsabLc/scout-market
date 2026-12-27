# Infra — Scout Market

> Fonctionnement général de la CI, des versions, des images et de la livraison.
> Dépôt public : machines, adresses, domaines, accès et état déployé sont dans la documentation
> d'exploitation privée (projet Infra Homelab), jamais ici.

## 01 Cycle complet

```text
branche ──PR──▶ CI ──squash──▶ main ──▶ PR Release Please ──fusion──▶ tag vX.Y.Z + GitHub Release
                                                                           │
                     ┌─────────────────────────────────────────────────────┘
                     ▼
     Publication des images de version : 5 images ▶ SBOM + provenance ▶ signature ▶ test par digest ▶ promotion GHCR
                     │
                     ▼ automatique
               RECETTE (dépôt de déploiement privé)
                     │
                     ▼ manuel : workflow de production du dépôt de déploiement + confirmation production-VERSION
               PRODUCTION
```

## 02 Intégration continue (sur chaque PR vers `main`)

| Workflow / job | Contrôle |
|---|---|
| Titre conventionnel | Titre de PR au format Conventional Commits (workflow réutilisable) |
| Qualite rapide | Version applicative, secrets (Trivy), refus des PHP vulnérables, image Playwright de la recette alignée sur le verrou npm, configuration Compose, audit npm |
| Betterleaks | Recherche de secrets dans l'historique |
| Validation Liquibase | Changelogs validés sur une base isolée |
| Tests applicatifs | Audits Composer et ImportMap, mapping Doctrine, assets, PHPStan, style, PHPUnit, Axe, Playwright |
| Image (matrice) | Construction et analyse Trivy de chaque image |
| Qualite et tests | Job de synthèse exigé par la protection de `main` |
| Verification de production (`production-smoke.yaml`) | Superposition Compose de production sur une installation isolée |

- Rapports Trivy publiés dans GitHub Security ; actions épinglées par SHA ; permissions en lecture par défaut.
- Dependabot : Composer, npm, GitHub Actions, images Docker.
  Composer : groupe `symfony`, puis groupe `outils-qualite` (PHP-CS-Fixer, PHPStan, PHPUnit ; développement, mineures et
  correctives), pour ne pas atteindre la limite de PR ouvertes ; un échec sur un outil retient tout le groupe.
  `endroid/qr-code` ignoré à partir de la 6.2 (exige PHP 8.5), mises à jour de sécurité comprises : règle à retirer avec le passage des images à PHP 8.5.
  Images Docker (`docker/php`, `docker/postgres`, `docker/liquibase`) : une seule entrée et un groupe `images-docker`,
  pour regrouper les montées des trois Dockerfiles (regroupement entre dossiers à confirmer sur le premier passage).
- `PLAYWRIGHT_IMAGE` (`ci.yaml`) n'est pas utilisée par la CI : le testeur de recette y lance la suite `tests/recette/`. Dependabot ne la suit pas : `dependabot.yml` ignore donc `@playwright/*` et `playwright*`, montés à part (une fois par mois environ) dans une PR qui change aussi cette ligne ; y reporter la version et le digest d'index (`docker buildx imagetools inspect`), sinon le contrôle de la qualité rapide échoue.
- Une version tout juste publiée attend 3 jours avant d'être proposée (`cooldown`) ; les mises à jour de sécurité n'attendent pas.
- Miroir GitLab SGDF (`miroir-gitlab.yaml`) : chaque push sur `main` et chaque tag `v*` sont recopiés ;
  sur GitLab, `.gitlab-ci.yml` n’exécute que le composant de sécurité PNB (Betterleaks).

### Garde d'auteur (`garde-auteur.yml`, sur chaque PR vers `main`)

Le contrôle `garde-auteur` vérifie qui a écrit et poussé la PR. Il admet :

- une PR du propriétaire dont aucun commit ni aucune poussée ne vient d'une App ; une PR de version ne change en plus
  que ses fichiers de version (liste en tête du workflow, à compléter si Release Please en suit un nouveau) ;
- une PR Dependabot Composer ou npm : commits signés, poussées de Dependabot seul, manifestes et verrous seuls ;
- une PR Dependabot d'actions ou d'images, sous les mêmes conditions sur ses fichiers : le contrôle reste rouge tant
  que le propriétaire ne l'a pas relancé (« Re-run jobs »), après relecture et juste avant de fusionner.

Il tourne sur `pull_request_target` : c'est la version de `main` qui s'exécute, sans récupérer ni lancer de code de la
PR ; toute sa logique est dans le YAML, testée par `tests/infrastructure/test_garde_auteur.py`. Une modification ne
prend donc effet qu'une fois fusionnée. Le rendre obligatoire se règle dans le ruleset de `main`, pas dans le dépôt.

Refus à prévoir : un commit ou une poussée du propriétaire (« Update branch » compris) sur une branche Dependabot, et
un commit de Dependabot repris sur une autre branche. Pour compléter une montée (par exemple un fichier que
Dependabot ne suit pas), reprendre le changement sur une branche neuve, avec des commits à son propre nom (après un `cherry-pick` :
`git commit --amend --reset-author`).
Un journal des poussées qui ne remonte pas à la création de la branche est aussi refusé : supprimer la branche puis la
recréer (Release Please recrée la sienne).

## 03 Versions (Release Please)

- Chaque fusion dans `main` lance **Préparer ou publier une version** (`release-please.yml`).
- Release Please ouvre ou actualise une PR de version ; elle met à jour `CHANGELOG.md`, `version.txt` et la version dans `app/config/services.yaml`.
- La fusion de cette PR crée le tag `vX.Y.Z` et la GitHub Release. Ne jamais créer de tag à la main.
- `feat` → mineure, `fix` → corrective, `!` → majeure.

## 04 Images

| Image | Rôle |
|---|---|
| `scout-market-php` | Application Symfony (PHP-FPM) et commandes de maintenance |
| `scout-market-nginx` | Serveur web et assets compilés |
| `scout-market-postgres` | PostgreSQL 18 et rôles limités |
| `scout-market-liquibase` | Migrations du schéma |
| `scout-market-backup` | Sauvegardes chiffrées |

- Publiées dans GHCR avec SBOM et provenance, signées sans clé (Cosign + OIDC GitHub).
- Toujours consommées **par digest** ; vérification : `make release-verify`.
- Une version existante se reteste et se repromeut en relançant **Publication des images de version** à la main.

## 05 Livraison

| Environnement | Déclenchement | Garde-fous |
|---|---|---|
| Recette | **Automatique** après la publication des images d'une release | Manifeste immuable (digests), migrations, contrôle HTTPS |
| Production | **Manuel** : workflow du dépôt de déploiement, version + saisie `production-VERSION` | Environnement GitHub protégé, sauvegarde avant migration (`release-backup-now`), vérification des signatures |

- Le déploiement est exécuté par le dépôt de déploiement privé, sur un runner auto-hébergé.
- Une release publiée ne prouve pas son déploiement : vérifier le manifeste et l'état réel.
- Lien public de distribution (V009) et retour à une version antérieure : pendant le retour arrière, un lien au nouveau
  format (64 caractères) ne fonctionne pas ; redistribuer celui qu'affiche la configuration de distribution. Avant
  la remontée de version, désactiver la saisie publique ; dès la remontée, régénérer le lien, puis seulement rouvrir
  la saisie et diffuser le nouveau lien.
- Jamais de données de développement en recette ou en production ; le jeu de recette dédié est chargé par `scripts/charger-jeu-donnees-recette.sh [AAAA-MM-JJ]`, sur accord, avec le compte applicatif PostgreSQL (le compte de supervision n'a aucun droit sur le schéma). Ses grilles couvrent 14 jours à partir de la date donnée, par défaut le jour calendaire de Paris.

## 06 Secrets

- Valeurs locales dans les fichiers d'environnement ignorés par Git ; modèles : `.env.example`, `app/.env.example`.
- CI : `RELEASE_PLEASE_TOKEN` (PR de version, tag, release) et `HOMELAB_DEPLOY_DISPATCH_TOKEN` (déclenchement de la recette) ;
  le `GITHUB_TOKEN` natif publie les images. Détail et droits minimaux : `GITHUB_SETUP.md`.
- Sauvegardes chiffrées avec une clé publique ; la clé privée reste hors des serveurs et des archives.
- Ne documenter que des noms de variables, jamais de valeurs.

## 07 Parcours sur la recette déployée

- `make test-recette` (`npm run test:recette`, dossier `tests/recette/`) rejoue des parcours connectés sur la recette : lecture des pages principales (tableau de bord, denrées, fournisseurs, recettes, menus, unités, stocks, utilisateurs, commande, distribution, profil), ouverture sans enregistrement des formulaires d'édition à sous-collections (denrée, fournisseur, recette, unité, utilisateur, grille de menus), puis création, modification et annulation d'un mouvement de stock, et déconnexion.
- Lancée par `controleur` en mode recette (`make test-recette`, une fois le déploiement automatique en recette terminé) avant une promotion ; jamais en production, jamais en CI, et hors `test:e2e` / `test:accessibility` (suites distinctes, `testDir` différent, absentes de la CI).
- Variables obligatoires, sans valeur par défaut : `RECETTE_URL`, `RECETTE_EMAIL`, `RECETTE_MOT_DE_PASSE`. L'URL doit être en HTTPS et son nom d'hôte contenir le segment `recette` (délimité par `.`, `-` ou le bord du nom ; `recettes-…` est refusé) ; la suite refuse aussi de démarrer si `CI` est défini. Ni trace, ni vidéo, ni capture d'écran (elles enregistreraient le mot de passe ou des données de la recette). En cas d'échec, Playwright écrit tout de même `test-results/recette/**/error-context.md` : la suite supprime l'instantané de page entière (`PLAYWRIGHT_NO_COPY_PROMPT`), mais le fichier garde le message d'erreur et l'extrait ARIA de l'élément testé. Ne pas le partager hors de la machine.
- Compte de contrôle, secrets et lancement sans saisie : documentation privée du dépôt de déploiement (`RECETTE.md`).
- Compte de contrôle : un utilisateur `ROLE_ADMIN` dédié, créé à la main en recette (jamais via les changesets de développement), sans changement de mot de passe imposé à la connexion. Il ne sert qu'à cette suite.

- Prérequis : le jeu de données de recette est chargé (au moins une denrée active avec un conditionnement, un fournisseur, une recette, une unité et une grille de menus) et l'origine de mouvement « Correction manuelle » (code `CORRECTION`) est présente, ce que fournit la migration initiale.
- La suite **écrit puis nettoie** : un mouvement de stock ne se supprime pas, il s'annule. Elle relève les mouvements actifs avant le test, crée une entrée « Correction manuelle » d'une denrée, la modifie, puis l'annule avec un motif portant le repère « Contrôle recette automatique ». Le nettoyage, exécuté même après un échec, n'annule que le mouvement de contrôle créé par le test. Si l'échec survient avant son identification, un nouveau mouvement n'est annulé que si sa page de confirmation indique « Entrée · Correction manuelle » ; tout autre nouveau mouvement reste en place et fait échouer le test. Il vérifie ensuite qu'il ne reste aucun mouvement de contrôle actif. Le mouvement annulé et son historique d'audit restent en recette : c'est attendu. Ne pas utiliser la recette pendant l'exécution (l'entrée de contrôle modifie brièvement le stock de la denrée choisie).
