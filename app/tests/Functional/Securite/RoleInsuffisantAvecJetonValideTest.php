<?php

declare(strict_types=1);

namespace App\Tests\Functional\Securite;

use App\Entity\Utilisateur;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Le rôle est vérifié indépendamment du jeton CSRF : un jeton valide n’ouvre rien. */
final class RoleInsuffisantAvecJetonValideTest extends WebTestCase
{
    private const JETON = 'jeton-csrf-de-test';

    private KernelBrowser $client;

    /** @var list<string> */
    private array $emails = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        foreach ($this->emails as $email) {
            static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM scout_market.utilisateur WHERE email = :email', ['email' => $email]);
        }

        parent::tearDown();
    }

    public function testUnGestionnaireAvecUnJetonValideNeDesactivePasUnCompte(): void
    {
        $cible = $this->creerUtilisateur(Utilisateur::ROLE_GESTIONNAIRE);

        $this->changerStatut($this->creerUtilisateur(Utilisateur::ROLE_GESTIONNAIRE), $cible);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->estActif($cible));
    }

    public function testLeMemeJetonEstAccepteDUnAdministrateur(): void
    {
        $cible = $this->creerUtilisateur(Utilisateur::ROLE_GESTIONNAIRE);

        $this->changerStatut($this->creerUtilisateur(Utilisateur::ROLE_ADMIN), $cible);

        self::assertResponseRedirects('/utilisateurs');
        self::assertFalse($this->estActif($cible));
    }

    private function changerStatut(Utilisateur $acteur, Utilisateur $cible): void
    {
        $this->client->loginUser($acteur);
        $cookie = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($cookie);
        $session = static::getContainer()->get('session.factory')->createSession();
        $session->setId($cookie->getValue());
        $session->start();
        $session->set('_csrf/statut_utilisateur_'.$cible->getId(), self::JETON);
        $session->save();

        $this->client->request('POST', '/utilisateurs/'.$cible->getId().'/statut', ['_token' => self::JETON]);
    }

    private function estActif(Utilisateur $utilisateur): bool
    {
        return (bool) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT actif FROM scout_market.utilisateur WHERE id = :id',
            ['id' => (string) $utilisateur->getId()],
        );
    }

    private function creerUtilisateur(string $role): Utilisateur
    {
        $email = 'role-'.bin2hex(random_bytes(5)).'@example.test';
        $utilisateur = (new Utilisateur())->setPrenom('Alix')->setNom('Contrôle')->setEmail($email)->setRole($role);
        $utilisateur->setPassword('empreinte-sans-usage');
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($utilisateur);
        $entityManager->flush();
        $this->emails[] = $email;

        return $utilisateur;
    }
}
