<?php

declare(strict_types=1);

namespace App\Tests\Functional\ScoutMarket;

use App\Entity\Denree;
use App\Entity\GrilleMenu;
use App\Entity\Groupe;
use App\Entity\Menu;
use App\Entity\MenuDenree;
use App\Entity\MenuDenreeQuantite;
use App\Enum\TypeDenree;
use App\Repository\ConfigurationDistributionRepository;
use App\Repository\PublicCibleRepository;
use App\Repository\TypeRepasRepository;
use App\Repository\UniteRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class RobustesseSaisiePubliqueTest extends WebTestCase
{
    private KernelBrowser $client;
    private GrilleMenu $grille;
    private Groupe $groupe;
    private Menu $menu;
    private Denree $denree;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254))]);
        $this->creerJeuDeDonnees();
    }

    protected function tearDown(): void
    {
        $connexion = static::getContainer()->get(Connection::class);
        $groupe = (string) $this->groupe->getId();
        $connexion->executeStatement('DELETE FROM scout_market.mouvement_stock WHERE groupe_id = :id', ['id' => $groupe]);
        $connexion->executeStatement('DELETE FROM scout_market.groupe WHERE id = :id', ['id' => $groupe]);
        $connexion->executeStatement('DELETE FROM scout_market.grille_menu WHERE id = :id', ['id' => (string) $this->grille->getId()]);
        $connexion->executeStatement('DELETE FROM scout_market.denree WHERE id = :id', ['id' => (string) $this->denree->getId()]);

        parent::tearDown();
    }

    public function testUneUniteSansEffectifRenseigneNEstPasBloqueeParLePlafondDeLaLigne(): void
    {
        $this->envoyer(['quantites' => [$this->cleDeLigne() => '5']]);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[role="alert"]');
        self::assertSame(1, $this->nombreDeMouvements());
    }

    public function testUneUniteSansEffectifRenseigneResteSoumiseAuPlafondAbsolu(): void
    {
        $this->envoyer(['quantites' => [$this->cleDeLigne() => '10001']]);

        self::assertSelectorTextContains('[role="alert"]', 'dépasse le plafond autorisé (10000 kg).');
        self::assertSame(0, $this->nombreDeMouvements());
    }

    /** @return iterable<string, array{string}> */
    public static function actions(): iterable
    {
        yield 'vérification' => [''];
        yield 'confirmation' => ['confirmer'];
    }

    #[DataProvider('actions')]
    public function testUneQuantiteNonTextuelleEstRefuseeAvecUnMessage(string $action): void
    {
        $this->envoyer(['action' => $action, 'quantites' => [$this->cleDeLigne() => [['1']]]]);

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('[role="alert"]', sprintf('Renseignez une quantité positive ou nulle pour %s.', $this->denree->getNom()));
        self::assertSame(0, $this->nombreDeMouvements());
    }

    /** @return iterable<string, array{string}> */
    public static function champsDeSelection(): iterable
    {
        yield 'groupe' => ['groupe'];
        yield 'menu' => ['menu'];
    }

    #[DataProvider('champsDeSelection')]
    public function testUneSelectionNonTextuelleEstRefuseeSansErreurServeur(string $champ): void
    {
        $this->envoyer([$champ => ['x'], 'quantites' => [$this->cleDeLigne() => '1']]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->nombreDeMouvements());
    }

    /** @param array<string, mixed> $champs */
    private function envoyer(array $champs): void
    {
        $jeton = (string) static::getContainer()->get(ConfigurationDistributionRepository::class)->unique()->getJetonDistributionPublique();
        $crawler = $this->client->request('GET', '/distribution/'.$jeton);

        $this->client->request('POST', '/distribution/'.$jeton, $champs + [
            '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value'),
            'action' => 'confirmer',
            'cle_soumission' => Uuid::v7()->toRfc4122(),
            'groupe' => (string) $this->groupe->getId(),
            'menu' => (string) $this->menu->getId(),
        ]);
    }

    private function cleDeLigne(): string
    {
        return $this->denree->getId().'|STANDARD';
    }

    private function nombreDeMouvements(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM scout_market.mouvement_stock WHERE groupe_id = :id',
            ['id' => (string) $this->groupe->getId()],
        );
    }

    private function creerJeuDeDonnees(): void
    {
        $container = static::getContainer();
        $kilogramme = $container->get(UniteRepository::class)->findOneBy(['symbole' => 'kg']);
        $dejeuner = $container->get(TypeRepasRepository::class)->findOneBy(['code' => 'DEJEUNER']);
        $public = $container->get(PublicCibleRepository::class)->findOneBy(['code' => 'SCOUTS_GUIDES']);
        self::assertNotNull($kilogramme);
        self::assertNotNull($dejeuner);
        self::assertNotNull($public);
        $suffixe = bin2hex(random_bytes(4));
        $aujourdhui = new \DateTimeImmutable('today');
        $this->grille = new GrilleMenu('Grille robustesse '.$suffixe, $aujourdhui->modify('-1 day'), $aujourdhui->modify('+1 day'));
        $this->groupe = (new Groupe())
            ->setGrilleMenu($this->grille)
            ->setNom('Unité sans effectif '.$suffixe)
            ->setType('scouts-guides')
            ->setEffectifJeune(0)
            ->setEffectifAdulte(0)
            ->setDateDebutPresence($aujourdhui->modify('-1 day'))
            ->setDateFinPresence($aujourdhui->modify('+1 day'));
        $this->denree = (new Denree())
            ->setNom('Semoule '.$suffixe)
            ->setType(TypeDenree::SEC)
            ->setUniteReference($kilogramme)
            ->setUniteInventaire($kilogramme);
        $ligne = (new MenuDenree())->setDenree($this->denree)->setConditionnement($kilogramme)->setCategorie('PLAT');
        $ligne->addQuantite((new MenuDenreeQuantite())->setPublicCible($public)->setQuantiteIndividuelle('0.100'));
        $this->menu = (new Menu())->setGrilleMenu($this->grille)->setTypeRepas($dejeuner)->setDateMenu($aujourdhui);
        $this->menu->addDenree($ligne);
        $entityManager = $container->get(EntityManagerInterface::class);
        foreach ([$this->grille, $this->groupe, $this->denree, $this->menu] as $entite) {
            $entityManager->persist($entite);
        }
        $entityManager->flush();
    }
}
