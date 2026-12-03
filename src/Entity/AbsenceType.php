<?php

namespace App\Entity;

use App\Repository\AbsenceTypeRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: AbsenceTypeRepository::class)]
#[ORM\Table(name: 'absence_type')]
#[UniqueEntity(fields: ['name'], message: 'absence.type.name_taken')]
#[UniqueEntity(fields: ['keyName'], message: 'absence.type.key_taken')]
class AbsenceType
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80, unique: true)]
    #[Assert\Length(max: 80)]
    private string $name;

    #[ORM\Column(length: 30, unique: true)]
    #[Assert\Length(max: 30)]
    private string $keyName; // e.g. "vacation", "sick"

    #[ORM\Column(options: ['default' => true])]
    private bool $isActive = true;

    #[ORM\Column(options: ['default' => true])]
    private bool $requiresApproval = true;

    #[ORM\Column(options: ['default' => true])]
    private bool $requiresQuota = true; // Krankheit z.B. false

    #[ORM\Column(type: 'decimal', precision: 5, scale: 1, nullable: true)]
    private ?string $defaultYearlyQuotaDays = null; // null = unlimited

    #[ORM\Column(options: ['default' => false])]
    private bool $allowOverLimit = false;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    public function getKeyName(): string
    {
        return $this->keyName;
    }

    public function setKeyName(string $keyName): self
    {
        $this->keyName = $keyName;
        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): self
    {
        $this->isActive = $isActive;
        return $this;
    }

    public function requiresApproval(): bool
    {
        return $this->requiresApproval;
    }

    public function setRequiresApproval(bool $requiresApproval): self
    {
        $this->requiresApproval = $requiresApproval;
        return $this;
    }

    public function requiresQuota(): bool
    {
        return $this->requiresQuota;
    }

    public function setRequiresQuota(bool $requiresQuota): self
    {
        $this->requiresQuota = $requiresQuota;
        return $this;
    }

    public function getDefaultYearlyQuotaDays(): ?float
    {
        return $this->defaultYearlyQuotaDays === null ? null : (float) $this->defaultYearlyQuotaDays;
    }

    public function setDefaultYearlyQuotaDays(int|float|null $days): self
    {
        $this->defaultYearlyQuotaDays = $days === null ? null : number_format((float) $days, 1, '.', '');
        return $this;
    }

    public function isAllowOverLimit(): bool
    {
        return $this->allowOverLimit;
    }

    public function setAllowOverLimit(bool $allowOverLimit): self
    {
        $this->allowOverLimit = $allowOverLimit;
        return $this;
    }
}
