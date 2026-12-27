<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Menu;
use App\Repository\ConfigurationDistributionRepository;
use App\Repository\GroupeRepository;
use App\Repository\MenuRepository;
use App\Service\SaisieDistributionPublique;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\RateLimit;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

final class SortieConsommationController extends AbstractController
{
    /** Jeton de 256 bits, ou UUID des liens distribués avant son introduction. */
    private const FORMAT_JETON = '[0-9a-fA-F]{64}|[0-9a-fA-F-]{36}';

    #[Route('/distribution/{jeton}', name: 'app_sortie_consommation', requirements: ['jeton' => self::FORMAT_JETON], methods: ['GET', 'POST'])]
    #[RateLimit('public_distribution', methods: ['POST'])]
    public function index(
        string $jeton,
        Request $request,
        ConfigurationDistributionRepository $configurations,
        GroupeRepository $groupes,
        MenuRepository $menus,
        SaisieDistributionPublique $saisie,
    ): Response {
        $configuration = $configurations->trouverParJeton($jeton);
        if (null === $configuration) {
            return $this->render('sortie_consommation/index.html.twig', ['configuration' => null]);
        }

        $groupesActifs = $groupes->findActifsPresents(new \DateTimeImmutable('today'));
        $tousLesMenus = $menus->findActifs();
        $cleSoumission = $request->request->getString('cle_soumission');
        if (!Uuid::isValid($cleSoumission)) {
            $cleSoumission = Uuid::v7()->toRfc4122();
        }
        $menusActifs = $saisie->menusProposes($tousLesMenus, $configuration->isDistribuerGouterDejeuner());
        $vues = $saisie->vues($menusActifs, $tousLesMenus, $configuration->isDistribuerGouterDejeuner());

        // Robustesse des entrées : une quantité non textuelle est ignorée, donc traitée comme absente.
        $quantitesSaisies = array_filter($request->request->all('quantites'), is_string(...));
        $selection = null;
        $erreurs = [];
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('sortie_consommation', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }

            ['selection' => $selection, 'erreurs' => $erreurs] = $saisie->valider(
                $this->selection($request->request->getString('groupe'), $groupesActifs),
                $this->selection($request->request->getString('menu'), $menusActifs),
                $vues,
                $quantitesSaisies,
            );
            if (null !== $selection && 'confirmer' === $request->request->getString('action')) {
                $saisie->enregistrer($selection, Uuid::fromString($cleSoumission));

                return $this->render('sortie_consommation/succes.html.twig', [
                    'groupe' => $selection['groupe'],
                    'menu' => $selection['menu'],
                    'configuration' => $configuration,
                ]);
            }
        }

        $menuSoumis = $this->selection($request->request->getString('menu'), $menusActifs);

        return $this->render('sortie_consommation/index.html.twig', [
            'configuration' => $configuration,
            'groupes' => $groupesActifs,
            'menus' => $menusActifs,
            'vues' => $vues,
            'selection' => $selection,
            'erreurs' => $erreurs,
            'valeurs' => $quantitesSaisies,
            'groupe_soumis' => $request->request->getString('groupe'),
            'menu_soumis' => $request->request->getString('menu'),
            'date_soumise' => $menuSoumis instanceof Menu ? ($menuSoumis->getDateMenu()?->format('Y-m-d') ?? 'special') : '',
            'cle_soumission' => $cleSoumission,
        ]);
    }

    #[Route('/sortie-consommation', name: 'app_sortie_consommation_sans_jeton', methods: ['GET'])]
    public function sansJeton(): Response
    {
        return $this->render('sortie_consommation/index.html.twig', ['configuration' => null]);
    }

    /**
     * @template T of object
     *
     * @param list<T> $items
     *
     * @return T|null
     */
    private function selection(string $id, array $items): ?object
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        foreach ($items as $item) {
            if (!method_exists($item, 'getId')) {
                continue;
            }
            if ((string) $item->getId() === $id) {
                return $item;
            }
        }

        return null;
    }
}
