<?php

namespace App\Controller\Api;

use App\Api\ApiPayload;
use App\Api\ApiProblem;
use App\Api\Dto\PageQuery;
use App\Api\Dto\WorkLocationTypeInput;
use App\Api\OpenApi\DataResponse;
use App\Api\OpenApi\ProblemResponse;
use App\Api\View\WorkLocationTypeView;
use App\Entity\WorkLocationType;
use App\Repository\WorkLocationTypeRepository;
use App\Service\WorkLocationTypeAdminService;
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

#[Route('/api/v1/work-location-types')]
#[OA\Tag(name: 'Work locations')]
#[ProblemResponse(400)]
#[ProblemResponse(401)]
final class WorkLocationTypeApiController extends AbstractApiController
{
    public function __construct(
        private readonly WorkLocationTypeRepository $repo,
        private readonly WorkLocationTypeAdminService $service,
    ) {}

    #[Route('', name: 'api_v1_work_location_types_list', methods: ['GET'])]
    #[OA\Get(summary: 'List work location types', description: 'Regular users get the active types, admins all types.')]
    #[DataResponse(WorkLocationTypeView::class, collection: true)]
    #[ProblemResponse(422)]
    public function list(#[MapQueryString] PageQuery $page = new PageQuery()): JsonResponse
    {
        $qb = $this->repo->createQueryBuilder('t')->orderBy('t.name', SortDirection::Ascending);
        if (!$this->isAdmin()) {
            $qb->andWhere('t.isActive = true');
        }

        return $this->paginate($qb, $page, WorkLocationTypeView::from(...));
    }

    #[Route('/{id<\d+>}', name: 'api_v1_work_location_types_get', methods: ['GET'])]
    #[OA\Get(summary: 'Get a work location type')]
    #[DataResponse(WorkLocationTypeView::class)]
    #[ProblemResponse(404)]
    public function show(int $id): JsonResponse
    {
        return $this->item(WorkLocationTypeView::from($this->findType($id)));
    }

    #[Route('', name: 'api_v1_work_location_types_create', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Post(summary: 'Create a work location type (admin)')]
    #[DataResponse(WorkLocationTypeView::class, status: 201, description: 'Created')]
    #[ProblemResponse(403)]
    #[ProblemResponse(409, 'Name or key already in use')]
    #[ProblemResponse(415)]
    #[ProblemResponse(422)]
    public function create(#[MapRequestPayload(acceptFormat: 'json')] WorkLocationTypeInput $input): JsonResponse
    {
        $type = new WorkLocationType();
        $this->service->update($type, $input);

        return $this->item(WorkLocationTypeView::from($type), Response::HTTP_CREATED);
    }

    #[Route('/{id<\d+>}', name: 'api_v1_work_location_types_update', methods: ['PATCH'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Patch(summary: 'Update a work location type (admin)', description: 'Merge patch. Types cannot be deleted; set active to false instead.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: WorkLocationTypeInput::class)))]
    #[DataResponse(WorkLocationTypeView::class)]
    #[ProblemResponse(403)]
    #[ProblemResponse(404)]
    #[ProblemResponse(409, 'Name or key already in use')]
    #[ProblemResponse(415)]
    #[ProblemResponse(422)]
    public function update(int $id, Request $request, ApiPayload $payload): JsonResponse
    {
        $type = $this->findType($id);
        [$input] = $payload->merge($request, WorkLocationTypeInput::fromType($type));
        $this->service->update($type, $input);

        return $this->item(WorkLocationTypeView::from($type));
    }

    private function findType(int $id): WorkLocationType
    {
        $type = $this->repo->find($id);
        if ($type === null || (!$type->isActive() && !$this->isAdmin())) {
            throw ApiProblem::notFound();
        }

        return $type;
    }
}
