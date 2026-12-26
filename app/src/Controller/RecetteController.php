<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Recette;
use App\Entity\RecetteDenree;
use App\Entity\RecetteDenreeQuantite;
use App\Entity\Utilisateur;
use App\Enum\RegimeAlimentaire;
use App\Repository\DenreeRepository;
use App\Repository\PublicCibleRepository;
use App\Repository\RecetteRepository;
use App\Repository\UniteRepository;
use App\Service\ConversionConditionnement;
use App\Service\DescriptionRecetteSanitizer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[IsGranted(Utilisateur::ROLE_GESTIONNAIRE)]
final class RecetteController extends AbstractController
{
    #[Route('/recettes', name: 'app_recettes', methods: ['GET'])]
    public function index(Request $request, RecetteRepository $recettes): Response
    {
        $actives = !$request->query->getBoolean('desactivees');
        $tri = in_array($request->query->getString('tri'), ['nom', 'categorie'], true)
            ? $request->query->getString('tri')
            : 'nom';
        $ordre = 'desc' === mb_strtolower($request->query->getString('ordre')) ? 'desc' : 'asc';

        return $this->render('recette/index.html.twig', [
            'actives' => $actives,
            'tri' => $tri,
            'ordre' => $ordre,
            'recettes' => $recettes->findPourGestion($actives, $tri, $ordre),
        ]);
    }

    #[Route('/recettes/{id}/supprimer', name: 'app_recette_supprimer', methods: ['POST'])]
    public function supprimer(string $id, Request $request, RecetteRepository $recettes, EntityManagerInterface $entityManager): Response
    {
        $recette = Uuid::isValid($id) ? $recettes->find($id) : null;
        if (null === $recette) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('supprimer_recette_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        // Les menus existants conservent ainsi leur référence vers la recette.
        $recette->setActif(!$recette->isActif());
        $entityManager->flush();
        $this->addFlash('success', sprintf('La recette « %s » a été %s.', $recette->getNom(), $recette->isActif() ? 'réactivée' : 'désactivée'));

        return $this->redirectToRoute('app_recettes', $recette->isActif() ? [] : ['desactivees' => 1]);
    }

    #[Route('/recettes/ajouter', name: 'app_recette_ajouter', methods: ['GET', 'POST'])]
    #[Route('/recettes/{id}/modifier', name: 'app_recette_modifier', methods: ['GET', 'POST'])]
    public function formulaire(
        Request $request,
        RecetteRepository $recettes,
        DenreeRepository $denrees,
        PublicCibleRepository $publics,
        UniteRepository $unites,
        ConversionConditionnement $conversion,
        DescriptionRecetteSanitizer $descriptionSanitizer,
        EntityManagerInterface $entityManager,
        ValidatorInterface $validator,
        ?string $id = null,
    ): Response {
        $recette = null !== $id && Uuid::isValid($id) ? $recettes->find($id) : null;
        if (null !== $id && null === $recette) {
            throw $this->createNotFoundException();
        }

        $recette ??= new Recette();
        $publicsActifs = $publics->findActifs();
        $denreesActives = $denrees->findActifs();
        $descriptionSaisie = $descriptionSanitizer->nettoyer($recette->getDescription() ?? '') ?? '';
        $erreurs = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('enregistrer_recette', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $nom = trim($request->request->getString('nom'));
            $violationsNom = $validator->validatePropertyValue(Recette::class, 'nom', $nom);
            if ('' === $nom) {
                $erreurs[] = 'Le nom est obligatoire.';
            } elseif (count($violationsNom) > 0) {
                foreach ($violationsNom as $violation) {
                    $erreurs[] = (string) $violation->getMessage();
                }
            } elseif ($recettes->existeAvecNom($nom, null !== $id ? $recette : null)) {
                $erreurs[] = 'Une recette portant ce nom existe déjà.';
            }
            $categorie = $request->request->getString('categorie');
            if (!in_array($categorie, Recette::CATEGORIES, true)) {
                $erreurs[] = 'La catégorie est obligatoire.';
            }
            $descriptionSaisie = $descriptionSanitizer->nettoyer($request->request->getString('description')) ?? '';

            $composition = [];
            foreach (array_values($request->request->all('lignes')) as $index => $donnees) {
                if (!is_array($donnees)) {
                    continue;
                }

                $denreeId = (string) ($donnees['denree'] ?? '');
                $uniteId = (string) ($donnees['conditionnement'] ?? '');
                $denree = Uuid::isValid($denreeId) ? $denrees->find($denreeId) : null;
                $unite = Uuid::isValid($uniteId) ? $unites->find($uniteId) : null;
                if (null === $denree
                    || null === $unite
                    || !in_array($unite, $conversion->conditionnementsPour($denree), true)) {
                    $erreurs[] = sprintf('Ligne %d invalide.', $index + 1);
                    continue;
                }

                $quantites = [];
                foreach ($publicsActifs as $public) {
                    $valeur = str_replace(',', '.', trim((string) ($donnees['quantites'][(string) $public->getId()] ?? '')));
                    if (!is_numeric($valeur) || (float) $valeur < 0) {
                        $erreurs[] = sprintf('Quantité invalide ligne %d.', $index + 1);
                        continue 2;
                    }
                    $quantites[(string) $public->getId()] = number_format((float) $valeur, 3, '.', '');
                }
                $regimeBrut = (string) ($donnees['regime'] ?? '');
                $regime = '' === $regimeBrut ? null : RegimeAlimentaire::tryFrom($regimeBrut);
                if ('' !== $regimeBrut && null === $regime) {
                    $erreurs[] = sprintf('Régime alimentaire invalide ligne %d.', $index + 1);
                    continue;
                }
                $composition[] = ['denree' => $denree, 'conditionnement' => $unite, 'regime' => $regime, 'quantites' => $quantites];
            }

            if ([] === $composition) {
                $erreurs[] = 'Ajoutez au moins une denrée.';
            }
            if ([] === $erreurs) {
                $recette
                    ->setNom($nom)
                    ->setCategorie($categorie)
                    ->setDescription('' === $descriptionSaisie ? null : $descriptionSaisie);
                foreach ($recette->getDenrees()->toArray() as $ancienne) {
                    $recette->removeDenree($ancienne);
                }
                foreach ($composition as $ordre => $donnees) {
                    $ligne = (new RecetteDenree())
                        ->setDenree($donnees['denree'])
                        ->setConditionnement($donnees['conditionnement'])
                        ->setRegime($donnees['regime'])
                        ->setOrdre($ordre);
                    foreach ($publicsActifs as $public) {
                        $ligne->addQuantite((new RecetteDenreeQuantite())
                            ->setPublicCible($public)
                            ->setQuantiteIndividuelle($donnees['quantites'][(string) $public->getId()]));
                    }
                    $recette->addDenree($ligne);
                }

                $entityManager->persist($recette);
                try {
                    $entityManager->flush();
                    $this->addFlash('success', 'La recette a bien été enregistrée.');

                    return $this->redirectToRoute('app_recettes');
                } catch (UniqueConstraintViolationException) {
                    $erreurs[] = 'Une recette portant ce nom existe déjà.';
                }
            }
        }

        $catalogue = [];
        foreach ($denreesActives as $denree) {
            $catalogue[(string) $denree->getId()] = array_map(
                static fn ($unite): array => ['id' => (string) $unite->getId(), 'nom' => $unite->getNom()],
                $conversion->conditionnementsPour($denree),
            );
        }

        $response = [] === $erreurs ? null : new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY);

        return $this->render('recette/form.html.twig', [
            'recette' => $recette,
            'denrees' => $denreesActives,
            'publics' => $publicsActifs,
            'catalogue' => $catalogue,
            'regimes' => RegimeAlimentaire::choix(),
            'erreurs' => $erreurs,
            'description_saisie' => $descriptionSaisie,
        ], $response);
    }
}
