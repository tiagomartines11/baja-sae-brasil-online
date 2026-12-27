<?php
declare(strict_types=1);

namespace Robos\Testes;

use Baja\Model\UserQuery;
use Baja\Pessoa\Recusado;
use Robos\Limpeza;
use Robos\Regras;
use Robos\Robo;
use Robos\Selecao;

/**
 * The selection made by the HR robots, on a small scale: twelve robots signed
 * up, one without an approved registration, one with only an afternoon free.
 *
 * What is asked here:
 *   - does a selection without mistakes pass every check?
 *   - when the system breaks a rule about places, is it noticed?
 *   - does cleaning also take away everything a selection leaves?
 */
final class SelecaoTest extends ComBanco
{
    private const NOMES = ['Um', 'Dois', 'Três', 'Quatro', 'Cinco', 'Seis', 'Sete', 'Oito', 'Nove', 'Dez', 'Onze', 'Doze'];
    /** @var array<string, string> the database before the robots */
    private array $antes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->antes = $this->fotografia();
        $this->preparo()->fazer(['pessoas' => []] + self::plano(), $this->quemRoda);
        foreach (self::NOMES as $i => $nome) {
            $n = $i + 1;
            $conta = sprintf('robo-%03d', $n);
            $pessoa = $this->voluntario($conta, "$conta@robos.invalid", "Robô $nome");
            $n === 11 || $this->aprovar($pessoa);
            $this->inscrever($pessoa, Robo::EVENTO, $n === 12 ? ['13:00', '17:30'] : ['08:00', '18:00'], 4);
        }
        $this->banco->executar("UPDATE voluntario_email SET estado = 'enviado'");
    }

    public function testAWholeSelectionPassesEveryCheckAndCleaningTakesItAllAway(): void
    {
        $selecao = $this->selecao();

        $r = $selecao->passo('escolher');
        self::assertSame([], self::erradas($r));
        self::assertSame('inscrito', $this->leriam('robo-011'), 'nobody may read a result yet');
        self::assertSame('lista_de_espera', $r['estados']['robo-011'], 'without an approved registration there is only the waitlist');
        self::assertContains('recusado', $r['estados']);

        $r = $selecao->passo('publicar');
        self::assertSame([], self::erradas($r));
        $comVaga = array_keys($r['estados'], 'selecionado', true);
        self::assertNotSame([], $comVaga);
        self::assertSame('selecionado', $this->leriam($comVaga[0]));

        // Somebody leaves, as on their own page. Their place is somebody else's now.
        $this->s->inscricoes->cancelar($this->s->campanhas->id(Robo::EVENTO), $this->pessoaDe($comVaga[0]));
        $r = $selecao->passo('chamar');
        self::assertSame([], self::erradas($r));
        self::assertSame('desistiu', $r['estados'][$comVaga[0]]);
        self::assertNotSame([], array_diff(array_keys($r['estados'], 'selecionado', true), $comVaga), 'somebody was called');
        foreach (['ultimo_lugar', 'rodada_cheia'] as $regra) {
            self::assertContains($regra, array_column($r['checagens'], 'regra'), "$regra was never tried");
        }

        $this->banco->executar("UPDATE voluntario_email SET estado = 'enviado'");
        self::assertSame([], $this->quebradas());

        (new Limpeza($this->banco))->apagar();
        $depois = $this->fotografia();
        $antes = $this->antes;
        unset($antes['baja_resultados.role_audit'], $depois['baja_resultados.role_audit']);
        self::assertSame($antes, $depois);
    }

    /** Two calls for one place, and both worked: that is what this check is for. */
    public function testNoticesWhenTheLastPlaceIsGivenTwice(): void
    {
        $selecao = new Selecao($this->s, static fn(array $chamadas): array => [true, true]);
        $selecao->passo('escolher');
        $selecao->passo('publicar');
        self::assertContains('ultimo_lugar', array_column(self::erradas($selecao->passo('chamar')), 'regra'));
    }

    /**
     * Breaks ONE thing at a time, as a defect of the system would. The rule
     * about it must complain, and only that one. Each defect is undone before
     * the next.
     */
    public function testNoticesEveryBrokenRuleAboutPlaces(): void
    {
        $selecao = $this->selecao();
        $selecao->passo('escolher');
        $selecao->passo('publicar');
        $this->banco->executar("UPDATE voluntario_email SET estado = 'enviado'");
        self::assertSame([], $this->quebradas());

        $a = $this->banco->linha('SELECT a.*, i.pessoa_id, t.atividade_catalogo_id FROM voluntario_alocacao a JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id)
            JOIN voluntario_demanda_atividade l USING (demanda_id) JOIN voluntario_atividade t USING (atividade_id) WHERE a.encerrada_em IS NULL ORDER BY t.atividade_catalogo_id DESC LIMIT 1');
        [$cand, $linha, $pessoa, $rh] = [(int) $a['candidatura_id'], (int) $a['demanda_id'], (int) $a['pessoa_id'], (int) $a['autor_id']];
        $espera = (int) $this->banco->valor("SELECT candidatura_id FROM voluntario_candidatura WHERE estado = 'lista_de_espera' LIMIT 1");
        // The restriction is about the activity above: what is under it counts too.
        $restrita = (int) ($this->banco->valor('SELECT parent_id FROM atividade_catalogo WHERE atividade_catalogo_id = ?', [$a['atividade_catalogo_id']]) ?? $a['atividade_catalogo_id']);
        $avaliacao = "(SELECT avaliacao_id FROM pessoa_relacao_avaliacao JOIN pessoa_relacao_equipe USING (relacao_id) WHERE pessoa_id = $pessoa)";
        $juiz = "(SELECT cargo_id FROM cargo WHERE codigo = 'juiz' AND programa_id = '" . Robo::PROGRAMA . "')";
        $mudou = "INSERT INTO voluntario_candidatura_mudanca (candidatura_id, de, para, origem, autor_id, criado_em) VALUES ($cand, 'selecionado', 'lista_de_espera', 'selecao', $rh, NOW())";
        $defeitos = [
            'está contado numa linha' => ["UPDATE voluntario_candidatura SET estado = 'lista_de_espera' WHERE candidatura_id = $cand", $mudou],
            'duas linhas no mesmo dia' => ["UPDATE voluntario_demanda SET quantidade = 50 WHERE demanda_id = $linha", "INSERT INTO voluntario_alocacao (candidatura_id, demanda_id, origem, autor_id, criado_em) VALUES ($cand, $linha, 'selecao', $rh, NOW())"],
            'fora dos dias e horas' => ["UPDATE voluntario_disponibilidade SET inicio = inicio + INTERVAL 1 HOUR WHERE candidatura_id = $cand"],
            'restrição por causa de uma equipe' => ["UPDATE pessoa_relacao_avaliacao SET resultado = 'restrito', motivo = 'x' WHERE avaliacao_id = (SELECT x.avaliacao_id FROM $avaliacao x)", "INSERT INTO pessoa_relacao_restricao (avaliacao_id, atividade_catalogo_id) VALUES ($avaliacao, $restrita)"],
            'pede um cargo' => ["UPDATE voluntario_demanda SET cargo_id = $juiz WHERE demanda_id = $linha"],
            'mais gente do que pede' => ["UPDATE voluntario_demanda SET quantidade = 0 WHERE demanda_id = $linha"],
            'não passou do limite' => ['UPDATE voluntario_rodada SET limite_pessoas = 1 WHERE limite_pessoas IS NOT NULL'],
            'aprovações pedidas' => ['DELETE FROM voluntario_selecao_aprovacao ORDER BY aprovacao_id DESC LIMIT 1'],
            'Cada decisão da seleção' => ["UPDATE voluntario_candidatura_mudanca SET autor_id = NULL WHERE origem = 'selecao' AND candidatura_id = $cand"],
            'histórico de cada inscrição' => ["UPDATE voluntario_candidatura SET estado = 'elegivel' WHERE candidatura_id = $espera"],
            'você foi selecionado' => ["DELETE FROM voluntario_email WHERE pessoa_id = $pessoa AND modelo_id IN (SELECT modelo_id FROM voluntario_email_modelo WHERE codigo = 'resultado_selecionado')"],
            'na fila uma vez só' => ["INSERT INTO voluntario_email (chave, modelo_id, pessoa_id, campanha_id, estado, enviar_apos, criado_em) SELECT CONCAT(chave, ':2'), modelo_id, pessoa_id, campanha_id, estado, enviar_apos, criado_em FROM voluntario_email WHERE chave LIKE 'resultado:%' LIMIT 1"],
            'vaga sem cadastro aprovado' => ["UPDATE voluntario_cadastro SET estado = 'em_analise' WHERE pessoa_id = $pessoa", "INSERT INTO voluntario_cadastro_mudanca (cadastro_id, de, para, origem, criado_em) SELECT cadastro_id, 'aprovado', 'em_analise', 'pessoa', NOW() FROM voluntario_cadastro WHERE pessoa_id = $pessoa"],
        ];
        foreach ($defeitos as $regra => $comandos) {
            $this->banco->con->beginTransaction();
            try {
                array_walk($comandos, fn(string $sql) => $this->banco->executar($sql));
                $quebradas = $this->quebradas();
            } finally {
                $this->banco->con->rollBack();
            }
            self::assertCount(1, $quebradas, "$regra: " . implode(' | ', $quebradas));
            self::assertStringContainsString($regra, $quebradas[0]);
        }
    }

    // ---- Help ------------------------------------------------------------------

    /** One after the other: what is really at the same time needs two programs, and is tried in a season. */
    private function selecao(): Selecao
    {
        $selecao = null;
        $selecao = new Selecao($this->s, static function (array $chamadas) use (&$selecao): array {
            return array_map(static function (array $c) use ($selecao): bool {
                try {
                    $selecao->chamarUma(...$c);
                    return true;
                } catch (Recusado) {
                    return false;
                }
            }, $chamadas);
        });
        return $selecao;
    }

    private function aprovar(int $pessoa): void
    {
        $rh = UserQuery::create()->findOneByUsername(Robo::RH[0]);
        $this->s->relacoes->semImpedimento(Robo::PROGRAMA, [$this->s->relacoes->ler($pessoa, Robo::PROGRAMA)['relacao_id']], $rh);
        $cargo = (int) $this->banco->valor("SELECT cargo_id FROM cargo WHERE codigo = 'assessor' AND programa_id = ?", [Robo::PROGRAMA]);
        $this->s->analiseCadastros->aprovar((int) $this->banco->valor('SELECT cadastro_id FROM voluntario_cadastro WHERE pessoa_id = ?', [$pessoa]), $cargo, $rh, true);
    }

    /** What this person's own page says about the event. */
    private function leriam(string $conta): string
    {
        return $this->s->inscricoes->ler($this->s->campanhas->id(Robo::EVENTO), $this->pessoaDe($conta))['candidaturas'][0]['estado'];
    }

    private function pessoaDe(string $conta): int
    {
        return (int) $this->banco->valor('SELECT pessoa_id FROM pessoa_email WHERE email = ?', ["$conta@robos.invalid"]);
    }

    /** @return list<array<string, mixed>> the checks that failed */
    private static function erradas(array $passo): array
    {
        return array_values(array_filter($passo['checagens'], static fn(array $c): bool => !$c['certo']));
    }

    /** @return list<string> the rules that do not hold in the database */
    private function quebradas(): array
    {
        return array_column(array_filter((new Regras($this->banco))->conferir(), static fn(array $r): bool => $r['falhas'] !== []), 'frase');
    }
}
