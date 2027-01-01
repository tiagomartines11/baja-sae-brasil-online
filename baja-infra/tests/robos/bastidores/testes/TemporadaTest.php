<?php
declare(strict_types=1);

namespace Robos\Testes;

use Baja\Model\User;
use Baja\Model\UserQuery;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use DateTimeImmutable;
use Robos\Limpeza;
use Robos\Regras;
use Robos\Robo;
use RuntimeException;

/**
 * What comes after the sign-ups, in miniature: six robots signed up, HR gave a
 * place to five of them and said what each one does on the first day.
 *
 * What is asked here:
 *   - does a season without mistakes pass every rule?
 *   - when the system breaks ONE rule about places, does that rule complain,
 *     and only that one? (The same idea as RegrasTest.php.)
 *   - does cleaning take away everything a season leaves?
 *
 * HR's part is made here by calling the system's code directly, only because
 * a test of the rules needs no web site. In a real run the robots use the
 * pages: see robos/selecao.ts and robos/alocacao.ts.
 */
final class TemporadaTest extends ComBanco
{
    private const NOMES = ['Um', 'Dois', 'Três', 'Quatro', 'Cinco', 'Seis'];
    /** @var array<string, string> the database before the robots */
    private array $antes;
    private User $rh;
    /** The part of the event that people come to. */
    private int $rodada;
    /** The first day. */
    private string $dia;
    /** @var int[] the numbers of the activities */
    private array $atividades;

    protected function setUp(): void
    {
        parent::setUp();
        $this->antes = $this->fotografia();
        $this->preparo()->fazer(['pessoas' => []] + self::plano(), $this->quemRoda, temporada: true);
        $this->rh = UserQuery::create()->findOneByUsername('robo-901');
        foreach (self::NOMES as $i => $nome) {
            $conta = sprintf('robo-%03d', $i + 1);
            $pessoa = $this->voluntario($conta, "$conta@robos.invalid", "Robô $nome");
            $this->s->analiseCadastros->aprovar((int) $this->banco->valor('SELECT cadastro_id FROM voluntario_cadastro WHERE pessoa_id = ?', [$pessoa]), (int) $this->banco->valor("SELECT cargo_id FROM cargo WHERE codigo = 'assessor'"), $this->rh, true);
            $this->inscrever($pessoa, Robo::EVENTO, ['08:00', '18:00'], 2);
        }
        $this->selecionar();
        $this->alocar();
        $this->banco->executar("UPDATE voluntario_email SET estado = 'enviado'"); // As if they had been sent.
    }

    /** Five places for six people, approved by two of HR, and published. */
    private function selecionar(): void
    {
        $r = $this->banco->linha("SELECT rodada_id, inicio FROM voluntario_rodada WHERE codigo = 'presencial' AND campanha_id = ?", [$this->s->campanhas->id(Robo::EVENTO)]);
        [$this->rodada, $this->dia] = [(int) $r['rodada_id'], $r['inicio']];
        $this->atividades = array_map('intval', $this->banco->coluna('SELECT atividade_id FROM voluntario_atividade WHERE rodada_id = ? ORDER BY atividade_id', [$this->rodada]));
        $this->banco->executar('UPDATE voluntario_rodada SET evento_id = ? WHERE rodada_id = ?', [Robo::COMPETICAO, $this->rodada]);
        $this->s->ajustes->mudarHoras($this->rodada, '08:00', '18:00', $this->rh);
        $this->s->ajustes->mudarLimite($this->rodada, 5, $this->rh);
        $this->s->ajustes->mudarAprovacoes($this->rodada, 2, $this->rh);
        $this->s->regras->publicar($this->s->regras->salvar($this->rodada, ['elegibilidade' => []], $this->rh), $this->rh);
        foreach ([3, 2] as $i => $quantos) {
            $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$this->atividades[$i]], 'dia' => $this->dia, 'quantidade' => $quantos], $this->rh);
        }
        $selecao = $this->s->selecoes->rodar($this->rodada, $this->rh);
        foreach (['robo-901', 'robo-902'] as $conta) {
            $quem = UserQuery::create()->findOneByUsername($conta);
            $this->s->selecoes->aprovar($selecao, $quem, $this->s->selecoes->ler($selecao, $quem)['impressao']);
        }
        $this->s->publicacao->publicar($this->rodada, $this->rh);
    }

    /** Everybody is told; then one of them goes to an extra place, and is told again; another gives up; and HR includes somebody who never signed up, and corrects their address. */
    private function alocar(): void
    {
        $this->avisarTodos();
        [$quem, $linha] = $this->alguem();
        $this->s->alocacoes->mover($quem, $linha, Lugar::atividade($this->atividades[2], $this->dia), new Mudanca($this->rh, 'NOTA-INTERNA-DO-RH: teste', mesmoAssim: true, avisar: true, trabalhouAte: [$quem => false]));
        $this->liderar($quem);
        $sai = $this->banco->linha('SELECT candidatura_id, pessoa_id FROM voluntario_alocacao JOIN voluntario_candidatura USING (candidatura_id) JOIN voluntario_inscricao USING (inscricao_id) WHERE encerrada_em IS NULL AND candidatura_id <> ? ORDER BY candidatura_id DESC LIMIT 1', [$quem]);
        $this->s->inscricoes->desistir((int) $sai['candidatura_id'], (int) $sai['pessoa_id']);
        $nova = ['nome' => 'Robô Sete', 'telefone' => '11 90000-0950', 'email' => 'robo-950@robos.invalid', 'sem_cpf' => true];
        $this->s->inclusoes->incluir($this->rodada, $nova, Lugar::atividade($this->atividades[2], $this->dia), new Mudanca($this->rh, 'NOTA-INTERNA-DO-RH: teste', mesmoAssim: true, avisar: true), ['tem_vinculo' => false]);
        $this->s->correcaoEmail->corrigir((int) $this->banco->valor("SELECT pessoa_id FROM pessoa_email WHERE email = 'robo-950@robos.invalid'"), 'robo-950-antigo@robos.invalid', 'NOTA-INTERNA-DO-RH: teste', $this->rh, Robo::PROGRAMA);
    }

    /** On the second day, because in the evening the places of the first one are over. HR gives somebody a place there, and who leads moves them, and then HR moves them back: the leader is told of that by e-mail. */
    private function liderar(int $quem): void
    {
        $lider = (int) $this->banco->valor("SELECT pessoa_id FROM pessoa_email WHERE email = 'robo-006@robos.invalid'");
        foreach ([0, 1] as $i) {
            $this->s->lideres->nomear($this->atividades[$i], $lider, $this->quemRoda);
        }
        $amanha = (new DateTimeImmutable($this->dia))->modify('+1 day')->format('Y-m-d');
        $doRh = fn(): Mudanca => new Mudanca($this->rh, 'NOTA-INTERNA-DO-RH: teste', mesmoAssim: true, avisar: true);
        $linha = fn(): int => (int) $this->banco->valor('SELECT demanda_id FROM voluntario_alocacao JOIN voluntario_demanda USING (demanda_id) WHERE candidatura_id = ? AND encerrada_em IS NULL AND dia = ?', [$quem, $amanha]);
        $this->s->alocacoes->colocar($quem, Lugar::atividade($this->atividades[0], $amanha), $doRh());
        $this->s->alocacaoLider->mover($quem, $linha(), $this->atividades[1], Mudanca::doLider(UserQuery::create()->findOneByUsername('robo-006'), true));
        $this->s->alocacoes->mover($quem, $linha(), Lugar::atividade($this->atividades[0], $amanha), $doRh());
    }

    private function avisarTodos(): void
    {
        $agora = $this->s->enviosAlocacao->previa($this->rodada, null, $this->rh)->itens;
        $this->s->enviosAlocacao->enviar($this->rodada, array_column($agora, 'impressao', 'candidatura_id'), $this->rh, 'Recado de teste.');
    }

    /** @return array{int, int} the first person who is on a line, and the line */
    private function alguem(): array
    {
        $a = $this->banco->linha('SELECT candidatura_id, demanda_id FROM voluntario_alocacao WHERE encerrada_em IS NULL ORDER BY candidatura_id LIMIT 1');
        return [(int) $a['candidatura_id'], (int) $a['demanda_id']];
    }

    // ---- The tests ----------------------------------------------------------------

    /** Also: every rule had something to look at, or nearly. A rule that looked at nothing proves nothing. */
    public function testASeasonWithoutMistakesPassesEveryRule(): void
    {
        self::assertSame([], $this->quebradas());
        $semNada = array_keys(array_filter(array_column((new Regras($this->banco, $this->armazens))->conferir(), 'vezes', 'frase'), static fn(int $vezes): bool => $vezes === 0));
        self::assertSame([], array_values(preg_grep('/aviso|lidera|lugar a mais|RH corrigiu|incluiu sem inscrição|dois lugares|linha tem|limite|aprovações pedidas/', $semNada)));
    }

    public function testCleaningTakesAwayEverythingASeasonLeaves(): void
    {
        foreach (['voluntario_selecao', 'voluntario_selecao_aprovacao', 'voluntario_regra_versao', 'voluntario_demanda', 'voluntario_alocacao', 'voluntario_alocacao_envio', 'voluntario_item', 'voluntario_inclusao', 'evento'] as $tabela) {
            self::assertNotSame($this->antes["baja_resultados.$tabela"], $this->fotografia()["baja_resultados.$tabela"], "the season left nothing in $tabela, so this test would prove nothing about it");
        }
        (new Limpeza($this->banco, $this->armazens))->apagar();
        $depois = $this->fotografia();
        // The history of who received which role refuses deletion. Its new lines stay.
        unset($this->antes['baja_resultados.role_audit'], $depois['baja_resultados.role_audit']);
        self::assertSame($this->antes, $depois);
    }

    /**
     * What a defect of the system could do. {c} is the candidacy of somebody with a place, {a} their place (an extra
     * one), {l} its line, {p} the person, {rh} somebody of HR, {e} who waits.
     *
     * @return array<string, array{string, string}> what we break => [the SQL that does it, part of the rule that must complain]
     */
    private static function defeitos(): array
    {
        $aviso = '(SELECT x.envio_id FROM (SELECT MAX(envio_id) AS envio_id FROM voluntario_alocacao_envio WHERE candidatura_id = {c}) x)';
        return [
            // About places.
            'a place without an approved registration' => ["UPDATE voluntario_cadastro SET estado = 'em_analise' WHERE pessoa_id = {p}; INSERT INTO voluntario_cadastro_mudanca (cadastro_id, de, para, origem, criado_em) SELECT cadastro_id, 'aprovado', 'em_analise', 'pessoa', NOW() FROM voluntario_cadastro WHERE pessoa_id = {p}", 'vaga sem cadastro aprovado'],
            'a place, and nobody read the answer about teams' => ["UPDATE pessoa_relacao_equipe SET tem_vinculo = 1, texto = 'x', precisa_avaliar = 1 WHERE pessoa_id = {p}", 'não leu a resposta sobre equipes'],
            'on a line without a place in the event' => ["UPDATE voluntario_candidatura SET estado = 'lista_de_espera' WHERE candidatura_id = {c}; UPDATE voluntario_alocacao_envio SET encerrado_em = NOW() WHERE candidatura_id = {c}; INSERT INTO voluntario_candidatura_mudanca (candidatura_id, de, para, origem, autor_id, criado_em) VALUES ({c}, 'selecionado', 'lista_de_espera', 'selecao', {rh}, NOW())", 'está contado numa linha'],
            'on a line at an hour when they cannot come' => ['UPDATE voluntario_disponibilidade SET inicio = inicio + INTERVAL 1 HOUR WHERE candidatura_id = {c}; UPDATE voluntario_alocacao SET motivo = NULL WHERE alocacao_id = {a}; UPDATE voluntario_demanda SET tipo = \'pedida\' WHERE demanda_id = {l}', 'fora dos dias e horas'],
            'on a line that asks for a higher rank' => ["UPDATE voluntario_demanda SET tipo = 'pedida', cargo_id = (SELECT cargo_id FROM cargo WHERE codigo = 'juiz' LIMIT 1) WHERE demanda_id = {l}; UPDATE voluntario_alocacao SET motivo = NULL WHERE alocacao_id = {a}", 'pede um cargo'],
            'more people on a line than it asks for' => ['UPDATE voluntario_demanda SET quantidade = 0 WHERE demanda_id = {l}', 'mais gente do que pede'],
            'more people than the limit' => ['UPDATE voluntario_rodada SET limite_pessoas = 1 WHERE limite_pessoas IS NOT NULL', 'não passou do limite'],
            'a selection that only one person approved' => ['DELETE FROM voluntario_selecao_aprovacao ORDER BY aprovacao_id DESC LIMIT 1', 'aprovações pedidas'],
            'a decision without an author' => ["UPDATE voluntario_candidatura_mudanca SET autor_id = NULL WHERE origem = 'selecao' AND candidatura_id = {c}", 'Cada decisão da seleção'],
            'a state nobody wrote down' => ["UPDATE voluntario_candidatura SET estado = 'elegivel' WHERE candidatura_id = {e}", 'histórico de cada inscrição'],
            'selected, and no e-mail' => ["DELETE FROM voluntario_email WHERE pessoa_id = {p} AND modelo_id IN (SELECT modelo_id FROM voluntario_email_modelo WHERE codigo = 'resultado_selecionado')", 'você foi selecionado'],
            'the result twice' => ["INSERT INTO voluntario_email (chave, modelo_id, pessoa_id, campanha_id, estado, enviar_apos, criado_em) SELECT CONCAT(e.chave, ':2'), e.modelo_id, e.pessoa_id, e.campanha_id, e.estado, e.enviar_apos, e.criado_em FROM voluntario_email e JOIN voluntario_email_modelo m USING (modelo_id) WHERE m.codigo = 'resultado_selecionado' LIMIT 1", 'na fila uma vez só'],
            // About who works where.
            'worked there until an hour at which they were already somewhere else' => ["INSERT INTO voluntario_alocacao (candidatura_id, demanda_id, origem, autor_id, criado_em, encerrada_em, trabalhou_de, trabalhou_ate) SELECT {c}, demanda_id, 'rh', {rh}, NOW(), NOW(), CONCAT(dia, ' 08:00:00'), CONCAT(dia, ' 12:00:00') FROM voluntario_demanda WHERE demanda_id = {l}; INSERT INTO voluntario_alocacao (candidatura_id, demanda_id, origem, autor_id, criado_em, encerrada_em, trabalhou_de, trabalhou_ate) SELECT {c}, demanda_id, 'rh', {rh}, NOW(), NOW(), CONCAT(dia, ' 10:00:00'), CONCAT(dia, ' 11:00:00') FROM voluntario_demanda WHERE demanda_id = {l}", 'dois lugares ao mesmo tempo'],
            'an extra place, and nobody knows who made it' => ['UPDATE voluntario_demanda SET autor_id = NULL WHERE demanda_id = {l}', 'lugar a mais'],
            'a leader moved somebody to an activity of somebody else' => ["DELETE FROM user_role WHERE scope_type = 'atividade' ORDER BY grant_id LIMIT 1", 'Quem lidera só mudou alguém'],
            'a leader moved somebody to other hours' => ["UPDATE voluntario_demanda SET inicio = TIMESTAMP(dia, '09:00:00'), fim = TIMESTAMP(dia, '10:00:00') WHERE demanda_id IN (SELECT demanda_id FROM voluntario_alocacao WHERE origem = 'lider')", 'Quem lidera só mudou alguém'],
            'the e-mail of who leads went to somebody else' => ["UPDATE voluntario_email SET pessoa_id = {p} WHERE chave LIKE 'mudancas:%'", 'só foi a quem lidera'],
            'included, and nobody knows why' => ["UPDATE voluntario_inclusao SET motivo = ' '", 'incluiu sem inscrição tem o motivo'],
            'an address was corrected, and the old one was not told' => ["DELETE FROM voluntario_email WHERE chave LIKE 'email_corrigido:%'", 'Cada e-mail que o RH corrigiu'],
            'told, and no e-mail' => ["DELETE FROM voluntario_email WHERE chave = CONCAT('alocacao:', $aviso)", 'teve um e-mail'],
            'told again what they had already read' => ["UPDATE voluntario_alocacao_envio SET encerrado_em = NULL WHERE candidatura_id = {c}; UPDATE voluntario_alocacao_envio SET impressao = REPEAT('0', 64), conteudo = '[]' WHERE candidatura_id = {c}", 'sem nada de novo'],
            'told to ask HR, and not what they do' => ["UPDATE voluntario_alocacao_envio SET conteudo = JSON_SET(conteudo, '$[0].atividades[0].nome', 'Atividade a combinar com o RH') WHERE envio_id = $aviso", 'pelo nome de cada uma'],
            "HR's reason in what they were told" => ["UPDATE voluntario_alocacao_envio SET mensagem = 'NOTA-INTERNA-DO-RH: x' WHERE envio_id = $aviso", 'escreveu para si'],
            'no place any more, and the page still shows work' => ["UPDATE voluntario_alocacao SET encerrada_em = NOW() WHERE candidatura_id = {c} AND encerrada_em IS NULL; UPDATE voluntario_demanda SET estado = 'cancelada' WHERE demanda_id = {l}; UPDATE voluntario_candidatura SET estado = 'desistiu' WHERE candidatura_id = {c}; INSERT INTO voluntario_candidatura_mudanca (candidatura_id, de, para, origem, criado_em) VALUES ({c}, 'selecionado', 'desistiu', 'pessoa', NOW())", 'nenhum aviso valendo'],
        ];
    }

    /** One defect at a time, on the same season: each one is undone before the next, because making a season takes long. */
    public function testNoticesEveryDefectAndBlamesTheRightRule(): void
    {
        // Who is on the extra place: the most interesting one, because all the rules look at them.
        $a = $this->banco->linha("SELECT a.alocacao_id, a.candidatura_id, a.demanda_id, i.pessoa_id FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE d.tipo = 'mao' AND a.encerrada_em IS NULL ORDER BY a.alocacao_id LIMIT 1")
            ?? throw new RuntimeException('Nobody is on an extra place.');
        $numeros = ['{a}' => $a['alocacao_id'], '{c}' => $a['candidatura_id'], '{l}' => $a['demanda_id'], '{p}' => $a['pessoa_id'], '{rh}' => $this->rh->getUserId(),
            '{e}' => $this->banco->valor("SELECT candidatura_id FROM voluntario_candidatura WHERE estado = 'lista_de_espera' LIMIT 1")];
        $errados = [];
        foreach (self::defeitos() as $oQue => [$defeito, $regra]) {
            $this->banco->con->beginTransaction();
            try {
                foreach (explode('; ', strtr($defeito, array_map(strval(...), $numeros))) as $sql) {
                    $this->banco->executar($sql);
                }
                $quebradas = array_keys($this->quebradas());
            } finally {
                $this->banco->con->rollBack();
            }
            if (count($quebradas) !== 1 || !str_contains($quebradas[0], $regra)) {
                $errados[$oQue] = $quebradas;
            }
        }
        self::assertSame([], $errados, 'each of these should have broken its own rule, and only that one');
        self::assertSame([], $this->quebradas(), 'all of them were undone');
    }

    /** HR kept them away from a whole group of activities: what is under it counts too. */
    public function testNoticesSomebodyWhereHrDoesNotWantThem(): void
    {
        [$quem] = $this->alguem();
        $pessoa = (int) $this->banco->valor('SELECT i.pessoa_id FROM voluntario_candidatura JOIN voluntario_inscricao i USING (inscricao_id) WHERE candidatura_id = ?', [$quem]);
        $atividade = (int) $this->banco->valor('SELECT COALESCE(k.parent_id, k.atividade_catalogo_id) FROM voluntario_alocacao JOIN voluntario_demanda_atividade USING (demanda_id) JOIN voluntario_atividade t USING (atividade_id) JOIN atividade_catalogo k ON k.atividade_catalogo_id = t.atividade_catalogo_id WHERE candidatura_id = ? AND encerrada_em IS NULL LIMIT 1', [$quem]);
        $relacao = (int) $this->banco->valor('SELECT relacao_id FROM pessoa_relacao_equipe WHERE pessoa_id = ? AND substituida_em IS NULL', [$pessoa]);
        $avaliacao = $this->banco->inserir('pessoa_relacao_avaliacao', ['relacao_id' => $relacao, 'resultado' => 'restrito', 'motivo' => 'x', 'autor_id' => $this->rh->getUserId(), 'criado_em' => date('Y-m-d H:i:s')]);
        self::assertSame([], $this->quebradas(), 'a restriction about nothing');
        $this->banco->inserir('pessoa_relacao_restricao', ['avaliacao_id' => $avaliacao, 'atividade_catalogo_id' => $atividade]);
        self::assertSame(['Quem tem restrição por causa de uma equipe não está contado naquela atividade'], array_keys($this->quebradas()));
    }

    /** @return array<string, list<string>> each broken rule => the robots */
    private function quebradas(): array
    {
        return array_filter(array_map(static fn(array $falhas): array => array_column($falhas, 'robo'), array_column((new Regras($this->banco, $this->armazens))->conferir(), 'falhas', 'frase')));
    }
}
