<?php

declare(strict_types=1);

namespace App\Tests\Functional\ScoutMarket;

use App\Entity\Denree;
use App\Entity\Fournisseur;
use App\Entity\GrilleMenu;
use App\Entity\Groupe;
use App\Entity\Menu;
use App\Entity\MenuDenree;
use App\Entity\MenuDenreeQuantite;
use App\Entity\PublicCible;
use App\Entity\ReferenceFournisseur;
use App\Entity\ReferenceFournisseurConditionnement;
use App\Entity\Unite;
use App\Enum\RegimeAlimentaire;
use App\Enum\TypeDenree;
use App\Repository\ConfigurationDistributionRepository;
use App\Repository\PublicCibleRepository;
use App\Repository\TypeRepasRepository;
use App\Repository\UniteRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class SaisieDistributionPubliqueComportementTest extends WebTestCase
{
    private KernelBrowser $client;
    private GrilleMenu $grille;
    private Groupe $groupe;
    private Menu $dejeuner;
    private Menu $gouter;
    private Denree $riz;
    private Denree $compote;
    private Denree $biscuit;
    private Fournisseur $fournisseur;
    private PublicCible $scouts;
    private bool $fusionInitiale;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254))]);
        $this->fusionInitiale = static::getContainer()->get(ConfigurationDistributionRepository::class)->unique()->isDistribuerGouterDejeuner();
        $this->reglerFusion(false);
        $this->creerJeuDeDonnees();
    }

    protected function tearDown(): void
    {
        $this->reglerFusion($this->fusionInitiale);
        $connexion = static::getContainer()->get(Connection::class);
        $groupe = (string) $this->groupe->getId();
        $connexion->executeStatement('DELETE FROM scout_market.mouvement_stock WHERE groupe_id = :id', ['id' => $groupe]);
        $connexion->executeStatement('DELETE FROM scout_market.groupe WHERE id = :id', ['id' => $groupe]);
        $connexion->executeStatement('DELETE FROM scout_market.grille_menu WHERE id = :id', ['id' => (string) $this->grille->getId()]);
        $connexion->executeStatement('DELETE FROM scout_market.denree_fournisseur WHERE fournisseur_id = :id', ['id' => (string) $this->fournisseur->getId()]);
        $connexion->executeStatement('DELETE FROM scout_market.fournisseur WHERE id = :id', ['id' => (string) $this->fournisseur->getId()]);
        foreach ([$this->riz, $this->compote, $this->biscuit] as $denree) {
            $connexion->executeStatement('DELETE FROM scout_market.denree WHERE id = :id', ['id' => (string) $denree->getId()]);
        }

        parent::tearDown();
    }

    public function testDeuxConfirmationsAvecLaMemeCleNEnregistrentQuUnMouvement(): void
    {
        $cle = Uuid::v7()->toRfc4122();
        $quantites = [$this->riz->getId().'|STANDARD' => '500', $this->riz->getId().'|VEGETARIEN' => '0'];

        foreach ([1, 2] as $envoi) {
            $this->confirmer($this->dejeuner, $quantites, $cle);

            self::assertResponseStatusCodeSame(200);
            self::assertSelectorExists('.distribution-success');
        }

        self::assertSame(1, $this->nombreDeMouvements());
    }

    public function testLeGouterFusionneNEstPlusProposeEtSesDenreesRejoignentLeDejeuner(): void
    {
        $this->reglerFusion(true);
        $crawler = $this->ouvrir();

        self::assertCount(1, $crawler->filter(sprintf('option[value="%s"]', $this->dejeuner->getId())));
        self::assertCount(0, $crawler->filter(sprintf('option[value="%s"]', $this->gouter->getId())));

        // 3 × (100 g au déjeuner + 50 g au goûter) × 10 personnes = 4500 g.
        $quantites = [
            $this->riz->getId().'|STANDARD' => '4501',
            $this->riz->getId().'|VEGETARIEN' => '0',
            $this->compote->getId().'|STANDARD' => '200',
        ];
        $this->confirmer($this->dejeuner, $quantites);

        self::assertSelectorTextContains('[role="alert"]', sprintf('La quantité de %s dépasse le plafond autorisé (4500 g).', $this->riz->getNom()));
        self::assertSelectorTextNotContains('[role="alert"]', $this->compote->getNom());

        $cle = $this->confirmer($this->dejeuner, [$this->riz->getId().'|STANDARD' => '4500'] + $quantites);

        self::assertSelectorExists('.distribution-success');
        self::assertEqualsCanonicalizing(
            [[(string) $this->riz->getId(), '4500.000', 'g'], [(string) $this->compote->getId(), '200.000', 'g']],
            $this->lignesDuMouvement($cle, [$this->riz, $this->compote]),
        );
    }

    public function testDeuxConditionnementsDUneDenreeDonnentUneSeuleSortieEnUniteDInventaire(): void
    {
        $cle = $this->confirmer($this->dejeuner, [
            $this->riz->getId().'|STANDARD' => '500',
            $this->riz->getId().'|VEGETARIEN' => '1,5',
        ]);

        self::assertSelectorExists('.distribution-success');
        self::assertSame(
            [[(string) $this->riz->getId(), '2.000', 'kg']],
            $this->lignesDuMouvement($cle, [$this->riz]),
        );
    }

    private function ouvrir(): \Symfony\Component\DomCrawler\Crawler
    {
        $jeton = (string) static::getContainer()->get(ConfigurationDistributionRepository::class)->unique()->getJetonDistributionPublique();
        $crawler = $this->client->request('GET', '/distribution/'.$jeton);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /** @param array<string, string> $quantites */
    private function confirmer(Menu $menu, array $quantites, ?string $cle = null): string
    {
        $cle ??= Uuid::v7()->toRfc4122();
        $crawler = $this->ouvrir();
        $this->client->request('POST', $this->client->getRequest()->getPathInfo(), [
            '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value'),
            'action' => 'confirmer',
            'cle_soumission' => $cle,
            'groupe' => (string) $this->groupe->getId(),
            'menu' => (string) $menu->getId(),
            'quantites' => $quantites,
        ]);

        return $cle;
    }

    private function nombreDeMouvements(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM scout_market.mouvement_stock WHERE groupe_id = :id',
            ['id' => (string) $this->groupe->getId()],
        );
    }

    /**
     * @param list<Denree> $denrees
     *
     * @return list<array{string, string, string}>
     */
    private function lignesDuMouvement(string $cle, array $denrees): array
    {
        $lignes = static::getContainer()->get(Connection::class)->fetchAllNumeric(
            'SELECT l.denree_id, l.quantite_saisie, u.symbole
             FROM scout_market.mouvement_stock_ligne l
             JOIN scout_market.mouvement_stock m ON m.id = l.mouvement_stock_id
             JOIN scout_market.unite u ON u.id = l.conditionnement_saisie_id
             WHERE m.cle_soumission = :cle',
            ['cle' => $cle],
        );
        $attendues = array_map(static fn (Denree $denree): string => (string) $denree->getId(), $denrees);
        self::assertCount(count($attendues), $lignes);

        return $lignes;
    }

    private function reglerFusion(bool $fusion): void
    {
        static::getContainer()->get(ConfigurationDistributionRepository::class)->unique()->setDistribuerGouterDejeuner($fusion);
        static::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    private function creerJeuDeDonnees(): void
    {
        $container = static::getContainer();
        $unites = $container->get(UniteRepository::class);
        $types = $container->get(TypeRepasRepository::class);
        $gramme = $unites->findOneBy(['symbole' => 'g']);
        $kilogramme = $unites->findOneBy(['symbole' => 'kg']);
        $scouts = $container->get(PublicCibleRepository::class)->findOneBy(['code' => 'SCOUTS_GUIDES']);
        $typeDejeuner = $types->findOneBy(['code' => 'DEJEUNER']);
        $typeGouter = $types->findOneBy(['code' => 'GOUTER']);
        self::assertNotNull($gramme);
        self::assertNotNull($kilogramme);
        self::assertNotNull($scouts);
        self::assertNotNull($typeDejeuner);
        self::assertNotNull($typeGouter);
        $this->scouts = $scouts;
        $suffixe = bin2hex(random_bytes(4));
        $aujourdhui = new \DateTimeImmutable('today');
        $this->grille = new GrilleMenu('Grille comportement '.$suffixe, $aujourdhui->modify('-1 day'), $aujourdhui->modify('+1 day'));
        $this->groupe = (new Groupe())
            ->setGrilleMenu($this->grille)
            ->setNom('Unité comportement '.$suffixe)
            ->setType('scouts-guides')
            ->setEffectifJeune(10)
            ->setEffectifAdulte(0)
            ->setNombreVegetariens(2)
            ->setDateDebutPresence($aujourdhui->modify('-1 day'))
            ->setDateFinPresence($aujourdhui->modify('+1 day'));
        // Référence en grammes, inventaire en kilogrammes : la conversion reste visible.
        $this->riz = $this->denree('Riz long '.$suffixe, TypeDenree::SEC, $gramme, $kilogramme);
        $this->compote = $this->denree('Compote '.$suffixe, TypeDenree::SEC, $gramme, $gramme);
        $this->biscuit = $this->denree('Biscuit '.$suffixe, TypeDenree::SEC, $gramme, $gramme);
        $this->fournisseur = new Fournisseur('Fournisseur comportement '.$suffixe);
        $reference = new ReferenceFournisseur($this->fournisseur, $this->riz, 'CPT-'.$suffixe);
        $niveaux = [
            new ReferenceFournisseurConditionnement($reference, 1, $kilogramme->getNom(), '1000', null, $gramme->getNom(), $kilogramme),
            new ReferenceFournisseurConditionnement($reference, 2, $gramme->getNom(), '1', $gramme, null, $gramme),
        ];

        $this->dejeuner = (new Menu())->setGrilleMenu($this->grille)->setTypeRepas($typeDejeuner)->setDateMenu($aujourdhui);
        $this->dejeuner->addDenree($this->ligne($this->riz, $gramme, null, '100'));
        $this->dejeuner->addDenree($this->ligne($this->riz, $kilogramme, RegimeAlimentaire::VEGETARIEN, '0.500'));
        $this->gouter = (new Menu())->setGrilleMenu($this->grille)->setTypeRepas($typeGouter)->setDateMenu($aujourdhui);
        $this->gouter->addDenree($this->ligne($this->riz, $gramme, null, '50'));
        $this->gouter->addDenree($this->ligne($this->compote, $gramme, null, '80'));
        // Un goûter d’un autre jour ne rejoint pas ce déjeuner.
        $autreJour = (new Menu())->setGrilleMenu($this->grille)->setTypeRepas($typeGouter)->setDateMenu($aujourdhui->modify('+1 day'));
        $autreJour->addDenree($this->ligne($this->biscuit, $gramme, null, '30'));

        $entityManager = $container->get(EntityManagerInterface::class);
        foreach ([$this->grille, $this->groupe, $this->riz, $this->compote, $this->biscuit, $this->fournisseur, $reference, ...$niveaux, $this->dejeuner, $this->gouter, $autreJour] as $entite) {
            $entityManager->persist($entite);
        }
        $entityManager->flush();
    }

    private function denree(string $nom, TypeDenree $type, Unite $reference, Unite $inventaire): Denree
    {
        return (new Denree())->setNom($nom)->setType($type)->setUniteReference($reference)->setUniteInventaire($inventaire);
    }

    private function ligne(Denree $denree, Unite $unite, ?RegimeAlimentaire $regime, string $portion): MenuDenree
    {
        $ligne = (new MenuDenree())->setDenree($denree)->setConditionnement($unite)->setRegime($regime)->setCategorie('PLAT');
        $ligne->addQuantite((new MenuDenreeQuantite())->setPublicCible($this->scouts)->setQuantiteIndividuelle($portion));

        return $ligne;
    }
}
