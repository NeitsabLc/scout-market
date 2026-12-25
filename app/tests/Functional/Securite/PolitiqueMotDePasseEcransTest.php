<?php

declare(strict_types=1);

namespace App\Tests\Functional\Securite;

use App\Entity\Utilisateur;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class PolitiqueMotDePasseEcransTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Actuel?Politique2026';
    private const MOT_DE_PASSE_FAIBLE = 'faible-sans-majuscule-2026';
    private const MESSAGE_POLITIQUE = 'Le mot de passe doit contenir au moins 12 caractères, une minuscule, une majuscule, un chiffre et un caractère spécial.';

    public function testLeChangementDeMotDePasseEtLeProfilRefusentLeMemeMotDePasseFaibleAvecLeMemeMessage(): void
    {
        $client = static::createClient();
        $utilisateur = $this->creerUtilisateur();

        try {
            $client->loginUser($utilisateur);
            $crawler = $client->request('GET', '/modifier-mon-mot-de-passe');
            $client->submit($crawler->selectButton('Enregistrer mon mot de passe')->form([
                'mot_de_passe_actuel' => self::MOT_DE_PASSE,
                'mot_de_passe' => self::MOT_DE_PASSE_FAIBLE,
                'confirmation' => self::MOT_DE_PASSE_FAIBLE,
            ]));
            self::assertResponseStatusCodeSame(422);
            $messageChangement = trim($client->getCrawler()->filter('[role="alert"]')->text());

            $crawler = $client->request('GET', '/mon-profil');
            $client->submit($crawler->selectButton('Modifier le mot de passe')->form([
                'mot_de_passe_actuel' => self::MOT_DE_PASSE,
                'mot_de_passe' => self::MOT_DE_PASSE_FAIBLE,
                'confirmation' => self::MOT_DE_PASSE_FAIBLE,
            ]));
            self::assertResponseStatusCodeSame(422);
            $messageProfil = trim($client->getCrawler()->filter('[role="alert"]')->text());

            self::assertSame(self::MESSAGE_POLITIQUE, $messageChangement);
            self::assertSame($messageChangement, $messageProfil);
        } finally {
            static::getContainer()->get(Connection::class)->executeStatement(
                'DELETE FROM scout_market.utilisateur WHERE id = :id',
                ['id' => (string) $utilisateur->getId()],
            );
        }
    }

    private function creerUtilisateur(): Utilisateur
    {
        $utilisateur = (new Utilisateur())
            ->setPrenom('Maxime')
            ->setNom('Politique')
            ->setEmail('politique-'.bin2hex(random_bytes(5)).'@example.test')
            ->setRole(Utilisateur::ROLE_GESTIONNAIRE);
        $utilisateur->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($utilisateur);
        $entityManager->flush();

        return $utilisateur;
    }
}
