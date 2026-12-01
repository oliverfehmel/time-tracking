<?php

namespace App\Mcp\Tool;

use App\Entity\WorkLocationType;
use App\Mcp\McpContext;
use App\Repository\WorkLocationTypeRepository;
use App\Service\TimeEditPolicy;
use App\Service\WorkLocationService;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * Where the user works on a day (office, home office, business trip, …).
 */
final readonly class WorkLocationTools
{
    public function __construct(
        private McpContext $context,
        private WorkLocationTypeRepository $typeRepo,
        private WorkLocationService $service,
        private TimeEditPolicy $editPolicy,
    ) {}

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'list_work_location_types',
        title: 'Work location types',
        description: 'The work locations that can be recorded (e.g. office, home office). Days with time entries but without a recorded location count as the default one.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function types(): array
    {
        return ['types' => array_map(static fn(WorkLocationType $t) => [
            'id'      => $t->getId(),
            'key'     => $t->getKeyName(),
            'name'    => $t->getName(),
            'default' => $t->isDefault(),
        ], $this->typeRepo->findActive())];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'set_work_location',
        title: 'Set work location',
        description: 'Records the work location of a day, e.g. "I\'m in the home office today". Regular users can only change the '
            . 'current and previous month, and only while changing past times is allowed.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true),
    )]
    public function set(
        #[Schema(description: 'Work location by name, key or id (see list_work_location_types)')]
        string $location,
        #[Schema(description: 'Day, "YYYY-MM-DD", "today" or "yesterday"; default today')]
        ?string $date = null,
        #[Schema(description: 'Admins only: another user\'s id')]
        ?int $userId = null,
    ): array {
        $this->context->assertCanWrite();
        $user = $this->context->targetUser($userId);
        $day  = $this->context->parseDate($date);
        $type = $this->findType($location);
        $this->editPolicy->isEditingAllowed();

        $record = $this->context->run(fn() => $this->service->setForDay($user, $day, $type, $this->context->enforceLocks()));

        return ['date' => $record->getDate()->format('Y-m-d'), 'workLocation' => $record->getLocationType()->getName()];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'clear_work_location',
        title: 'Remove work location',
        description: 'Removes the recorded work location of a day; the day falls back to the default location.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true),
    )]
    public function clear(
        #[Schema(description: 'Day, "YYYY-MM-DD", "today" or "yesterday"; default today')]
        ?string $date = null,
        #[Schema(description: 'Admins only: another user\'s id')]
        ?int $userId = null,
    ): array {
        $this->context->assertCanWrite();
        $user = $this->context->targetUser($userId);
        $day  = $this->context->parseDate($date);

        $removed = $this->context->run(fn() => $this->service->clearForDay($user, $day, $this->context->enforceLocks()));

        return ['date' => $day->format('Y-m-d'), 'removed' => $removed, 'fallback' => $this->typeRepo->findDefault()?->getName()];
    }

    private function findType(string $value): WorkLocationType
    {
        $needle = mb_strtolower(trim($value));
        foreach ($this->typeRepo->findActive() as $type) {
            if ((string) $type->getId() === $needle || mb_strtolower($type->getKeyName()) === $needle || mb_strtolower($type->getName()) === $needle) {
                return $type;
            }
        }

        throw new ToolCallException($this->context->trans('mcp.error.unknown_work_location', [
            '%value%'   => $value,
            '%choices%' => implode(', ', array_map(static fn(WorkLocationType $t) => $t->getName(), $this->typeRepo->findActive())),
        ]));
    }
}
