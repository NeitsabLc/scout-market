<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\ConfigurationDistribution;
use PHPUnit\Framework\TestCase;

final class ConfigurationDistributionTest extends TestCase
{
    public function testLeJetonComporte256BitsEtExpireUnAnApresSaCreation(): void
    {
        $avant = new \DateTimeImmutable('+1 year');
        $configuration = new ConfigurationDistribution();
        $apres = new \DateTimeImmutable('+1 year');

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $configuration->getJetonDistributionPublique());
        self::assertGreaterThanOrEqual($avant, $configuration->getExpirationJetonDistributionPublique());
        self::assertLessThanOrEqual($apres, $configuration->getExpirationJetonDistributionPublique());
    }

    public function testLeRenouvellementChangeLeJetonEtRepartPourUnAn(): void
    {
        $configuration = new ConfigurationDistribution();
        $ancienJeton = $configuration->getJetonDistributionPublique();
        $ancienJetonInitial = $configuration->getJetonDistributionInitial();
        $maintenant = new \DateTimeImmutable('2027-03-10 09:00:00');

        $configuration->renouvelerJetonDistributionPublique($maintenant);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $configuration->getJetonDistributionPublique());
        self::assertNotSame($ancienJeton, $configuration->getJetonDistributionPublique());
        self::assertEquals(new \DateTimeImmutable('2028-03-10 09:00:00'), $configuration->getExpirationJetonDistributionPublique());
        self::assertNotEquals($ancienJetonInitial, $configuration->getJetonDistributionInitial());
    }

    public function testLeJetonEstExpireDesLInstantDExpiration(): void
    {
        $configuration = new ConfigurationDistribution();
        $configuration->renouvelerJetonDistributionPublique(new \DateTimeImmutable('2027-03-10 09:00:00'));

        self::assertFalse($configuration->isJetonDistributionPubliqueExpire(new \DateTimeImmutable('2028-03-10 08:59:59')));
        self::assertTrue($configuration->isJetonDistributionPubliqueExpire(new \DateTimeImmutable('2028-03-10 09:00:00')));
    }
}
