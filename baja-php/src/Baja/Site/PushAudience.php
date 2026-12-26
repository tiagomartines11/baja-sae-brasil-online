<?php
declare(strict_types=1);

namespace Baja\Site;

/**
 * Who a phone notification goes to (BAJAAPP-115).
 *
 * Visitors subscribe on the public site (resultados/notificacoes.php):
 * to "everything about this event", stored as the OneSignal tag
 * "<event>_psa", and to single teams, stored as "<event>_<team number>".
 * Both carry the event, so a notification sent about one event reaches
 * only that event's subscribers.
 *
 * Before this class, a team notification asked OneSignal for the tag
 * "<team>" OR "<event>_<team>", and took the team from the form as typed.
 * So a person allowed to notify ONE event could reach another event's
 * subscribers (by sending "26BR_psa" as the team), or every event's
 * subscribers of an old bare tag "12". Now:
 *
 *   - a team is accepted only when it is a team of the event the person
 *     is notifying about (teamsOfEvent);
 *   - every filter names the event (teamFilter, everyoneFilter); there is
 *     no bare tag any more.
 */
final class PushAudience
{
    /**
     * Splits the teams a form asked for into those that are teams of this
     * event and those that are not (dropped, and shown as such).
     *
     * @param array<mixed> $requested   what the form sent, as sent
     * @param array<int|string> $eventTeamIds the numbers of this event's teams
     * @return array{accepted: string[], dropped: string[]} accepted without repeats, in the order asked
     */
    public static function teamsOfEvent(array $requested, array $eventTeamIds): array
    {
        $ofEvent = array_map('strval', $eventTeamIds);
        $accepted = [];
        $dropped = [];
        foreach ($requested as $team) {
            $asText = is_scalar($team) ? (string) $team : '';
            // A team number is digits only, and one of this event's teams.
            if (preg_match('/^\d+$/', $asText) === 1 && in_array($asText, $ofEvent, true)) {
                $accepted[$asText] = $asText;
            } else {
                $dropped[] = $asText;
            }
        }
        return ['accepted' => array_values($accepted), 'dropped' => $dropped];
    }

    /** The OneSignal filter for one team's subscribers in one event. */
    public static function teamFilter(string $eventoId, string $teamId): array
    {
        return [['field' => 'tag', 'key' => $eventoId . '_' . $teamId, 'relation' => '=', 'value' => '1']];
    }

    /** The OneSignal filter for everyone subscribed to one event. */
    public static function everyoneFilter(string $eventoId): array
    {
        return [['field' => 'tag', 'key' => $eventoId . '_psa', 'relation' => '=', 'value' => '1']];
    }
}
