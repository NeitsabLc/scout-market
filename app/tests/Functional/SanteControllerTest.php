<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Controller\SanteController;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SanteControllerTest extends WebTestCase
{
    public function testLaSanteEstPubliqueEtSansSession(): void
    {
        $client = static::createClient();
        $client->request('GET', '/health');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('ok', $client->getResponse()->getContent());
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSame([], $client->getResponse()->headers->getCookies());
    }

    public function testUneBaseInjoignableDonne503SansDetail(): void
    {
        $connexion = $this->createStub(Connection::class);
        $connexion->method('executeQuery')->willThrowException(new InvalidArgumentException('detail interne'));

        $reponse = (new SanteController())($connexion);

        self::assertSame(503, $reponse->getStatusCode());
        self::assertSame('indisponible', $reponse->getContent());
    }
}
