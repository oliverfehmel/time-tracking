<?php

namespace App\Service;

use App\Api\Dto\WorkLocationTypeInput;
use App\Entity\WorkLocationType;
use App\Repository\WorkLocationTypeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Work location types, shared by the admin UI, the REST API and the MCP server: unique name and key, and at most one
 * default type — marking a type as default removes the flag from the others.
 */
final readonly class WorkLocationTypeAdminService
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkLocationTypeRepository $repo,
        private UniqueEntityGuard $unique,
    ) {}

    /**
     * Creates (new entity) or updates a type from REST API / MCP input, already validated by the caller.
     *
     * @throws DomainRuleViolation "duplicate" for a name or key in use
     */
    public function update(WorkLocationType $type, WorkLocationTypeInput $input): void
    {
        $type->setName(trim($input->name));
        $type->setKeyName($input->key);
        $type->setIsActive($input->active);
        $type->setIsDefault($input->default);
        $icon = $input->icon === null ? '' : trim($input->icon);
        $type->setIcon($icon === '' ? null : $icon);
        $this->unique->assertUnique($type, ['keyName' => 'key']);

        $this->save($type);
    }

    /**
     * Stores a type whose values were checked already (the admin form validates them itself).
     */
    public function save(WorkLocationType $type): void
    {
        if ($type->isDefault()) {
            foreach ($this->repo->findBy(['isDefault' => true]) as $other) {
                if ($other !== $type) {
                    $other->setIsDefault(false);
                }
            }
        }

        $this->em->persist($type);
        $this->em->flush();
    }
}
