<?php

declare(strict_types=1);

namespace App\Tests\Functional\Securite;

use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class DurcissementSessionTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Session?ScoutMarket2026';
    private const NOUVEAU_MOT_DE_PASSE = 'Nouveau?ScoutMarket2026';

    public function testUnCompteDesactiveEstDeconnecteALaRequeteSuivante(): void
    {
        $client = static::createClient([], ['REMOTE_ADDR' => $this->adresseIpUnique()]);
        $utilisateur = $this->creerUtilisateur();

        try {
            $this->seConnecter($client, $utilisateur);
            $this->desactiver($utilisateur);

            $client->request('GET', '/');
            self::assertResponseRedirects('/login');

            $client->request('GET', '/modifier-mon-mot-de-passe');
            self::assertResponseRedirects('/login');
        } finally {
            $this->supprimerUtilisateur($utilisateur);
        }
    }

    public function testUnCompteActifResteConnecte(): void
    {
        $client = static::createClient([], ['REMOTE_ADDR' => $this->adresseIpUnique()]);
        $utilisateur = $this->creerUtilisateur();

        try {
            $this->seConnecter($client, $utilisateur);

            foreach (['/', '/', '/modifier-mon-mot-de-passe'] as $chemin) {
                $client->request('GET', $chemin);
                self::assertResponseIsSuccessful();
            }
        } finally {
            $this->supprimerUtilisateur($utilisateur);
        }
    }

    public function testLeChangementDeSonMotDePasseConserveLaSession(): void
    {
        $this->verifierSessionApresChangement('/modifier-mon-mot-de-passe', 'Enregistrer mon mot de passe', '/');
    }

    public function testLeChangementDeMotDePasseDepuisLeProfilConserveLaSession(): void
    {
        $this->verifierSessionApresChangement('/mon-profil', 'Modifier le mot de passe', '/mon-profil');
    }

    public function testLePremierChangementObligatoireConserveLaSession(): void
    {
        $client = static::createClient([], ['REMOTE_ADDR' => $this->adresseIpUnique()]);
        $utilisateur = $this->creerUtilisateur(changementRequis: true);

        try {
            $this->envoyerIdentifiants($client, $utilisateur);
            $client->followRedirect();
            self::assertResponseRedirects('/modifier-mon-mot-de-passe');
            $crawler = $client->followRedirect();

            $client->submit($crawler->selectButton('Enregistrer mon mot de passe')->form([
                'mot_de_passe' => self::NOUVEAU_MOT_DE_PASSE,
                'confirmation' => self::NOUVEAU_MOT_DE_PASSE,
            ]));
            self::assertResponseRedirects('/');

            foreach (['/', '/'] as $chemin) {
                $client->request('GET', $chemin);
                self::assertResponseIsSuccessful();
            }
        } finally {
            $this->supprimerUtilisateur($utilisateur);
        }
    }

    private function verifierSessionApresChangement(string $formulaire, string $bouton, string $destination): void
    {
        $client = static::createClient([], ['REMOTE_ADDR' => $this->adresseIpUnique()]);
        $utilisateur = $this->creerUtilisateur();

        try {
            $this->seConnecter($client, $utilisateur);
            $crawler = $client->request('GET', $formulaire);
            $client->submit($crawler->selectButton($bouton)->form([
                'mot_de_passe_actuel' => self::MOT_DE_PASSE,
                'mot_de_passe' => self::NOUVEAU_MOT_DE_PASSE,
                'confirmation' => self::NOUVEAU_MOT_DE_PASSE,
            ]));
            self::assertResponseRedirects($destination);

            foreach (['/', '/'] as $chemin) {
                $client->request('GET', $chemin);
                self::assertResponseIsSuccessful();
            }
        } finally {
            $this->supprimerUtilisateur($utilisateur);
        }
    }

    private function seConnecter(KernelBrowser $client, Utilisateur $utilisateur): void
    {
        $this->envoyerIdentifiants($client, $utilisateur);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    private function envoyerIdentifiants(KernelBrowser $client, Utilisateur $utilisateur): void
    {
        $crawler = $client->request('GET', '/login');
        $client->submit($crawler->selectButton('Se connecter')->form([
            '_username' => $utilisateur->getEmail(),
            '_password' => self::MOT_DE_PASSE,
        ]));
        self::assertResponseRedirects('/');
    }

    private function desactiver(Utilisateur $utilisateur): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $persistant = $entityManager->find(Utilisateur::class, $utilisateur->getId());
        self::assertInstanceOf(Utilisateur::class, $persistant);
        $persistant->setActif(false);
        $entityManager->flush();
    }

    private function adresseIpUnique(): string
    {
        // Login attempts are counted per address and kept between test runs.
        return sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));
    }

    private function creerUtilisateur(bool $changementRequis = false): Utilisateur
    {
        $utilisateur = (new Utilisateur())
            ->setPrenom('Compte')
            ->setNom('Session')
            ->setEmail('session-'.bin2hex(random_bytes(5)).'@example.test')
            ->setRole(Utilisateur::ROLE_ADMIN)
            ->setChangementMotDePasseRequis($changementRequis);
        $utilisateur->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($utilisateur);
        $entityManager->flush();

        return $utilisateur;
    }

    private function supprimerUtilisateur(Utilisateur $utilisateur): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $persistant = $entityManager->find(Utilisateur::class, $utilisateur->getId());
        if ($persistant instanceof Utilisateur) {
            $entityManager->remove($persistant);
            $entityManager->flush();
        }
    }
}
