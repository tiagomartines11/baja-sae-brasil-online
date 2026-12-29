<?php
declare(strict_types=1);

namespace Baja\Push;

use Propel\Runtime\Connection\ConnectionInterface;

/** What is not needed any more goes away by itself, once a day. */
final class Cleanup
{
    /** A browser that never opened our page in this time is not coming back. */
    public const DEVICE_MONTHS = 24;
    public const HISTORY_DAYS = 180;

    public function __construct(private ConnectionInterface $con, private int $nowMs)
    {
    }

    /** @return array{follows: int, devices: int, messages: int} how many of each were deleted */
    public function run(): array
    {
        $months = self::DEVICE_MONTHS;
        return [
            'follows' => $this->delete(
                'DELETE FROM push_segue WHERE evento_id IN (SELECT e.evento_id FROM evento e WHERE ' . FollowPeriod::IS_OVER . ')',
                FollowPeriod::today($this->nowMs)
            ),
            'devices' => $this->delete('DELETE FROM push_aparelho WHERE visto_em < ?', 1000 * strtotime("-$months months", intdiv($this->nowMs, 1000))),
            // A message still being sent is never this old.
            'messages' => $this->delete('DELETE FROM push_mensagem WHERE criada_em < ?', $this->nowMs - self::HISTORY_DAYS * 86_400_000),
        ];
    }

    private function delete(string $sql, string|int $value): int
    {
        $statement = $this->con->prepare($sql);
        $statement->execute([$value]);
        return $statement->rowCount();
    }
}
