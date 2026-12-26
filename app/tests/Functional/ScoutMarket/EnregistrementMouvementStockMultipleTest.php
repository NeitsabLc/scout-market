<?php

declare(strict_types=1);

namespace App\Tests\Functional\ScoutMarket;

use App\Entity\Denree;
use App\Entity\OrigineMouvement;
use App\Entity\Unite;
use App\Entity\Utilisateur;
use App\Enum\TypeDenree;
use App\Repository\OrigineMouvementRepository;
use App\Repository\UniteRepository;
use App\Repository\UtilisateurRepository;
use App\Service\EnregistrementMouvementStockMultiple;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

final class EnregistrementMouvementStockMultipleTest extends KernelTestCase
{
    private Denree $denree;
    private Unite $kilogramme;
    private OrigineMouvement $correction;
    private Utilisateur $administrateur;

    protected function setUp(): void
    {
        static::bootKernel();
        $container = static::getContainer();
        $kilogramme = $container->get(UniteRepository::class)->findOneBy(['symbole' => 'kg']);
        $correction = $container->get(OrigineMouvementRepository::class)->findOneBy(['code' => 'CORRECTION']);
        $administrateur = $container->get(UtilisateurRepository::class)->findOneBy(['email' => 'admin@scout-market.local']);
        self::assertInstanceOf(Unite::class, $kilogramme);
        self::assertInstanceOf(OrigineMouvement::class, $correction);
        self::assertInstanceOf(Utilisateur::class, $administrateur);
        $this->kilogramme = $kilogramme;
        $this->correction = $correction;
        $this->administrateur = $administrateur;
        $this->denree = (new Denree())
            ->setNom('Pâtes mouvement '.bin2hex(random_bytes(4)))
            ->setType(TypeDenree::SEC)
            ->setUniteReference($kilogramme)
            ->setUniteInventaire($kilogramme);
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($this->denree);
        $entityManager->flush();
    }

    protected function tearDown(): void
    {
        $connexion = static::getContainer()->get(Connection::class);
        $connexion->executeStatement(
            'DELETE FROM scout_market.mouvement_stock WHERE id IN (SELECT mouvement_stock_id FROM scout_market.mouvement_stock_ligne WHERE denree_id = :id)',
            ['id' => (string) $this->denree->getId()],
        );
        $connexion->executeStatement('DELETE FROM scout_market.denree WHERE id = :id', ['id' => (string) $this->denree->getId()]);

        parent::tearDown();
    }

    #[DataProvider('quantitesRefusees')]
    public function testUneQuantiteNegativeNulleOuNonNumeriqueEstRefuseeSansRienEnregistrer(string $quantite): void
    {
        $resultat = $this->enregistrer($quantite);

        self::assertSame(['erreurs' => ['Ligne 1 : saisissez une quantité strictement positive.'], 'nombre' => 0], $resultat);
        self::assertSame([], $this->lignesEnregistrees());
    }

    /** @return iterable<string, array{string}> */
    public static function quantitesRefusees(): iterable
    {
        yield 'négative' => ['-2'];
        yield 'nulle' => ['0'];
        yield 'non numérique' => ['deux'];
        yield 'vide' => [''];
    }

    public function testUneLigneValideEstEnregistreeDansLeConditionnementSaisi(): void
    {
        $resultat = $this->enregistrer('2,5');

        self::assertSame(['erreurs' => [], 'nombre' => 1], $resultat);
        self::assertSame([['quantite_saisie' => '2.500', 'conditionnement_saisie_id' => (string) $this->kilogramme->getId(), 'type' => 'SORTIE']], $this->lignesEnregistrees());
    }

    /** @return array{erreurs: list<string>, nombre: int} */
    private function enregistrer(string $quantite): array
    {
        $denreeId = (string) $this->denree->getId();
        $requete = Request::create('/stocks/mouvement', 'POST', [
            'type' => 'SORTIE',
            'origine' => (string) $this->correction->getId(),
            'lignes' => [[
                'denree' => $denreeId,
                'conditionnement_sortie' => (string) $this->kilogramme->getId(),
                'quantite' => $quantite,
            ]],
        ]);

        return static::getContainer()->get(EnregistrementMouvementStockMultiple::class)->enregistrer(
            $requete,
            $this->administrateur,
            [$this->denree],
            [$this->correction],
            [],
            [],
            [],
            [],
            [$denreeId => [$this->kilogramme]],
            null,
            '',
        );
    }

    /** @return list<array<string, mixed>> */
    private function lignesEnregistrees(): array
    {
        return static::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT ligne.quantite_saisie, ligne.conditionnement_saisie_id::text AS conditionnement_saisie_id, type.code AS type
             FROM scout_market.mouvement_stock_ligne ligne
             JOIN scout_market.mouvement_stock mouvement ON mouvement.id = ligne.mouvement_stock_id
             JOIN scout_market.type_mouvement type ON type.id = mouvement.type_mouvement_id
             WHERE ligne.denree_id = :id',
            ['id' => (string) $this->denree->getId()],
        );
    }
}
