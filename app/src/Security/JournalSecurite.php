<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Utilisateur;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Journal des événements de sécurité. Les comptes y sont désignés par leur UUID ;
 * les identifiants saisis et les sources n’y figurent qu’en empreinte.
 */
#[WithMonologChannel('securite')]
final class JournalSecurite
{
    private const LONGUEUR_EMPREINTE = 16;

    private readonly string $cleEmpreinte;

    public function __construct(
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.secret%')]
        #[\SensitiveParameter]
        string $secret,
    ) {
        // Clé dédiée : les empreintes ne se comparent à aucun autre usage du secret applicatif.
        $this->cleEmpreinte = hash_hmac('sha256', 'journal-securite', $secret, true);
    }

    public function connexionReussie(UserInterface $utilisateur): void
    {
        $this->journaliser('connexion_reussie', $this->compte($utilisateur));
    }

    public function connexionEchouee(string $identifiant, ?string $source): void
    {
        $this->journaliser('connexion_echouee', $this->empreintes($identifiant, $source));
    }

    public function connexionLimitee(string $identifiant, ?string $source): void
    {
        $this->journaliser('connexion_limitee', $this->empreintes($identifiant, $source));
    }

    public function deconnexion(UserInterface $utilisateur): void
    {
        $this->journaliser('deconnexion', $this->compte($utilisateur));
    }

    public function accesRefuse(?UserInterface $utilisateur, string $route, string $methode): void
    {
        $this->journaliser('acces_refuse', [
            'route' => $route,
            'methode' => $methode,
            'authentifie' => null !== $utilisateur,
        ] + (null === $utilisateur ? [] : $this->compte($utilisateur)));
    }

    public function limitationDebit(string $route, string $methode, ?string $source): void
    {
        $this->journaliser('limitation_debit', [
            'route' => $route,
            'methode' => $methode,
            'empreinte_source' => $this->empreinte($source ?? ''),
        ]);
    }

    public function motDePasseModifie(UserInterface $utilisateur): void
    {
        $this->journaliser('mot_de_passe_modifie', $this->compte($utilisateur));
    }

    public function adresseModifiee(UserInterface $utilisateur): void
    {
        $this->journaliser('adresse_modifiee', $this->compte($utilisateur));
    }

    /** L’erreur de transport n’est pas reprise : son message peut contenir une adresse. */
    public function avisAdresseNonEnvoye(UserInterface $utilisateur): void
    {
        $this->journaliser('avis_adresse_non_envoye', $this->compte($utilisateur), LogLevel::ERROR);
    }

    public function reinitialisationDemandee(string $identifiant, ?string $source): void
    {
        $this->journaliser('reinitialisation_demandee', $this->empreintes($identifiant, $source));
    }

    public function reinitialisationEffectuee(UserInterface $utilisateur): void
    {
        $this->journaliser('reinitialisation_effectuee', $this->compte($utilisateur));
    }

    public function utilisateurCree(?UserInterface $acteur, Utilisateur $cible): void
    {
        $this->journaliser('utilisateur_cree', $this->acteurEtCible($acteur, $cible) + ['role' => $cible->getRole()]);
    }

    public function utilisateurModifie(?UserInterface $acteur, Utilisateur $cible, ?string $rolePrecedent): void
    {
        $role = $rolePrecedent === $cible->getRole() ? [] : ['role_precedent' => $rolePrecedent, 'role' => $cible->getRole()];

        $this->journaliser('utilisateur_modifie', $this->acteurEtCible($acteur, $cible) + $role);
    }

    public function utilisateurActive(?UserInterface $acteur, Utilisateur $cible): void
    {
        $this->journaliser('utilisateur_active', $this->acteurEtCible($acteur, $cible));
    }

    public function utilisateurDesactive(?UserInterface $acteur, Utilisateur $cible): void
    {
        $this->journaliser('utilisateur_desactive', $this->acteurEtCible($acteur, $cible));
    }

    public function invitationEnvoyee(?UserInterface $acteur, Utilisateur $cible): void
    {
        $this->journaliser('invitation_envoyee', $this->acteurEtCible($acteur, $cible));
    }

    public function jetonDistributionRegenere(?UserInterface $acteur): void
    {
        $this->journaliser('jeton_distribution_regenere', ['acteur' => $this->uuid($acteur)]);
    }

    /** @param array<string, bool|string|null> $contexte */
    private function journaliser(string $evenement, array $contexte, string $niveau = LogLevel::INFO): void
    {
        $this->logger->log($niveau, $evenement, ['evenement' => $evenement] + $contexte);
    }

    /** @return array{utilisateur: ?string, role: ?string} */
    private function compte(UserInterface $utilisateur): array
    {
        return [
            'utilisateur' => $this->uuid($utilisateur),
            'role' => $utilisateur instanceof Utilisateur ? $utilisateur->getRole() : null,
        ];
    }

    /** @return array{acteur: ?string, cible: ?string} */
    private function acteurEtCible(?UserInterface $acteur, Utilisateur $cible): array
    {
        return ['acteur' => $this->uuid($acteur), 'cible' => $this->uuid($cible)];
    }

    private function uuid(?UserInterface $utilisateur): ?string
    {
        return $utilisateur instanceof Utilisateur ? (string) $utilisateur->getId() : null;
    }

    /** @return array{empreinte_identifiant: string, empreinte_source: string} */
    private function empreintes(string $identifiant, ?string $source): array
    {
        return [
            'empreinte_identifiant' => $this->empreinte(mb_strtolower(trim($identifiant))),
            'empreinte_source' => $this->empreinte($source ?? ''),
        ];
    }

    private function empreinte(string $valeur): string
    {
        return substr(hash_hmac('sha256', $valeur, $this->cleEmpreinte), 0, self::LONGUEUR_EMPREINTE);
    }
}
