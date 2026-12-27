<?php

declare(strict_types=1);

namespace App\Tests\Functional\Securite;

use App\Entity\Utilisateur;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

final class ChangementAdresseProfilTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Profil?Adresse2026';
    private const REFUS_MOT_DE_PASSE = 'Saisissez votre mot de passe actuel pour changer d’adresse électronique.';
    private const REFUS_ADRESSE = 'Cette adresse électronique ne peut pas être utilisée.';

    private KernelBrowser $client;
    private Utilisateur $compte;
    private string $adresseInitiale;
    private TestHandler $journal;

    /** @var list<string> */
    private array $identifiantsCrees = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->compte = $this->creerCompte();
        $this->adresseInitiale = $this->compte->getEmail();
        $this->client->loginUser($this->compte);
        $this->journal = new TestHandler();
        $this->journal->setSkipReset(true);
        $logger = static::getContainer()->get('monolog.logger.securite');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($this->journal);
    }

    protected function tearDown(): void
    {
        $connexion = static::getContainer()->get(Connection::class);
        foreach ($this->identifiantsCrees as $identifiant) {
            $connexion->executeStatement('DELETE FROM scout_market.utilisateur WHERE id = :id', ['id' => $identifiant]);
        }

        parent::tearDown();
    }

    #[DataProvider('motsDePasseRefuses')]
    public function testUnChangementDAdresseSansLeBonMotDePasseEstRefuse(string $motDePasse): void
    {
        $this->enregistrer(['email' => $this->adresseLibre(), 'prenom' => 'Modifié', 'mot_de_passe_actuel' => $motDePasse]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', self::REFUS_MOT_DE_PASSE);
        self::assertSame($this->adresseInitiale, $this->colonne('email'));
        self::assertSame('Camille', $this->colonne('prenom'));
        self::assertEmailCount(0);
    }

    /** @return iterable<string, array{string}> */
    public static function motsDePasseRefuses(): iterable
    {
        yield 'absent' => [''];
        yield 'incorrect' => ['Incorrect?2026'];
    }

    public function testUnChangementDAdresseConfirmePrevientLAncienneAdresse(): void
    {
        $nouvelleAdresse = $this->adresseLibre();

        $this->enregistrer(['email' => $nouvelleAdresse, 'mot_de_passe_actuel' => self::MOT_DE_PASSE]);

        self::assertResponseRedirects('/mon-profil');
        self::assertSame($nouvelleAdresse, $this->colonne('email'));
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertEmailAddressContains($message, 'To', $this->adresseInitiale);
        self::assertEmailSubjectContains($message, 'adresse électronique');
        self::assertEmailHtmlBodyContains($message, 'Camille');
        self::assertEmailHtmlBodyNotContains($message, $nouvelleAdresse);

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertInputValueSame('email', $nouvelleAdresse);
    }

    #[DataProvider('ecrituresDeLaMemeAdresse')]
    public function testLePrenomEtLeNomSeModifientSansMotDePasse(callable $ecriture): void
    {
        $this->enregistrer(['prenom' => 'Lou', 'nom' => 'Nouveau', 'email' => $ecriture($this->adresseInitiale)]);

        self::assertResponseRedirects('/mon-profil');
        self::assertSame('Lou', $this->colonne('prenom'));
        self::assertSame('Nouveau', $this->colonne('nom'));
        self::assertSame($this->adresseInitiale, $this->colonne('email'));
        self::assertEmailCount(0);
    }

    /** @return iterable<string, array{callable(string): string}> */
    public static function ecrituresDeLaMemeAdresse(): iterable
    {
        yield 'identique' => [static fn (string $adresse): string => $adresse];
        yield 'majuscules et espaces' => [static fn (string $adresse): string => ' '.strtoupper($adresse).' '];
    }

    public function testUneAdresseDejaPriseEtUneAdresseInvalideDonnentLaMemeReponse(): void
    {
        $this->enregistrer(['email' => $this->creerCompte()->getEmail(), 'mot_de_passe_actuel' => self::MOT_DE_PASSE]);
        self::assertResponseStatusCodeSame(422);
        $adressePrise = $this->messagesDErreur();
        self::assertEmailCount(0);

        $this->enregistrer(['email' => 'adresse-invalide', 'mot_de_passe_actuel' => self::MOT_DE_PASSE]);
        self::assertResponseStatusCodeSame(422);

        self::assertStringContainsString(self::REFUS_ADRESSE, $adressePrise);
        self::assertSame($adressePrise, $this->messagesDErreur());
        self::assertSame($this->adresseInitiale, $this->colonne('email'));
    }

    public function testSansMotDePasseUneAdressePriseEtUneAdresseLibreDonnentLaMemeReponse(): void
    {
        $this->enregistrer(['email' => $this->creerCompte()->getEmail()]);
        self::assertResponseStatusCodeSame(422);
        $adressePrise = $this->messagesDErreur();

        $this->enregistrer(['email' => $this->adresseLibre()]);
        self::assertResponseStatusCodeSame(422);

        self::assertStringContainsString(self::REFUS_MOT_DE_PASSE, $adressePrise);
        self::assertSame($adressePrise, $this->messagesDErreur());
    }

    public function testLAdresseResteInchangeeSiLAvisNePeutPasPartir(): void
    {
        static::getContainer()->get('event_dispatcher')->addListener(
            MessageEvent::class,
            fn () => throw new TransportException('Refus du serveur pour '.$this->adresseInitiale),
        );

        $this->enregistrer(['email' => $this->adresseLibre(), 'mot_de_passe_actuel' => self::MOT_DE_PASSE]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'Réessayez plus tard');
        self::assertSame($this->adresseInitiale, $this->colonne('email'));
        self::assertFalse($this->journal->hasInfoThatContains('adresse_modifiee'));
        $enregistrements = $this->journal->getRecords();
        self::assertCount(1, $enregistrements);
        self::assertSame(Level::Error, $enregistrements[0]->level);
        self::assertSame('avis_adresse_non_envoye', $enregistrements[0]->message);
        self::assertSame($this->contexteAttendu('avis_adresse_non_envoye'), $enregistrements[0]->context);
        $this->client->request('GET', '/mon-profil');
        self::assertResponseIsSuccessful();
        self::assertInputValueSame('email', $this->adresseInitiale);
    }

    public function testUneAdressePriseEntreTempsEstRefuseeSansAvisNiModification(): void
    {
        $nouvelleAdresse = $this->adresseLibre();
        static::getContainer()->get(EntityManagerInterface::class)->getEventManager()->addEventListener(
            Events::onFlush,
            new class($nouvelleAdresse) {
                public function __construct(private readonly string $adresse)
                {
                }

                public function onFlush(OnFlushEventArgs $evenement): void
                {
                    $evenement->getObjectManager()->getConnection()->executeStatement(
                        'INSERT INTO scout_market.utilisateur (id, email, mot_de_passe, prenom, nom, roles) '
                        ."VALUES (:id, :email, '!', 'Autre', 'Compte', '[\"ROLE_GESTIONNAIRE\"]')",
                        ['id' => (string) Uuid::v7(), 'email' => $this->adresse],
                    );
                }
            },
        );

        $this->enregistrer(['email' => $nouvelleAdresse, 'mot_de_passe_actuel' => self::MOT_DE_PASSE]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', self::REFUS_ADRESSE);
        self::assertEmailCount(0);
        self::assertSame($this->adresseInitiale, $this->colonne('email'));
        self::assertSame([], $this->journal->getRecords());
        $this->client->request('GET', '/mon-profil');
        self::assertResponseIsSuccessful();
    }

    public function testLeChangementDAdresseEstJournaliseSansDonneePersonnelle(): void
    {
        $this->enregistrer(['email' => $this->adresseLibre(), 'mot_de_passe_actuel' => self::MOT_DE_PASSE]);

        $enregistrements = $this->journal->getRecords();
        self::assertCount(1, $enregistrements);
        self::assertSame(Level::Info, $enregistrements[0]->level);
        self::assertSame($this->contexteAttendu('adresse_modifiee'), $enregistrements[0]->context);
    }

    public function testUnChangementDAdresseAnnuleLeLienDeReinitialisation(): void
    {
        $jeton = $this->definirLienDeReinitialisation();

        $this->enregistrer(['email' => $this->adresseLibre(), 'mot_de_passe_actuel' => self::MOT_DE_PASSE]);

        self::assertResponseRedirects('/mon-profil');
        $this->ouvrirLienDeReinitialisation($jeton);
        self::assertSelectorNotExists('input[name="mot_de_passe"]');
    }

    public function testUnChangementDeNomConserveLeLienDeReinitialisation(): void
    {
        $jeton = $this->definirLienDeReinitialisation();

        $this->enregistrer(['nom' => 'Nouveau']);

        self::assertResponseRedirects('/mon-profil');
        self::assertSame([], $this->journal->getRecords());
        $this->ouvrirLienDeReinitialisation($jeton);
        self::assertSelectorExists('input[name="mot_de_passe"]');
    }

    private function definirLienDeReinitialisation(): string
    {
        $jeton = bin2hex(random_bytes(32));
        $this->compte->definirJetonReinitialisation($jeton, new \DateTimeImmutable('+1 hour'));
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        return $jeton;
    }

    private function ouvrirLienDeReinitialisation(string $jeton): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/reinitialiser-mot-de-passe/'.$jeton);
        self::assertResponseIsSuccessful();
    }

    /** @return array<string, string> */
    private function contexteAttendu(string $evenement): array
    {
        return [
            'evenement' => $evenement,
            'utilisateur' => (string) $this->compte->getId(),
            'role' => Utilisateur::ROLE_GESTIONNAIRE,
        ];
    }

    /** @param array<string, string> $champs */
    private function enregistrer(array $champs): void
    {
        $formulaire = $this->client->request('GET', '/mon-profil')->filter('#profil_email')->closest('form');
        self::assertNotNull($formulaire);

        $this->client->request('POST', '/mon-profil', $champs + [
            '_token' => (string) $formulaire->filter('input[name="_token"]')->attr('value'),
            'formulaire' => 'informations',
            'prenom' => 'Camille',
            'nom' => 'Profil',
            'email' => $this->adresseInitiale,
        ]);
    }

    private function messagesDErreur(): string
    {
        return $this->client->getCrawler()->filter('[role="alert"]')->text();
    }

    private function adresseLibre(): string
    {
        return 'profil-'.bin2hex(random_bytes(6)).'@example.test';
    }

    private function creerCompte(): Utilisateur
    {
        $container = static::getContainer();
        $compte = (new Utilisateur())
            ->setPrenom('Camille')
            ->setNom('Profil')
            ->setEmail($this->adresseLibre())
            ->setRole(Utilisateur::ROLE_GESTIONNAIRE);
        $compte->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($compte, self::MOT_DE_PASSE));
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($compte);
        $entityManager->flush();
        $this->identifiantsCrees[] = (string) $compte->getId();

        return $compte;
    }

    private function colonne(string $colonne): string
    {
        return (string) static::getContainer()->get(Connection::class)->fetchOne(
            sprintf('SELECT %s FROM scout_market.utilisateur WHERE id = :id', $colonne),
            ['id' => (string) $this->compte->getId()],
        );
    }
}
