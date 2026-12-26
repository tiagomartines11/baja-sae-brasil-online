<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\Resultados;

use Baja\Api\Resultados\CachePolicy;
use Baja\Api\Resultados\EventoEndpoint;
use Baja\Api\Resultados\EventosEndpoint;
use Baja\Api\Resultados\Programs;
use Baja\Model\Evento;
use Baja\Programa\ProgramaTree;
use PHPUnit\Framework\TestCase;

/**
 * What eventos.php lists: which events, and what it says about each.
 *
 * BACKGROUND FOR SOMEONE NEW TO THIS
 *
 * Every event has a type (evento.tipo): Nacional, Sudeste, Nordeste, Sul,
 * the competitions, or Outro, anything else (a test or side event). The
 * list leaves Outro out for now. It also leaves out events not listed
 * (evento.ativo off), as the results site's archive menu does. Which
 * program's events are asked for in the first place depends on the address
 * and needs the database: tests/Programa/Db/FormulaBesideBajaTest.php.
 *
 * Each entry says what evento.php says in "event" and "status", built by
 * the same code, and links to evento.php for the rest.
 *
 * Everything here is built in memory: Propel objects can be created and
 * filled without a database.
 */
final class EventosShapeTest extends TestCase
{
    private static function programs(): Programs
    {
        return new Programs(
            new ProgramaTree(['BAJA' => null, 'BAJA_SU' => 'BAJA', 'FORMULA' => null]),
            ['BAJA' => 'Baja SAE BRASIL', 'BAJA_SU' => 'Baja Sul', 'FORMULA' => 'Fórmula SAE']
        );
    }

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
            'event' => EventoEndpoint::event($evento, self::programs()),
            'status' => EventoEndpoint::status($evento),
            'url' => '/resultados/evento.php?evt=26BR',
        ]]], EventosEndpoint::shape([$evento], self::programs()));
        $this->assertSame('Nacional', EventoEndpoint::event($evento, self::programs())['type']);
        $this->assertFalse(EventoEndpoint::status($evento)['finished']);
    }

    /**
     * Each event says its program and, in "site", the one at the top whose
     * site lists it. For a regional event the two differ: a consumer that
     * wants "Baja's events" compares "site", not "id".
     */
    public function testEachEventSaysItsProgram(): void
    {
        $program = static fn(string $id): array
            => EventoEndpoint::event(self::evento('26BR', 'Nacional')->setProgramaId($id), self::programs())['program'];

        $this->assertSame(['id' => 'BAJA', 'name' => 'Baja SAE BRASIL', 'site' => 'BAJA'], $program('BAJA'));
        $this->assertSame(['id' => 'BAJA_SU', 'name' => 'Baja Sul', 'site' => 'BAJA'], $program('BAJA_SU'));
        $this->assertSame(['id' => 'FORMULA', 'name' => 'Fórmula SAE', 'site' => 'FORMULA'], $program('FORMULA'));
    }

    public function testNoEvents(): void
    {
        $this->assertSame(['events' => []], EventosEndpoint::shape([], self::programs()));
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
