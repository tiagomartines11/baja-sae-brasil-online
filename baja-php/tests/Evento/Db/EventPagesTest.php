<?php
declare(strict_types=1);

namespace Baja\Tests\Evento\Db;

use Baja\Evento\EventEnding;
use Baja\Evento\EventLocked;
use Baja\Evento\PointsPending;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Rbac\Db\RbacPageTestCase;
use Baja\Tests\Support\WritableTestDatabase;

/**
 * Ending, reopening, copying and deleting an event, and the test events
 * (BAJAAPP-160), through the real pages and commands.
 *
 * The made-up world is RbacDbTestCase's. 96BR, which runs, is a real event with
 * a lap counting (ZZA) and a judged prova (ZZB); 96TT is a test event, made here.
 */
final class EventPagesTest extends RbacPageTestCase
{
    private const TEST = '96TT';
    private const COPY = '96TC';

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeOwn();
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->con->exec("INSERT INTO evento (evento_id, titulo, nome, tipo, ano, menu, ativo, programa_id, teste) VALUES ('96TT', 'Teste 2099', 'Evento para testar', 0, 2099, '[]', 1, 'BAJA', 1)");
        $this->con->exec("INSERT INTO prova (evento_id, prova_id, nome, params) VALUES ('96TT', 'ZZA', 'Enduro', '{\"type\": \"laps\"}')");
    }

    protected function tearDown(): void
    {
        if (getenv('BAJA_TEST_DB') === '1') {
            $this->removeOwn();
        }
        parent::tearDown();
    }

    private function removeOwn(): void
    {
        $codes = "('96BR', '96TT', '96TC')";
        foreach (['contagem_ocorrencia', 'contagem_decisao', 'contagem_fonte', 'contagem_arquivo', 'evento_arquivamento'] as $table) {
            $this->con->exec("DELETE FROM $table WHERE evento_id IN $codes");
        }
        $this->con->exec("DELETE FROM evento WHERE evento_id IN ('96TT', '96TC')");
    }

    /** A form of evento.php, as the page sends it for an event that runs. */
    private static function form(array $changes = []): array
    {
        return $changes + [
            'act' => 'Atualizar', 'titulo' => 'Novo título', 'nome' => 'Novo nome', 'programa' => 'Nacional', 'ano' => '2099', 'carga_horaria' => '12',
            'menu' => '[]', 'programa_id' => 'BAJA', 'data' => '', 'data_inicio' => '', 'data_fim' => '', 'local' => '', 'presidente' => 'Outra pessoa', 'mandato' => '2099',
        ];
    }

    private function save(string $event, array $fields): array
    {
        return $this->submitAs('admin', $event, 'evento.php', ['id' => $event], $fields);
    }

    /** @return array<string, mixed> */
    private function event(string $event): array
    {
        $statement = $this->con->prepare('SELECT * FROM evento WHERE evento_id = ?');
        $statement->execute([$event]);
        return $statement->fetchAll(\PDO::FETCH_ASSOC)[0] ?? [];
    }

    private function lapCount(string $event): void
    {
        $this->con->exec("INSERT INTO contagem_fonte (evento_id, prova_id, nome) VALUES ('$event', 'ZZA', 'Celular')");
        $source = (int) $this->con->lastInsertId();
        $this->con->exec("INSERT INTO contagem_dispositivo (fonte_id, token_hash, criado_em_ms) VALUES ($source, SHA2(UUID(), 256), 1)");
        $phone = (int) $this->con->lastInsertId();
        $this->con->exec("INSERT INTO contagem_passagem (uuid_cliente, fonte_id, dispositivo_id, ts_ms, ts_dispositivo_ms, recebido_em_ms, modo_entrada) VALUES (UUID(), $source, $phone, 1, 1, 1, 'manual')");
        $this->con->exec("INSERT INTO contagem_ocorrencia (evento_id, prova_id, tipo, ts_ms, criado_em_ms) VALUES ('$event', 'ZZA', 'largada', 1, 1)");
        $this->con->exec("INSERT INTO contagem_decisao (evento_id, prova_id, tipo, criado_em_ms) VALUES ('$event', 'ZZA', 'contar', 1)");
        $this->con->exec("INSERT INTO contagem_volta (evento_id, prova_id, equipe_numero, numero_volta, ts_ms) VALUES ('$event', 'ZZA', 1, 1, 1)");
        $this->con->exec("INSERT INTO contagem_arquivo (evento_id, prova_id, arquivado_em_ms, tabela, dados) VALUES ('$event', 'ZZA', 1, 'contagem_passagem', '{}')");
    }

    // --- The menu ---------------------------------------------------------------------------

    /**
     * SITUATION: a link of the menu that is no web page ("javascript:"), in a
     * new event and in one that exists.
     * EXPECTED: nothing is saved. The form says which link, and shows the menu
     * as it was typed. With web addresses and pages of the site it is saved.
     */
    public function testALinkOfTheMenuIsAWebPage(): void
    {
        $before = $this->event('96TT');
        $menu = '[{"Bom": "https://exemplo.invalid/a?b=1"}, {"Ruim": "javascript:alert(1)"}, {"Área": {"Mapa": "mapa.php", "Pior": "mailto:php@exemplo.invalid"}}]';

        $refused = $this->save('96TT', self::form(['menu' => $menu]));
        $this->assertStringContainsString('Corrija: Ruim, Pior.', $refused['body']);
        $this->assertStringContainsString(htmlspecialchars($menu, ENT_QUOTES), $refused['body']);
        $this->assertSame($before, $this->event('96TT'));

        $new = $this->submitAs('admin', '96BR', 'evento.php', ['novo' => 'true'], self::form(['act' => 'Salvar', 'evento_id' => self::COPY, 'menu' => $menu]));
        $this->assertStringContainsString('Corrija: Ruim, Pior.', $new['body']);
        $this->assertSame([], $this->event(self::COPY));

        $right = '[{"Bom": "https://exemplo.invalid/a?b=1"}, {"Área": {"Mapa": "mapa.php", "Fila": "/96BR/fila.php?id=2"}}]';
        $this->assertSame(302, $this->save('96TT', self::form(['menu' => $right]))['status']);
        $this->assertEquals(json_decode($right), json_decode($this->event('96TT')['menu']));
    }

    // --- The awards -------------------------------------------------------------------------

    /**
     * SITUATION: the awards of an event with a team whose name, school and
     * state have characters that mean something in HTML.
     * EXPECTED: on the page and in the PDF they are shown as they were typed,
     * in a category that takes the winner of a resultado and in one filled in
     * by hand. What a formula of the resultado gives is HTML, as always.
     */
    public function testTheAwardsShowATeamsTextAsText(): void
    {
        $this->con->exec("INSERT INTO equipe (evento_id, equipe_id, escola, equipe, estado) VALUES ('96TT', 7, 'Escola <i>A</i> & B', 'Os \"<b>Bons</b>\"', 'S<')");
        $this->con->exec("INSERT INTO input (evento_id, prova_id, equipe_id, dados, vars, pontos) VALUES ('96TT', 'ZZA', 7, '{}', '{}', '{\"PONTOS\": 12}')");
        $columns = json_encode(['pos' => 'PONTOS', 'colunas' => [
            ['header' => 'Equipe', 'val' => 'Equipe'],
            ['header' => 'Nome', 'val' => 'Equipe'],
            ['header' => 'Nota', 'val' => '"<em>12</em>"'],
        ]]);
        $this->con->prepare("INSERT INTO resultado (resultado_id, evento_id, nome, inputs, colunas) VALUES ('96TT_GER', '96TT', 'Geral', '| ZZA |', ?)")->execute([$columns]);
        $categories = json_encode(['categorias' => [
            ['id' => 'a', 'titulo' => 'Campeã', 'modo' => 'result_top', 'resultado_id' => '96TT_GER', 'positions' => [1], 'mostrar' => ['Equipe', 'Nome', 'Escola', 'UF', 'Nota']],
            ['id' => 'b', 'titulo' => 'À mão', 'modo' => 'manual', 'manual_team_ids' => [7], 'mostrar' => ['#', 'Equipe', 'Escola', 'UF']],
        ]]);
        $this->con->prepare("INSERT INTO premiacao (premiacao_id, evento_id, nome, status, categorias) VALUES ('96TT_PRE', '96TT', 'Prêmios', 1, ?)")->execute([$categories]);

        $page = $this->openAs('admin', '96TT', 'premiacao_view.php', ['id' => '96TT_PRE'])['body'];
        $awards = \Baja\Model\PremiacaoQuery::create()->findPk('96TT_PRE');
        $pdf = \Baja\Premiacao\Renderer::renderPdfDocument('Teste', $awards, \Baja\Premiacao\Resolver::resolve($awards));

        [$team, $school, $state] = ['<td>Os &quot;&lt;b&gt;Bons&lt;/b&gt;&quot;</td>', '<td>Escola &lt;i&gt;A&lt;/i&gt; &amp; B</td>', '<td>S&lt;</td>'];
        foreach (['the page' => $page, 'the PDF' => $pdf] as $where => $html) {
            $this->assertStringContainsString("<tr>$team$team$school$state<td><em>12</em></td></tr>", $html, $where);
            $this->assertStringContainsString("<tr><td>7</td>$team$school$state</tr>", $html, $where);
        }
    }

    // --- An event that ended ----------------------------------------------------------------

    public function testAnEndedEventSavesOnlyWhatStaysOpen(): void
    {
        $this->con->exec("UPDATE evento SET finalizado = 1, menu = '[\"96BR_A\",  {\"X\": []}]' WHERE evento_id = '96BR'");
        $before = $this->event('96BR');

        // A whole form, as an old page or a clever visitor would send it.
        $saved = $this->save('96BR', self::form(['finalizado' => '1', 'ativo' => '1', 'certificado' => '1', 'spoilers' => '1']));

        $this->assertSame(302, $saved['status'], $saved['body']);
        $this->assertEquals(['ativo' => 1, 'tem_certificado' => 1, 'presidente' => 'Outra pessoa', 'mandato_presidente' => '2099', 'carga_horaria' => 12] + $before, $this->event('96BR'));

        $page = $this->openAs('admin', '96BR', 'evento.php', ['id' => '96BR'])['body'];
        foreach (['titulo', 'nome', 'programa', 'ano', 'spoilers', 'data', 'data_inicio', 'data_fim', 'local', 'programa_id', 'menu'] as $field) {
            $this->assertMatchesRegularExpression('/name="' . $field . '"[^>]*\bdisabled\b/', $page, $field);
        }
        foreach (['ativo', 'finalizado', 'certificado', 'presidente', 'mandato', 'carga_horaria'] as $field) {
            $this->assertDoesNotMatchRegularExpression('/name="' . $field . '"[^>]*\bdisabled\b/', $page, $field);
        }
    }

    public function testReopeningNeedsAReasonAndIsRecorded(): void
    {
        $this->con->exec("UPDATE evento SET finalizado = 1 WHERE evento_id = '96BR'");
        $before = $this->event('96BR');
        foreach (['' => 'escreva por quê', '   ' => 'escreva por quê', str_repeat('é', 501) => 'até 500 letras'] as $reason => $message) {
            $refused = $this->save('96BR', self::form(['motivo_reabrir' => (string) $reason]));
            $this->assertStringContainsString($message, $refused['body']);
            $this->assertSame($before, $this->event('96BR'));
        }
        $this->assertNull(EventEnding::lastReopening('96BR'));

        $saved = $this->save('96BR', self::form(['motivo_reabrir' => 'Nota <b>errada</b> do #7', 'era_finalizado' => '1']));
        $this->assertSame(302, $saved['status']);
        $this->assertEquals(['finalizado' => 0, 'ativo' => 0, 'presidente' => 'Outra pessoa', 'mandato_presidente' => '2099', 'carga_horaria' => 12, 'tem_certificado' => 0] + $before, $this->event('96BR'), 'the title stays: it was not open in that save');
        $this->assertSame(['zzrbac_admin', 'Nota <b>errada</b> do #7'], [EventEnding::lastReopening('96BR')['username'], EventEnding::lastReopening('96BR')['reason']]);
        $page = $this->openAs('admin', '96BR', 'evento.php', ['id' => '96BR'])['body'];
        $this->assertStringContainsString('por zzrbac_admin: Nota &lt;b&gt;errada&lt;/b&gt; do #7', $page);
    }

    /** The page of somebody else was opened before it ended, or before it was opened again. */
    public function testAFormFromBeforeTheChangeSavesNothing(): void
    {
        $before = $this->event('96BR');
        $this->assertStringContainsString('foi reaberto enquanto', $this->save('96BR', ['act' => 'Atualizar', 'finalizado' => '1', 'era_finalizado' => '1'])['body']);
        $this->assertSame($before, $this->event('96BR'));

        $this->con->exec("UPDATE evento SET finalizado = 1 WHERE evento_id = '96BR'");
        $before = $this->event('96BR');
        $this->assertStringContainsString('foi finalizado enquanto', $this->save('96BR', self::form(['era_finalizado' => '0']))['body']);
        $this->assertSame($before, $this->event('96BR'));
    }

    public function testEndingWaitsForThePointsAndKeepsWhatWasTyped(): void
    {
        $this->con->exec("INSERT INTO recalculo (evento_id, prova_id, pedido, feito) VALUES ('96BR', 'ZZB', 2, 1)");
        $before = $this->event('96BR');
        $refused = $this->save('96BR', self::form(['finalizado' => '1']));
        $this->assertStringContainsString('ainda estão sendo calculados', $refused['body']);
        $this->assertStringContainsString('value="Novo título"', $refused['body']);
        $this->assertSame($before, $this->event('96BR'));

        $this->con->exec("UPDATE recalculo SET feito = 2 WHERE evento_id = '96BR'");
        $this->assertSame(302, $this->save('96BR', self::form(['finalizado' => '1']))['status']);
        $this->assertSame(1, (int) $this->event('96BR')['finalizado']);
    }

    public function testEndingWaitsForTheLapCount(): void
    {
        $other = WritableTestDatabase::separatePdo();
        $other->query("SELECT GET_LOCK('contagem_96BR_ZZA', 0)")->fetchAll();
        $refused = $this->save('96BR', self::form(['finalizado' => '1']));
        $this->assertStringContainsString('a contagem de voltas ainda está gravando', $refused['body']);
        $this->assertSame(0, (int) $this->event('96BR')['finalizado']);
        $other->query("SELECT RELEASE_LOCK('contagem_96BR_ZZA')")->fetchAll();
        $this->assertSame(302, $this->save('96BR', self::form(['finalizado' => '1']))['status']);
    }

    public function testOnlyOurRefusalsHaveWords(): void
    {
        $this->assertSame(EventLocked::MESSAGE, EventEnding::refusal(new \RuntimeException('x', 0, new EventLocked('96BR'))));
        $this->assertNull(EventEnding::refusal(new \RuntimeException('x')));
        $this->assertTrue(is_a(PointsPending::class, \RuntimeException::class, true));
    }

    // --- Test events ------------------------------------------------------------------------

    public function testATestEventIsMadeOnceAndIsNeverTheDefault(): void
    {
        $created = $this->submitAs('admin', '96BR', 'evento.php', ['novo' => 'true'], self::form(['act' => 'Salvar', 'evento_id' => self::COPY, 'teste' => '1']));
        $this->assertSame(302, $created['status'], $created['body']);
        $this->assertSame(1, (int) $this->event(self::COPY)['teste']);

        $saved = $this->save(self::COPY, self::form(['teste' => '0', 'em_andamento' => '1', 'titulo' => 'Mudado']));
        $this->assertStringContainsString('padrao=recusado', $saved['location']);
        $this->assertEquals([1, 0, 'Mudado'], [$this->event(self::COPY)['teste'], $this->event(self::COPY)['em_andamento'], $this->event(self::COPY)['titulo']]);

        $page = $this->openAs('admin', '96BR', 'evento.php', ['id' => self::COPY, 'padrao' => 'recusado'])['body'];
        $this->assertStringContainsString('um evento de teste não pode ser o padrão', $page);
        $this->assertStringNotContainsString('name="teste"', $page);
        $this->assertSame(1, substr_count($page, 'class="evento-de-teste"'), 'the mark, also when the address is of another event');
        $this->assertStringContainsString('name="teste"', $this->openAs('admin', '96BR', 'evento.php', ['novo' => 'true'])['body']);
        $this->assertStringNotContainsString('class="evento-de-teste"', $this->openAs('admin', '96BR', 'evento.php', ['id' => '96BR'])['body']);
        $this->assertStringContainsString('(teste)', $this->openAs('admin', '96BR', 'admin_eventos.php')['body']);
    }

    public function testATestEventIsDeletedWithItsLapCountAlsoAfterItEnded(): void
    {
        $this->lapCount(self::TEST);
        $this->con->exec("UPDATE evento SET finalizado = 1 WHERE evento_id = '96TT'");
        $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova(self::TEST, 'ZZA'));

        $deleted = $this->save(self::TEST, ['act' => 'Deletar Evento']);

        $this->assertSame('admin_eventos.php', $deleted['location'], $deleted['body']);
        $this->assertSame([], $this->event(self::TEST));
        foreach (['prova', 'contagem_fonte', 'contagem_ocorrencia', 'contagem_decisao', 'contagem_volta', 'contagem_arquivo'] as $table) {
            $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM $table WHERE evento_id = '96TT'"), $table);
        }
        $this->assertNotNull($this->grantRows('joana')[0]['revoked_at']);
    }

    public function testARealEventIsNotDeletedOnThePage(): void
    {
        $this->assertStringNotContainsString('Deletar Evento', $this->openAs('admin', '96BR', 'evento.php', ['id' => '96BR'])['body']);
        $refused = $this->save('96BR', ['act' => 'Deletar Evento']);
        $this->assertStringContainsString('Só um evento de teste pode ser apagado aqui', $refused['body']);
        $this->assertNotSame([], $this->event('96BR'));
    }

    // --- Copies -----------------------------------------------------------------------------

    private function clone(array $fields): array
    {
        return $this->submitAs('admin', '96BR', 'clonar_evento.php', [], $fields + ['ref_evento_id' => '96BR', 'novo_evento_id' => self::COPY]);
    }

    public function testACloneForTestingBringsTheScoresAndNoLaps(): void
    {
        $this->con->exec("UPDATE prova SET status = 1, totals = '{\"n\": 3}', params = '{\"type\": \"laps\", \"contagem\": {\"janela_ms\": 5000}}' WHERE evento_id = '96BR' AND prova_id = 'ZZA'");
        $this->con->exec("INSERT INTO equipe (evento_id, equipe_id, escola, equipe, presente) VALUES ('96BR', 7, 'Escola', 'Sete', 0)");
        $this->con->exec("INSERT INTO input (evento_id, prova_id, equipe_id, dados, vars, pontos, versao) VALUES ('96BR', 'ZZB', 7, '{\"T\": 1.5}', '{\"V\": 2}', '{\"P\": 3}', 4)");
        $this->con->exec("INSERT INTO tournament (evento_id, prova_id, match_id, round, equipe1_id, winner) VALUES ('96BR', 'ZZB', 1, 'F', '7', 7)");
        $this->con->exec("INSERT INTO resultado (resultado_id, evento_id, nome, colunas) VALUES ('96BR_FIN', '96BR', 'Final', '[]')");
        $this->con->exec("INSERT INTO premiacao (premiacao_id, evento_id, nome, categorias) VALUES ('96BR_PRE', '96BR', 'Prêmios', '{\"categorias\": [{\"resultado_id\": \"96BR_FIN\"}]}')");
        $this->con->exec("UPDATE evento SET finalizado = 1 WHERE evento_id = '96BR'");
        $this->lapCount('96BR');

        $cloned = $this->clone(['teste' => '1', 'copia_notas' => '1']);

        $this->assertSame('evento.php?id=96TC', $cloned['location'], $cloned['body']);
        $this->assertEquals([1, 0], [$this->event(self::COPY)['teste'], $this->event(self::COPY)['finalizado']]);
        foreach (['equipe', 'input', 'tournament'] as $table) {
            $rows = fn(string $event): array => array_map(static fn(array $row): array => ['evento_id' => ''] + $row, $this->con->query("SELECT * FROM $table WHERE evento_id = '$event'")->fetchAll(\PDO::FETCH_ASSOC));
            $this->assertNotSame([], $rows('96BR'));
            $this->assertSame($rows('96BR'), $rows(self::COPY), $table);
        }
        $this->assertSame('96TC_FIN', $this->value("SELECT JSON_UNQUOTE(categorias -> '$.categorias[0].resultado_id') FROM premiacao WHERE premiacao_id = '96TC_PRE'"));
        $this->assertSame('1|3|5000|desligada', $this->value("SELECT CONCAT_WS('|', status, totals ->> '$.n', params ->> '$.contagem.janela_ms', params ->> '$.contagem.modo_publicacao') FROM prova WHERE evento_id = '96TC' AND prova_id = 'ZZA'"));
        foreach (['contagem_fonte', 'contagem_ocorrencia', 'contagem_decisao', 'contagem_volta'] as $table) {
            $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM $table WHERE evento_id = '96TC'"), $table);
        }
    }

    public function testARealCloneIsAsBeforeAndNeverHasScores(): void
    {
        $this->assertStringContainsString('Só um evento de teste pode copiar', $this->clone(['copia_notas' => '1'])['body']);
        $this->assertSame([], $this->event(self::COPY));

        $this->con->exec("INSERT INTO equipe (evento_id, equipe_id, escola, equipe) VALUES ('96BR', 7, 'Escola', 'Sete')");
        $this->con->exec("UPDATE prova SET status = 1 WHERE evento_id = '96BR'");
        $this->clone(['clone_provas' => '1']);
        $this->assertSame(0, (int) $this->event(self::COPY)['teste']);
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM equipe WHERE evento_id = '96TC'"));
        $this->assertSame(0, (int) $this->value("SELECT SUM(status) FROM prova WHERE evento_id = '96TC'"));
    }

    // --- The commands -----------------------------------------------------------------------

    /** @return array{int, string} the exit code and everything it said */
    private static function command(string $script, array $arguments, string $typed = ''): array
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . "/scripts/$script", ...$arguments], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes);
        fwrite($pipes[0], $typed);
        fclose($pipes[0]);
        $said = (string) stream_get_contents($pipes[1]);
        return [proc_close($process), $said];
    }

    public function testMarkingTheEventsOfBefore(): void
    {
        $marked = fn(): array => $this->con->query("SELECT evento_id FROM evento WHERE teste = 1 AND evento_id LIKE '96%' ORDER BY 1")->fetchAll(\PDO::FETCH_COLUMN);
        [$code, $said] = self::command('marcar-eventos-teste.php', ['96SE']);
        $this->assertSame([0, ['96TT']], [$code, $marked()], $said);
        $this->assertStringContainsString('to mark', $said);

        $this->con->exec("INSERT INTO evento (evento_id, titulo, nome, ano, programa_id, em_andamento) VALUES ('96TC', 'Padrão', 'Padrão', 1990, 'AERO', 1)");
        $this->assertSame(1, self::command('marcar-eventos-teste.php', ['--apply', '96SE', '96TC'])[0]);
        $this->assertSame(1, self::command('marcar-eventos-teste.php', ['--apply', '96SE', '96ZZ'])[0]);
        $this->assertSame(2, self::command('marcar-eventos-teste.php', ['--unset', '96SE'])[0]);
        $this->assertSame(['96TT'], $marked(), 'all or none');

        // Also one that ended.
        $this->con->exec("UPDATE evento SET finalizado = 1 WHERE evento_id = '96SE'");
        $this->assertSame(0, self::command('marcar-eventos-teste.php', ['--apply', '96SE'])[0]);
        $this->assertSame(['96SE', '96TT'], $marked());
        $this->assertStringContainsString('already', self::command('marcar-eventos-teste.php', ['--apply', '96SE'])[1]);
    }

    public function testDeletingARealEventByCommand(): void
    {
        $this->lapCount('96BR');
        $this->con->exec("UPDATE evento SET finalizado = 1 WHERE evento_id = '96BR'");
        $this->user('admin');

        [$code, $said] = self::command('apagar-evento.php', ['96BR']);
        $this->assertSame(0, $code, $said);
        $this->assertMatchesRegularExpression('/ 1  contagem_passagem/', $said);
        $this->assertMatchesRegularExpression('/ 2  prova/', $said);
        $this->assertSame(2, self::command('apagar-evento.php', ['--apply', '96BR'], "96BR\n")[0], 'without who');
        $this->assertSame(1, self::command('apagar-evento.php', ['--apply', '--user=zzrbac_ninguem', '96BR'], "96BR\n")[0]);
        $this->assertSame(1, self::command('apagar-evento.php', ['--apply', '--user=zzrbac_admin', '96BR'], "96br\n")[0]);
        $this->assertNotSame([], $this->event('96BR'));

        [$code, $said] = self::command('apagar-evento.php', ['--apply', '--user=zzrbac_admin', '96BR'], "96BR\n");
        $this->assertSame(0, $code, $said);
        $this->assertSame([], $this->event('96BR'));
        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM contagem_arquivo WHERE evento_id = '96BR'"), 'what was put away stays');
        $this->assertSame('evento.delete', $this->auditRows()[0]['action']);
    }
}
