<?php

declare(strict_types=1);

namespace App\Tests\Functional\Securite;

use App\Entity\Denree;
use App\Entity\GrilleMenu;
use App\Entity\Groupe;
use App\Entity\Menu;
use App\Entity\MenuDenree;
use App\Entity\Recette;
use App\Entity\Utilisateur;
use App\Enum\TypeDenree;
use App\Repository\TypeRepasRepository;
use App\Repository\UniteRepository;
use App\Repository\UtilisateurRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CloisonnementTest extends WebTestCase
{
    /** @var list<array{string, string}> */
    private array $aSupprimer = [];

    protected function tearDown(): void
    {
        $connexion = static::getContainer()->get(Connection::class);
        foreach (array_reverse($this->aSupprimer) as [$table, $identifiant]) {
            $connexion->executeStatement(sprintf('DELETE FROM scout_market.%s WHERE id = :id', $table), ['id' => $identifiant]);
        }

        parent::tearDown();
    }

    public function testUnCompteUniteQuiEnvoieUnPostSurLesMenusEstRefuseSansRienModifier(): void
    {
        $client = static::createClient();
        $jeu = $this->creerGrilleAvecMenu('A');
        $compte = $this->creerCompte(Utilisateur::ROLE_GROUPE, $jeu['groupe']);
        $client->loginUser($compte);
        $avant = $this->compterLignes();

        $client->request('POST', '/menus', [
            'label' => 'Grille pirate',
            'date_debut' => '2027-05-01',
            'date_fin' => '2027-05-03',
            'type_distribution' => 'SCOUT_MARKET',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($avant, $this->compterLignes());
    }

    public function testUnCompteUniteNeVoitQueLesMenusDeLaGrilleDeSonUnite(): void
    {
        $client = static::createClient();
        $jeuUnite = $this->creerGrilleAvecMenu('A');
        $jeuAutre = $this->creerGrilleAvecMenu('B');
        $compte = $this->creerCompte(Utilisateur::ROLE_GROUPE, $jeuUnite['groupe']);
        $client->loginUser($compte);

        $client->request('GET', '/menus?date='.(new \DateTimeImmutable('today'))->format('Y-m-d').'&grille='.$jeuAutre['grille']->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', $jeuUnite['grille']->getLabel());
        self::assertSelectorTextContains('.group-menu-meals', $jeuUnite['denree']->getNom());
        self::assertSelectorTextNotContains('body', $jeuAutre['denree']->getNom());
        self::assertSelectorTextNotContains('body', $jeuAutre['grille']->getLabel());
    }

    public function testUnChampRoleAjouteAuFormulaireDeProfilNeChangePasLeRole(): void
    {
        $client = static::createClient();
        $compte = $this->creerCompte(Utilisateur::ROLE_GESTIONNAIRE);
        $client->loginUser($compte);
        $crawler = $client->request('GET', '/mon-profil');

        $client->request('POST', '/mon-profil', [
            '_token' => (string) $crawler->filter('input[name="formulaire"][value="informations"]')->closest('form')?->filter('input[name="_token"]')->attr('value'),
            'formulaire' => 'informations',
            'prenom' => 'Lou',
            'nom' => 'Élevé',
            'email' => $compte->getEmail(),
            'role' => Utilisateur::ROLE_ADMIN,
            'roles' => [Utilisateur::ROLE_ADMIN],
        ]);

        self::assertResponseRedirects('/mon-profil');
        self::assertSame('["ROLE_GESTIONNAIRE"]', $this->colonneUtilisateur((string) $compte->getId(), 'roles::text'));
        self::assertSame('Élevé', $this->colonneUtilisateur((string) $compte->getId(), 'nom'));
    }

    public function testUneModificationDeProfilSansJetonCsrfEstRefuseeSansRienModifier(): void
    {
        $client = static::createClient();
        $compte = $this->creerCompte(Utilisateur::ROLE_GESTIONNAIRE);
        $client->loginUser($compte);

        $client->request('POST', '/mon-profil', [
            'formulaire' => 'informations',
            'prenom' => 'Lou',
            'nom' => 'Sans Jeton',
            'email' => $compte->getEmail(),
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('Cloison', $this->colonneUtilisateur((string) $compte->getId(), 'nom'));
    }

    public function testUneDesactivationDeCompteSansJetonCsrfEstRefuseeSansRienModifier(): void
    {
        $client = static::createClient();
        $cible = $this->creerCompte(Utilisateur::ROLE_GESTIONNAIRE);
        $client->loginUser($this->administrateur());

        $client->request('POST', '/utilisateurs/'.$cible->getId().'/statut');

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->colonneUtilisateur((string) $cible->getId(), 'actif'));
    }

    public function testUneSuppressionDeRecetteSansJetonCsrfEstRefuseeSansRienModifier(): void
    {
        $client = static::createClient();
        $recette = (new Recette())->setNom('Recette cloisonnée '.bin2hex(random_bytes(4)))->setCategorie('PLAT');
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($recette);
        $entityManager->flush();
        $this->aSupprimer[] = ['recette', (string) $recette->getId()];
        $client->loginUser($this->administrateur());

        $client->request('POST', '/recettes/'.$recette->getId().'/supprimer');

        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM scout_market.recette WHERE id = :id',
            ['id' => (string) $recette->getId()],
        ));
    }

    /** @return array{grille: GrilleMenu, groupe: Groupe, denree: Denree} */
    private function creerGrilleAvecMenu(string $lettre): array
    {
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $kilogramme = $container->get(UniteRepository::class)->findOneBy(['symbole' => 'kg']);
        $dejeuner = $container->get(TypeRepasRepository::class)->findOneBy(['code' => 'DEJEUNER']);
        self::assertNotNull($kilogramme);
        self::assertNotNull($dejeuner);
        $suffixe = $lettre.' '.bin2hex(random_bytes(4));
        $aujourdhui = new \DateTimeImmutable('today');
        $grille = new GrilleMenu('Grille cloison '.$suffixe, $aujourdhui, $aujourdhui->modify('+1 day'));
        $groupe = (new Groupe())
            ->setGrilleMenu($grille)
            ->setNom('Unité cloison '.$suffixe)
            ->setType('scouts-guides')
            ->setEffectifJeune(10)
            ->setEffectifAdulte(2)
            ->setDateDebutPresence($aujourdhui)
            ->setDateFinPresence($aujourdhui->modify('+1 day'));
        $denree = (new Denree())
            ->setNom('Denrée cloison '.$suffixe)
            ->setType(TypeDenree::SEC)
            ->setUniteReference($kilogramme)
            ->setUniteInventaire($kilogramme);
        $menu = (new Menu())->setGrilleMenu($grille)->setTypeRepas($dejeuner)->setDateMenu($aujourdhui);
        $ligne = (new MenuDenree())->setDenree($denree)->setConditionnement($kilogramme)->setCategorie('PLAT');
        $menu->addDenree($ligne);
        foreach ([$grille, $groupe, $denree, $menu, $ligne] as $entite) {
            $entityManager->persist($entite);
        }
        $entityManager->flush();
        $this->aSupprimer[] = ['denree', (string) $denree->getId()];
        $this->aSupprimer[] = ['grille_menu', (string) $grille->getId()];
        $this->aSupprimer[] = ['groupe', (string) $groupe->getId()];

        return ['grille' => $grille, 'groupe' => $groupe, 'denree' => $denree];
    }

    private function creerCompte(string $role, ?Groupe $groupe = null): Utilisateur
    {
        $compte = (new Utilisateur())
            ->setPrenom('Lou')
            ->setNom('Cloison')
            ->setEmail('cloison-'.bin2hex(random_bytes(5)).'@example.test')
            ->setPassword('mot-de-passe-inutilisable')
            ->setRole($role)
            ->setGroupe($groupe);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($compte);
        $entityManager->flush();
        $this->aSupprimer[] = ['utilisateur', (string) $compte->getId()];

        return $compte;
    }

    private function administrateur(): Utilisateur
    {
        $administrateur = static::getContainer()->get(UtilisateurRepository::class)->findOneBy(['email' => 'admin@scout-market.local']);
        self::assertInstanceOf(Utilisateur::class, $administrateur);

        return $administrateur;
    }

    private function colonneUtilisateur(string $identifiant, string $colonne): mixed
    {
        return static::getContainer()->get(Connection::class)->fetchOne(
            sprintf('SELECT %s FROM scout_market.utilisateur WHERE id = :id', $colonne),
            ['id' => $identifiant],
        );
    }

    /** @return array{grilles: int, menus: int} */
    private function compterLignes(): array
    {
        $connexion = static::getContainer()->get(Connection::class);

        return [
            'grilles' => (int) $connexion->fetchOne('SELECT COUNT(*) FROM scout_market.grille_menu'),
            'menus' => (int) $connexion->fetchOne('SELECT COUNT(*) FROM scout_market.menu'),
        ];
    }
}
