<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use App\Security\JournalSecurite;
use App\Security\PolitiqueMotDePasse;
use App\Service\ChangementAdresseUtilisateur;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

final class ProfilController extends AbstractController
{
    /** Même message pour une adresse mal formée ou indisponible. */
    private const ADRESSE_REFUSEE = 'Cette adresse électronique ne peut pas être utilisée. Vérifiez votre saisie ou contactez l’équipe d’intendance.';

    #[Route('/mon-profil', name: 'app_mon_profil', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        UtilisateurRepository $utilisateurs,
        UserPasswordHasherInterface $hasher,
        EntityManagerInterface $entityManager,
        PolitiqueMotDePasse $politique,
        JournalSecurite $journal,
        ChangementAdresseUtilisateur $changementAdresse,
    ): Response {
        $utilisateur = $this->getUser();
        if (!$utilisateur instanceof Utilisateur) {
            return $this->redirectToRoute('app_connexion');
        }

        $formulaire = $request->request->getString('formulaire');
        $erreursInformations = [];
        $erreursMotDePasse = [];
        $donnees = [
            'prenom' => $utilisateur->getPrenom(),
            'nom' => $utilisateur->getNom(),
            'email' => $utilisateur->getEmail(),
        ];

        if ($request->isMethod('POST') && 'informations' === $formulaire) {
            if (!$this->isCsrfTokenValid('modifier_profil', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $donnees = [
                'prenom' => trim($request->request->getString('prenom')),
                'nom' => trim($request->request->getString('nom')),
                'email' => mb_strtolower(trim($request->request->getString('email'))),
            ];
            if ('' === $donnees['prenom'] || mb_strlen($donnees['prenom']) > 100) {
                $erreursInformations[] = 'Le prénom est obligatoire et limité à 100 caractères.';
            }
            if ('' === $donnees['nom'] || mb_strlen($donnees['nom']) > 100) {
                $erreursInformations[] = 'Le nom est obligatoire et limité à 100 caractères.';
            }
            if (false === filter_var($donnees['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($donnees['email']) > 180) {
                $erreursInformations[] = self::ADRESSE_REFUSEE;
            }
            $adresseChangee = $donnees['email'] !== $utilisateur->getEmail();
            // Le mot de passe est vérifié avant l’existence de l’adresse, qui n’est jamais consultée sans lui.
            if ($adresseChangee && !$hasher->isPasswordValid($utilisateur, $request->request->getString('mot_de_passe_actuel'))) {
                $erreursInformations[] = 'Saisissez votre mot de passe actuel pour changer d’adresse électronique.';
            }
            if ([] === $erreursInformations && $adresseChangee && null !== $utilisateurs->findOneBy(['email' => $donnees['email']])) {
                $erreursInformations[] = self::ADRESSE_REFUSEE;
            }
            if ([] === $erreursInformations && $adresseChangee) {
                try {
                    $changementAdresse->enregistrer($utilisateur, $donnees['prenom'], $donnees['nom'], $donnees['email']);
                } catch (UniqueConstraintViolationException) {
                    $erreursInformations[] = self::ADRESSE_REFUSEE;
                } catch (TransportExceptionInterface) {
                    $erreursInformations[] = 'L’adresse électronique n’a pas pu être modifiée. Réessayez plus tard.';
                }
            }

            if ([] === $erreursInformations) {
                if (!$adresseChangee) {
                    $utilisateur->setPrenom($donnees['prenom'])->setNom($donnees['nom']);
                    $entityManager->flush();
                }
                $this->addFlash('success', 'Vos informations ont été mises à jour.');

                return $this->redirectToRoute('app_mon_profil');
            }
        }

        if ($request->isMethod('POST') && 'mot_de_passe' === $formulaire) {
            if (!$this->isCsrfTokenValid('modifier_mot_de_passe_profil', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $motDePasse = $request->request->getString('mot_de_passe');
            if (!$hasher->isPasswordValid($utilisateur, $request->request->getString('mot_de_passe_actuel'))) {
                $erreursMotDePasse[] = 'Le mot de passe actuel est incorrect.';
            }
            $erreursMotDePasse = [
                ...$erreursMotDePasse,
                ...$politique->erreurs($motDePasse, $request->request->getString('confirmation')),
            ];

            if ([] === $erreursMotDePasse) {
                $utilisateur
                    ->setPassword($hasher->hashPassword($utilisateur, $motDePasse))
                    ->effacerJetonReinitialisation();
                $entityManager->flush();
                $journal->motDePasseModifie($utilisateur);
                $this->addFlash('success', 'Votre mot de passe a été mis à jour.');

                return $this->redirectToRoute('app_mon_profil');
            }
        }

        return $this->render('utilisateur/profil.html.twig', [
            'donnees' => $donnees,
            'erreurs_informations' => $erreursInformations,
            'erreurs_mot_de_passe' => $erreursMotDePasse,
        ], [] === $erreursInformations && [] === $erreursMotDePasse ? null : new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
