<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Rbac\Scope\ScopeNode;

/**
 * Base of the tests of the selection and of what comes before and after it
 * (BAJAAPP-119).
 *
 * THE COMPETITION is the one of InscricaoDbTestCase: Wednesday 18 to Saturday
 * 21 March 2099. Its activities:
 *
 *     Segurança
 *       Tenda 1            (not offered at sign-up)
 *     Projeto
 *       Suspensão
 *     Final
 *     Transmissão ao vivo  (not offered at sign-up either)
 *
 * THE USERS
 *
 *     $rh         "RH de voluntários": may do everything here
 *     $gerente    manages volunteers, and may not approve anything
 *
 * THE PEOPLE are made by aprovada(): signed up, registration approved, rank
 * "assessor", and able to work on every day from 00:00 to 24:00, unless the
 * test says otherwise. HR read their answer about teams ("Não") and found no
 * impediment: without that, a selection gives nobody a place.
 *
 * preparar() gives the round what a selection asks for: hours of a normal day
 * (08:00 to 18:00), a limit of people, and rules.
 */
abstract class SelecaoDbTestCase extends InscricaoDbTestCase
{
    protected const QUA = '2099-03-18';
    protected const QUI = '2099-03-19';
    protected const SEX = '2099-03-20';
    protected const SAB = '2099-03-21';

    protected User $rh;
    protected User $gerente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->gerente = $this->usuarioCom('gerente', 'volunteer_manager', ScopeNode::programa('ZZEXEMPLO'));
    }

    /** The atividade_id of the competition's activity with this code. */
    protected function local(string $codigo): int
    {
        return (int) $this->banco->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND k.codigo = ?', [$this->rodada, $codigo]);
    }

    protected function cargo(string $codigo): int
    {
        return (int) $this->banco->valor("SELECT cargo_id FROM cargo WHERE programa_id = 'ZZEXEMPLO' AND codigo = ?", [$codigo]);
    }

    /** A line of the demand, on the normal day unless $mais says something else. @return int demanda_id */
    protected function linha(string|array $atividades, ?string $dia, int $quantidade = 1, array $mais = []): int
    {
        return $this->s->demandas->salvar($this->rodada, null, ['atividades' => array_map($this->local(...), (array) $atividades), 'dia' => $dia, 'quantidade' => $quantidade] + $mais, $this->rh);
    }

    protected function preparar(int $limite = 10, array $regras = [], bool $publicar = true): void
    {
        $this->s->ajustes->mudarHoras($this->rodada, '08:00', '18:00', $this->rh);
        $this->s->ajustes->mudarLimite($this->rodada, $limite, $this->rh);
        $this->regras($regras, $publicar);
    }

    /** @return int versao_id */
    protected function regras(array $regras, bool $publicar = true): int
    {
        $versao = $this->s->regras->salvar($this->rodada, $regras, $this->rh);
        if ($publicar) {
            $this->s->regras->publicar($versao, $this->rh);
        }
        return $versao;
    }

    /** @param list<string|array{0: string, 1: string}> $dias whole days, or a start and an end ("2099-03-18 14:00") */
    protected static function quando(array $dias): array
    {
        return ['periodos' => array_map(static fn(string|array $d) => is_array($d)
            ? ['inicio' => $d[0], 'fim' => $d[1]]
            : ['inicio' => "$d 00:00", 'fim' => date('Y-m-d 00:00', (int) strtotime("$d +1 day"))], $dias)];
    }

    /** Somebody signed up, whose registration HR did not look at yet. $cartoes as in cartoes(), $respostas as in respostas(). @return int the candidacy */
    protected function inscrita(string $nome, ?array $dias = null, array $cartoes = [], array $respostas = []): int
    {
        return $this->inscreverPelaPagina($this->pronta($nome, $cartoes), null, null, $respostas + ['preferencia' => null, 'quando' => self::quando($dias ?? [self::QUA, self::QUI, self::SEX, self::SAB])]);
    }

    /** The education card of somebody who graduated in this year. */
    protected static function formadaEm(int $ano): array
    {
        return ['formacao' => ['formacoes' => [['nivel' => 'graduacao', 'curso' => 'Engenharia', 'escola' => 'Universidade Exemplo', 'concluida' => true, 'ano' => $ano]]]];
    }

    /** The same, with the registration approved, this rank, and no impediment about teams. @return int the candidacy */
    protected function aprovada(string $nome, ?array $dias = null, string $cargo = 'assessor', array $cartoes = [], array $respostas = []): int
    {
        $candidatura = $this->inscrita($nome, $dias, $cartoes, $respostas);
        $this->aprovarCadastro($candidatura, $cargo);
        return $candidatura;
    }

    /** The answer about teams of this candidate, waiting or not. */
    protected function relacao(int $candidatura): int
    {
        return $this->s->relacoes->ler($this->pessoaDe($candidatura), 'ZZEXEMPLO')['relacao_id'];
    }

    /** The person changes the answer about teams in their profile. It waits for HR. */
    protected function responderEquipes(int $candidatura, string $texto): void
    {
        $this->salvarCartao($this->pessoaDe($candidatura), 'equipes', ['texto' => $texto]);
    }

    protected function catalogo(string $codigo): int
    {
        return $this->s->cadastros->idDoCodigo('atividade_catalogo', 'ZZEXEMPLO', $codigo);
    }

    protected function aprovarCadastro(int $candidatura, string $cargo = 'assessor'): void
    {
        $this->s->analiseCadastros->aprovar((int) $this->banco->valor('SELECT cadastro_id FROM voluntario_cadastro WHERE pessoa_id = ?', [$this->pessoaDe($candidatura)]), $this->cargo($cargo), $this->rh, semCpf: true);
        $this->s->relacoes->semImpedimento('ZZEXEMPLO', [$this->relacao($candidatura)], $this->rh);
    }

    protected function pessoaDe(int $candidatura): int
    {
        return (int) $this->banco->valor('SELECT i.pessoa_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) WHERE c.candidatura_id = ?', [$candidatura]);
    }

    /** The result of a run. @return array<int, string> candidacy => result */
    protected function resultados(int $selecao): array
    {
        $r = array_column($this->banco->linhas('SELECT candidatura_id, resultado FROM voluntario_selecao_candidato WHERE selecao_id = ?', [$selecao]), 'resultado', 'candidatura_id');
        ksort($r);
        return $r;
    }

    protected function motivo(int $selecao, int $candidatura): string
    {
        return $this->s->selecoes->candidato($selecao, $candidatura, $this->rh)['motivo'];
    }

    /** Reads the result as it is now, and approves that one. */
    protected function aprovarSelecao(int $selecao, User $quem): bool
    {
        return $this->s->selecoes->aprovar($selecao, $quem, $this->s->selecoes->ler($selecao, $this->rh)['impressao']);
    }

    /** Runs the selection, approves it and publishes the round. @return int selecao_id */
    protected function selecionarEPublicar(): int
    {
        $selecao = $this->s->selecoes->rodar($this->rodada, $this->rh, 'semente');
        $this->assertTrue($this->aprovarSelecao($selecao, $this->rh));
        $this->s->publicacao->publicar($this->rodada, $this->rh);
        return $selecao;
    }

    /** @return int[] the lines the person is counted on now */
    protected function lugares(int $candidatura): array
    {
        return array_map('intval', $this->banco->coluna('SELECT demanda_id FROM voluntario_alocacao WHERE candidatura_id = ? AND encerrada_em IS NULL ORDER BY demanda_id', [$candidatura]));
    }
}
