<?php
declare(strict_types=1);

namespace Baja\Push;

use PDO;
use Propel\Runtime\Connection\ConnectionInterface;

/** "Notificações enviadas": the messages of an event, and what became of each. */
final class History
{
    public const PAGE = 100;

    private const STATES = ['nova' => 'waiting', 'enviando' => 'sending', 'terminada' => 'finished', 'cancelada' => 'cancelled'];

    public function __construct(private ConnectionInterface $con)
    {
    }

    /**
     * Newest first.
     *
     * @param ?Kind $kind only of this kind
     * @param ?int $before only older than the message with this id
     * @return list<array<string, mixed>>
     */
    public function of(string $eventId, ?Kind $kind, ?int $before): array
    {
        $where = 'evento_id = ?' . ($kind === null ? '' : ' AND tipo = ?') . ($before === null ? '' : ' AND id < ?');
        $statement = $this->con->prepare("SELECT * FROM push_mensagem WHERE $where ORDER BY id DESC LIMIT " . self::PAGE);
        $statement->execute(array_values(array_filter([$eventId, $kind?->value, $before], static fn(mixed $value): bool => $value !== null)));
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'at_ms' => (int) $row['criada_em'],
            'kind' => match (Kind::from((string) $row['tipo'])) {
                Kind::QUEUE => 'queue',
                Kind::SCORE => 'score',
                Kind::GENERAL => 'general',
                Kind::TEST => 'test',
            },
            'title' => (string) $row['titulo'],
            'text' => (string) $row['texto'],
            'link' => (string) $row['link'],
            'teams' => $row['equipes'] === null ? null : json_decode((string) $row['equipes'], true),
            'author' => $row['autor'],
            'state' => self::STATES[$row['estado']],
            // A message that waits has no mode yet: the worker gives it.
            'captured_mode' => $row['modo'] === Settings::CAPTURE,
            'devices' => (int) $row['aparelhos'],
            'delivered' => (int) $row['entregues'],
            'captured' => (int) $row['capturados'],
            'other_keys' => (int) $row['outro_par'],
            'removed' => (int) $row['removidos'],
            'failed' => (int) $row['falharam'],
            'dropped' => (int) $row['descartados'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** How many devices of a program's site receive for real in "captura". */
    public function testDevices(string $programId, Settings $settings): int
    {
        $statement = $this->con->prepare('SELECT COUNT(*) FROM push_aparelho WHERE programa_id = ? AND de_verdade = 1 AND par = ?');
        $statement->execute([$programId, $settings->pair()]);
        return (int) $statement->fetchAll(PDO::FETCH_COLUMN)[0];
    }
}
