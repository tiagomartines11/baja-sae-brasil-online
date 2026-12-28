<?php
declare(strict_types=1);

namespace Baja\Push;

/**
 * Who a message is for:
 *
 *     Audience::event('26BR')            who follows the event in general
 *     Audience::teams('26BR', [7, 12])   who follows any of these teams in it
 *     Audience::device(31)               one device
 *
 * Always one event: following car 7 in 26BR says nothing about 27BR's.
 */
final class Audience
{
    /** push_segue.equipe_id of who follows the event in general. */
    public const EVENT_IN_GENERAL = 0;

    /** @param ?list<int> $teams */
    private function __construct(
        public readonly ?string $eventId,
        public readonly ?array $teams,
        public readonly ?int $deviceId,
    ) {
    }

    public static function event(string $eventId): self
    {
        return new self($eventId, null, null);
    }

    /** @param non-empty-list<int> $teams numbers of the event's teams; the caller checks that they are */
    public static function teams(string $eventId, array $teams): self
    {
        $teams = array_values(array_unique(array_map('intval', $teams)));
        if ($teams === [] || min($teams) < 1) {
            // 0 would mean everybody who follows the event.
            throw new \InvalidArgumentException('Audience::teams() needs the numbers of teams');
        }
        return new self($eventId, $teams, null);
    }

    public static function device(int $deviceId): self
    {
        return new self(null, null, $deviceId);
    }

    /** @param array<string, mixed> $row of push_mensagem */
    public static function ofMessage(array $row): self
    {
        if ($row['aparelho_id'] !== null) {
            return self::device((int) $row['aparelho_id']);
        }
        return $row['equipes'] === null
            ? self::event((string) $row['evento_id'])
            : self::teams((string) $row['evento_id'], json_decode((string) $row['equipes'], true));
    }

    /**
     * The devices, as the end of a query over push_aparelho `a`. One that
     * follows two of the teams appears twice: count or select DISTINCT a.id.
     *
     * @return array{string, list<mixed>}
     */
    public function sql(string $programId): array
    {
        if ($this->deviceId !== null) {
            return ['FROM push_aparelho a WHERE a.programa_id = ? AND a.id = ?', [$programId, $this->deviceId]];
        }
        $teams = $this->teams ?? [self::EVENT_IN_GENERAL];
        return [
            'FROM push_segue s JOIN push_aparelho a ON a.id = s.aparelho_id
              WHERE a.programa_id = ? AND s.evento_id = ? AND s.equipe_id IN (' . implode(',', array_fill(0, count($teams), '?')) . ')',
            [$programId, $this->eventId, ...$teams],
        ];
    }
}
