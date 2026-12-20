<?php

declare(strict_types=1);

namespace App\Tests\Functional\ScoutMarket;

use App\Entity\Utilisateur;
use App\Repository\GrilleMenuRepository;
use App\Repository\UtilisateurRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Turbo n'affiche la réponse d'un formulaire que si elle redirige ou porte un statut d'erreur :
 * une page d'erreurs rendue en 200 laisse l'utilisateur sans message.
 */
final class ErreursFormulairesTest extends WebTestCase
{
    /** @param array<string, string> $saisie */
    #[DataProvider('formulaires')]
    public function testUneSaisieRefuseeRepond422AvecLeMessage(string $url, string $bouton, array $saisie, string $message): void
    {
        $client = $this->clientAdministrateur();

        $this->verifierRefus($client, $url, $bouton, $saisie, $message);
    }

    /** @return iterable<string, array{string, string, array<string, string>, string}> */
    public static function formulaires(): iterable
    {
        yield 'profil, informations' => ['/mon-profil', 'Enregistrer les informations', ['prenom' => ''], 'Le prénom est obligatoire'];
        yield 'profil, mot de passe' => ['/mon-profil', 'Modifier le mot de passe', ['mot_de_passe_actuel' => 'incorrect'], 'Le mot de passe actuel est incorrect.'];
        yield 'fournisseur' => ['/fournisseurs/ajouter', 'Enregistrer le fournisseur', ['nom' => ''], 'Le nom du fournisseur est obligatoire.'];
        yield 'unité participante' => ['/groupes/ajouter', 'Enregistrer', ['nom' => ''], 'Le nom de l’unité est obligatoire.'];
        yield 'grille de menus, ajout' => ['/menus/grilles/ajouter', 'Créer la grille', ['label' => ''], 'Le libellé de la grille est obligatoire.'];
    }

    public function testLesParametresDUneGrilleRefusesRepondent422AvecLeMessage(): void
    {
        $client = $this->clientAdministrateur();
        $grille = static::getContainer()->get(GrilleMenuRepository::class)->findActives()[0] ?? null;
        self::assertNotNull($grille);

        $this->verifierRefus(
            $client,
            '/menus/grilles/'.$grille->getId().'/parametres',
            'Enregistrer',
            ['label' => ''],
            'Le libellé est obligatoire',
        );
    }

    /** @param array<string, string> $saisie */
    private function verifierRefus(KernelBrowser $client, string $url, string $bouton, array $saisie, string $message): void
    {
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $client->submit($crawler->selectButton($bouton)->form($saisie));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', $message);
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
}
