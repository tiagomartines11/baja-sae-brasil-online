<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\Resultados;

use Baja\Api\Resultados\CachePolicy;
use Baja\Api\Resultados\EventoEndpoint;
use Baja\Api\Resultados\EventosEndpoint;
use Baja\Model\Evento;
use PHPUnit\Framework\TestCase;

/**
 * What eventos.php lists: which events, and what it says about each.
 *
 * BACKGROUND FOR SOMEONE NEW TO THIS
 *
 * Every event has a type (evento.tipo): Nacional, Sudeste, Nordeste, Sul,
 * the competitions, or Outro, anything else (a test or side event). The
 * list leaves Outro out for now. It also leaves out events not listed
 * (evento.ativo off), as the results site's archive menu does.
 *
 * Each entry says what evento.php says in "event" and "status", built by
 * the same code, and links to evento.php for the rest.
 *
 * Everything here is built in memory: Propel objects can be created and
 * filled without a database.
 */
final class EventosShapeTest extends TestCase
{
    private static function evento(string $id, ?string $tipo, bool $ativo = true, bool $finished = true): Evento
    {
        $evento = (new Evento())
            ->setEventoId($id)
            ->setNome('Evento ' . $id)
            ->setAno(2000 + (int)substr($id, 0, 2))
            ->setAtivo($ativo)
            ->setFinalizado($finished);
        if ($tipo !== null) {
            $evento->setTipo($tipo);
        }
        return $evento;
    }

    public function testOutroAndUnlistedEventsAreLeftOutAndTheOrderIsKept(): void
    {
        $listed = EventosEndpoint::listed([
            self::evento('26BR', 'Nacional'),
            self::evento('26ZZ', 'Outro'),
            self::evento('25SU', 'Sudeste'),
            self::evento('00NE', 'Nordeste', ativo: false),
            self::evento('24SL', 'Sul'),
        ]);

        $this->assertSame(['26BR', '25SU', '24SL'], array_map(fn(Evento $e) => $e->getEventoId(), $listed));
    }

    /** An event with no type is not "Outro". */
    public function testAnEventWithoutATypeIsListed(): void
    {
        $this->assertCount(1, EventosEndpoint::listed([self::evento('19BR', null)]));
    }

    public function testEachEntryIsWhatEventoPhpSaysAndWhereToFetchTheRest(): void
    {
        $evento = self::evento('26BR', 'Nacional', finished: false);

        $this->assertSame(['events' => [[
            'event' => EventoEndpoint::event($evento),
            'status' => EventoEndpoint::status($evento),
            'url' => '/resultados/evento.php?evt=26BR',
        ]]], EventosEndpoint::shape([$evento]));
        $this->assertSame('Nacional', EventoEndpoint::event($evento)['type']);
        $this->assertFalse(EventoEndpoint::status($evento)['finished']);
    }

    public function testNoEvents(): void
    {
        $this->assertSame(['events' => []], EventosEndpoint::shape([]));
    }

    /** As short as the least finished event's: its status can still change. */
    public function testTheCacheTimeFollowsTheLeastFinishedEvent(): void
    {
        $this->assertSame(CachePolicy::EVENT_FINISHED_SECONDS, CachePolicy::forEvents([self::evento('25SU', 'Sudeste')]));
        $this->assertSame(CachePolicy::EVENT_RUNNING_SECONDS, CachePolicy::forEvents([
            self::evento('25SU', 'Sudeste'),
            self::evento('26BR', 'Nacional', finished: false),
        ]));
        $this->assertSame(CachePolicy::EVENT_RUNNING_SECONDS, CachePolicy::forEvents([]));
    }

    /** "Outro" is the enum's last value: the ones before it keep their stored numbers. */
    public function testOutroIsAppendedToTheType(): void
    {
        $this->assertSame(
            ['Nacional', 'Sudeste', 'Nordeste', 'Sul', 'Outro'],
            \Baja\Model\Map\EventoTableMap::getValueSet(\Baja\Model\Map\EventoTableMap::COL_TIPO)
        );
    }
}
