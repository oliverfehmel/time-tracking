<?php

namespace App\Mcp\Tool;

use App\Api\Dto\WorkLocationTypeInput;
use App\Entity\WorkLocationType;
use App\Mcp\McpContext;
use App\Repository\WorkLocationTypeRepository;
use App\Service\WorkLocationTypeAdminService;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;

/**
 * Work location types (admins only): the same rules as the admin UI and the REST API.
 */
final readonly class AdminWorkLocationTypeTools
{
    public function __construct(
        private McpContext $context,
        private WorkLocationTypeRepository $typeRepo,
        private WorkLocationTypeAdminService $service,
    ) {}

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_list_work_location_types',
        title: 'List all work location types (admin)',
        description: 'All work location types, also inactive ones, with icon (FontAwesome classes) and which one is the default.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function types(): array
    {
        $this->context->assertAdmin();

        return ['types' => array_map($this->type(...), $this->allTypes())];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_create_work_location_type',
        title: 'Create a work location type (admin)',
        description: 'Creates a work location users can record, e.g. "Customer site". Marking it as default removes the flag from the previous default. '
            . 'Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false),
    )]
    public function create(
        string $name,
        #[Schema(description: 'Unique key: lowercase letters, digits, "_" and "-", e.g. "customer_site"')]
        string $key,
        #[Schema(description: 'FontAwesome classes, e.g. "fa-solid fa-building"')]
        ?string $icon = null,
        #[Schema(description: 'The location of days with time entries but without a recorded location')]
        bool $default = false,
        #[Schema(description: 'Users can record it')]
        bool $active = true,
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();

        $input = new WorkLocationTypeInput();
        McpContext::overlay($input, [
            'name'    => $name,
            'key'     => trim($key),
            'icon'    => $icon === null ? null : trim($icon),
            'default' => $default,
            'active'  => $active,
        ]);
        $this->context->validate($input);

        $type = new WorkLocationType();
        $this->context->run(fn() => $this->service->update($type, $input));

        return ['type' => $this->type($type)];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_update_work_location_type',
        title: 'Update a work location type (admin)',
        description: 'Changes the given fields of a work location type; omitted ones stay as they are. default = true makes it the default '
            . '(and removes the flag from the previous one). Types cannot be deleted: set active to false instead. Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true),
    )]
    public function update(
        #[Schema(description: 'Work location type by name, key or id (see admin_list_work_location_types)')]
        string $type,
        ?string $name = null,
        #[Schema(description: 'Unique key: lowercase letters, digits, "_" and "-"')]
        ?string $key = null,
        #[Schema(description: 'FontAwesome classes, e.g. "fa-solid fa-house"; "" removes the icon')]
        ?string $icon = null,
        ?bool $default = null,
        #[Schema(description: 'false = users can no longer record it (recorded days keep it)')]
        ?bool $active = null,
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();
        $locationType = $this->context->pick($this->allTypes(), $type, 'mcp.error.unknown_work_location');

        $input = WorkLocationTypeInput::fromType($locationType);
        $given = McpContext::overlay($input, [
            'name'    => $name,
            'key'     => $key === null ? null : trim($key),
            'icon'    => $icon === null ? null : trim($icon),
            'default' => $default,
            'active'  => $active,
        ]);
        $this->context->validate($input, $given);

        $this->context->run(fn() => $this->service->update($locationType, $input));

        return ['type' => $this->type($locationType)];
    }

    /**
     * @return list<WorkLocationType>
     */
    private function allTypes(): array
    {
        return $this->typeRepo->findBy([], ['name' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @return array<string,mixed>
     */
    private function type(WorkLocationType $type): array
    {
        return [
            'id'      => $type->getId(),
            'key'     => $type->getKeyName(),
            'name'    => $type->getName(),
            'icon'    => $type->getIcon(),
            'active'  => $type->isActive(),
            'default' => $type->isDefault(),
        ];
    }
}
