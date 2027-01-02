<?php
declare(strict_types=1);

namespace Baja\Api\App;

/**
 * Every endpoint of /api/app/. A new one is a class with an endpoint()
 * method, or all() when it brings several, a line here, and an entry in docs/app-api.yaml; the tests fail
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
            ...Profile\ProfileEndpoints::all(),
            ...Profile\HistoryEndpoints::all(),
            ...Profile\EmailEndpoints::all(),
            ...Profile\PhotoEndpoints::all(),
            Volunteer\OverviewEndpoint::endpoint(),
            ...Volunteer\ArrivalEndpoints::all(),
            ...Volunteer\RegistrationEndpoints::all(),
            ...Volunteer\SignupEndpoints::all(),
            ...Volunteer\ItemEndpoints::all(),
            ...Volunteer\ActivitiesEndpoints::all(),
            ...Hr\RegistrationEndpoints::all(),
            ...Hr\PersonEndpoints::all(),
            ...Hr\HistoryEndpoints::all(),
            ...Hr\RelationEndpoints::all(),
            ...Hr\EventEndpoints::all(),
            ...Hr\SetupEndpoints::all(),
            ...Hr\SetupRoundEndpoints::all(),
            ...Hr\SetupTextEndpoints::all(),
            ...Hr\DuplicateEndpoints::all(),
            ...Hr\RoundEndpoints::all(),
            ...Hr\RequestEndpoints::all(),
            ...Hr\RuleEndpoints::all(),
            ...Hr\DemandEndpoints::all(),
            ...Hr\LeaderEndpoints::all(),
            ...Hr\PeopleEndpoints::all(),
            ...Hr\SelectionEndpoints::all(),
            ...Hr\PublicationEndpoints::all(),
            ...Hr\WaitlistEndpoints::all(),
            ...Hr\AllocationEndpoints::all(),
            ...Hr\LedAllocationEndpoints::all(),
            ...Hr\AllocationLogEndpoints::all(),
            ...Hr\AllocationMessageEndpoints::all(),
            ...Hr\InclusionEndpoints::all(),
            ...Hr\GuidanceEndpoints::all(),
            ...Hr\ItemEndpoints::all(),
            ...Hr\KitchenEndpoints::all(),
            ...Hr\AttendanceEndpoints::all(),
            ...Hr\JudgeRoleEndpoints::all(),
            ...Hr\AllocationHistoryEndpoints::all(),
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
