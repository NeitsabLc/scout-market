<?php

declare(strict_types=1);

namespace App\Tests\Functional\Securite;

use App\Entity\Utilisateur;
use App\Repository\ConfigurationDistributionRepository;
use App\Repository\UtilisateurRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class JournalSecuriteTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Journal?Securite2026';
    private const NOUVEAU_MOT_DE_PASSE = 'Nouveau?Journal2026';
    private const PRENOM = 'Camille';
    private const NOM = 'Journalisée';

    private KernelBrowser $client;
    private TestHandler $journal;

    /** @var list<string> */
    private array $emailsCrees = [];

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['REMOTE_ADDR' => $this->adresseIpUnique()]);
        $this->client->disableReboot();
        $this->journal = new TestHandler();
        $this->journal->setSkipReset(true);
        $logger = static::getContainer()->get('monolog.logger.securite');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($this->journal);
    }

    protected function tearDown(): void
    {
        $connexion = static::getContainer()->get(Connection::class);
        foreach ($this->emailsCrees as $email) {
            $connexion->executeStatement('DELETE FROM scout_market.utilisateur WHERE email = :email', ['email' => $email]);
        }

        parent::tearDown();
    }

    public function testUneConnexionReussieEstJournaliseeAvecLIdentifiantInterneEtLeRole(): void
    {
        $utilisateur = $this->creerUtilisateur();
        $adresseIp = $this->adresseIpUnique();
        $this->client->setServerParameter('REMOTE_ADDR', $adresseIp);

        $this->seConnecter($utilisateur->getEmail(), self::MOT_DE_PASSE);

        self::assertResponseRedirects('/');
        $contexte = $this->contexteUnique('connexion_reussie');
        self::assertSame((string) $utilisateur->getId(), $contexte['utilisateur'] ?? null);
        self::assertSame(Utilisateur::ROLE_GESTIONNAIRE, $contexte['role'] ?? null);
        $this->assertJournalSansDonneePersonnelle([$utilisateur->getEmail(), self::PRENOM, self::NOM, $adresseIp, self::MOT_DE_PASSE]);
    }

    public function testUneConnexionEchoueeNeJournaliseQueDesEmpreintesDeLIdentifiantEtDeLaSource(): void
    {
        $utilisateur = $this->creerUtilisateur();
        $premiereAdresse = $this->adresseIpUnique();
        $secondeAdresse = $this->adresseIpUnique();

        $this->client->setServerParameter('REMOTE_ADDR', $premiereAdresse);
        $this->seConnecter($utilisateur->getEmail(), 'mauvais-mot-de-passe');
        $this->client->setServerParameter('REMOTE_ADDR', $secondeAdresse);
        $this->seConnecter($utilisateur->getEmail(), 'mauvais-mot-de-passe');

        $echecs = $this->enregistrements('connexion_echouee');
        self::assertCount(2, $echecs);
        foreach ($echecs as $echec) {
            self::assertSame(Level::Info, $echec->level);
            self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) ($echec->context['empreinte_identifiant'] ?? ''));
            self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) ($echec->context['empreinte_source'] ?? ''));
            self::assertNotSame(substr(hash('sha256', $utilisateur->getEmail()), 0, 16), $echec->context['empreinte_identifiant']);
        }
        self::assertSame($echecs[0]->context['empreinte_identifiant'], $echecs[1]->context['empreinte_identifiant']);
        self::assertNotSame($echecs[0]->context['empreinte_source'], $echecs[1]->context['empreinte_source']);
        $this->assertJournalSansDonneePersonnelle([$utilisateur->getEmail(), $premiereAdresse, $secondeAdresse, 'mauvais-mot-de-passe', self::PRENOM, self::NOM]);
    }

    public function testLeBlocageDesTentativesDeConnexionEstJournalise(): void
    {
        $identifiant = 'limite-'.bin2hex(random_bytes(5)).'@example.test';

        for ($tentative = 0; $tentative < 6; ++$tentative) {
            $this->seConnecter($identifiant, 'mauvais-mot-de-passe');
        }

        $blocages = $this->enregistrements('connexion_limitee');
        self::assertNotSame([], $blocages);
        self::assertSame(Level::Info, $blocages[0]->level);
        self::assertSame('connexion_limitee', $blocages[0]->message);
        $this->assertJournalSansDonneePersonnelle([$identifiant]);
    }

    public function testLaDeconnexionEstJournalisee(): void
    {
        $utilisateur = $this->creerUtilisateur();
        $this->client->loginUser($utilisateur);
        $crawler = $this->client->request('GET', '/');

        $this->client->submit($crawler->filter('form.sidebar__logout-form')->form());

        self::assertResponseRedirects('/login');
        $contexte = $this->contexteUnique('deconnexion');
        self::assertSame((string) $utilisateur->getId(), $contexte['utilisateur'] ?? null);
        $this->assertJournalSansDonneePersonnelle([$utilisateur->getEmail(), self::PRENOM, self::NOM]);
    }

    public function testUnRefusDAccesDUnUtilisateurConnecteEstJournaliseAvecLaRouteEtLeRole(): void
    {
        $utilisateur = $this->creerUtilisateur();
        $this->client->loginUser($utilisateur);

        $this->client->request('GET', '/utilisateurs');

        self::assertResponseStatusCodeSame(403);
        $contexte = $this->contexteUnique('acces_refuse');
        self::assertSame('app_utilisateurs', $contexte['route'] ?? null);
        self::assertSame('GET', $contexte['methode'] ?? null);
        self::assertSame((string) $utilisateur->getId(), $contexte['utilisateur'] ?? null);
        self::assertSame(Utilisateur::ROLE_GESTIONNAIRE, $contexte['role'] ?? null);
        $this->assertJournalSansDonneePersonnelle([$utilisateur->getEmail(), self::PRENOM, self::NOM]);
    }

    public function testUnRefusCsrfDeLaSaisiePubliqueEstJournaliseCommeAnonymeSansLeJeton(): void
    {
        $configuration = static::getContainer()->get(ConfigurationDistributionRepository::class)->unique();
        self::assertTrue($configuration->isDistributionPubliqueActive());
        $jeton = (string) $configuration->getJetonDistributionPublique();

        $this->client->request('POST', '/distribution/'.$jeton, ['_token' => 'jeton-csrf-invalide']);

        $contexte = $this->contexteUnique('acces_refuse');
        self::assertFalse($contexte['authentifie'] ?? null);
        self::assertSame('app_sortie_consommation', $contexte['route'] ?? null);
        self::assertSame('POST', $contexte['methode'] ?? null);
        $this->assertJournalSansDonneePersonnelle([$jeton]);
    }

    public function testUneLimitationDeDebitEstJournaliseeAvecLaRoute(): void
    {
        $email = 'debit-'.bin2hex(random_bytes(5)).'@example.test';
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $jetonCsrf = (string) $crawler->filter('input[name="_token"]')->attr('value');

        for ($demande = 0; $demande < 4; ++$demande) {
            $this->client->request('POST', '/mot-de-passe-oublie', ['_token' => $jetonCsrf, 'email' => $email]);
        }

        self::assertResponseStatusCodeSame(429);
        $contexte = $this->contexteUnique('limitation_debit');
        self::assertSame('app_mot_de_passe_oublie', $contexte['route'] ?? null);
        $this->assertJournalSansDonneePersonnelle([$email]);
    }

    public function testLeChangementDeSonMotDePasseEstJournalise(): void
    {
        $utilisateur = $this->creerUtilisateur();
        $this->client->loginUser($utilisateur);
        $crawler = $this->client->request('GET', '/modifier-mon-mot-de-passe');

        $this->client->submit($crawler->selectButton('Enregistrer mon mot de passe')->form([
            'mot_de_passe_actuel' => self::MOT_DE_PASSE,
            'mot_de_passe' => self::NOUVEAU_MOT_DE_PASSE,
            'confirmation' => self::NOUVEAU_MOT_DE_PASSE,
        ]));

        self::assertResponseRedirects('/');
        $contexte = $this->contexteUnique('mot_de_passe_modifie');
        self::assertSame((string) $utilisateur->getId(), $contexte['utilisateur'] ?? null);
        $this->assertJournalSansDonneePersonnelle([$utilisateur->getEmail(), self::MOT_DE_PASSE, self::NOUVEAU_MOT_DE_PASSE]);
    }

    public function testLeChangementDeMotDePasseDepuisLeProfilEstJournalise(): void
    {
        $utilisateur = $this->creerUtilisateur();
        $this->client->loginUser($utilisateur);
        $crawler = $this->client->request('GET', '/mon-profil');

        $this->client->submit($crawler->selectButton('Modifier le mot de passe')->form([
            'mot_de_passe_actuel' => self::MOT_DE_PASSE,
            'mot_de_passe' => self::NOUVEAU_MOT_DE_PASSE,
            'confirmation' => self::NOUVEAU_MOT_DE_PASSE,
        ]));

        self::assertResponseRedirects('/mon-profil');
        $contexte = $this->contexteUnique('mot_de_passe_modifie');
        self::assertSame((string) $utilisateur->getId(), $contexte['utilisateur'] ?? null);
        $this->assertJournalSansDonneePersonnelle([$utilisateur->getEmail(), self::MOT_DE_PASSE, self::NOUVEAU_MOT_DE_PASSE]);
    }

    public function testLaDemandeDeReinitialisationEstJournaliseeSansAdresseNiJeton(): void
    {
        $utilisateur = $this->creerUtilisateur();
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');

        $this->client->submit($crawler->selectButton('Envoyer le lien')->form(['email' => $utilisateur->getEmail()]));

        self::assertResponseRedirects('/mot-de-passe-oublie');
        $contexte = $this->contexteUnique('reinitialisation_demandee');
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) ($contexte['empreinte_identifiant'] ?? ''));
        $this->assertJournalSansDonneePersonnelle([$utilisateur->getEmail(), self::PRENOM, self::NOM]);
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{64}/', $this->journalSerialise());
    }

    public function testLAboutissementDUneReinitialisationEstJournaliseSansLeJeton(): void
    {
        $jeton = bin2hex(random_bytes(32));
        $utilisateur = $this->creerUtilisateur(Utilisateur::ROLE_GESTIONNAIRE, $jeton);
        $crawler = $this->client->request('GET', '/reinitialiser-mot-de-passe/'.$jeton);

        $this->client->submit($crawler->selectButton('Activer mon espace')->form([
            'mot_de_passe' => self::NOUVEAU_MOT_DE_PASSE,
            'confirmation' => self::NOUVEAU_MOT_DE_PASSE,
        ]));

        self::assertResponseRedirects('/login');
        $contexte = $this->contexteUnique('reinitialisation_effectuee');
        self::assertSame((string) $utilisateur->getId(), $contexte['utilisateur'] ?? null);
        $this->assertJournalSansDonneePersonnelle([$jeton, hash('sha256', $jeton), $utilisateur->getEmail(), self::NOUVEAU_MOT_DE_PASSE]);
    }

    public function testLaCreationDUnCompteEstJournaliseeAvecLActeurEtLaCible(): void
    {
        $administrateur = $this->administrateur();
        $this->client->loginUser($administrateur);
        $email = 'cree-'.bin2hex(random_bytes(5)).'@example.test';
        $this->emailsCrees[] = $email;
        $crawler = $this->client->request('GET', '/utilisateurs/ajouter');

        $this->client->request('POST', '/utilisateurs/ajouter', [
            '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value'),
            'utilisateur_id' => '',
            'prenom' => 'Dominique',
            'nom' => 'Créée',
            'email' => $email,
            'role' => Utilisateur::ROLE_GESTIONNAIRE,
            'groupe' => '',
        ]);

        self::assertResponseRedirects('/utilisateurs');
        $cree = static::getContainer()->get(UtilisateurRepository::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(Utilisateur::class, $cree);
        $contexte = $this->contexteUnique('utilisateur_cree');
        self::assertSame((string) $administrateur->getId(), $contexte['acteur'] ?? null);
        self::assertSame((string) $cree->getId(), $contexte['cible'] ?? null);
        $this->assertJournalSansDonneePersonnelle([$email, 'Dominique', 'Créée', 'admin@scout-market.local']);
    }

    public function testLaModificationDuRoleEstJournaliseeAvecLAncienEtLeNouveauRole(): void
    {
        $administrateur = $this->administrateur();
        $cible = $this->creerUtilisateur();
        $this->client->loginUser($administrateur);
        $crawler = $this->client->request('GET', '/utilisateurs/'.$cible->getId().'/modifier');

        $this->client->request('POST', '/utilisateurs/'.$cible->getId().'/modifier', [
            '_token' => (string) $crawler->filter('input[name="utilisateur_id"]')->closest('form')?->filter('input[name="_token"]')->attr('value'),
            'utilisateur_id' => (string) $cible->getId(),
            'prenom' => self::PRENOM,
            'nom' => self::NOM,
            'email' => $cible->getEmail(),
            'role' => Utilisateur::ROLE_ADMIN,
            'groupe' => '',
        ]);

        self::assertResponseRedirects('/utilisateurs');
        $contexte = $this->contexteUnique('utilisateur_modifie');
        self::assertSame((string) $administrateur->getId(), $contexte['acteur'] ?? null);
        self::assertSame((string) $cible->getId(), $contexte['cible'] ?? null);
        self::assertSame(Utilisateur::ROLE_GESTIONNAIRE, $contexte['role_precedent'] ?? null);
        self::assertSame(Utilisateur::ROLE_ADMIN, $contexte['role'] ?? null);
        $this->assertJournalSansDonneePersonnelle([$cible->getEmail(), self::PRENOM, self::NOM]);
    }

    public function testLaDesactivationPuisLaReactivationDUnCompteSontJournalisees(): void
    {
        $administrateur = $this->administrateur();
        $cible = $this->creerUtilisateur();
        $this->client->loginUser($administrateur);
        $crawler = $this->client->request('GET', '/utilisateurs');
        $action = '/utilisateurs/'.$cible->getId().'/statut';
        $jetonCsrf = (string) $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $action))->attr('value');

        $this->client->request('POST', $action, ['_token' => $jetonCsrf]);
        $this->client->request('POST', $action, ['_token' => $jetonCsrf]);

        self::assertResponseRedirects('/utilisateurs');
        foreach (['utilisateur_desactive', 'utilisateur_active'] as $evenement) {
            $contexte = $this->contexteUnique($evenement);
            self::assertSame((string) $administrateur->getId(), $contexte['acteur'] ?? null);
            self::assertSame((string) $cible->getId(), $contexte['cible'] ?? null);
        }
        $this->assertJournalSansDonneePersonnelle([$cible->getEmail(), self::PRENOM, self::NOM]);
    }

    public function testLeRenvoiDInvitationEstJournaliseAvecLActeurEtLaCible(): void
    {
        $administrateur = $this->administrateur();
        $cible = $this->creerUtilisateur();
        $this->client->loginUser($administrateur);
        $crawler = $this->client->request('GET', '/utilisateurs/'.$cible->getId().'/modifier');

        $this->client->submit($crawler->selectButton('Renvoyer le mail d’invitation')->form());

        self::assertResponseRedirects('/utilisateurs/'.$cible->getId().'/modifier');
        $contexte = $this->contexteUnique('invitation_envoyee');
        self::assertSame((string) $administrateur->getId(), $contexte['acteur'] ?? null);
        self::assertSame((string) $cible->getId(), $contexte['cible'] ?? null);
        $this->assertJournalSansDonneePersonnelle([$cible->getEmail(), self::PRENOM, self::NOM]);
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{64}/', $this->journalSerialise());
    }

    public function testLaRegenerationDuJetonDeDistributionEstJournaliseeSansAucunJeton(): void
    {
        $administrateur = $this->administrateur();
        $this->client->loginUser($administrateur);
        $configurations = static::getContainer()->get(ConfigurationDistributionRepository::class);
        $ancienJeton = (string) $configurations->unique()->getJetonDistributionPublique();
        $crawler = $this->client->request('GET', '/intendance/distribution/configuration');

        $this->client->request('POST', '/intendance/distribution/configuration', [
            '_token' => (string) $crawler->filter('form.renew-link-form input[name="_token"]')->attr('value'),
            'action' => 'renouveler',
        ]);

        self::assertResponseRedirects('/intendance/distribution/configuration');
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $nouveauJeton = (string) $configurations->unique()->getJetonDistributionPublique();
        self::assertNotSame($ancienJeton, $nouveauJeton);
        $contexte = $this->contexteUnique('jeton_distribution_regenere');
        self::assertSame((string) $administrateur->getId(), $contexte['acteur'] ?? null);
        $this->assertJournalSansDonneePersonnelle([$ancienJeton, $nouveauJeton]);
    }

    private function seConnecter(string $identifiant, string $motDePasse): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Se connecter')->form([
            '_username' => $identifiant,
            '_password' => $motDePasse,
        ]));
    }

    /** @return list<LogRecord> */
    private function enregistrements(string $evenement): array
    {
        return array_values(array_filter(
            $this->journal->getRecords(),
            static fn (LogRecord $enregistrement): bool => $evenement === ($enregistrement->context['evenement'] ?? null),
        ));
    }

    /** @return array<string, mixed> */
    private function contexteUnique(string $evenement): array
    {
        $enregistrements = $this->enregistrements($evenement);
        self::assertCount(1, $enregistrements, sprintf('Un seul enregistrement « %s » est attendu sur le canal securite.', $evenement));
        self::assertSame('securite', $enregistrements[0]->channel);
        self::assertSame(Level::Info, $enregistrements[0]->level);
        self::assertSame($evenement, $enregistrements[0]->message);

        return $enregistrements[0]->context;
    }

    /** @param list<string> $valeursInterdites */
    private function assertJournalSansDonneePersonnelle(array $valeursInterdites): void
    {
        $journal = $this->journalSerialise();
        foreach ($valeursInterdites as $valeur) {
            self::assertStringNotContainsStringIgnoringCase($valeur, $journal);
        }
    }

    private function journalSerialise(): string
    {
        return json_encode(array_map(
            static fn (LogRecord $enregistrement): array => [$enregistrement->message, $enregistrement->context, $enregistrement->extra],
            $this->journal->getRecords(),
        ), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    private function creerUtilisateur(string $role = Utilisateur::ROLE_GESTIONNAIRE, ?string $jetonReinitialisation = null): Utilisateur
    {
        $email = 'journal-'.bin2hex(random_bytes(5)).'@example.test';
        $utilisateur = (new Utilisateur())
            ->setPrenom(self::PRENOM)
            ->setNom(self::NOM)
            ->setEmail($email)
            ->setRole($role);
        $utilisateur->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($utilisateur, self::MOT_DE_PASSE));
        if (null !== $jetonReinitialisation) {
            $utilisateur->definirJetonReinitialisation($jetonReinitialisation, new \DateTimeImmutable('+1 hour'));
        }
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($utilisateur);
        $entityManager->flush();
        $this->emailsCrees[] = $email;

        return $utilisateur;
    }

    private function administrateur(): Utilisateur
    {
        $administrateur = static::getContainer()->get(UtilisateurRepository::class)->findOneBy(['email' => 'admin@scout-market.local']);
        self::assertInstanceOf(Utilisateur::class, $administrateur);

        return $administrateur;
    }

    private function adresseIpUnique(): string
    {
        return sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));
    }
}
