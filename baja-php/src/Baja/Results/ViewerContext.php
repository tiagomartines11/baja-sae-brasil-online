<?php
declare(strict_types=1);

namespace Baja\Results;

/**
 * Who is looking at a results table, and so whether spoilers are hidden
 * from them. This is the only place that decides it.
 *
 * During an event the organisers can turn spoilers on: columns that have a
 * "val_spoilers" then show that instead of their real value (for example
 * "?" instead of the points), until the event is finished.
 *
 *   publicView()    what the public gets: the results API, which the app
 *                   shows, and the results snapshots. Spoilers
 *                   are hidden whenever the event has them on and is not
 *                   finished. Nobody gets past them here, whoever they are:
 *                   the answers are cached publicly. While they are hidden, a
 *                   resultado with a hidden column ranks nobody
 *                   (hidesRanking()).
 *
 *   authorized()    resultados/prova.php with a forum session, which nginx
 *                   gives only to a browser with the judges' staff cookie
 *                   (docs/results-caching.md). Same rule, except that a user
 *                   named in the resultado's "authorized_users", or a
 *                   developer, sees the real values, and the ranking.
 *                   prova.php opens only for those users; anybody else is
 *                   sent to the app. Never cached.
 *
 *   premiacao()     the awards screens (Baja\Premiacao\Resolver). They have
 *                   never hidden spoilers; they only exist for the organisers.
 */
final class ViewerContext
{
    private const PUBLIC = 'public';
    private const AUTHORIZED = 'authorized';
    private const PREMIACAO = 'premiacao';

    private function __construct(
        private readonly string $kind,
        private readonly ?EventStatus $event,
        private readonly ?string $username = null,
        private readonly bool $developer = false,
    ) {
    }

    public static function publicView(EventStatus $event): self
    {
        return new self(self::PUBLIC, $event);
    }

    /**
     * @param ?string $username  the name of the viewer's `user` row; null when
     *                           they have none. Never the forum's name for
     *                           them, which anybody can register once it is free
     * @param bool    $developer bootstrap.php's $_DEV_MODE
     */
    public static function authorized(EventStatus $event, ?string $username, bool $developer): self
    {
        return new self(self::AUTHORIZED, $event, $username, $developer);
    }

    public static function premiacao(): self
    {
        return new self(self::PREMIACAO, null);
    }

    /**
     * Whether columns with a "val_spoilers" show that instead of their value.
     *
     * @param array<mixed> $authorizedUsers the resultado's "authorized_users"
     */
    public function hidesSpoilers(array $authorizedUsers): bool
    {
        if ($this->kind === self::PREMIACAO) {
            return false;
        }
        if (!$this->eventHidesSpoilers() || $this->kind === self::PUBLIC) {
            return $this->eventHidesSpoilers();
        }
        return !$this->developer && !$this->isNamedIn($authorizedUsers);
    }

    /** Capital letters do not count, as on the forum: the config is typed by hand. */
    private function isNamedIn(array $authorizedUsers): bool
    {
        $names = array_map(static fn(mixed $name): string => is_scalar($name) ? mb_strtolower((string) $name, 'UTF-8') : '', $authorizedUsers);
        return (string) $this->username !== '' && in_array(mb_strtolower((string) $this->username, 'UTF-8'), $names, true);
    }

    /**
     * Whether nobody is ranked for this viewer (BAJAAPP-42): the public view,
     * while spoilers apply, of a resultado with at least one column that has
     * a "val_spoilers".
     *
     * The order of the teams would give away what the hidden columns hide:
     * with "pos" naming a hidden column it ranks by the spoiler value, and
     * with "pos" naming a formula variable it would rank by the real points.
     * So no team gets a position at all: every "Pos" cell shows "–".
     *
     * A resultado with no "val_spoilers" column hides nothing, so it ranks as
     * usual. authorized() and the premiação are not affected.
     */
    public function hidesRanking(ResultsConfig $config): bool
    {
        return $this->kind === self::PUBLIC
            && $this->eventHidesSpoilers()
            && $config->hasSpoilerColumns();
    }

    /** The event has spoilers on and is not finished. */
    private function eventHidesSpoilers(): bool
    {
        return $this->event->spoilers && !$this->event->finished;
    }
}
