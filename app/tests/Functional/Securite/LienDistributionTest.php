<?php

declare(strict_types=1);

namespace App\Tests\Functional\Securite;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class LienDistributionTest extends WebTestCase
{
    private const CONFIGURATION = '/intendance/distribution/configuration';

    private KernelBrowser $client;

    /** @var array<string, mixed> */
    private array $configurationInitiale;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $configuration = $this->connexion()->fetchAssociative(
            'SELECT jeton_distribution_publique, jeton_lien_public, expiration_jeton_lien_public FROM scout_market.configuration_distribution',
        );
        self::assertIsArray($configuration);
        $this->configurationInitiale = $configuration;
    }

    protected function tearDown(): void
    {
        $this->connexion()->executeStatement(
            'UPDATE scout_market.configuration_distribution SET jeton_distribution_publique = :jeton_distribution_publique, '
            .'jeton_lien_public = :jeton_lien_public, expiration_jeton_lien_public = :expiration_jeton_lien_public',
            $this->configurationInitiale,
        );

        parent::tearDown();
    }

    #[DataProvider('jetons')]
    public function testUnLienValideOuvreLaSaisie(string $jeton): void
    {
        $this->definirLien($jeton, '+1 hour');

        $this->client->request('GET', '/distribution/'.$jeton);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="cle_soumission"]');
    }

    #[DataProvider('jetons')]
    public function testUnLienExpireRepondCommeUnLienInconnu(string $jeton): void
    {
        $this->definirLien($jeton, '-1 second');
        $inconnu = 64 === strlen($jeton) ? bin2hex(random_bytes(32)) : Uuid::v7()->toRfc4122();

        foreach (['GET', 'POST'] as $methode) {
            $this->client->request($methode, '/distribution/'.$inconnu);
            $attendu = $this->client->getResponse();
            $this->client->request($methode, '/distribution/'.$jeton);
            $obtenu = $this->client->getResponse();

            self::assertSelectorTextSame('h1', 'Distribution indisponible');
            self::assertSame($attendu->getStatusCode(), $obtenu->getStatusCode());
            self::assertSame($this->corpsComparable($attendu->getContent()), $this->corpsComparable($obtenu->getContent()));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function jetons(): iterable
    {
        yield 'lien distribué avant la mise à jour' => [Uuid::v7()->toRfc4122()];
        yield 'jeton de 256 bits' => [bin2hex(random_bytes(32))];
    }

    public function testLeGestionnaireVoitLaDateDExpirationEtPeutRegenererLeLien(): void
    {
        $ancienJeton = Uuid::v7()->toRfc4122();
        $this->definirLien($ancienJeton, '2099-03-15 12:00:00');
        $this->connecterAdministrateur();

        $crawler = $this->client->request('GET', self::CONFIGURATION);
        self::assertSelectorTextContains('.public-link-card', 'valable jusqu’au 15/03/2099');

        $this->client->request('POST', self::CONFIGURATION, [
            '_token' => (string) $crawler->filter('form.renew-link-form input[name="_token"]')->attr('value'),
            'action' => 'renouveler',
        ]);
        self::assertResponseRedirects(self::CONFIGURATION);
        $crawler = $this->client->followRedirect();

        $lien = (string) $crawler->filter('.public-link-copy input')->attr('value');
        self::assertMatchesRegularExpression('#/distribution/[0-9a-f]{64}$#', $lien);
        self::assertSelectorTextContains('.public-link-card', 'valable jusqu’au '.(new \DateTimeImmutable('+1 year'))->format('d/m/Y'));

        $this->client->request('GET', '/distribution/'.$ancienJeton);
        self::assertSelectorTextSame('h1', 'Distribution indisponible');
        $this->client->request('GET', (string) parse_url($lien, PHP_URL_PATH));
        self::assertSelectorExists('input[name="cle_soumission"]');
    }

    public function testLeGestionnaireVoitQueLeLienAExpire(): void
    {
        $this->definirLien(bin2hex(random_bytes(32)), '2020-03-15 12:00:00');
        $this->connecterAdministrateur();

        $this->client->request('GET', self::CONFIGURATION);

        self::assertSelectorTextContains('.public-link-card', 'a expiré le 15/03/2020');
        self::assertSelectorTextContains('.public-link-card .status-badge', 'Expirée');
    }

    private function definirLien(string $jeton, string $expiration): void
    {
        $this->connexion()->executeStatement(
            'UPDATE scout_market.configuration_distribution SET jeton_lien_public = :jeton, expiration_jeton_lien_public = :expiration',
            ['jeton' => $jeton, 'expiration' => (new \DateTimeImmutable($expiration))->format(\DATE_ATOM)],
        );
    }

    /** Retire le nonce de la politique de contenu, propre à chaque réponse. */
    private function corpsComparable(string|false $corps): string
    {
        return (string) preg_replace('/nonce="[^"]*"/', 'nonce=""', (string) $corps);
    }

    private function connecterAdministrateur(): void
    {
        $administrateur = static::getContainer()->get(UtilisateurRepository::class)->findOneBy(['email' => 'admin@scout-market.local']);
        self::assertInstanceOf(Utilisateur::class, $administrateur);
        $this->client->loginUser($administrateur);
    }

    private function connexion(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
