<?php

declare(strict_types=1);

namespace App\Tests\Functional\ScoutMarket;

use App\Entity\Denree;
use App\Entity\GrilleMenu;
use App\Entity\Groupe;
use App\Entity\Menu;
use App\Entity\MenuDenree;
use App\Entity\MenuDenreeQuantite;
use App\Entity\PublicCible;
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

final class SaisieDistributionPubliqueTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var array{grille: GrilleMenu, groupe: Groupe, menu: Menu, special: Menu, riz: Denree, lentilles: Denree, sel: Denree} */
    private array $jeu;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254))]);
        $this->jeu = $this->creerJeuDeDonnees();
    }

    protected function tearDown(): void
    {
        $connexion = static::getContainer()->get(Connection::class);
        $groupe = (string) $this->jeu['groupe']->getId();
        $connexion->executeStatement('DELETE FROM scout_market.mouvement_stock WHERE groupe_id = :id', ['id' => $groupe]);
        $connexion->executeStatement('DELETE FROM scout_market.groupe WHERE id = :id', ['id' => $groupe]);
        $connexion->executeStatement('DELETE FROM scout_market.grille_menu WHERE id = :id', ['id' => (string) $this->jeu['grille']->getId()]);
        foreach (['riz', 'lentilles', 'sel'] as $cle) {
            $connexion->executeStatement('DELETE FROM scout_market.denree WHERE id = :id', ['id' => (string) $this->jeu[$cle]->getId()]);
        }

        parent::tearDown();
    }

    public function testUneQuantiteAuDelaDuPlafondDeLaLigneEstRefuseeSansMouvement(): void
    {
        $this->confirmer($this->jeu['menu'], ['riz' => '4,6', 'lentilles' => '1', 'sel' => '1']);

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('[role="alert"]', sprintf('La quantité de %s dépasse le plafond autorisé (4,5 kg).', $this->jeu['riz']->getNom()));
        self::assertSame(0, $this->nombreDeMouvements());
    }

    public function testLePlafondDUneLigneDeRegimeSeCalculeSurLeNombreDePersonnesAuRegime(): void
    {
        $this->confirmer($this->jeu['menu'], ['riz' => '1', 'lentilles' => '1,6', 'sel' => '0']);

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('[role="alert"]', sprintf('La quantité de %s dépasse le plafond autorisé (1,5 kg).', $this->jeu['lentilles']->getNom()));
        self::assertSelectorTextNotContains('[role="alert"]', $this->jeu['riz']->getNom());
        self::assertSame(0, $this->nombreDeMouvements());
    }

    public function testUneLigneSansPortionIndicativeNeDepassePasDixMille(): void
    {
        $this->confirmer($this->jeu['menu'], ['riz' => '0', 'lentilles' => '0', 'sel' => '10000,5']);

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('[role="alert"]', sprintf('La quantité de %s dépasse le plafond autorisé (10000 kg).', $this->jeu['sel']->getNom()));
        self::assertSame(0, $this->nombreDeMouvements());
    }

    public function testUneQuantiteGeanteEstRefuseeSansErreurServeur(): void
    {
        $this->confirmer($this->jeu['menu'], ['riz' => '1e30', 'lentilles' => '0', 'sel' => '0']);

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('[role="alert"]', sprintf('La quantité de %s dépasse le plafond autorisé (4,5 kg).', $this->jeu['riz']->getNom()));
        self::assertSame(0, $this->nombreDeMouvements());
    }

    public function testLaDateDuMouvementEstLaDateDuMenuALHeureDeParisMalgreLesChampsDuNavigateur(): void
    {
        $paris = new \DateTimeZone('Europe/Paris');
        $dateMenu = $this->jeu['menu']->getDateMenu();
        self::assertNotNull($dateMenu);
        $attendue = new \DateTimeImmutable($dateMenu->format('Y-m-d').' '.(new \DateTimeImmutable('now', $paris))->format('H:i:s'), $paris);

        $cle = $this->confirmer($this->jeu['menu'], ['riz' => '4,5', 'lentilles' => '1,5', 'sel' => '0'], [
            'date_navigateur' => '2001-02-03T04:05:06+00:00',
            'heure_navigateur' => '04:05:06',
            'decalage_utc' => '-600',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[role="alert"]');
        $dateMouvement = $this->dateDuMouvement($cle)->setTimezone($paris);
        self::assertSame($dateMenu->format('Y-m-d'), $dateMouvement->format('Y-m-d'));
        self::assertLessThan(120, abs($dateMouvement->getTimestamp() - $attendue->getTimestamp()));
    }

    public function testLaDateDUnMenuSpecialEstLeMomentDeLaSaisieMalgreLesChampsDuNavigateur(): void
    {
        $maintenant = new \DateTimeImmutable();

        $cle = $this->confirmer($this->jeu['special'], ['riz' => '2'], [
            'date_navigateur' => '2001-02-03T04:05:06+00:00',
            'heure_navigateur' => '04:05:06',
            'decalage_utc' => '-600',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[role="alert"]');
        self::assertLessThan(120, abs($this->dateDuMouvement($cle)->getTimestamp() - $maintenant->getTimestamp()));
    }

    /**
     * @param array<string, string> $quantites
     * @param array<string, string> $champsNavigateur
     */
    private function confirmer(Menu $menu, array $quantites, array $champsNavigateur = []): string
    {
        $jeton = (string) static::getContainer()->get(ConfigurationDistributionRepository::class)->unique()->getJetonDistributionPublique();
        $crawler = $this->client->request('GET', '/distribution/'.$jeton);
        self::assertResponseIsSuccessful();
        $cle = Uuid::v7()->toRfc4122();
        $lignes = [];
        foreach ($quantites as $denree => $quantite) {
            $regime = 'lentilles' === $denree ? RegimeAlimentaire::VEGETARIEN->value : 'STANDARD';
            $lignes[$this->jeu[$denree]->getId().'|'.$regime] = $quantite;
        }

        $this->client->request('POST', '/distribution/'.$jeton, [
            '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value'),
            'action' => 'confirmer',
            'cle_soumission' => $cle,
            'groupe' => (string) $this->jeu['groupe']->getId(),
            'menu' => (string) $menu->getId(),
            'quantites' => $lignes,
        ] + $champsNavigateur);

        return $cle;
    }

    private function nombreDeMouvements(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM scout_market.mouvement_stock WHERE groupe_id = :id',
            ['id' => (string) $this->jeu['groupe']->getId()],
        );
    }

    private function dateDuMouvement(string $cle): \DateTimeImmutable
    {
        $valeur = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT date_mouvement FROM scout_market.mouvement_stock WHERE cle_soumission = :cle',
            ['cle' => $cle],
        );
        self::assertIsString($valeur);

        return new \DateTimeImmutable($valeur);
    }

    /** @return array{grille: GrilleMenu, groupe: Groupe, menu: Menu, special: Menu, riz: Denree, lentilles: Denree, sel: Denree} */
    private function creerJeuDeDonnees(): array
    {
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $configuration = $container->get(ConfigurationDistributionRepository::class)->unique();
        self::assertTrue($configuration->isDistributionPubliqueActive());
        $kilogramme = $container->get(UniteRepository::class)->findOneBy(['symbole' => 'kg']);
        $dejeuner = $container->get(TypeRepasRepository::class)->findOneBy(['code' => 'DEJEUNER']);
        self::assertNotNull($kilogramme);
        self::assertNotNull($dejeuner);
        $publics = [];
        foreach ($container->get(PublicCibleRepository::class)->findAll() as $public) {
            $publics[$public->getCode()] = $public;
        }
        $suffixe = bin2hex(random_bytes(4));
        $aujourdhui = new \DateTimeImmutable('today');
        $grille = new GrilleMenu('Grille saisie publique '.$suffixe, $aujourdhui->modify('-1 day'), $aujourdhui->modify('+1 day'));
        $groupe = (new Groupe())
            ->setGrilleMenu($grille)
            ->setNom('Unité saisie publique '.$suffixe)
            ->setType('scouts-guides')
            ->setEffectifJeune(10)
            ->setEffectifAdulte(2)
            ->setNombreVegetariens(2)
            ->setDateDebutPresence($aujourdhui->modify('-1 day'))
            ->setDateFinPresence($aujourdhui->modify('+1 day'));
        $denrees = [];
        foreach (['riz' => 'Riz complet', 'lentilles' => 'Lentilles corail', 'sel' => 'Sel fin'] as $cle => $nom) {
            $denrees[$cle] = (new Denree())
                ->setNom($nom.' '.$suffixe)
                ->setType(TypeDenree::SEC)
                ->setUniteReference($kilogramme)
                ->setUniteInventaire($kilogramme);
        }
        $menu = (new Menu())->setGrilleMenu($grille)->setTypeRepas($dejeuner)->setDateMenu($aujourdhui->modify('-1 day'));
        $menu->addDenree($this->ligne($denrees['riz'], $kilogramme, null, [$publics['SCOUTS_GUIDES'], '0.100'], [$publics['ADULTE'], '0.125'], [$publics['FARFADETS'], '0.500']));
        $menu->addDenree($this->ligne($denrees['lentilles'], $kilogramme, RegimeAlimentaire::VEGETARIEN, [$publics['SCOUTS_GUIDES'], '0.250'], [$publics['ADULTE'], '0.200']));
        $menu->addDenree($this->ligne($denrees['sel'], $kilogramme, null));
        $special = (new Menu())->setGrilleMenu($grille)->setSpecialCode('EXPLO');
        $special->addDenree($this->ligne($denrees['riz'], $kilogramme, null, [$publics['SCOUTS_GUIDES'], '0.100'], [$publics['ADULTE'], '0.125']));
        foreach ([$grille, $groupe, ...array_values($denrees), $menu, $special] as $entite) {
            $entityManager->persist($entite);
        }
        $entityManager->flush();

        return ['grille' => $grille, 'groupe' => $groupe, 'menu' => $menu, 'special' => $special] + $denrees;
    }

    /** @param array{PublicCible, string} ...$portions */
    private function ligne(Denree $denree, Unite $unite, ?RegimeAlimentaire $regime, array ...$portions): MenuDenree
    {
        $ligne = (new MenuDenree())->setDenree($denree)->setConditionnement($unite)->setRegime($regime)->setCategorie('PLAT');
        foreach ($portions as [$public, $quantite]) {
            $ligne->addQuantite((new MenuDenreeQuantite())->setPublicCible($public)->setQuantiteIndividuelle($quantite));
        }

        return $ligne;
    }
}
