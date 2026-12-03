<?php

namespace App\Controller\Api;

use App\Api\ApiPayload;
use App\Api\Dto\SettingsInput;
use App\Api\OpenApi\DataResponse;
use App\Api\OpenApi\ProblemResponse;
use App\Api\View\SettingsView;
use App\Entity\Settings;
use App\Form\SettingsType;
use App\Service\AccessChannel;
use App\Service\SettingsAdminService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/v1/settings')]
#[OA\Tag(name: 'Settings')]
#[ProblemResponse(400)]
#[ProblemResponse(401)]
final class SettingsApiController extends AbstractApiController
{
    public function __construct(
        private readonly SettingsAdminService $service,
    ) {}

    #[Route('', name: 'api_v1_settings_get', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Get(summary: 'Get the general settings (admin)')]
    #[DataResponse(SettingsView::class)]
    #[ProblemResponse(403)]
    public function show(): JsonResponse
    {
        return $this->view($this->service->settings());
    }

    #[Route('', name: 'api_v1_settings_update', methods: ['PATCH'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Patch(summary: 'Update the general settings (admin)', description: 'Merge patch: send only the fields to change. The REST API cannot be disabled through the API itself (409 would_lock_out); use the web UI.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: SettingsInput::class)))]
    #[DataResponse(SettingsView::class)]
    #[ProblemResponse(403)]
    #[ProblemResponse(409, 'apiAccess "disabled" would lock out the caller')]
    #[ProblemResponse(415)]
    #[ProblemResponse(422)]
    public function update(Request $request, ApiPayload $payload): JsonResponse
    {
        [$input] = $payload->merge($request, SettingsInput::fromSettings($this->service->settings()));

        return $this->view($this->service->update($input, AccessChannel::Api));
    }

    #[Route('/logo', name: 'api_v1_settings_logo', methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Put(summary: 'Replace the logo (admin)', description: 'The request body is the image itself (PNG, JPEG, WebP or SVG, at most 4 MB); the type is read from the content. SVGs are cleaned of scripts and external references. The favicons are generated from the logo.')]
    #[OA\RequestBody(required: true, content: [
        new OA\MediaType(mediaType: 'image/png', schema: new OA\Schema(type: 'string', format: 'binary')),
        new OA\MediaType(mediaType: 'image/jpeg', schema: new OA\Schema(type: 'string', format: 'binary')),
        new OA\MediaType(mediaType: 'image/webp', schema: new OA\Schema(type: 'string', format: 'binary')),
        new OA\MediaType(mediaType: 'image/svg+xml', schema: new OA\Schema(type: 'string', format: 'binary')),
    ])]
    #[DataResponse(SettingsView::class)]
    #[ProblemResponse(403)]
    #[ProblemResponse(422, 'Not an image of these types, too large, unreadable, or an SVG that cannot be stored safely')]
    public function logo(Request $request): JsonResponse
    {
        // One byte more than allowed is enough for the size check, however large the body is
        $content = (string) stream_get_contents($request->getContent(true), SettingsType::MAX_LOGO_BYTES + 1);

        return $this->view($this->service->replaceLogo($content, 'logo'));
    }

    private function view(Settings $settings): JsonResponse
    {
        return $this->item(SettingsView::from($settings, $this->service->logoUrl($settings)));
    }
}
