<?php
declare(strict_types=1);

namespace Baja\Api\App;

/**
 * Every endpoint of /api/app/. A new one is a class with an endpoint()
 * method, a line here, and an entry in docs/app-api.yaml; the tests fail
 * when the last two do not match.
 */
final class Endpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        return [
            SessionEndpoint::endpoint(),
            LogoutEndpoint::endpoint(),
            HomeEndpoint::endpoint(),
            ScoresEndpoint::endpoint(),
            SaveScoreEndpoint::endpoint(),
            ...QueueEndpoints::all(),
            ...QueueTeamEndpoints::all(),
            ...QueueSettingsEndpoints::all(),
            ...ConfigEndpoints::all(),
            ...NotificationEndpoints::all(),
            ...NotificationSendingEndpoints::all(),
            ...EventLinksEndpoints::all(),
            ...TeamRegistryEndpoints::all(),
            ...EventCarEndpoints::all(),
        ];
    }
}
