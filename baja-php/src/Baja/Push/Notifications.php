<?php
declare(strict_types=1);

namespace Baja\Push;

use Baja\Programa\ProgramaResolver;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Sends a phone notification. For whoever has something to say:
 *
 *     Notifications::forRequest()->send(
 *         Audience::teams('26BR', [7]),
 *         'Pontuação Publicada', '#7 - Aceleração: 57,3',
 *         '/resultados?evt=26BR&equipe=7',
 *         Kind::SCORE,
 *     );
 *
 * It only writes one row, so it takes no time and cannot fail because of a
 * push service: the worker (scripts/push-worker.php) sends. Called inside a
 * transaction, the message exists only if the transaction is saved.
 *
 * About a test event nothing is sent: the message is stored as cancelled, so
 * that the history and the queue show it and nobody receives it.
 */
final class Notifications
{
    /** @var array<string, Kind> what was written and the worker was not told of yet */
    private static array $untold = [];
    private static bool $tellsAtTheEnd = false;

    private ProgramaResolver $programs;

    public function __construct(private ConnectionInterface $con)
    {
        $this->programs = new ProgramaResolver($con);
    }

    public static function forRequest(): self
    {
        return new self(Propel::getWriteConnection('resultados'));
    }

    /**
     * @param string $link a page of ours (Link::ours())
     * @param ?int $expiresAtMs when it stops being worth sending; by default the kind says
     * @param ?string $author the user name of who wrote it, for the history
     * @param ?string $request a UUID made by the page: the same one again sends nothing more
     * @return int the message's id
     */
    public function send(
        Audience $to,
        string $title,
        string $text,
        string $link,
        Kind $kind = Kind::GENERAL,
        ?int $expiresAtMs = null,
        ?string $author = null,
        ?string $request = null,
        ?int $nowMs = null,
    ): int {
        $address = Link::ours($link) ?? throw new \InvalidArgumentException('A notification only opens our own sites');
        // Characters that show nothing (not the line break). In JSON each takes
        // six bytes, and a text full of them would be too long to send.
        [$title, $text] = preg_replace('/[\x00-\x07\x0b\x0e-\x1f]/', '', [$title, $text]);
        if (trim($title) === '' || trim($text) === '') {
            throw new \InvalidArgumentException('A notification needs a title and a text');
        }
        $nowMs ??= self::nowMs();
        $isTest = $to->eventId !== null && $this->isTestEvent($to->eventId);
        $statement = $this->con->prepare(
            'INSERT INTO push_mensagem (programa_id, evento_id, tipo, prioridade, equipes, aparelho_id, titulo, texto, link, autor, pedido, criada_em, vale_ate, estado, terminada_em)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        );
        $statement->execute([
            $this->programOf($to), $to->eventId, $kind->value, $kind->priority(),
            $to->teams === null ? null : json_encode($to->teams), $to->deviceId,
            mb_substr($title, 0, 120), mb_substr($text, 0, 400), $address, $author, $request,
            $nowMs, $expiresAtMs ?? $nowMs + $kind->lifetimeMs(),
            $isTest ? 'cancelada' : 'nova', $isTest ? $nowMs : null,
        ]);
        $id = (int) $this->con->lastInsertId();
        if ($isTest) {
            return $id;
        }

        self::$untold[$kind->value] = $kind;
        if (!$this->con->inTransaction()) {
            self::tellWorker();
        } elseif (!self::$tellsAtTheEnd) {
            // The worker would not see it before the commit. Whoever knows
            // when that is calls tellWorker(); at the latest, it is done here.
            self::$tellsAtTheEnd = true;
            register_shutdown_function(self::tellWorker(...));
        }
        return $id;
    }

    /** After the commit: the worker need not wait for its next look. */
    public static function tellWorker(): void
    {
        if (self::$untold !== []) {
            [$kinds, self::$untold] = [self::$untold, []];
            (new Wake())->tap($kinds);
        }
    }

    /**
     * How many devices a message would reach now. None, for a test event.
     */
    public function count(Audience $to, Settings $settings): int
    {
        if ($to->eventId !== null && $this->isTestEvent($to->eventId)) {
            return 0;
        }
        [$from, $values] = $to->sql($this->programOf($to));
        return (int) $this->rows("SELECT COUNT(DISTINCT a.id) $from AND a.par = ?", [...$values, $settings->pair()])[0][0];
    }

    /** The program at the top of the tree: whose site the devices subscribed on. */
    public function programOfEvent(string $eventId): string
    {
        $program = $this->programs->programaOfEvento($eventId)
            ?? throw new \InvalidArgumentException("There is no event $eventId");
        return $this->programs->tree()->topOf($program);
    }

    private function isTestEvent(string $eventId): bool
    {
        return (bool) ($this->rows('SELECT teste FROM evento WHERE evento_id = ?', [$eventId])[0][0] ?? false);
    }

    private function programOf(Audience $to): string
    {
        if ($to->eventId !== null) {
            return $this->programOfEvent($to->eventId);
        }
        return (string) ($this->rows('SELECT programa_id FROM push_aparelho WHERE id = ?', [$to->deviceId])[0][0]
            ?? throw new \InvalidArgumentException('There is no such device'));
    }

    /** @param list<mixed> $values @return list<list<mixed>> */
    private function rows(string $sql, array $values): array
    {
        $statement = $this->con->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll(PDO::FETCH_NUM);
    }

    public static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
