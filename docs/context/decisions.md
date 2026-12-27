# Décisions — Scout Market

> Choix durables et leçons apprises. Chaque entrée précise son motif ;
> une nouvelle décision remplace explicitement l'ancienne au lieu de s'y ajouter.
> Dates : premier commit qui introduit ou formalise la décision.

## 01 Décisions

| Date | Décision | Motif |
|---|---|---|
| 2026-09-08 | Liquibase possède le schéma ; Doctrine ne sert qu'au mapping et aux requêtes | Une seule chaîne de migration, relisible en SQL |
| 2026-09-27 | Un changeset appliqué est immuable ; sauvegarde avant toute migration durable | Rejouabilité et retour arrière |
| 2026-09-08 | Bases de test dédiées et recréables ; une base métier n'est jamais une cible de test destructive | Protéger les données réelles |
| 2026-09-27 | Contrôleurs fins ; règles métier et contrôles d'accès côté serveur | Testabilité, sécurité |
| 2026-09-27 | GitHub est la forge de référence ; `CONTRIBUTING.md` définit le cycle vers `main` | Un seul flux de revue |
| 2026-10-27 | Le GitLab SGDF (PNB) est un miroir alimenté par GitHub Actions, sans modification directe ; Dependabot tient lieu de Renovate (critère 2.22) | Renovate ferait diverger le miroir |
| 2026-09-27 | Release Please et images signées par digest | Livraison traçable |
| 2026-10-22 | Les détails privés de production appartiennent au projet Infra Homelab | Dépôt public |
| 2026-10-28 | Code, tables et colonnes en français, par exception à la règle commune (code en anglais) | Vocabulaire métier SGDF entièrement français |
| 2026-11-03 | Un rafraîchissement de sécurité d'image de base (paquets Debian ou Alpine, PostgreSQL) passe par une PR `fix(security)` dédiée, digest mis à jour, CI verte avant fusion | Traçabilité des correctifs (PR #100 à #102) |
| 2026-11-12 | Les agents fusionnent sans nouvel accord une PR à jour sur `main` dont la CI est verte (contrôles de `AGENTS.md` §08 pour nos PR, CI seule pour Dependabot) ; la PR Release Please et la mise en production restent soumises à accord | Remplace « ne jamais fusionner sans accord explicite », contraire aux consignes du propriétaire |
| 2026-11-12 | Le parcours de recette passe par une suite Playwright (`make test-recette`), pas par le navigateur de l'app : exécution sans validation manuelle à chaque action, mot de passe de recette jamais enregistré | Recette rejouable et traçable ; aucun secret conservé dans le dépôt ni dans les traces |
| 2026-11-28 | Contrôle `garde-auteur` sur chaque PR vers `main` : seuls passent le propriétaire (sans commit ni poussée d'une App) et Dependabot sur ses fichiers ; actions et images après relance par le propriétaire ; toute la logique reste dans le YAML du workflow, qui ne récupère aucun code | Une PR n'est fusionnable que si son origine est établie ; un script ou une action du dépôt ferait dépendre le contrôle de fichiers qu'il contrôle |
| 2026-12-06 | La CI et la publication passent `OS_PACKAGE_REFRESH` daté du jour aux images ; la mise à jour des paquets système n'est plus rejouée depuis le cache de construction | Une couche en cache masquait les correctifs de paquets publiés après sa création |
| 2026-12-08 | Les navigateurs de test sont installés sur le runner par le paquet Playwright verrouillé (`playwright install --with-deps`) ; plus d'image Playwright en CI | Dependabot ne montait pas l'image avec le paquet : chaque montée échouait et ne pouvait pas être fusionnée sans reprise |
| 2026-12-13 | `ci.yaml` garde une ligne `PLAYWRIGHT_IMAGE` (digest d'index, version du `@playwright/test` verrouillé), que la CI n'utilise pas mais que le testeur de recette lit ; `tests/infrastructure/test_image_playwright.py` exige sa présence et l'alignement sur le verrou | Sans elle, le testeur de recette refuse la version et elle ne part pas seule en production ; contrepartie : une montée Dependabot de Playwright reste rouge jusqu'à la reprise de la ligne sur une branche du propriétaire |
| 2026-12-16 | Tous les composants Symfony restent dans la série d'`extra.symfony.require` : la section `conflict` de `app/composer.json` refuse la série suivante pour chacun, indirects compris ; `tests/infrastructure/test_serie_symfony.py` le vérifie | Dependabot résout sans le plugin Flex et mélangeait 8.1 et 8.2 ; les correctifs de la série passent toujours ; changer de série se fait en une fois (contraintes directes, `extra.symfony.require`, `conflict`) ; contrepartie : une montée Dependabot qui ajoute un composant Symfony échoue en CI et se reprend sur une branche du propriétaire, avec sa ligne `conflict` |
| 2026-12-22 | Journaux de production sur la sortie d'erreur, plus aucun fichier applicatif ; la rotation revient au pilote de journaux des conteneurs | Les fichiers en mémoire disparaissaient au redémarrage et consommaient la mémoire du conteneur ; même traitement que les autres services ; contrepartie : conservation bornée en taille, pas en durée |
| 2026-12-23 | Le compte technique (attribution des sorties de distribution publiques) n'a pas de mot de passe et ne se gère pas depuis l'administration : absent de la liste, fiche, modification, statut et invitation en 404 ; le parcours « mot de passe oublié » lui répond comme à une adresse inconnue, sans envoyer de lien, et ses liens se comportent comme un lien inconnu ; un changeset ne remplace une valeur de données que si elle est encore celle d'origine | Un compte de service ne sert pas à se connecter ; une migration ne doit pas écraser une valeur déjà modifiée localement |
| 2026-12-25 | Événements de sécurité sur un canal `securite` dédié, au niveau `info`, avec son propre gestionnaire hors du tampon `fingers_crossed` | Le tampon ne sort qu'en cas d'erreur : une connexion ratée ou un refus n'y laisseraient aucune trace |
| 2026-12-25 | Dans ce journal, comptes désignés par UUID ; identifiant saisi et source en HMAC tronqué, clé dérivée du secret de l'application | Rapprocher les tentatives sans conserver de donnée personnelle, et empêcher de retrouver une valeur par simple essai d'empreinte |
| 2026-12-25 | Saisie publique : plafond par ligne de 3 × la plus grande portion indicative (public de l'unité ou adultes) × l'effectif concerné, jamais plus de 10 000 ; besoin théorique nul (portion ou effectif non renseigné) : seul le plafond absolu | Écran sans connexion : borner les erreurs et les abus sans gêner une distribution normale ; une unité mal renseignée ne doit pas bloquer la distribution |
| 2026-12-25 | La date d'une sortie publique est fixée par le serveur : date du menu à l'heure de Paris, ou maintenant pour un menu spécial | L'horloge et les champs du navigateur ne sont pas fiables |
| 2026-12-27 | Lien public de distribution : jeton aléatoire de 256 bits, valable un an, dans une nouvelle colonne ; les liens déjà distribués restent acceptés un an après la migration. L'ancienne colonne est conservée pour le retour arrière, renouvelée avec le jeton, et sera supprimée dans une version ultérieure | Ne pas invalider les QR codes imprimés ; migration réversible par étapes ; un lien remplacé avant un retour arrière ne redevient pas valable pendant celui-ci ; à la remontée, régénérer le lien (`infra.md` §05) |

## 02 Leçons apprises

> Chaque bug qui a coûté du temps devient une règle.

| Ce qui a cassé | Correction | Règle retenue |
|---|---|---|
| Des repas spéciaux d'une unité apparaissaient pour d'autres unités | Filtrage par groupe | Toute requête de distribution filtre par unité ; test de cloisonnement associé |
| Les commandes oubliaient les petits-déjeuners et goûters (#66) | Prise en compte de tous les types de repas | Le calcul de commande est testé pour chaque type de repas |
| Le rapport SARIF de la CI pouvait exposer des secrets (#60) | Masquage dans le rapport | Tout rapport publié par la CI est filtré des secrets |
| Une commande de création d'administrateur restait disponible | Commande retirée | Aucun raccourci de création de compte privilégié hors parcours prévu |
| Image PHP vulnérable (CVE PHP 8.4, #82, #88) | Image épinglée par digest, refus des versions vulnérables en CI | La CI refuse une image PHP antérieure à la version corrigée |
| Betterleaks échouait faute de droits sur le runner (#38) | Exécution avec l'utilisateur du runner | Les outils de CI tournent sans privilège, avec l'utilisateur du runner |
| Une montée Playwright de Dependabot faisait échouer l'étape d'accessibilité de la CI (#103) | Image Playwright de la CI montée avec le paquet | Les navigateurs de CI viennent du paquet verrouillé, jamais d'une version épinglée à part |
| Un test E2E échouait en fin de soirée UTC (dès 22 h ou 23 h selon l'heure d'été), quand la date UTC diffère de celle de Paris : le jeu de développement datait les repas en UTC, l'appli filtre en Europe/Paris | `SET LOCAL TIME ZONE 'Europe/Paris'` au chargement du jeu | Toute date « du jour » calculée en SQL l'est dans le fuseau Europe/Paris |
| Le chargement du jeu de recette échouait (« permission denied for schema ») : le lanceur utilisait le compte de supervision PostgreSQL, qui n'a que le droit de connexion depuis la séparation des rôles | Lanceur passé au compte applicatif ; jeu daté en Europe/Paris, date de début optionnelle | Un script de données passe par le compte applicatif, jamais par celui de supervision |
| La relance manuelle de **Publier** (version existante) ne déclenchait jamais la recette : `publier-candidat` sauté en `workflow_dispatch`, saut propagé aux jobs suivants (25/11/2026) | `promouvoir-version` et `deployer-recette` conditionnés par `needs.<job>.result == 'success'` et `!cancelled()` | Tout job situé après un job sauté volontairement porte une condition explicite : `needs.<job>.result == 'success'` pour chaque dépendance directe, et `!cancelled()` |
| Un mot de passe refusé ne montrait aucun message : la page d'erreurs était rendue en 200, que Turbo n'affiche pas après un envoi de formulaire (20/12/2026) | Erreurs rendues en 422, confirmation affichée après redirection, sur tous les formulaires concernés | Un POST géré par Turbo redirige ou répond en erreur (422), jamais 200 ; le test vérifie le statut en plus du message |
