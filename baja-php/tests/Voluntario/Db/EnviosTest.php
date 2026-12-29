<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * Stored answers: old versions, and the sensitive ones (BAJAAPP-119).
 *
 * THE SENSITIVE ANSWER here is the dietary restriction. It can point at an
 * illness or a religion, so the law asks for more care: the person consents
 * to that one question, it is encrypted, few may read it, reading is written
 * down, and it is not in the nightly backup.
 */
#[Group('voluntarios')]
final class EnviosTest extends InscricaoDbTestCase
{
    private function comer(int $candidatura, array $restricao, ?string $outra = null): void
    {
        $sigilosa = static fn(mixed $valor) => ['valor' => $valor, 'consentimento' => true];
        $item = $this->item('alimentacao');
        $this->s->itens->responder($item, $candidatura, $this->s->itens->formulario($item, $candidatura)['versao_id'], array_filter(['restricao' => $sigilosa($restricao), 'restricao-outra' => $outra === null ? null : $sigilosa($outra)]));
    }

    private function envio(int $candidatura): int
    {
        return (int) $this->banco->valor('SELECT MAX(envio_id) FROM voluntario_envio WHERE candidatura_id = ?', [$candidatura]);
    }

    private function feito(int $candidatura): bool
    {
        return array_column($this->s->itens->da($candidatura), 'feito', 'codigo')['alimentacao'];
    }

    /**
     * Ana answered version 1, where "M" was "M". HR then publishes version 2,
     * with other words. Bia answers that one. Ana's answer still shows the
     * question and the words she saw.
     */
    public function testAnOldAnswerKeepsItsVersion(): void
    {
        $item = $this->item('camiseta');
        $tamanho = function (int $candidatura) use ($item): array {
            $this->s->itens->responder($item, $candidatura, $this->s->itens->formulario($item, $candidatura)['versao_id'], ['tamanho' => 'M']);
            return [$candidatura, $this->envio($candidatura)];
        };
        [, $deAna] = $tamanho($this->selecionada('Ana Teste'));
        $dados = self::exemplo('inscricao.json');
        $i = array_search('camiseta', array_column($dados['formularios'], 'codigo'), true);
        $dados['formularios'][$i]['secoes'][0]['perguntas'][0]['enunciado'] = 'Que camiseta você veste?';
        $dados['formularios'][$i]['secoes'][0]['perguntas'][0]['opcoes'][1]['rotulo'] = 'Média';
        $this->carregar($dados);
        [, $deBia] = $tamanho($this->selecionada('Bia Teste'));

        $lida = function (int $envio): array {
            $r = array_column($this->s->envios->ler($envio), null, 'codigo')['tamanho'];
            return [$r['enunciado'], $r['valor']['rotulo']];
        };
        $this->assertSame(['Tamanho da camiseta', 'M'], $lida($deAna));
        $this->assertSame(['Que camiseta você veste?', 'Média'], $lida($deBia));
        $this->assertSame([1, 2], $this->banco->coluna("SELECT v.numero FROM voluntario_formulario_versao v JOIN voluntario_formulario f USING (formulario_id) WHERE f.codigo = 'camiseta' AND f.programa_id = 'ZZEXEMPLO' ORDER BY 1"));
    }

    /** Every kind of answer comes back as it went in. The example has no number, date, yes/no or list of its own, so this form has. */
    public function testReadingBack(): void
    {
        $dados = self::exemplo('inscricao.json');
        $i = array_search('inscricao', array_column($dados['formularios'], 'codigo'), true);
        $dados['formularios'][$i]['secoes'][] = ['titulo' => 'Mais', 'perguntas' => [
            ['codigo' => 'distancia', 'tipo' => 'numero', 'enunciado' => 'A quantos km mora?'], ['codigo' => 'chegada', 'tipo' => 'data', 'enunciado' => 'Quando chega?'], ['codigo' => 'carro', 'tipo' => 'sim_nao', 'enunciado' => 'Vem de carro?'],
            ['codigo' => 'linguas', 'tipo' => 'varias', 'enunciado' => 'Que línguas fala?', 'opcoes' => [['codigo' => 'ingles', 'rotulo' => 'Inglês'], ['codigo' => 'espanhol', 'rotulo' => 'Espanhol']]],
        ]];
        $this->carregar($dados);
        $this->inscrever($ana = $this->novata('Ana Teste'), ['observacoes' => "Linha 1\nLinha 2", 'distancia' => 90, 'chegada' => '2099-03-17', 'carro' => false, 'linguas' => ['espanhol', 'ingles']]);
        $lidas = array_column($this->s->envios->ler((int) $this->s->inscricoes->ler($this->campanha, $ana)['envio']['envio_id']), 'valor', 'codigo');
        $this->assertSame("Linha 1\nLinha 2", $lidas['observacoes']);
        $this->assertSame(['espanhol', 'ingles'], array_column($lidas['linguas'], 'codigo'));
        $this->assertSame(['projeto', 'final'], array_column($lidas['preferencia'], 'codigo'));
        $this->assertSame([90, '2099-03-17', false, true], [$lidas['distancia'], $lidas['chegada'], $lidas['carro'], $lidas['compromisso']]);
        $this->assertSame([['inicio' => '2099-03-20 12:00:00', 'fim' => '2099-03-21 00:00:00', 'nota' => null]], $lidas['quando']);
    }

    /**
     * Ana cannot have gluten, and types an allergy. Neither word is anywhere
     * in the database in clear text. A blank answer looks the same from
     * outside, also in length.
     */
    public function testTheSensitiveAnswerIsNotReadableInTheDatabase(): void
    {
        [$ana, $bia] = [$this->selecionada('Ana Teste'), $this->selecionada('Bia Teste')];
        $this->comer($ana, ['gluten', 'outra'], 'Alergia inventada');
        $this->comer($bia, []);
        foreach ($this->banco->coluna("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND (TABLE_NAME LIKE 'voluntario\\_%' OR TABLE_NAME LIKE 'pessoa%') AND TABLE_NAME NOT IN ('voluntario_pergunta_opcao')") as $tabela) {
            $tudo = json_encode($this->banco->linhas("SELECT * FROM $tabela"), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('Alergia inventada', $tudo, $tabela);
            $this->assertStringNotContainsString('glúten', $tudo, $tabela);
        }
        $this->assertCount(1, array_unique($this->banco->coluna('SELECT LENGTH(valor_cifrado) FROM voluntario_resposta_sigilosa')));
        $visivel = array_column($this->s->envios->ler($this->envio($ana)), null, 'codigo')['restricao'];
        $this->assertSame([true, null], [$visivel['sensivel'], $visivel['valor']], 'the page of answers only says that there is one');
    }

    /**
     * Who organises the food may read it: a role with
     * voluntario.read_sensitive on the program. Each reading is written down.
     * A manager without that permission, and nobody at all, may not.
     */
    public function testOnlyWithPermissionAndWrittenDown(): void
    {
        $ana = $this->selecionada('Ana Teste');
        $this->comer($ana, ['gluten']);
        $envio = $this->envio($ana);
        $cozinha = $this->usuarioCom('cozinha', 'volunteer_sensitive_reader', ScopeNode::programa('ZZEXEMPLO'));
        $gerente = $this->usuarioCom('gerente', 'volunteer_manager', ScopeNode::programa('ZZEXEMPLO'));

        foreach ([$gerente, null] as $sem) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->envios->lerSigilosas($envio, $sem, 'curiosidade'));
        }
        $this->assertSame([], $this->leituras());
        $lidas = $this->s->envios->lerSigilosas($envio, $cozinha, 'pedido do almoço');
        $this->assertSame([['codigo' => 'gluten', 'rotulo' => 'Sem glúten']], $lidas['restricao']);
        $this->assertSame([['resposta_sigilosa', 'pedido do almoço', $cozinha->getUserId()]], $this->leituras());
    }

    private function leituras(): array
    {
        return array_map('array_values', $this->banco->linhas('SELECT tipo, finalidade, autor_id FROM pessoa_acesso_restrito ORDER BY 1'));
    }

    /** Somebody with access to the database copies Ana's encrypted answer over Bia's. It does not open as Bia's. Nor with another key. */
    public function testACopiedRowDoesNotOpen(): void
    {
        [$ana, $bia] = [$this->selecionada('Ana Teste'), $this->selecionada('Bia Teste')];
        $this->comer($ana, ['gluten']);
        $this->comer($bia, ['vegana']);
        self::usarChave('b');
        $this->recusa(Recusado::SEM_CHAVE, fn() => $this->s->envios->sigilosasDaPropriaPessoa($this->envio($bia)));
        self::usarChave('a');
        $this->banco->executar('UPDATE voluntario_resposta_sigilosa b JOIN voluntario_resposta_sigilosa a ON a.pergunta_id = b.pergunta_id AND a.envio_id = ? SET b.valor_cifrado = a.valor_cifrado WHERE b.envio_id = ?', [$this->envio($ana), $this->envio($bia)]);
        $this->recusa(Recusado::SEM_CHAVE, fn() => $this->s->envios->sigilosasDaPropriaPessoa($this->envio($bia)));
    }

    /**
     * THE SERVER BROKE, and yesterday's backup was restored. The sensitive
     * answers are not in it, so their table is empty.
     *
     * Ana had said "gluten" and Bia left it blank. Both must show as NOT
     * ANSWERED, and be reminded. If Ana showed as "nothing to declare", she
     * would be served what makes her ill.
     */
    public function testAfterARestoreTheyAreAskedAgain(): void
    {
        [$ana, $bia] = [$this->selecionada('Ana Teste'), $this->selecionada('Bia Teste')];
        $this->comer($ana, ['gluten']);
        $this->comer($bia, []);
        $this->assertSame([true, true], [$this->feito($ana), $this->feito($bia)]);
        $this->assertSame([2, 0], array_slice(array_values($this->s->itens->totais($this->item('alimentacao'))), 0, 2));

        $this->banco->executar('DELETE FROM voluntario_resposta_sigilosa');

        $this->assertSame([false, false], [$this->feito($ana), $this->feito($bia)]);
        $this->assertSame(['responderam' => 0, 'sem_resposta' => 2, 'nao_confirmadas' => 0, 'perguntas' => []], $this->s->itens->totais($this->item('alimentacao')));
        $this->clock->moveTo('2099-02-13 08:00:00'); // Seven days before the deadline.
        $this->s->lembretes->agendar();
        $this->esvaziarFila();
        $this->comer($ana, ['gluten']);
        $this->assertSame([true, false], [$this->feito($ana), $this->feito($bia)]);
    }

    /**
     * A shirt form published before the profile existed also asked for the
     * CPF, and the database still has it. A CPF is kept encrypted, in a place
     * of its own, and an ordinary answer is not. So that question is no longer
     * shown, and a page that still sends it is refused. The size goes on.
     */
    public function testAnOldFormDoesNotAskForTheCpf(): void
    {
        [$ana, $item] = [$this->selecionada('Ana Teste'), $this->item('camiseta')];
        $versao = $this->s->itens->formulario($item, $ana)['versao_id'];
        // Loading such a form is refused today, so the test turns the question about the nights into the old one.
        $this->banco->executar("UPDATE voluntario_pergunta SET codigo = 'cpf', tipo = 'texto_curto', enunciado = 'CPF', rodada_codigo = NULL, fato = 'pessoa.cpf' WHERE versao_id = ? AND codigo = 'noites'", [$versao]);
        $this->assertSame(['tamanho'], array_column($this->s->itens->formulario($item, $ana)['secoes'][0]['perguntas'], 'codigo'));
        $this->assertSame(['cpf'], array_keys($this->errosDe(fn() => $this->s->itens->responder($item, $ana, $versao, ['tamanho' => 'M', 'cpf' => self::cpf('123123123')]))));
        $this->s->itens->responder($item, $ana, $versao, ['tamanho' => 'M']);
        $this->assertSame(['tamanho'], array_column(array_filter($this->s->envios->ler($this->envio($ana)), static fn(array $r) => $r['valor'] !== null), 'codigo'));
    }

    /**
     * The order for the kitchen, with no names. Six vegetarians is a number.
     * One "no gluten" and one "other" would point at two people everybody
     * knows, so they are only "others: 2".
     */
    public function testTotals(): void
    {
        foreach (['Um', 'Dois', 'Três', 'Quatro', 'Cinco', 'Seis'] as $numero) {
            $this->comer($this->selecionada("Vegetariana $numero"), ['vegetariana']);
        }
        $this->comer($this->selecionada('Ana Teste'), ['vegetariana', 'gluten']);
        $this->comer($this->selecionada('Bia Teste'), ['outra'], 'Alergia inventada');
        $this->comer($this->selecionada('Caio Teste'), []);
        $this->selecionada('Duda Teste');

        $t = $this->s->itens->totais($this->item('alimentacao'));
        $this->assertSame([9, 1], [$t['responderam'], $t['sem_resposta']]);
        $this->assertSame(['Vegetariana' => 7, '(em branco)' => 1, 'outros' => 2], $t['perguntas']['restricao']['respostas']);
        $this->assertStringNotContainsString('Alergia', json_encode($t));
        $this->assertStringNotContainsString('glúten', json_encode($t, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Ana ticked "Outra" and wrote what it was. On the page she agreed once, for
     * both. She takes her consent back: both answers are gone, the item stays
     * done with nothing in it, and the date is written down. Bia's stays.
     */
    public function testTakingConsentBack(): void
    {
        [$ana, $bia] = [$this->selecionada('Ana Teste'), $this->selecionada('Bia Teste')];
        $this->comer($ana, ['gluten', 'outra'], 'Alergia inventada');
        $this->comer($bia, ['vegana']);
        $this->assertSame('Alergia inventada', $this->s->envios->sigilosasDaPropriaPessoa($this->envio($ana))['restricao-outra']);
        $pessoa = (int) $this->banco->valor("SELECT pessoa_id FROM pessoa WHERE nome = 'Ana Teste'");
        $texto = $this->s->textos->id('ZZEXEMPLO', 'consentimento-alimentar');
        $this->clock->moveTo('2099-02-01 10:00:00');
        $this->s->envios->retirarConsentimento([$pessoa], $texto);

        $this->assertSame(['restricao' => null, 'restricao-outra' => null], $this->s->envios->sigilosasDaPropriaPessoa($this->envio($ana)));
        $this->assertTrue($this->feito($ana));
        $this->assertSame('vegana', $this->s->envios->sigilosasDaPropriaPessoa($this->envio($bia))['restricao'][0]['codigo']);
        $this->assertSame(['2099-02-01 10:00:00', null], $this->banco->coluna("SELECT retirado_em FROM voluntario_aceite WHERE tipo = 'consentimento' ORDER BY aceite_id"));
    }

    /** Ana corrects her answer. The first one is not kept, not even encrypted. */
    public function testOnlyTheNewestSensitiveAnswerIsKept(): void
    {
        $ana = $this->selecionada('Ana Teste');
        $this->comer($ana, ['gluten']);
        $primeiro = $this->envio($ana);
        $this->comer($ana, ['vegana']);
        $this->assertSame(0, $this->quantas('voluntario_resposta_sigilosa', "envio_id = $primeiro"));
        $this->assertTrue($this->feito($ana));
    }
}
