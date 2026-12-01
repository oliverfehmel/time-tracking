<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\SettingsRepository;
use App\Security\OAuth\OAuthMetadata;
use App\Service\ExternalAccessPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Explains how the REST API and the MCP server work and links to Swagger UI (/api/docs).
 */
#[IsGranted('ROLE_USER')]
final class ApiGuideController extends AbstractController
{
    #[Route('/api', name: '_api_guide', methods: ['GET'])]
    public function guide(
        #[CurrentUser] User $user,
        Request $request,
        SettingsRepository $settingsRepo,
        ExternalAccessPolicy $accessPolicy,
        OAuthMetadata $metadata,
    ): Response {
        $mcpAllowed = $accessPolicy->allowsMcp($user);

        return $this->render('api/guide.html.twig', [
            'baseUrl'         => $request->getSchemeAndHttpHost() . $request->getBasePath() . '/api/v1',
            'halfDaysEnabled' => $settingsRepo->getOrCreate()->isHalfDaysEnabled(),
            'apiAllowed'      => $accessPolicy->allowsApi($user),
            'mcpAllowed'      => $mcpAllowed,
            'mcpUrl'          => $mcpAllowed ? $metadata->resource() : null,
        ]);
    }
}
