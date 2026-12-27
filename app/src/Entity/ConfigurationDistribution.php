<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Traits\EntityIdTrait;
use App\Entity\Traits\TimestampableTrait;
use App\Repository\ConfigurationDistributionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[ORM\Entity(repositoryClass: ConfigurationDistributionRepository::class)]
#[ORM\Table(name: 'configuration_distribution', schema: 'scout_market')]
class ConfigurationDistribution
{
    use EntityIdTrait;
    use TimestampableTrait;
    private const DUREE_VALIDITE_JETON = '+1 year';

    #[ORM\Column(name: 'distribution_publique_active', options: ['default' => true])]
    private bool $distributionPubliqueActive = true;

    #[ORM\Column(name: 'distribuer_gouter_dejeuner', options: ['default' => false])]
    private bool $distribuerGouterDejeuner = false;

    /** Colonne de la version précédente, conservée pour le retour arrière ; n’ouvre plus aucun accès. */
    #[ORM\Column(name: 'jeton_distribution_publique', type: 'uuid', unique: true)]
    private Uuid $jetonDistributionInitial;

    #[ORM\Column(name: 'jeton_lien_public', length: 64, unique: true)]
    private string $jetonDistributionPublique;

    #[ORM\Column(name: 'expiration_jeton_lien_public', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $expirationJetonDistributionPublique;

    public function __construct()
    {
        $this->initializeId();
        $this->initializeTimestamps();
        $this->genererJetonDistributionPublique(new \DateTimeImmutable());
    }

    public function isDistributionPubliqueActive(): bool
    {
        return $this->distributionPubliqueActive;
    }

    public function setDistributionPubliqueActive(bool $actif): self
    {
        $this->distributionPubliqueActive = $actif;
        $this->touch();

        return $this;
    }

    public function isDistributionPubliqueOuverte(): bool
    {
        return $this->distributionPubliqueActive && !$this->isJetonDistributionPubliqueExpire();
    }

    public function isDistribuerGouterDejeuner(): bool
    {
        return $this->distribuerGouterDejeuner;
    }

    public function setDistribuerGouterDejeuner(bool $valeur): self
    {
        $this->distribuerGouterDejeuner = $valeur;
        $this->touch();

        return $this;
    }

    public function getJetonDistributionPublique(): string
    {
        return $this->jetonDistributionPublique;
    }

    public function getJetonDistributionInitial(): Uuid
    {
        return $this->jetonDistributionInitial;
    }

    public function getExpirationJetonDistributionPublique(): \DateTimeImmutable
    {
        return $this->expirationJetonDistributionPublique;
    }

    public function isJetonDistributionPubliqueExpire(?\DateTimeImmutable $maintenant = null): bool
    {
        return $this->expirationJetonDistributionPublique <= ($maintenant ?? new \DateTimeImmutable());
    }

    public function renouvelerJetonDistributionPublique(?\DateTimeImmutable $maintenant = null): self
    {
        $this->genererJetonDistributionPublique($maintenant ?? new \DateTimeImmutable());
        $this->touch();

        return $this;
    }

    private function genererJetonDistributionPublique(\DateTimeImmutable $maintenant): void
    {
        $this->jetonDistributionPublique = bin2hex(random_bytes(32));
        $this->expirationJetonDistributionPublique = $maintenant->modify(self::DUREE_VALIDITE_JETON);
        // Un lien remplacé ne redevient pas valable en cas de retour à la version précédente.
        $this->jetonDistributionInitial = new UuidV7();
    }
}
