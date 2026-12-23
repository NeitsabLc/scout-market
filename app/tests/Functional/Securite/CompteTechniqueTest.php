<?php

declare(strict_types=1);

namespace App\Tests\Functional\Securite;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class CompteTechniqueTest extends WebTestCase
{
    private const EMAIL_TECHNIQUE = 'saisie-consommation@scout-market.local';

    public function testLeCompteTechniqueNEstPasListeDansLAdministration(): void
    {
        $client = $this->clientAdministrateur();

        $client->request('GET', '/utilisateurs');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.foods-table', 'admin@scout-market.local');
        self::assertSelectorTextNotContains('.foods-table', self::EMAIL_TECHNIQUE);
    }

    public function testLaFicheDuCompteTechniqueEstIntrouvable(): void
    {
        $client = $this->clientAdministrateur();

        $client->request('GET', '/utilisateurs/'.$this->identifiantTechnique().'/modifier');

        self::assertResponseStatusCodeSame(404);
    }

    public function testLeCompteTechniqueNePeutPasDevenirAdministrateur(): void
    {
        $client = $this->clientAdministrateur();
        $donnees = [
            '_token' => $this->jetonCsrf($client, 'creer_utilisateur'),
            'utilisateur_id' => $this->identifiantTechnique(),
            'prenom' => 'Saisie',
            'nom' => 'Distribution',
            'email' => self::EMAIL_TECHNIQUE,
            'role' => Utilisateur::ROLE_ADMIN,
            'groupe' => '',
        ];

        try {
            $client->request('POST', '/utilisateurs', $donnees);

            self::assertResponseStatusCodeSame(404);
            self::assertSame('["ROLE_TECHNIQUE"]', $this->colonneTechnique('roles::text'));
        } finally {
            $this->connexion()->executeStatement(
                'UPDATE scout_market.utilisateur SET roles = \'["ROLE_TECHNIQUE"]\'::JSONB WHERE email = :email',
                ['email' => self::EMAIL_TECHNIQUE],
            );
        }
    }

    public function testLeCompteTechniqueNePeutPasEtreDesactive(): void
    {
        $client = $this->clientAdministrateur();
        $identifiant = $this->identifiantTechnique();
        $jeton = $this->jetonCsrf($client, 'statut_utilisateur_'.$identifiant);

        try {
            $client->request('POST', '/utilisateurs/'.$identifiant.'/statut', ['_token' => $jeton]);

            self::assertResponseStatusCodeSame(404);
            self::assertTrue($this->colonneTechnique('actif'));
        } finally {
            $this->connexion()->executeStatement(
                'UPDATE scout_market.utilisateur SET actif = TRUE, desactive_at = NULL WHERE email = :email',
                ['email' => self::EMAIL_TECHNIQUE],
            );
        }
    }

    public function testLInvitationNePeutPasEtreEnvoyeeAuCompteTechnique(): void
    {
        $client = $this->clientAdministrateur();
        $identifiant = $this->identifiantTechnique();
        $jeton = $this->jetonCsrf($client, 'invitation_utilisateur_'.$identifiant);
        $motDePasseInitial = $this->colonneTechnique('mot_de_passe');

        try {
            $client->request('POST', '/utilisateurs/'.$identifiant.'/invitation', ['_token' => $jeton]);

            self::assertResponseStatusCodeSame(404);
            self::assertNull($this->colonneTechnique('jeton_reinitialisation'));
        } finally {
            $this->connexion()->executeStatement(
                'UPDATE scout_market.utilisateur
                 SET mot_de_passe = :mot_de_passe, jeton_reinitialisation = NULL,
                     expiration_jeton_reinitialisation = NULL, changement_mot_de_passe_requis = FALSE
                 WHERE email = :email',
                ['mot_de_passe' => $motDePasseInitial, 'email' => self::EMAIL_TECHNIQUE],
            );
        }
    }

    public function testLeCompteTechniqueNAAucunMotDePasseUtilisable(): void
    {
        static::bootKernel();

        $empreinte = (string) $this->colonneTechnique('mot_de_passe');

        self::assertNull(password_get_info($empreinte)['algo']);
    }

    private function clientAdministrateur(): KernelBrowser
    {
        $client = static::createClient();
        $administrateur = static::getContainer()->get(UtilisateurRepository::class)
            ->findOneBy(['email' => 'admin@scout-market.local']);
        self::assertInstanceOf(Utilisateur::class, $administrateur);
        $client->loginUser($administrateur);

        return $client;
    }

    private function jetonCsrf(KernelBrowser $client, string $identifiantJeton): string
    {
        $client->request('GET', '/utilisateurs/ajouter');
        $requete = $client->getRequest();
        $pile = static::getContainer()->get('request_stack');
        $pile->push($requete);
        try {
            $jeton = static::getContainer()->get(CsrfTokenManagerInterface::class)->getToken($identifiantJeton)->getValue();
            $requete->getSession()->save();
        } finally {
            $pile->pop();
        }

        return $jeton;
    }

    private function identifiantTechnique(): string
    {
        return (string) $this->colonneTechnique('id');
    }

    private function colonneTechnique(string $colonne): mixed
    {
        return $this->connexion()->fetchOne(
            sprintf('SELECT %s FROM scout_market.utilisateur WHERE email = :email', $colonne),
            ['email' => self::EMAIL_TECHNIQUE],
        );
    }

    private function connexion(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
