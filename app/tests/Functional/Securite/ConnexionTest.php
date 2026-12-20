<?php

declare(strict_types=1);

namespace App\Tests\Functional\Securite;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ConnexionTest extends WebTestCase
{
    public function testLaPageDeConnexionEstPublique(): void
    {
        $client = static::createClient();
        $client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Ravi de vous revoir');
        self::assertSelectorExists('a[href="/mot-de-passe-oublie"]');
        self::assertSelectorExists('.login-password[data-controller="password-visibility"] input[type="password"][data-password-visibility-target="field"]');
        self::assertSelectorExists('button[data-action="password-visibility#toggle"][aria-label="Afficher le mot de passe"]');

        $politique = $client->getResponse()->headers->get('Content-Security-Policy');
        self::assertNotNull($politique);
        self::assertStringContainsString("script-src 'self' 'nonce-", $politique);
        self::assertStringNotContainsString('cdn.jsdelivr.net', $politique);
        self::assertStringNotContainsString("'unsafe-inline'", $politique);
    }

    public function testLaPageMotDePasseOublieEstPublique(): void
    {
        $client = static::createClient();
        $client->request('GET', '/mot-de-passe-oublie');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Mot de passe oublié');
    }

    public function testUnUtilisateurConnecteNePeutPasUtiliserLeLienDUnAutreCompte(): void
    {
        $client = static::createClient();
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $jeton = bin2hex(random_bytes(32));
        $invite = (new Utilisateur())
            ->setPrenom('Compte')
            ->setNom('Invité')
            ->setEmail('lien-autre-compte-'.bin2hex(random_bytes(5)).'@example.test')
            ->setRole(Utilisateur::ROLE_ADMIN)
            ->setPassword('mot-de-passe-inutilisable')
            ->definirJetonReinitialisation($jeton, new \DateTimeImmutable('+24 hours'));
        $entityManager->persist($invite);
        $entityManager->flush();
        $inviteId = $invite->getId();

        $client->request('GET', '/reinitialiser-mot-de-passe/'.$jeton);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.password-card img[alt="Scouts et Guides de France"]');
        self::assertSelectorTextContains('h1', 'Bienvenue, Compte Invité');
        self::assertSelectorExists('input[name="mot_de_passe"]');
        self::assertSelectorTextContains('button[type="submit"]', 'Activer mon espace');
        self::assertSelectorExists('.password-progress[aria-label="Étape 1 sur 1"]');

        $administrateur = $container->get(UtilisateurRepository::class)->findOneBy(['email' => 'admin@scout-market.local']);
        self::assertInstanceOf(Utilisateur::class, $administrateur);
        $client->loginUser($administrateur);
        $client->request('GET', '/reinitialiser-mot-de-passe/'.$jeton);

        self::assertResponseRedirects('/');
        $client->followRedirect();
        self::assertSelectorTextContains('.flash--error', 'Ce lien est associé à un autre compte.');

        $inviteGere = $container->get(EntityManagerInterface::class)->find(Utilisateur::class, $inviteId);
        self::assertInstanceOf(Utilisateur::class, $inviteGere);
        $container->get(EntityManagerInterface::class)->remove($inviteGere);
        $container->get(EntityManagerInterface::class)->flush();
    }

    public function testUnePageProtegeeRedirigeVersLaConnexion(): void
    {
        $client = static::createClient();
        $client->request('GET', '/');

        self::assertResponseRedirects('/login');
    }

    public function testUnAdministrateurPeutSeConnecterAvecUneAdresseNormalisee(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/login');

        $formulaire = $crawler->selectButton('Se connecter')->form([
            '_username' => '  ADMIN@SCOUT-MARKET.LOCAL  ',
            '_password' => 'ScoutMarket?2026!',
        ]);
        $client->submit($formulaire);

        self::assertResponseRedirects('/');

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Tableau de bord');
        self::assertSelectorTextContains('.user-summary', 'Admin Scout Market');
    }

    public function testUnMotDePasseIncorrectEstRefuse(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/login');

        $formulaire = $crawler->selectButton('Se connecter')->form([
            '_username' => 'admin@scout-market.local',
            '_password' => 'mot-de-passe-incorrect',
        ]);
        $client->submit($formulaire);
        $client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[role="alert"]', 'Identifiants incorrects.');
    }

    public function testLeCompteTechniqueNePeutPasSeConnecter(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/login');

        $formulaire = $crawler->selectButton('Se connecter')->form([
            '_username' => 'saisie-consommation@scout-market.local',
            '_password' => 'ScoutMarket?2026!',
        ]);
        $client->submit($formulaire);
        $client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[role="alert"]', 'Identifiants incorrects.');
    }

    public function testLaSortieDeConsommationNeRedirigePasVersLaConnexion(): void
    {
        $client = static::createClient();
        $client->request('GET', '/sortie-consommation');

        self::assertResponseIsSuccessful();
    }

    public function testLeMotDePasseActuelEstExigePourUnChangementOrdinaire(): void
    {
        $client = static::createClient();
        $utilisateur = static::getContainer()->get(UtilisateurRepository::class)
            ->findOneBy(['email' => 'admin@scout-market.local']);
        self::assertNotNull($utilisateur);
        $client->loginUser($utilisateur);

        $crawler = $client->request('GET', '/modifier-mon-mot-de-passe');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="mot_de_passe_actuel"][required]');

        $formulaire = $crawler->selectButton('Enregistrer mon mot de passe')->form([
            'mot_de_passe_actuel' => 'incorrect',
            'mot_de_passe' => 'Nouveau?ScoutMarket2026',
            'confirmation' => 'Nouveau?ScoutMarket2026',
        ]);
        $client->submit($formulaire);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'Le mot de passe actuel est incorrect.');
    }

    public function testLaDemandeDeLienRedirigeVersLaMemeConfirmationQueLeCompteExisteOuNon(): void
    {
        $client = static::createClient([], ['REMOTE_ADDR' => $this->adresseIpUnique()]);
        $utilisateur = $this->creerUtilisateur();
        $confirmations = [];

        try {
            foreach ([$utilisateur->getEmail(), 'inconnu-'.bin2hex(random_bytes(5)).'@example.test'] as $email) {
                $crawler = $client->request('GET', '/mot-de-passe-oublie');
                self::assertSelectorNotExists('[role="status"]');
                $client->submit($crawler->selectButton('Envoyer le lien')->form(['email' => $email]));

                self::assertResponseRedirects('/mot-de-passe-oublie');
                $crawler = $client->followRedirect();
                self::assertResponseIsSuccessful();
                self::assertSelectorNotExists('input[name="email"]');
                $confirmations[] = $crawler->filter('#contenu-principal')->html();
            }

            self::assertStringContainsString('Si un compte actif correspond à cette adresse', $confirmations[0]);
            self::assertSame($confirmations[0], $confirmations[1]);

            $entityManager = static::getContainer()->get(EntityManagerInterface::class);
            $entityManager->clear();
            $compte = $entityManager->find(Utilisateur::class, $utilisateur->getId());
            self::assertInstanceOf(Utilisateur::class, $compte);
            self::assertNotNull($compte->getJetonReinitialisation(), 'Le compte existant doit avoir reçu un lien.');
        } finally {
            $this->supprimerUtilisateur($utilisateur);
        }
    }

    public function testUnNouveauMotDePasseRefuseAfficheLesErreursPuisUnValideRedirige(): void
    {
        $client = static::createClient([], ['REMOTE_ADDR' => $this->adresseIpUnique()]);
        $jeton = bin2hex(random_bytes(32));
        $utilisateur = $this->creerUtilisateur($jeton);

        try {
            $crawler = $client->request('GET', '/reinitialiser-mot-de-passe/'.$jeton);
            $client->submit($crawler->selectButton('Activer mon espace')->form([
                'mot_de_passe' => 'trop-simple-sans-majuscule',
                'confirmation' => 'different-sans-majuscule',
            ]));

            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('[role="alert"]', 'Le mot de passe doit contenir au moins 12 caractères');
            self::assertSelectorTextContains('[role="alert"]', 'Les deux mots de passe ne correspondent pas.');

            $client->submit($client->getCrawler()->selectButton('Activer mon espace')->form([
                'mot_de_passe' => 'Nouveau?ScoutMarket2026',
                'confirmation' => 'Nouveau?ScoutMarket2026',
            ]));

            self::assertResponseRedirects('/login');
            $client->followRedirect();
            self::assertSelectorTextContains('[role="status"]', 'Votre mot de passe a été mis à jour.');
        } finally {
            $this->supprimerUtilisateur($utilisateur);
        }
    }

    public function testUnLienExpireAvantLEnvoiAfficheQueLeLienEstInvalide(): void
    {
        $client = static::createClient([], ['REMOTE_ADDR' => $this->adresseIpUnique()]);
        $jeton = bin2hex(random_bytes(32));
        $utilisateur = $this->creerUtilisateur($jeton, '-1 minute');

        try {
            $client->request('GET', '/reinitialiser-mot-de-passe/'.$jeton);
            self::assertResponseIsSuccessful();
            $client->request('POST', '/reinitialiser-mot-de-passe/'.$jeton);

            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('[role="alert"]', 'Ce lien est invalide ou a expiré.');
        } finally {
            $this->supprimerUtilisateur($utilisateur);
        }
    }

    private function adresseIpUnique(): string
    {
        // Le compteur de tentatives est conservé entre deux exécutions : une adresse par test évite un refus 429.
        return sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));
    }

    private function creerUtilisateur(?string $jeton = null, string $expiration = '+1 hour'): Utilisateur
    {
        $utilisateur = (new Utilisateur())
            ->setPrenom('Compte')
            ->setNom('Test')
            ->setEmail('mot-de-passe-'.bin2hex(random_bytes(5)).'@example.test')
            ->setRole(Utilisateur::ROLE_ADMIN)
            ->setPassword('mot-de-passe-inutilisable');
        if (null !== $jeton) {
            $utilisateur->definirJetonReinitialisation($jeton, new \DateTimeImmutable($expiration));
        }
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
