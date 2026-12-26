<?php

declare(strict_types=1);

namespace App\Tests\Functional\Securite;

use App\Entity\Utilisateur;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class JournalRefusCsrfTest extends WebTestCase
{
    private KernelBrowser $client;
    private TestHandler $journal;
    private ?string $emailCree = null;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254))]);
        $this->client->disableReboot();
        $this->journal = new TestHandler();
        $this->journal->setSkipReset(true);
        $logger = static::getContainer()->get('monolog.logger.securite');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($this->journal);
    }

    protected function tearDown(): void
    {
        if (null !== $this->emailCree) {
            static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM scout_market.utilisateur WHERE email = :email', ['email' => $this->emailCree]);
        }

        parent::tearDown();
    }

    public function testUnRefusCsrfAnonymeSurLaDemandeDeReinitialisationEstJournalise(): void
    {
        $this->client->request('POST', '/mot-de-passe-oublie', ['_token' => 'jeton-csrf-invalide', 'email' => 'inconnu@example.test']);

        $this->assertRefusAnonyme('app_mot_de_passe_oublie', 'inconnu@example.test');
    }

    public function testUnRefusCsrfAnonymeSurLaSaisieDeReinitialisationEstJournaliseSansLeJeton(): void
    {
        $jeton = bin2hex(random_bytes(32));
        $this->emailCree = 'csrf-'.bin2hex(random_bytes(5)).'@example.test';
        $utilisateur = (new Utilisateur())
            ->setPrenom('Claude')
            ->setNom('Refusé')
            ->setEmail($this->emailCree)
            ->setRole(Utilisateur::ROLE_GESTIONNAIRE);
        $utilisateur->setPassword('empreinte-sans-usage');
        $utilisateur->definirJetonReinitialisation($jeton, new \DateTimeImmutable('+1 hour'));
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($utilisateur);
        $entityManager->flush();

        $this->client->request('POST', '/reinitialiser-mot-de-passe/'.$jeton, ['_token' => 'jeton-csrf-invalide']);

        $this->assertRefusAnonyme('app_reinitialiser_mot_de_passe', $jeton);
    }

    private function assertRefusAnonyme(string $route, string $valeurInterdite): void
    {
        $refus = array_values(array_filter(
            $this->journal->getRecords(),
            static fn (LogRecord $enregistrement): bool => 'acces_refuse' === $enregistrement->message,
        ));
        self::assertCount(1, $refus);
        self::assertSame($route, $refus[0]->context['route'] ?? null);
        self::assertSame('POST', $refus[0]->context['methode'] ?? null);
        self::assertFalse($refus[0]->context['authentifie'] ?? null);
        self::assertStringNotContainsString($valeurInterdite, json_encode($refus[0]->context, \JSON_THROW_ON_ERROR));
    }
}
