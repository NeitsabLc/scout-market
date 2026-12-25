<?php

declare(strict_types=1);

namespace App\Tests\Functional\Securite;

use App\Entity\Denree;
use App\Entity\Fournisseur;
use App\Entity\GrilleMenu;
use App\Entity\Groupe;
use App\Entity\MouvementStock;
use App\Entity\MouvementStockLigne;
use App\Entity\Recette;
use App\Entity\Utilisateur;
use App\Enum\TypeDenree;
use App\Repository\ConfigurationDistributionRepository;
use App\Repository\OrigineMouvementRepository;
use App\Repository\TypeMouvementRepository;
use App\Repository\UniteRepository;
use App\Repository\UtilisateurRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

final class MatriceAccesTest extends WebTestCase
{
    private const CONNEXION = 'connexion';
    private const PROFILS = ['anonyme', 'unite', 'gestionnaire', 'administrateur'];

    /** @var array<string, string> */
    private static array $identifiants = [];

    public static function setUpBeforeClass(): void
    {
        static::bootKernel();
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $suffixe = bin2hex(random_bytes(4));
        $kilogramme = $container->get(UniteRepository::class)->findOneBy(['symbole' => 'kg']);
        $administrateur = $container->get(UtilisateurRepository::class)->findOneBy(['email' => 'admin@scout-market.local']);
        $entree = $container->get(TypeMouvementRepository::class)->findOneBy(['code' => 'ENTREE']);
        $correction = $container->get(OrigineMouvementRepository::class)->findOneBy(['code' => 'CORRECTION']);
        self::assertNotNull($kilogramme);
        self::assertInstanceOf(Utilisateur::class, $administrateur);
        self::assertNotNull($entree);
        self::assertNotNull($correction);

        $aujourdhui = new \DateTimeImmutable('today');
        $grille = new GrilleMenu('Grille matrice '.$suffixe, $aujourdhui, $aujourdhui->modify('+2 days'));
        $groupe = (new Groupe())
            ->setGrilleMenu($grille)
            ->setNom('Unité matrice '.$suffixe)
            ->setType('scouts-guides')
            ->setEffectifJeune(12)
            ->setEffectifAdulte(3)
            ->setDateDebutPresence($aujourdhui)
            ->setDateFinPresence($aujourdhui->modify('+2 days'));
        $denree = (new Denree())
            ->setNom('Denrée matrice '.$suffixe)
            ->setType(TypeDenree::SEC)
            ->setUniteReference($kilogramme)
            ->setUniteInventaire($kilogramme);
        $fournisseur = new Fournisseur('Fournisseur matrice '.$suffixe);
        $recette = (new Recette())->setNom('Recette matrice '.$suffixe)->setCategorie('PLAT');
        $mouvement = new MouvementStock($administrateur, $entree, $correction);
        $ligne = new MouvementStockLigne($mouvement, $denree, '2.000');
        $ligne->setConditionnementSaisie($kilogramme);
        $compteUnite = (new Utilisateur())
            ->setPrenom('Alex')->setNom('Unité')
            ->setEmail('matrice-unite-'.$suffixe.'@example.test')
            ->setPassword('mot-de-passe-inutilisable')
            ->setRole(Utilisateur::ROLE_GROUPE)
            ->setGroupe($groupe);
        $compteGestionnaire = (new Utilisateur())
            ->setPrenom('Sacha')->setNom('Gestion')
            ->setEmail('matrice-gestionnaire-'.$suffixe.'@example.test')
            ->setPassword('mot-de-passe-inutilisable')
            ->setRole(Utilisateur::ROLE_GESTIONNAIRE);
        $compteCible = (new Utilisateur())
            ->setPrenom('Noa')->setNom('Cible')
            ->setEmail('matrice-cible-'.$suffixe.'@example.test')
            ->setPassword('mot-de-passe-inutilisable')
            ->setRole(Utilisateur::ROLE_GESTIONNAIRE);
        foreach ([$grille, $groupe, $denree, $fournisseur, $recette, $mouvement, $ligne, $compteUnite, $compteGestionnaire, $compteCible] as $entite) {
            $entityManager->persist($entite);
        }
        $entityManager->flush();

        self::$identifiants = [
            'grille' => (string) $grille->getId(),
            'groupe' => (string) $groupe->getId(),
            'denree' => (string) $denree->getId(),
            'fournisseur' => (string) $fournisseur->getId(),
            'recette' => (string) $recette->getId(),
            'mouvement' => (string) $mouvement->getId(),
            'utilisateur' => (string) $compteCible->getId(),
            'compte_unite' => (string) $compteUnite->getId(),
            'compte_gestionnaire' => (string) $compteGestionnaire->getId(),
            'compte_administrateur' => (string) $administrateur->getId(),
            'jeton_reinitialisation' => bin2hex(random_bytes(32)),
        ];
        static::ensureKernelShutdown();
    }

    public static function tearDownAfterClass(): void
    {
        static::bootKernel();
        $connexion = static::getContainer()->get(Connection::class);
        $connexion->executeStatement('DELETE FROM scout_market.mouvement_stock WHERE id = :id', ['id' => self::$identifiants['mouvement']]);
        $connexion->executeStatement(
            'DELETE FROM scout_market.utilisateur WHERE id IN (:a, :b, :c)',
            ['a' => self::$identifiants['utilisateur'], 'b' => self::$identifiants['compte_unite'], 'c' => self::$identifiants['compte_gestionnaire']],
        );
        $connexion->executeStatement('DELETE FROM scout_market.groupe WHERE id = :id', ['id' => self::$identifiants['groupe']]);
        $connexion->executeStatement('DELETE FROM scout_market.grille_menu WHERE id = :id', ['id' => self::$identifiants['grille']]);
        $connexion->executeStatement('DELETE FROM scout_market.recette WHERE id = :id', ['id' => self::$identifiants['recette']]);
        $connexion->executeStatement('DELETE FROM scout_market.fournisseur WHERE id = :id', ['id' => self::$identifiants['fournisseur']]);
        $connexion->executeStatement('DELETE FROM scout_market.denree WHERE id = :id', ['id' => self::$identifiants['denree']]);
        static::ensureKernelShutdown();
        parent::tearDownAfterClass();
    }

    /** @param array{anonyme: int|string, unite: int|string, gestionnaire: int|string, administrateur: int|string} $attendus */
    #[DataProvider('matrice')]
    public function testChaqueProfilObtientLeCodeDeLaMatrice(string $methode, string $chemin, array $attendus): void
    {
        $client = static::createClient([], ['REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254))]);
        $obtenus = [];
        foreach (self::PROFILS as $profil) {
            $obtenus[$profil] = $this->codeObtenu($client, $profil, $methode, $chemin);
        }

        self::assertSame($attendus, $obtenus, sprintf('%s %s', $methode, $chemin));
    }

    public function testLaMatriceCouvreToutesLesRoutesApplicatives(): void
    {
        static::bootKernel();
        $routes = array_keys(static::getContainer()->get(RouterInterface::class)->getRouteCollection()->all());
        $routesApplicatives = array_values(array_filter($routes, static fn (string $nom): bool => !str_starts_with($nom, '_')));

        self::assertEqualsCanonicalizing($routesApplicatives, array_keys(self::matrice()));
    }

    /** @return array<string, array{string, string, array{anonyme: int|string, unite: int|string, gestionnaire: int|string, administrateur: int|string}}> */
    public static function matrice(): array
    {
        return [
            'app_commande' => ['GET', '/intendance/commande', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_connexion' => ['GET', '/login', ['anonyme' => 200, 'unite' => 302, 'gestionnaire' => 302, 'administrateur' => 302]],
            'app_deconnexion' => ['POST', '/logout', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 403, 'administrateur' => 403]],
            'app_denrees' => ['GET', '/denrees', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_denree_ajouter' => ['GET', '/denrees/ajouter', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_denree_mouvements' => ['GET', '/denrees/{denree}/mouvements', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_denree_utilisations' => ['GET', '/denrees/{denree}/utilisations', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_denree_modifier' => ['GET', '/denrees/{denree}/modifier', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_denree_statut' => ['POST', '/denrees/{denree}/statut', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 403, 'administrateur' => 403]],
            'app_distribution' => ['GET', '/intendance/distribution', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 302, 'administrateur' => 302]],
            'app_distribution_scout_market' => ['GET', '/intendance/distribution/scout-market', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_distribution_en_caisse' => ['GET', '/intendance/distribution/en-caisse', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_distribution_configuration' => ['GET', '/intendance/distribution/configuration', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_distribution_qr_code' => ['GET', '/intendance/distribution/qr-code', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_distribution_listes_courses' => ['GET', '/intendance/distribution/listes-courses', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 302, 'administrateur' => 302]],
            'app_fournisseurs' => ['GET', '/fournisseurs', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_fournisseur_ajouter' => ['GET', '/fournisseurs/ajouter', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_fournisseur_modifier' => ['GET', '/fournisseurs/{fournisseur}/modifier', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_fournisseur_desactiver' => ['POST', '/fournisseurs/{fournisseur}/desactiver', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 403, 'administrateur' => 403]],
            'app_fournisseur_reactiver' => ['POST', '/fournisseurs/{fournisseur}/reactiver', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 403, 'administrateur' => 403]],
            'app_groupes' => ['GET', '/groupes', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_groupe_ajouter' => ['GET', '/groupes/ajouter', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_groupe_modifier' => ['GET', '/groupes/{groupe}/modifier', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_groupes_supprimer' => ['POST', '/groupes/{groupe}/supprimer', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 403, 'administrateur' => 403]],
            'app_conditions_utilisation' => ['GET', '/conditions-utilisation', ['anonyme' => 200, 'unite' => 200, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_politique_confidentialite' => ['GET', '/politique-confidentialite', ['anonyme' => 200, 'unite' => 200, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_menus' => ['GET', '/menus', ['anonyme' => self::CONNEXION, 'unite' => 200, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_grille_menu_ajouter' => ['GET', '/menus/grilles/ajouter', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_grille_menu_parametres' => ['GET', '/menus/grilles/{grille}/parametres', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_grille_menu_dupliquer' => ['POST', '/menus/grilles/{grille}/dupliquer', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 403, 'administrateur' => 403]],
            'app_menus_speciaux' => ['GET', '/menus/speciaux', ['anonyme' => self::CONNEXION, 'unite' => 302, 'gestionnaire' => 302, 'administrateur' => 302]],
            'app_grille_menu_fiches_recettes' => ['GET', '/menus/grilles/{grille}/fiches-recettes.pdf', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_grille_menu_modifier' => ['GET', '/menus/grilles/{grille}', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_grille_menu_speciaux' => ['GET', '/menus/grilles/{grille}/speciaux', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_mot_de_passe_oublie' => ['GET', '/mot-de-passe-oublie', ['anonyme' => 200, 'unite' => 200, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_reinitialiser_mot_de_passe' => ['GET', '/reinitialiser-mot-de-passe/{jeton_reinitialisation}', ['anonyme' => 200, 'unite' => 302, 'gestionnaire' => 302, 'administrateur' => 302]],
            'app_modifier_mot_de_passe' => ['GET', '/modifier-mon-mot-de-passe', ['anonyme' => self::CONNEXION, 'unite' => 200, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_mouvements_stock' => ['GET', '/stocks', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_mouvement_stock_annuler' => ['GET', '/stocks/mouvement/{mouvement}/annuler', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_mouvement_stock' => ['GET', '/stocks/mouvement', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_mouvement_stock_modifier' => ['GET', '/stocks/mouvement/{mouvement}', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_mon_profil' => ['GET', '/mon-profil', ['anonyme' => self::CONNEXION, 'unite' => 200, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_recettes' => ['GET', '/recettes', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_recette_supprimer' => ['POST', '/recettes/{recette}/supprimer', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 403, 'administrateur' => 403]],
            'app_recette_ajouter' => ['GET', '/recettes/ajouter', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_recette_modifier' => ['GET', '/recettes/{recette}/modifier', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_sante' => ['GET', '/health', ['anonyme' => 200, 'unite' => 200, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_sortie_consommation' => ['GET', '/distribution/{jeton}', ['anonyme' => 200, 'unite' => 200, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_sortie_consommation_sans_jeton' => ['GET', '/sortie-consommation', ['anonyme' => 200, 'unite' => 200, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_tableau_de_bord' => ['GET', '/', ['anonyme' => self::CONNEXION, 'unite' => 302, 'gestionnaire' => 200, 'administrateur' => 200]],
            'app_utilisateurs' => ['GET', '/utilisateurs', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 403, 'administrateur' => 200]],
            'app_utilisateur_ajouter' => ['GET', '/utilisateurs/ajouter', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 403, 'administrateur' => 200]],
            'app_utilisateur_modifier' => ['GET', '/utilisateurs/{utilisateur}/modifier', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 403, 'administrateur' => 200]],
            'app_utilisateurs_statut' => ['POST', '/utilisateurs/{utilisateur}/statut', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 403, 'administrateur' => 403]],
            'app_utilisateur_invitation' => ['POST', '/utilisateurs/{utilisateur}/invitation', ['anonyme' => self::CONNEXION, 'unite' => 403, 'gestionnaire' => 403, 'administrateur' => 403]],
        ];
    }

    private function codeObtenu(KernelBrowser $client, string $profil, string $methode, string $chemin): int|string
    {
        $client->getCookieJar()->clear();
        $client->restart();
        $compte = $this->compte($profil);
        if ($compte instanceof Utilisateur) {
            $client->loginUser($compte);
        }
        $client->request($methode, $this->cheminConcret($chemin));
        $reponse = $client->getResponse();
        if ($reponse->isRedirect() && str_ends_with((string) $reponse->headers->get('Location'), '/login')) {
            return self::CONNEXION;
        }

        return $reponse->getStatusCode();
    }

    private function compte(string $profil): ?Utilisateur
    {
        $identifiant = match ($profil) {
            'unite' => self::$identifiants['compte_unite'],
            'gestionnaire' => self::$identifiants['compte_gestionnaire'],
            'administrateur' => self::$identifiants['compte_administrateur'],
            default => null,
        };
        if (null === $identifiant) {
            return null;
        }
        $compte = static::getContainer()->get(EntityManagerInterface::class)->find(Utilisateur::class, $identifiant);
        self::assertInstanceOf(Utilisateur::class, $compte);

        return $compte;
    }

    private function cheminConcret(string $chemin): string
    {
        $remplacements = ['{jeton}' => (string) static::getContainer()->get(ConfigurationDistributionRepository::class)->unique()->getJetonDistributionPublique()];
        foreach (self::$identifiants as $cle => $valeur) {
            $remplacements['{'.$cle.'}'] = $valeur;
        }

        return strtr($chemin, $remplacements);
    }
}
