<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\PolitiqueMotDePasse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PolitiqueMotDePasseTest extends TestCase
{
    private const MESSAGE_POLITIQUE = 'Le mot de passe doit contenir au moins 12 caractères, une minuscule, une majuscule, un chiffre et un caractère spécial.';

    #[DataProvider('motsDePasseFaibles')]
    public function testUnMotDePasseFaibleEstRefuseAvecLeMessageDeLaPolitique(string $motDePasse): void
    {
        self::assertSame([self::MESSAGE_POLITIQUE], (new PolitiqueMotDePasse())->erreurs($motDePasse, $motDePasse));
    }

    /** @return iterable<string, array{string}> */
    public static function motsDePasseFaibles(): iterable
    {
        yield 'onze caractères' => ['Abcdefgh?12'];
        yield 'sans majuscule' => ['sans-majuscule?2026'];
        yield 'sans minuscule' => ['SANS-MINUSCULE?2026'];
        yield 'sans chiffre' => ['Sans-Chiffre?Jamais'];
        yield 'sans caractère spécial' => ['SansSpecial2026'];
    }

    public function testUneConfirmationDifferenteEstRefuseeEtUnMotDePasseConformeEstAccepte(): void
    {
        $politique = new PolitiqueMotDePasse();

        self::assertSame(['Les deux mots de passe ne correspondent pas.'], $politique->erreurs('Abcdefgh?123', 'Abcdefgh?124'));
        self::assertSame([], $politique->erreurs('Abcdefgh?123', 'Abcdefgh?123'));
    }

    public function testUnMotDePasseFaibleEtNonConfirmeCumuleLesDeuxMessages(): void
    {
        self::assertSame(
            [self::MESSAGE_POLITIQUE, 'Les deux mots de passe ne correspondent pas.'],
            (new PolitiqueMotDePasse())->erreurs('court', 'autre'),
        );
    }
}
