<?php

namespace App\Controller\Api;

use App\Api\ApiDates;
use App\Api\ApiPayload;
use App\Api\Dto\HolidayInput;
use App\Api\Dto\HolidayQuery;
use App\Api\OpenApi\DataResponse;
use App\Api\OpenApi\ProblemResponse;
use App\Api\View\HolidayView;
use App\Entity\Holiday;
use App\Repository\HolidayRepository;
use App\Service\HolidayAdminService;
use Doctrine\DBAL\Types\Types;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use SortDirection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/v1/holidays')]
#[OA\Tag(name: 'Holidays')]
#[ProblemResponse(400)]
#[ProblemResponse(401)]
final class HolidayApiController extends AbstractApiController
{
    public function __construct(
        private readonly HolidayRepository $repo,
        private readonly HolidayAdminService $service,
    ) {}

    #[Route('', name: 'api_v1_holidays_list', methods: ['GET'])]
    #[OA\Get(summary: 'List holidays', description: 'Regular users get the holidays assigned to them (without user list), admins all holidays. Oldest first.')]
    #[DataResponse(HolidayView::class, collection: true)]
    #[ProblemResponse(403, 'userId of another user (regular users)')]
    #[ProblemResponse(404)]
    #[ProblemResponse(422)]
    public function list(#[MapQueryString] HolidayQuery $query = new HolidayQuery()): JsonResponse
    {
        $qb = $this->repo->createQueryBuilder('h')
            ->leftJoin('h.users', 'assigned')->addSelect('assigned') // userIds without one query per holiday
            ->orderBy('h.date', SortDirection::Ascending)
            ->addOrderBy('h.id', SortDirection::Ascending);

        if ($query->userId !== null || !$this->isAdmin()) {
            $qb->andWhere(':u MEMBER OF h.users')->setParameter('u', $this->resolveUser($query->userId));
        }
        if ($query->from !== null) {
            $qb->andWhere('h.date >= :from')->setParameter('from', ApiDates::parseDate($query->from), Types::DATE_IMMUTABLE);
        }
        if ($query->to !== null) {
            $qb->andWhere('h.date <= :to')->setParameter('to', ApiDates::parseDate($query->to), Types::DATE_IMMUTABLE);
        }

        return $this->paginate($qb, $query, $this->view(...));
    }

    #[Route('/{id<\d+>}', name: 'api_v1_holidays_get', methods: ['GET'])]
    #[OA\Get(summary: 'Get a holiday')]
    #[DataResponse(HolidayView::class)]
    #[ProblemResponse(404)]
    public function show(int $id): JsonResponse
    {
        return $this->item($this->view($this->findHoliday($id)));
    }

    #[Route('', name: 'api_v1_holidays_create', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Post(summary: 'Create a holiday (admin)')]
    #[DataResponse(HolidayView::class, status: 201, description: 'Created')]
    #[ProblemResponse(403)]
    #[ProblemResponse(409, 'A holiday with this name already exists on this date')]
    #[ProblemResponse(415)]
    #[ProblemResponse(422)]
    public function create(#[MapRequestPayload(acceptFormat: 'json')] HolidayInput $input): JsonResponse
    {
        $holiday = new Holiday();
        $this->service->save($holiday, $input);

        return $this->item($this->view($holiday), Response::HTTP_CREATED);
    }

    #[Route('/{id<\d+>}', name: 'api_v1_holidays_update', methods: ['PATCH'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Patch(summary: 'Update a holiday (admin)', description: 'Merge patch; userIds replaces the assignment.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: HolidayInput::class)))]
    #[DataResponse(HolidayView::class)]
    #[ProblemResponse(403)]
    #[ProblemResponse(404)]
    #[ProblemResponse(409, 'A holiday with this name already exists on this date')]
    #[ProblemResponse(415)]
    #[ProblemResponse(422)]
    public function update(int $id, Request $request, ApiPayload $payload): JsonResponse
    {
        $holiday = $this->findHoliday($id);
        [$input] = $payload->merge($request, HolidayInput::fromHoliday($holiday));

        $this->service->save($holiday, $input);

        return $this->item($this->view($holiday));
    }

    #[Route('/{id<\d+>}', name: 'api_v1_holidays_delete', methods: ['DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Delete(summary: 'Delete a holiday (admin)')]
    #[OA\Response(response: 204, description: 'Deleted')]
    #[ProblemResponse(403)]
    #[ProblemResponse(404)]
    public function delete(int $id): Response
    {
        $this->service->delete($this->findHoliday($id));

        return $this->noContent();
    }

    private function findHoliday(int $id): Holiday
    {
        return $this->ensureAccess($this->repo->find($id));
    }

    private function view(Holiday $holiday): HolidayView
    {
        return HolidayView::from($holiday, $this->isAdmin());
    }
}
