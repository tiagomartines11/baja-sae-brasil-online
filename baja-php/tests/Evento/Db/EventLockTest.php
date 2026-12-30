<?php
declare(strict_types=1);

namespace Baja\Tests\Evento\Db;

use Baja\Configuracao\ConfigKind;
use Baja\Configuracao\ConfigSaver;
use Baja\Configuracao\ConfigStore;
use Baja\Configuracao\Draft;
use Baja\Contagem\Access\CounterLinks;
use Baja\Contagem\Access\PitLoggers;
use Baja\Contagem\Engine\Data\Decision;
use Baja\Contagem\Engine\Data\Ocorrencia;
use Baja\Contagem\Review\TotalsImport;
use Baja\Contagem\Service\ClassificationWriter;
use Baja\Contagem\Service\RaceReset;
use Baja\Contagem\Sync\DeviceTokens;
use Baja\Equipes\Cars;
use Baja\Equipes\Records;
use Baja\Evento\EventLock;
use Baja\Evento\EventLocked;
use Baja\Evento\PointsPending;
use Baja\Fila\Actor;
use Baja\Fila\QueueSettings;
use Baja\Fila\QueueService;
use Baja\Model\EquipeQuery;
use Baja\Model\EventoQuery;
use Baja\Model\Input;
use Baja\Model\InputQuery;
use Baja\Model\Premiacao;
use Baja\Model\Prova;
use Baja\Model\ProvaQuery;
use Baja\Model\Resultado;
use Baja\Model\Timer;
use Baja\Model\Tournament;
use Baja\Notas\Recalculations;
use Baja\Notas\ScoreRows;
use Baja\Notas\ScoreSaver;
use Baja\Tests\Contagem\Db\DbTestCase;
use Baja\Tests\Support\WritableTestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Propel;
use Throwable;

/**
 * After an event ends, nothing in it changes (Baja\Evento\EventLock,
 * BAJAAPP-160).
 *
 * Every way of writing to an event is tried twice, on the same made-up event:
 * after the end, when it must be refused and leave EVERY table of the event
 * as it was, and while the event runs, when it must change something. The
 * second half is what proves that the first one tried anything.
 *
 * tests/Unit/Evento/WritersListTest.php finds a new writer that is not here.
 */
final class EventLockTest extends DbTestCase
{
    private const USER = self::USER_PREFIX . 'trava';
    private const NOR = 'ZZN';

    protected function setUp(): void
    {
        parent::setUp();
        $this->startRace($this->at(0));
        $this->recordCountedPass(self::CAR_A, $this->at(100));
        $this->recordCountedPass(self::CAR_A, $this->at(300));

        $prova = new Prova();
        $prova->setEventoId(self::EVENTO_ID);
        $prova->setProvaId(self::NOR);
        $prova->setNome('Prova comum');
        $prova->setParams((object) ['inputs' => [(object) ['code' => 'T', 'name' => 'Tempo', 'type' => 'number']]]);
        $prova->save();
        $event = self::EVENTO_ID;
        $this->executeSql("INSERT INTO input (evento_id, prova_id, equipe_id, dados, versao) VALUES (?, ?, ?, '{\"T\": 5}', 1)", [$event, self::NOR, self::CAR_B]);
        $this->executeSql("INSERT INTO resultado (resultado_id, evento_id, nome, colunas) VALUES (?, ?, 'Geral', '[]')", [$event . '_ZZG', $event]);
        $this->executeSql("INSERT INTO fila (evento_id, fila_id, nome, status) VALUES (?, 1, 'Fila', 1)", [$event]);
        $this->newRequest();
    }

    protected function tearDown(): void
    {
        if (getenv('BAJA_TEST_DB') === '1') {
            foreach (['fila_historico', 'senha', 'fila', 'timer', 'tournament', 'equipe_historico', 'config_historico'] as $table) {
                $where = $table === 'equipe_historico' ? "registro_id LIKE CONCAT(?, '%')" : 'evento_id = ?';
                $this->tryToClean("DELETE FROM $table WHERE $where");
            }
        }
        parent::tearDown();
    }

    private function tryToClean(string $sql): void
    {
        try {
            $this->executeSql($sql, [self::EVENTO_ID]);
        } catch (Throwable) {
            // no such column: the row goes with the event
        }
    }

    /** @return array<string, array{callable(self): mixed}> */
    public static function writers(): array
    {
        $event = self::EVENTO_ID;
        $laps = self::PROVA_ID;
        $nor = self::NOR;
        $actor = static fn(): Actor => new Actor(null, self::USER);
        $prova = static fn(string $id): Prova => ProvaQuery::create()->findPk([$event, $id]);
        $draft = static fn(ConfigKind $kind, string $id, string $name, string $json, array $provas = []): Draft
            => new Draft($kind, $event, $id, $name, $provas, $json);

        return [
            'a judge saves a score' => [static fn() => (new ScoreSaver($prova($nor), self::USER))->save(self::CAR_A, ['T' => '7'])],
            'a judge changes a score' => [static fn() => (new ScoreSaver($prova($nor), self::USER))->save(self::CAR_B, ['T' => '7'], 1)],
            'a judge deletes a score' => [static fn() => (new ScoreSaver($prova($nor), self::USER))->clear(self::CAR_B)],
            'all scores deleted' => [static fn() => ScoreRows::deleteAll($event, $nor)],
            'points asked for' => [static fn() => Recalculations::request($event, $nor)],
            'points worked out' => [static fn() => Recalculations::runAndWait($event, $nor)],
            'a score saved by Propel' => [static function () use ($event, $nor): void {
                $input = new Input();
                $input->setEventoId($event);
                $input->setProvaId($nor);
                $input->setEquipeId(self::CAR_C);
                $input->setDados((object) ['T' => 1]);
                $input->save();
            }],
            'a score deleted by Propel' => [static fn() => InputQuery::create()->findPk([$event, $nor, self::CAR_B])->delete()],
            'a car changed by Propel' => [static fn() => EquipeQuery::create()->findPk([$event, self::CAR_A])->setEquipe('Outro')->save()],
            'a prova changed' => [static fn() => $prova($nor)->setNome('Outra')->save()],
            'a prova deleted' => [static fn() => $prova($nor)->delete()],
            'a result created' => [static function () use ($event): void {
                $row = new Resultado();
                $row->setResultadoId($event . '_ZZH');
                $row->setEventoId($event);
                $row->setNome('Novo');
                $row->save();
            }],
            'an award created' => [static function () use ($event): void {
                $row = new Premiacao();
                $row->setPremiacaoId($event . '_ZZP');
                $row->setEventoId($event);
                $row->setNome('Prêmio');
                $row->save();
            }],
            'a bracket match created' => [static function () use ($event, $nor): void {
                $row = new Tournament();
                $row->setEventoId($event);
                $row->setProvaId($nor);
                $row->setMatchId(1);
                $row->setRound(1);
                $row->save();
            }],
            'a timer created' => [static function () use ($event): void {
                $row = new Timer();
                $row->setEventoId($event);
                $row->setTimerId(1);
                $row->generateAccessKey();
                $row->generateViewKey();
                $row->save();
            }],
            'a config saved' => [static function () use ($event, $nor, $draft): void {
                $stored = ConfigStore::read(ConfigKind::Prova, $event, $nor);
                (new ConfigSaver(self::USER))->save($draft(ConfigKind::Prova, $nor, 'Prova mudada', $stored->config->json->text), $stored->version);
            }],
            'the menu saved' => [static function () use ($event, $draft): void {
                $stored = ConfigStore::read(ConfigKind::Menu, $event, $event);
                ConfigStore::write($draft(ConfigKind::Menu, $event, $stored->config->name, '[]'), null);
            }],
            'a backup kept' => [static fn() => ConfigSaver::changeBackups(ConfigKind::Prova, $event, $nor, static fn($backups) => $backups->push('{"a": 1}'))],
            'a car added' => [static fn() => Cars::add($event, [self::car('Novo') + ['number' => 77]], self::USER)],
            'a car changed' => [static function () use ($event): void {
                $stored = Cars::find($event, self::CAR_A);
                Cars::save($event, self::CAR_A, ['name' => 'Mudado'] + $stored, Records::version($stored), self::USER);
            }],
            'a queue created' => [static fn() => QueueSettings::forRequest()->create($event, ['name' => 'Outra'] + QueueSettings::defaults(), $actor())],
            'a queue number taken' => [static fn() => QueueService::forRequest()->take($event, 1, self::CAR_A, [], $actor())],
            'race control' => [static fn(self $test) => $test->service->withLock(fn() => $test->service->recordOcorrencia(Ocorrencia::ENCERRAMENTO, $test->at(900), null, self::USER))],
            'a decision stored' => [static fn(self $test) => $test->service->storeDecision(Decision::excluirFonte(0, (int) $test->fontes[0]->getFonteId(), null, null), self::USER, null)],
            'the laps rebuilt' => [static function (self $test): void {
                $test->executeSqlAround('UPDATE contagem_volta SET fontes = 9 WHERE evento_id = ?');
                $test->service->rebuildLaps();
            }],
            'everything published again' => [static function (self $test): void {
                $test->executeSqlAround("UPDATE input SET dados = JSON_SET(dados, '$.VOLTAS', 55) WHERE evento_id = ? AND prova_id = 'ZZL'");
                $test->service->republishAll();
            }],
            'the race wiped' => [static fn() => (new RaceReset($prova($laps)))->archiveAndDeleteRawData(self::USER)],
            'a counting source changed' => [static fn(self $test) => $test->fontes[0]->setNome('Outra')->save()],
            'a phone registered' => [static fn(self $test) => DeviceTokens::issue($test->fontes[0], self::USER, 'telefone')],
            'phones revoked' => [static function (self $test): void {
                $test->executeSqlAround("UPDATE contagem_dispositivo d JOIN contagem_fonte f ON f.fonte_id = d.fonte_id SET d.usuario = 'alguem', d.revogado_em_ms = NULL WHERE f.evento_id = ?");
                foreach ($test->fontes as $source) {
                    DeviceTokens::revokeForUserOnSource($source, 'alguem');
                }
            }],
            'cars marked as classified' => [static function (self $test) use ($prova, $laps): void {
                $test->executeSqlAround("UPDATE prova SET params = JSON_MERGE_PATCH(params, '{\"contagem\": {\"campo_classificacao\": \"APTO\"}}') WHERE evento_id = ? AND prova_id = 'ZZL'");
                ClassificationWriter::markAllPresent($prova($laps), self::USER);
            }],
        ];
    }

    /** What the test itself breaks first, so that there is something to repair: around the lock. */
    public function executeSqlAround(string $sql): void
    {
        $this->executeSql($sql, [self::EVENTO_ID]);
        $this->newRequest();
        $this->before = $this->everything();
    }

    /** @var array<string, string>|null */
    private ?array $before = null;

    #[DataProvider('writers')]
    public function testRefusedAfterTheEndAndNothingChanged(callable $write): void
    {
        $this->end();
        $this->before = $this->everything();
        $this->attempt($write);
        $after = $this->everything();
        foreach ($this->before as $table => $rows) {
            $this->assertSame($rows, $after[$table], "the table $table");
        }
    }

    #[DataProvider('writers')]
    public function testTheSameThingWorksWhileTheEventRuns(callable $write): void
    {
        $this->before = $this->everything();
        $error = $this->attempt($write);
        $this->assertNull($error, (string) $error);
        $this->assertNotSame($this->before, $this->everything(), 'it changed something');
    }

    public function testItWorksAgainAfterReopening(): void
    {
        $this->end();
        $save = fn() => (new ScoreSaver(ProvaQuery::create()->findPk([self::EVENTO_ID, self::NOR]), self::USER))->save(self::CAR_A, ['T' => '7'])->status;
        $this->assertSame('event_ended', $save());
        EventoQuery::create()->findPk(self::EVENTO_ID)->setFinalizado(false)->save();
        $this->assertSame('saved', $save());
    }

    /** @return array<string, array{callable(\Baja\Model\Evento): mixed}> */
    public static function lockedFields(): array
    {
        return [
            'name' => [static fn($event) => $event->setNome('Outro')],
            'title' => [static fn($event) => $event->setTitulo('Outro')],
            'type' => [static fn($event) => $event->setTipo('Sul')],
            'year' => [static fn($event) => $event->setAno(2055)],
            'menu' => [static fn($event) => $event->setMenu([1])],
            'date' => [static fn($event) => $event->setData('hoje')],
            'first day' => [static fn($event) => $event->setDataInicio('2001-01-01')],
            'last day' => [static fn($event) => $event->setDataFim('2001-01-02')],
            'place' => [static fn($event) => $event->setLocal('Lua')],
            'president' => [static fn($event) => $event->setPresidente('Alguém')],
            'spoilers' => [static fn($event) => $event->setSpoilers(!$event->getSpoilers())],
        ];
    }

    #[DataProvider('lockedFields')]
    public function testTheEventsOwnDetailsAreLocked(callable $change): void
    {
        $this->end();
        $before = $this->everything();
        $event = EventoQuery::create()->findPk(self::EVENTO_ID);
        $change($event);
        // Not even together with reopening it.
        $event->setFinalizado(false);
        try {
            $event->save();
            $this->fail('it was saved');
        } catch (EventLocked) {
            $this->assertSame($before, $this->everything());
        }
    }

    public function testWhatOnlyListsAndCertificatesReadStaysOpen(): void
    {
        $this->end();
        $event = EventoQuery::create()->findPk(self::EVENTO_ID);
        $event->setAtivo(!$event->getAtivo());
        $event->setTemCertificado(!$event->getTemCertificado());
        $event->setMandatoPresidente('2001-2002');
        $event->setCargaHoraria(12);
        $this->assertSame(1, $event->save());
    }

    public function testAnEventWithPointsStillToWorkOutDoesNotEnd(): void
    {
        Recalculations::request(self::EVENTO_ID, self::NOR);
        $event = EventoQuery::create()->findPk(self::EVENTO_ID);
        try {
            $event->setFinalizado(true)->save();
            $this->fail('it ended');
        } catch (PointsPending $pending) {
            $this->assertSame(['Prova comum'], $pending->provas);
        }
        $this->assertFalse(EventLock::isLocked(self::EVENTO_ID));

        Recalculations::run(self::EVENTO_ID, self::NOR);
        EventoQuery::create()->findPk(self::EVENTO_ID)->setFinalizado(true)->save();
        $this->assertTrue(EventLock::isLocked(self::EVENTO_ID));
    }

    /** Somebody is half way through a write: the end waits, so the write is never after it. */
    public function testEndingWaitsForWhoeverIsWriting(): void
    {
        $other = WritableTestDatabase::separatePdo();
        $other->beginTransaction();
        $held = $other->prepare('SELECT finalizado FROM evento WHERE evento_id = ? FOR SHARE');
        $held->execute([self::EVENTO_ID]);
        $held->fetchAll();

        // Another writer is not kept waiting by the first one.
        $con = Propel::getWriteConnection('resultados');
        $con->exec('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $con->transaction(static fn() => EventLock::hold(self::EVENTO_ID));
            try {
                EventoQuery::create()->findPk(self::EVENTO_ID)->setFinalizado(true)->save();
                $this->fail('it ended in the middle of a write');
            } catch (Throwable $error) {
                $this->assertStringContainsString('1205', self::allMessages($error), 'it waited');
            }
        } finally {
            $con->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $other->rollBack();
        }
        EventoQuery::create()->findPk(self::EVENTO_ID)->setFinalizado(true)->save();
        $this->assertTrue(EventLock::isLocked(self::EVENTO_ID));
    }

    private static function allMessages(Throwable $error): string
    {
        return $error->getMessage() . ($error->getPrevious() === null ? '' : ' ' . self::allMessages($error->getPrevious()));
    }

    /** @return array<string, mixed> */
    private static function car(string $name): array
    {
        return ['name' => $name, 'short_name' => $name, 'school' => 'Escola', 'short_school' => 'Escola', 'city' => '', 'state' => null, 'present' => true, 'team_id' => null];
    }

    /** Straight in the database: how it ended is not what is being tested. */
    private function end(): void
    {
        $this->executeSql('UPDATE evento SET finalizado = 1 WHERE evento_id = ?', [self::EVENTO_ID]);
        $this->newRequest();
    }

    /** Runs it as one request. A refusal may be an exception or an answer, as each writer gives it. */
    private function attempt(callable $write): ?Throwable
    {
        $this->newRequest();
        try {
            $write($this);
            return null;
        } catch (Throwable $error) {
            return $error;
        } finally {
            $this->newRequest();
        }
    }

    /** @return array<string, string> every row the event has in every locked table, and its own */
    private function everything(): array
    {
        $rows = [];
        foreach ([...EventLock::TABLES, 'evento'] as $table) {
            $bySource = in_array($table, ['contagem_fonte_usuario', 'contagem_dispositivo', 'contagem_passagem', 'contagem_total'], true);
            $where = $bySource ? 'fonte_id IN (SELECT fonte_id FROM contagem_fonte WHERE evento_id = ?)' : 'evento_id = ?';
            $statement = Propel::getWriteConnection('resultados')->prepare("SELECT * FROM $table WHERE $where");
            $statement->execute([self::EVENTO_ID]);
            $found = array_map(static fn(array $row): string => (string) json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE), $statement->fetchAll(\PDO::FETCH_ASSOC));
            sort($found);
            $rows[$table] = implode("\n", $found);
        }
        return $rows;
    }
}
