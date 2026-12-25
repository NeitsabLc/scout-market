<?php

declare(strict_types=1);

namespace App\Tests\Functional\ScoutMarket;

use App\Entity\Denree;
use App\Entity\Fournisseur;
use App\Entity\MouvementStock;
use App\Entity\MouvementStockLigne;
use App\Entity\ReferenceFournisseur;
use App\Entity\ReferenceFournisseurConditionnement;
use App\Entity\Unite;
use App\Entity\Utilisateur;
use App\Enum\TypeDenree;
use App\Repository\OrigineMouvementRepository;
use App\Repository\TypeMouvementRepository;
use App\Repository\UtilisateurRepository;
use App\Service\CalculStockDynamique;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CalculStockDynamiqueTest extends KernelTestCase
{
    /** @var array{gramme: Unite, kilogramme: Unite, fournisseur: Fournisseur, denree: Denree, autre: Denree, vide: Denree} */
    private array $jeu;

    protected function setUp(): void
    {
        static::bootKernel();
        $this->jeu = $this->creerJeuDeDonnees();
    }

    protected function tearDown(): void
    {
        $connexion = static::getContainer()->get(Connection::class);
        foreach (['denree', 'autre', 'vide'] as $cle) {
            $identifiant = (string) $this->jeu[$cle]->getId();
            $connexion->executeStatement(
                'DELETE FROM scout_market.mouvement_stock WHERE id IN (SELECT mouvement_stock_id FROM scout_market.mouvement_stock_ligne WHERE denree_id = :id)',
                ['id' => $identifiant],
            );
            $connexion->executeStatement(
                'DELETE FROM scout_market.denree_fournisseur_conditionnement WHERE reference_fournisseur_id IN (SELECT id FROM scout_market.denree_fournisseur WHERE denree_id = :id)',
                ['id' => $identifiant],
            );
            $connexion->executeStatement('DELETE FROM scout_market.denree_fournisseur WHERE denree_id = :id', ['id' => $identifiant]);
            $connexion->executeStatement('DELETE FROM scout_market.denree WHERE id = :id', ['id' => $identifiant]);
        }
        $connexion->executeStatement('DELETE FROM scout_market.fournisseur WHERE id = :id', ['id' => (string) $this->jeu['fournisseur']->getId()]);
        foreach (['gramme', 'kilogramme'] as $cle) {
            $connexion->executeStatement('DELETE FROM scout_market.unite WHERE id = :id', ['id' => (string) $this->jeu[$cle]->getId()]);
        }

        parent::tearDown();
    }

    public function testLesEntreesEtLesSortiesSontCumuleesDansLUniteDInventaireHorsMouvementsAnnules(): void
    {
        $stocks = static::getContainer()->get(CalculStockDynamique::class)->pourDenrees([$this->jeu['denree']]);

        self::assertSame([(string) $this->jeu['denree']->getId()], array_keys($stocks));
        self::assertEqualsWithDelta(5.0, $stocks[(string) $this->jeu['denree']->getId()]['entrees'], 0.0001);
        self::assertEqualsWithDelta(0.5, $stocks[(string) $this->jeu['denree']->getId()]['sorties'], 0.0001);
    }

    public function testUneDenreeSansMouvementAUnStockNulSansCompterLesAutresDenrees(): void
    {
        $stocks = static::getContainer()->get(CalculStockDynamique::class)->pourDenrees([$this->jeu['vide'], $this->jeu['autre']]);

        self::assertSame(['entrees' => 0.0, 'sorties' => 0.0], $stocks[(string) $this->jeu['vide']->getId()]);
        self::assertEqualsWithDelta(7.0, $stocks[(string) $this->jeu['autre']->getId()]['entrees'], 0.0001);
        self::assertEqualsWithDelta(0.0, $stocks[(string) $this->jeu['autre']->getId()]['sorties'], 0.0001);
    }

    /** @return array{gramme: Unite, kilogramme: Unite, fournisseur: Fournisseur, denree: Denree, autre: Denree, vide: Denree} */
    private function creerJeuDeDonnees(): array
    {
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $administrateur = $container->get(UtilisateurRepository::class)->findOneBy(['email' => 'admin@scout-market.local']);
        $entree = $container->get(TypeMouvementRepository::class)->findOneBy(['code' => 'ENTREE']);
        $sortie = $container->get(TypeMouvementRepository::class)->findOneBy(['code' => 'SORTIE']);
        $correction = $container->get(OrigineMouvementRepository::class)->findOneBy(['code' => 'CORRECTION']);
        self::assertInstanceOf(Utilisateur::class, $administrateur);
        self::assertNotNull($entree);
        self::assertNotNull($sortie);
        self::assertNotNull($correction);
        $suffixe = bin2hex(random_bytes(4));
        $gramme = new Unite('gramme '.$suffixe, 'g'.$suffixe);
        $kilogramme = new Unite('kilogramme '.$suffixe, 'k'.$suffixe);
        $fournisseur = new Fournisseur('Fournisseur stock '.$suffixe);
        $denree = (new Denree())->setNom('Farine stock '.$suffixe)->setType(TypeDenree::SEC)->setUniteReference($gramme)->setUniteInventaire($kilogramme);
        $autre = (new Denree())->setNom('Sucre stock '.$suffixe)->setType(TypeDenree::SEC)->setUniteReference($kilogramme)->setUniteInventaire($kilogramme);
        $vide = (new Denree())->setNom('Cacao stock '.$suffixe)->setType(TypeDenree::SEC)->setUniteReference($kilogramme)->setUniteInventaire($kilogramme);
        $reference = (new ReferenceFournisseur($fournisseur, $denree, 'STOCK-'.$suffixe))->setPrincipal(true);
        $niveauKilogramme = new ReferenceFournisseurConditionnement($reference, 1, $kilogramme->getNom(), '1000', null, $gramme->getNom(), $kilogramme);
        $niveauGramme = new ReferenceFournisseurConditionnement($reference, 2, $gramme->getNom(), '1', $gramme, null, $gramme);
        $entites = [$gramme, $kilogramme, $fournisseur, $denree, $autre, $vide, $reference, $niveauKilogramme, $niveauGramme];

        $mouvements = [
            [$entree, $denree, '5.000', $kilogramme, false],
            [$sortie, $denree, '500.000', $gramme, false],
            [$sortie, $denree, '1.000', $kilogramme, true],
            [$entree, $autre, '7.000', $kilogramme, false],
        ];
        foreach ($mouvements as [$type, $denreeMouvement, $quantite, $conditionnement, $annule]) {
            $mouvement = new MouvementStock($administrateur, $type, $correction);
            $ligne = new MouvementStockLigne($mouvement, $denreeMouvement, $quantite);
            $ligne->setConditionnementSaisie($conditionnement);
            if ($annule) {
                $mouvement->annuler($administrateur, 'Saisie en double');
            }
            $entites[] = $mouvement;
            $entites[] = $ligne;
        }
        foreach ($entites as $entite) {
            $entityManager->persist($entite);
        }
        $entityManager->flush();
        $entityManager->clear();

        return compact('gramme', 'kilogramme', 'fournisseur', 'denree', 'autre', 'vide');
    }
}
