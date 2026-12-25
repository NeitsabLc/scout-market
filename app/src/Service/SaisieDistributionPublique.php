<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Groupe;
use App\Entity\Menu;
use App\Entity\MouvementStock;
use App\Entity\MouvementStockLigne;
use App\Entity\Utilisateur;
use App\Repository\OrigineMouvementRepository;
use App\Repository\TypeMouvementRepository;
use App\Repository\UtilisateurRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** Règles de la saisie publique des sorties de distribution. */
final class SaisieDistributionPublique
{
    private const ORDRE_PUBLICS_DISTRIBUTION = [
        'FARFADETS' => 10,
        'LOUVETEAUX_JEANNETTES' => 20,
        'SCOUTS_GUIDES' => 30,
        'PIONNIERS_CARAVELLES' => 40,
        'ADULTE' => 100,
    ];
    private const PUBLIC_ADULTE = 'ADULTE';
    private const MARGE_PLAFOND = 3;
    private const PLAFOND_ABSOLU = 10000.0;
    private const FUSEAU_AFFICHAGE = 'Europe/Paris';

    public function __construct(
        private readonly ConversionConditionnement $conversion,
        private readonly AffichageQuantite $affichage,
        private readonly TypeMouvementRepository $types,
        private readonly OrigineMouvementRepository $origines,
        private readonly UtilisateurRepository $utilisateurs,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param list<Menu> $menus
     *
     * @return list<Menu>
     */
    public function menusProposes(array $menus, bool $fusion): array
    {
        return array_values(array_filter(
            $menus,
            fn (Menu $menu): bool => (!$menu->isSpecial() || !$menu->getDenrees()->isEmpty())
                && (!$fusion || !$this->repasEst($menu, 'GOUTER')),
        ));
    }

    /**
     * @param list<Menu> $menusProposes
     * @param list<Menu> $menus
     *
     * @return array<string, array{menu: Menu, lignes: list<array<string, mixed>>}>
     */
    public function vues(array $menusProposes, array $menus, bool $fusion): array
    {
        $vues = [];
        foreach ($menusProposes as $menu) {
            $vues[(string) $menu->getId()] = $this->vueMenu($menu, $menus, $fusion);
        }

        return $vues;
    }

    /**
     * @param array<string, array{menu: Menu, lignes: list<array<string, mixed>>}> $vues
     * @param array<mixed>                                                         $saisies
     *
     * @return array{selection: ?array{groupe: Groupe, menu: Menu, vue: array{menu: Menu, lignes: list<array<string, mixed>>}, quantites: array<string, string>}, erreurs: list<string>}
     */
    public function valider(?Groupe $groupe, ?Menu $menu, array $vues, array $saisies): array
    {
        $erreurs = [];
        if (null === $groupe) {
            $erreurs[] = 'Sélectionnez un groupe valide.';
        }
        if (null === $menu) {
            $erreurs[] = 'Sélectionnez un repas valide.';
        }
        if (null === $groupe || null === $menu) {
            return ['selection' => null, 'erreurs' => $erreurs];
        }
        if ($menu->getGrilleMenu() !== $groupe->getGrilleMenu()) {
            return ['selection' => null, 'erreurs' => ['Ce repas ne correspond pas à la grille de menus de l’unité.']];
        }

        $vue = $this->vuePourGroupe($vues[(string) $menu->getId()], $groupe);
        $quantites = [];
        foreach ($vue['lignes'] as $ligne) {
            $brut = str_replace([' ', ','], ['', '.'], trim((string) ($saisies[$ligne['cle']] ?? '')));
            if ('' === $brut || !is_numeric($brut) || (float) $brut < 0) {
                $erreurs[] = sprintf('Renseignez une quantité positive ou nulle pour %s.', $ligne['denree']->getNom());
                continue;
            }
            $plafond = $this->plafond($ligne, $groupe);
            if (round((float) $brut, 3) > $plafond) {
                $erreurs[] = sprintf(
                    'La quantité de %s dépasse le plafond autorisé (%s %s).',
                    $ligne['denree']->getNom(),
                    $this->affichage->nombre($plafond),
                    $ligne['unite']->getSymbole(),
                );
            }
            $quantites[$ligne['cle']] = number_format((float) $brut, 3, '.', '');
        }
        if ([] === array_filter($quantites, static fn (string $quantite): bool => (float) $quantite > 0)) {
            $erreurs[] = 'Au moins une denrée doit avoir une quantité supérieure à zéro.';
        }

        $selection = [] === $erreurs
            ? ['groupe' => $groupe, 'menu' => $menu, 'vue' => $vue, 'quantites' => $quantites]
            : null;

        return ['selection' => $selection, 'erreurs' => $erreurs];
    }

    /**
     * Enregistre la sortie d’une sélection validée ; une clé déjà connue ne crée rien.
     *
     * @param array{groupe: Groupe, menu: Menu, vue: array{menu: Menu, lignes: list<array<string, mixed>>}, quantites: array<string, string>} $selection
     */
    public function enregistrer(array $selection, Uuid $cleSoumission): void
    {
        $dejaEnregistre = $this->entityManager->getRepository(MouvementStock::class)->findOneBy(['cleSoumission' => $cleSoumission->toRfc4122()]);
        if ($dejaEnregistre instanceof MouvementStock) {
            return;
        }

        $type = $this->types->findOneBy(['code' => 'SORTIE', 'actif' => true]);
        $origine = $this->origines->findOneBy(['code' => 'DISTRIBUTION', 'actif' => true]);
        $utilisateur = $this->utilisateurs->loadUserByIdentifier(Utilisateur::IDENTIFIANT_SAISIE_DISTRIBUTION);
        if (null === $type || null === $origine || null === $utilisateur) {
            throw new \RuntimeException('Référentiel incomplet.');
        }

        $mouvement = (new MouvementStock($utilisateur, $type, $origine))
            ->setGroupe($selection['groupe'])
            ->setMenu($selection['menu'])
            ->setCleSoumission($cleSoumission)
            ->setDateMouvement($this->dateMouvement($selection['menu']));
        $this->entityManager->persist($mouvement);
        $this->ajouterSorties($mouvement, $selection['vue']['lignes'], $selection['quantites']);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // Deux confirmations concurrentes portant la même clé : la première a gagné.
        }
    }

    /**
     * Une sortie par denrée, quelles que soient ses lignes (standard et régimes).
     *
     * @param list<array<string, mixed>> $lignes
     * @param array<string, string>      $quantites
     */
    private function ajouterSorties(MouvementStock $mouvement, array $lignes, array $quantites): void
    {
        $sorties = [];
        foreach ($lignes as $ligne) {
            $quantite = (float) $quantites[$ligne['cle']];
            if ($quantite <= 0) {
                continue;
            }
            $denreeId = (string) $ligne['denree']->getId();
            $sorties[$denreeId] ??= [
                'denree' => $ligne['denree'],
                'conditionnement' => $ligne['unite'],
                'quantite' => 0.0,
                'quantiteInventaire' => 0.0,
                'conditionnementUnique' => true,
            ];
            if ($sorties[$denreeId]['conditionnement'] !== $ligne['unite']) {
                $sorties[$denreeId]['conditionnementUnique'] = false;
            }
            $sorties[$denreeId]['quantite'] += $quantite;
            $sorties[$denreeId]['quantiteInventaire'] += $this->conversion->convertir(
                $ligne['denree'],
                $ligne['unite'],
                $ligne['denree']->getUniteInventaire(),
                $quantite,
            );
        }

        foreach ($sorties as $sortie) {
            $conditionnement = $sortie['conditionnementUnique']
                ? $sortie['conditionnement']
                : $sortie['denree']->getUniteInventaire();
            $quantite = $sortie['conditionnementUnique']
                ? $sortie['quantite']
                : $sortie['quantiteInventaire'];
            $mouvementLigne = new MouvementStockLigne(
                $mouvement,
                $sortie['denree'],
                number_format($quantite, 3, '.', ''),
            );
            $mouvementLigne->setConditionnementSaisie($conditionnement);
            $this->entityManager->persist($mouvementLigne);
        }
    }

    /**
     * Marge sur la plus grande portion indicative du public de l’unité ou des adultes,
     * bornée par un plafond absolu, seul applicable quand le besoin théorique est nul
     * (portion ou effectif non renseigné) : une unité incomplète ne bloque pas la distribution.
     *
     * @param array<string, mixed> $ligne
     */
    private function plafond(array $ligne, Groupe $groupe): float
    {
        $publics = [strtoupper(str_replace('-', '_', $groupe->getType())), self::PUBLIC_ADULTE];
        $portion = 0.0;
        foreach ($ligne['quantites'] as $quantite) {
            if (in_array($quantite['code'], $publics, true)) {
                $portion = max($portion, $quantite['quantite']);
            }
        }
        $effectif = null === $ligne['regime']
            ? $groupe->getEffectifJeune() + $groupe->getEffectifAdulte()
            : $groupe->nombrePourRegime($ligne['regime']);

        $besoin = $portion * $effectif;

        return $besoin > 0.0
            ? min(self::PLAFOND_ABSOLU, round(self::MARGE_PLAFOND * $besoin, 3))
            : self::PLAFOND_ABSOLU;
    }

    /** Date du menu à l’heure courante de Paris (maintenant pour un menu spécial), en UTC. */
    private function dateMouvement(Menu $menu): \DateTimeImmutable
    {
        $paris = new \DateTimeZone(self::FUSEAU_AFFICHAGE);
        $instant = $this->clock->now()->setTimezone($paris);
        $dateMenu = $menu->getDateMenu();
        if (null !== $dateMenu) {
            $instant = new \DateTimeImmutable($dateMenu->format('Y-m-d').' '.$instant->format('H:i:s'), $paris);
        }

        return $instant->setTimezone(new \DateTimeZone('UTC'));
    }

    private function repasEst(Menu $menu, string $code): bool
    {
        return !$menu->isSpecial() && $menu->getTypeRepas()?->getCode() === $code;
    }

    /**
     * @param list<Menu> $menus
     *
     * @return array{menu: Menu, lignes: list<array<string, mixed>>}
     */
    private function vueMenu(Menu $menu, array $menus, bool $fusion): array
    {
        $sources = [$menu];
        if ($fusion && $this->repasEst($menu, 'DEJEUNER')) {
            foreach ($menus as $candidat) {
                if ($candidat->getDateMenu()?->format('Y-m-d') === $menu->getDateMenu()?->format('Y-m-d')
                    && $candidat->getGrilleMenu() === $menu->getGrilleMenu()
                    && $this->repasEst($candidat, 'GOUTER')) {
                    $sources[] = $candidat;
                }
            }
        }

        $groupes = [];
        foreach ($sources as $source) {
            foreach ($source->getDenrees() as $ligne) {
                $denreeId = (string) $ligne->getDenree()->getId();
                $regime = $ligne->getRegime();
                $cle = $denreeId.'|'.(null === $regime ? 'STANDARD' : $regime->value);
                $groupes[$cle]['cle'] = $cle;
                $groupes[$cle]['denree'] = $ligne->getDenree();
                $groupes[$cle]['regime'] = $regime;
                $groupes[$cle]['sources'][] = $ligne;
            }
        }

        $resultat = [];
        foreach ($groupes as $groupe) {
            $premiereUnite = $groupe['sources'][0]->getConditionnement();
            $memeUnite = true;
            foreach ($groupe['sources'] as $ligne) {
                if ($ligne->getConditionnement() !== $premiereUnite) {
                    $memeUnite = false;
                }
            }
            $unite = $memeUnite ? $premiereUnite : $groupe['denree']->getUniteReference();
            $facteurSortie = $this->conversion->versUniteReference($groupe['denree'], $unite, 1);
            $quantites = [];
            foreach ($groupe['sources'] as $ligne) {
                $facteur = $this->conversion->versUniteReference($groupe['denree'], $ligne->getConditionnement(), 1);
                foreach ($ligne->getQuantites() as $quantite) {
                    $publicId = (string) $quantite->getPublicCible()->getId();
                    $quantites[$publicId] ??= [
                        'code' => $quantite->getPublicCible()->getCode(),
                        'libelle' => $quantite->getPublicCible()->getLibelle(),
                        'quantite' => 0.0,
                    ];
                    $quantites[$publicId]['quantite'] += (float) $quantite->getQuantiteIndividuelle() * $facteur / $facteurSortie;
                }
            }
            uasort($quantites, static function (array $a, array $b): int {
                $ordreA = self::ORDRE_PUBLICS_DISTRIBUTION[$a['code']] ?? 90;
                $ordreB = self::ORDRE_PUBLICS_DISTRIBUTION[$b['code']] ?? 90;

                return $ordreA <=> $ordreB ?: $a['libelle'] <=> $b['libelle'];
            });
            $resultat[] = [
                'cle' => $groupe['cle'],
                'denree' => $groupe['denree'],
                'regime' => $groupe['regime'],
                'unite' => $unite,
                'quantites' => $quantites,
            ];
        }

        return ['menu' => $menu, 'lignes' => $resultat];
    }

    /**
     * @param array{menu: Menu, lignes: list<array<string, mixed>>} $vue
     *
     * @return array{menu: Menu, lignes: list<array<string, mixed>>}
     */
    private function vuePourGroupe(array $vue, Groupe $groupe): array
    {
        $vue['lignes'] = array_values(array_filter(
            $vue['lignes'],
            static fn (array $ligne): bool => $groupe->aBesoinDuRegime($ligne['regime']),
        ));

        return $vue;
    }
}
