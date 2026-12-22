<?php

declare(strict_types=1);

namespace App\Tests\Unit\Logging;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class ProductionLogDestinationTest extends TestCase
{
    public function testAucunGestionnaireDeProductionNEcritDansLeRepertoireDesJournaux(): void
    {
        foreach ($this->gestionnaires() as $nom => $gestionnaire) {
            self::assertStringNotContainsString('%kernel.logs_dir%', (string) ($gestionnaire['path'] ?? ''), $nom);
            // A rotating file handler always needs a file system.
            self::assertNotSame('rotating_file', $gestionnaire['type'], $nom);
        }
    }

    public function testLesJournauxDeProductionPartentEnJsonSurLaSortieDErreur(): void
    {
        $gestionnaires = $this->gestionnaires();
        $flux = array_filter($gestionnaires, static fn (array $gestionnaire): bool => 'stream' === $gestionnaire['type']);

        self::assertSame(['nested', 'deprecation'], array_keys($flux));
        foreach ($flux as $nom => $gestionnaire) {
            self::assertSame('php://stderr', $gestionnaire['path'] ?? null, $nom);
            self::assertSame('monolog.formatter.json', $gestionnaire['formatter'] ?? null, $nom);
        }
        self::assertSame('fingers_crossed', $gestionnaires['main']['type']);
        self::assertSame('nested', $gestionnaires['main']['handler']);
    }

    /** @return array<string, array<string, mixed>> */
    private function gestionnaires(): array
    {
        $configuration = Yaml::parseFile(dirname(__DIR__, 3).'/config/packages/monolog.yaml');

        return $configuration['when@prod']['monolog']['handlers'];
    }
}
