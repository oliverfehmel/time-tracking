<?php

namespace App\Api\OpenApi;

use Nelmio\ApiDocBundle\Describer\DescriberInterface;
use Nelmio\ApiDocBundle\OpenApiPhp\Util;
use OpenApi\Annotations as OA;
use OpenApi\Generator;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Every operation can answer 403 when the organisation has switched the REST API off (for everybody or for regular
 * users, see the general settings). Operations that do not document a 403 of their own get it here — repeating
 * #[ProblemResponse(403)] on every method would clash with the method-specific descriptions.
 *
 * Runs after the route describer (priority -400), which collects the operations.
 */
#[AutoconfigureTag('nelmio_api_doc.describer.default', ['priority' => -500])]
final class AccessDisabledDescriber implements DescriberInterface
{
    public function describe(OA\OpenApi $api): void
    {
        if (Generator::UNDEFINED === $api->paths) {
            return;
        }

        foreach ($api->paths as $path) {
            foreach (Util::OPERATIONS as $method) {
                $operation = $path->{$method};
                if (!$operation instanceof OA\Operation || self::documents403($operation)) {
                    continue;
                }

                /** @var OA\Response $response */
                $response              = Util::getIndexedCollectionItem($operation, OA\Response::class, 403);
                $response->description = 'The REST API is disabled for this user by the organisation (code api_disabled)';

                /** @var OA\MediaType $media */
                $media         = Util::getIndexedCollectionItem($response, OA\MediaType::class, 'application/problem+json');
                $media->schema = Util::createChild($media, OA\Schema::class, ['ref' => '#/components/schemas/Problem']);
            }
        }
    }

    private static function documents403(OA\Operation $operation): bool
    {
        if (Generator::UNDEFINED === $operation->responses) {
            return false;
        }

        foreach ($operation->responses as $response) {
            if ((string) $response->response === '403') {
                return true;
            }
        }

        return false;
    }
}
