<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Utilisateur;
use App\Security\JournalSecurite;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

final class ChangementAdresseUtilisateur
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly EntityManagerInterface $entityManager,
        private readonly JournalSecurite $journal,
        #[Autowire('%env(MAILER_FROM_EMAIL)%')] private readonly string $emailExpediteur,
        #[Autowire('%env(MAILER_FROM_NAME)%')] private readonly string $nomExpediteur,
    ) {
    }

    /**
     * Enregistre l’identité avec la nouvelle adresse et prévient l’ancienne, sans lui communiquer la nouvelle.
     * L’avis part une fois l’adresse acceptée par la base ; s’il ne part pas, rien n’est modifié.
     *
     * @throws UniqueConstraintViolationException si l’adresse appartient déjà à un compte
     * @throws TransportExceptionInterface        si l’avis ne part pas
     */
    public function enregistrer(Utilisateur $utilisateur, string $prenom, string $nom, string $email): void
    {
        $ancienPrenom = $utilisateur->getPrenom();
        $ancienNom = $utilisateur->getNom();
        $ancienneAdresse = $utilisateur->getEmail();

        try {
            $this->entityManager->wrapInTransaction(function () use ($utilisateur, $prenom, $nom, $email, $ancienneAdresse): void {
                $utilisateur
                    ->setPrenom($prenom)
                    ->setNom($nom)
                    ->setEmail($email)
                    ->effacerJetonReinitialisation();
                $this->entityManager->flush();
                $this->mailer->send((new TemplatedEmail())
                    ->from(new Address($this->emailExpediteur, $this->nomExpediteur))
                    ->to($ancienneAdresse)
                    ->subject('Changement de votre adresse électronique Scout Market')
                    ->htmlTemplate('emails/changement_adresse.html.twig')
                    ->context(['prenom' => $prenom]));
            });
        } catch (\Throwable $exception) {
            // L’objet en session doit rester identique au compte enregistré, sinon l’utilisateur est déconnecté.
            $utilisateur->setPrenom($ancienPrenom)->setNom($ancienNom)->setEmail($ancienneAdresse);
            if ($exception instanceof TransportExceptionInterface) {
                $this->journal->avisAdresseNonEnvoye($utilisateur);
            }

            throw $exception;
        }

        $this->journal->adresseModifiee($utilisateur);
    }
}
