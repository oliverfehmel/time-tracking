<?php

namespace App\Api\Dto;

use App\Entity\WorkLocationType;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /work-location-types and PATCH /work-location-types/{id} (merge patch).
 */
final class WorkLocationTypeInput
{
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 80)]
    public string $name = '';

    #[Assert\NotBlank]
    #[Assert\Length(max: 30)]
    #[Assert\Regex('/^[a-z0-9_-]+$/D', htmlPattern: '[a-z0-9_-]+')]
    #[OA\Property(description: 'Unique slug, e.g. office, home_office', example: 'home_office')]
    public string $key = '';

    public bool $active = true;

    #[OA\Property(description: 'Used for days with time entries but without an explicit work location. Setting it removes the flag from the previous default type.')]
    public bool $default = false;

    #[Assert\Length(max: 100)]
    #[Assert\Regex('/^[a-z0-9 -]+$/D', htmlPattern: '[a-z0-9 -]+')]
    #[OA\Property(description: 'FontAwesome classes; null = no icon', example: 'fa-solid fa-house')]
    public ?string $icon = null;

    public static function fromType(WorkLocationType $type): self
    {
        $input          = new self();
        $input->name    = $type->getName();
        $input->key     = $type->getKeyName();
        $input->active  = $type->isActive();
        $input->default = $type->isDefault();
        $input->icon    = $type->getIcon();

        return $input;
    }
}
