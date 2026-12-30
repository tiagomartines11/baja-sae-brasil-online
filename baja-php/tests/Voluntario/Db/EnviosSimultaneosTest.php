<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use PHPUnit\Framework\Attributes\Group;

/**
 * The day sign-up opens: many people at the same instant (BAJAAPP-119).
 *
 * Each visitor is served by one of several processes, as on the server, each
 * with a connection of its own. A visit is what a new volunteer does: signs
 * in for the first time, asks to be a volunteer, saves a draft of the
 * sign-up, and signs up for the event.
 *
 * They all write at the end of the same tables, and MySQL used to cancel
 * some of them (a deadlock: see BancoTest). Whoever it happened to got an
 * "Erro interno". Now everybody gets through, and nothing is written twice.
 */
#[Group('voluntarios')]
final class EnviosSimultaneosTest extends InscricaoDbTestCase
{
    /** @param list<int[]> $visitas for each process, the forum accounts of its visitors. @return array<string, int> how each visit ended => how many */
    private function aoMesmoTempo(array $visitas): array
    {
        $respostas = json_encode([self::cartoes(), self::respostas()], JSON_THROW_ON_ERROR);
        $comeca = (string) (microtime(true) + 1); // Time for all of them to be ready.
        $processos = [];
        foreach ($visitas as $contas) {
            $canos = [];
            $processo = proc_open([PHP_BINARY, __DIR__ . '/Support/visita-completa.php', $comeca, (string) $this->campanha, ...array_map(strval(...), $contas)], [['pipe', 'r'], ['pipe', 'w'], STDERR], $canos);
            $this->assertIsResource($processo);
            fwrite($canos[0], $respostas);
            fclose($canos[0]);
            $processos[] = [$processo, $canos[1]];
        }
        $fim = [];
        foreach ($processos as [$processo, $cano]) {
            $fim = [...$fim, ...explode("\n", trim((string) stream_get_contents($cano)))];
            fclose($cano);
            proc_close($processo);
        }
        return array_count_values($fim);
    }

    /** Checks that each of these is there once for each of $pessoas people. */
    private function assertUmDeCada(int $pessoas): void
    {
        $gente = "pessoa_id IN (SELECT pessoa_id FROM pessoa WHERE nome LIKE 'Gente Jf%')";
        foreach ([
            'pessoa' => $gente, 'pessoa_formacao' => $gente, 'pessoa_relacao_equipe' => "$gente AND substituida_em IS NULL", 'voluntario_cadastro' => "$gente AND estado = 'em_analise'", 'voluntario_inscricao' => "$gente AND estado = 'enviada'",
            'voluntario_candidatura' => "inscricao_id IN (SELECT inscricao_id FROM voluntario_inscricao WHERE $gente)",
            'voluntario_disponibilidade' => "candidatura_id IN (SELECT candidatura_id FROM voluntario_candidatura JOIN voluntario_inscricao USING (inscricao_id) WHERE $gente)",
        ] as $tabela => $onde) {
            $this->assertSame($pessoas, $this->quantas($tabela, $onde), $tabela);
        }
        $this->assertSame(0, $this->quantas('voluntario_envio', "estado = 'rascunho'"), 'the drafts are gone');
    }

    /** Eight processes with four visitors each. */
    public function testManyPeople(): void
    {
        $this->assertSame(['ok' => 32], $this->aoMesmoTempo(array_chunk(range(950001, 950032), 4)));
        $this->assertUmDeCada(32);
    }

    /** One person who opened the page in six tabs and pressed the button in all of them. They are still one person, with one of everything. */
    public function testTheSamePersonInSeveralTabs(): void
    {
        $this->assertSame(['ok' => 6], $this->aoMesmoTempo(array_fill(0, 6, [950001])));
        $this->assertUmDeCada(1);
    }
}
