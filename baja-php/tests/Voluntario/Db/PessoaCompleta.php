<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Links;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Unit\Arquivo\FotoTeste;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Formulario\Cifra;
use Baja\Voluntario\Formulario\Dono;
use Baja\Voluntario\Formulario\Formularios;

/** A person with something in every table, for the tests of erasing and of exporting (BAJAAPP-119). */
trait PessoaCompleta
{
    /** Fills a row about this person in every table that can have one: ExclusaoPessoaTest checks that none was forgotten. */
    protected function comTudo(string $nome, string $noveDigitos): int
    {
        $s = $this->s;
        $id = $this->pessoa($nome);
        $s->pessoas->adicionarEmail($id, "p$noveDigitos@exemplo.invalid");
        $s->cpf->guardar($id, self::cpf($noveDigitos), 'manual');
        $atividade = $this->atividade('projeto');
        $fato = $s->historico->registrar($id, ['atividade_catalogo_id' => $atividade, 'certeza' => 'alocado', 'evento_id' => '96BR', 'ano' => 2099], null);
        $s->historico->corrigir($fato, ['ano' => 2098], 'motivo', null);
        $s->ficha->mudarSituacao($id, 'BAJA', 'observacao', '2099-01-01', 'Motivo inventado', null);
        $s->ficha->declararParticipacoes($id, 'BAJA', 3, '2099-01-01');
        $s->ficha->registrarFormacao($id, 'graduacao', 'Engenharia', 'Escola Inventada', 2090, true);
        $campanha = $s->rodadas->salvarCampanha('BAJA', 'zz-2099', 'Campanha', null, null, null);
        $rodada = $s->rodadas->salvarRodada($campanha, 'presencial', ['nome' => 'R', 'conclusao' => 'presenca', 'inicio' => '2099-03-10', 'fim' => '2099-03-12'], null);
        $naRodada = $s->rodadas->salvarAtividade($rodada, $atividade, [], null);
        [$candidatura] = $s->candidaturas->importar($id, $rodada, EstadoCandidatura::INSCRITO, null);
        $s->candidaturas->importarDias($candidatura, ['2099-03-10']);
        $s->candidaturas->importarPreferencias($candidatura, [$naRodada => 1]);
        $s->rodadas->definirLideres($naRodada, [...$s->rodadas->lideres($naRodada), $id], null);
        $s->ficha->darCargo($id, $s->cadastros->salvar('cargo', 'BAJA', 'zz-juiz', ['nome' => 'Juiz'], null), '2099-01-01', 'motivo', null);
        $s->ficha->darCredencial($id, $s->cadastros->salvar('tipo_credencial', 'BAJA', 'zz-local', ['nome' => 'Local'], null), '2099-01-01', null, null);
        $comite = $s->cadastros->salvar('comite', 'BAJA', 'zz-nacional', ['nome' => 'Nacional', 'abrangencia' => 'nacional'], null);
        $s->ficha->darAssento($id, $comite, $s->cadastros->salvar('comite_funcao', null, 'zz-membro', ['nome' => 'Membro'], null), '2099-01-01', null, null);
        $s->ficha->registrarVinculo($id, $s->cadastros->salvar('tipo_vinculo', null, 'zz-ex', ['nome' => 'Ex-membro'], null), 'BAJA', ['equipe' => 'Equipe Inventada'], 'manual');
        if ($this->banco->valor("SELECT 1 FROM area_atuacao WHERE nome = 'ZZ Area'") === null) {
            $this->banco->inserir('area_atuacao', ['nome' => 'ZZ Area']);
        }
        $s->ficha->adicionarArea($id, 'ZZ Area');
        $s->pessoas->definir($id, ['outras_areas' => 'Solda inventada']);
        $s->acesso->registrarLeitura($id, 'cpf', 'teste', null);
        $relacao = $this->banco->inserir('pessoa_relacao_equipe', ['pessoa_id' => $id, 'programa_id' => 'BAJA', 'texto' => 'Fui da Equipe Inventada', 'criado_em' => '2099-03-01 10:00:00']);
        $avaliacao = $this->banco->inserir('pessoa_relacao_avaliacao', ['relacao_id' => $relacao, 'resultado' => 'restrito', 'motivo' => 'teste', 'criado_em' => '2099-03-01 10:00:00']);
        $this->banco->inserir('pessoa_relacao_restricao', ['avaliacao_id' => $avaliacao, 'equipe' => 'Equipe Inventada']);
        $codigo = $s->fotos->salvar($id, FotoTeste::lisa(300, 300))['codigo'];
        $this->banco->inserir('pessoa_foto_remocao', ['pessoa_id' => $id, 'motivo' => 'A foto era de um carro', 'criado_em' => '2099-02-01 10:00:00', 'trocada_em' => '2099-03-01 10:00:00']);
        $this->banco->inserir('pessoa_foto_remocao', ['pessoa_id' => $id, 'motivo' => 'O rosto estava longe', 'codigo_novo' => $codigo, 'criado_em' => '2099-03-01 10:00:00']);
        $this->inscricaoDe($id, $campanha, $rodada, $candidatura);
        $this->selecaoDe($id, $rodada, $naRodada, $candidatura);
        $this->perfilDe($id, $fato, $campanha);
        return $id;
    }

    /** The person's part in the tables of the profile (BAJAAPP-135): an address not proved yet, a changed name, "this is wrong", and a campaign HR opened for them. And an e-mail they turned off. */
    private function perfilDe(int $id, int $fato, int $campanha): void
    {
        $quando = ['criado_em' => '2099-03-01 10:00:00'];
        $this->banco->inserir('pessoa_email_pendente', ['pessoa_id' => $id, 'email' => "outro$id@exemplo.invalid"] + $quando);
        $this->banco->inserir('pessoa_email_correcao', ['pessoa_id' => $id, 'email_antigo' => "antigo$id@exemplo.invalid", 'motivo' => 'teste'] + $quando);
        $this->banco->inserir('pessoa_nome_mudanca', ['pessoa_id' => $id, 'nome_antes' => 'Nome Antigo', 'nome_depois' => 'Nome Novo'] + $quando);
        $this->banco->inserir('voluntario_historico_apontamento', ['historico_id' => $fato, 'texto' => 'Não fui eu'] + $quando);
        $this->banco->inserir('voluntario_campanha_excecao', ['campanha_id' => $campanha, 'pessoa_id' => $id, 'motivo' => 'teste'] + $quando);
        $this->banco->inserir('voluntario_aviso_desligado', ['campanha_id' => $campanha, 'pessoa_id' => $id] + $quando);
    }

    /** The person's part in the tables of sign-up: account, link, e-mail, consent, one normal and one sensitive answer, an item and its reminder. */
    private function inscricaoDe(int $id, int $campanha, int $rodada, int $candidatura): void
    {
        $s = $this->s;
        $s->links->criar($id, (int) $s->pessoas->emailPrincipal($id)['email_id'], Links::CONTA, $campanha);
        $this->banco->inserir('pessoa_conta_mudanca', ['pessoa_id' => $id, 'acao' => 'conectada', 'meio' => 'rh', 'forum_user_id' => 900000, 'motivo' => 'teste', 'criado_em' => '2099-03-01 10:00:00']);
        $s->modelos->salvar('ZZEXEMPLO', 'conta_ligada', 'Assunto', 'Corpo', null);
        $s->fila->colocar("zz:$id", 'conta_ligada', 'ZZEXEMPLO', $id);
        $texto = $s->textos->salvar('BAJA', 'zz-texto', '1', ['titulo' => 'T', 'corpo' => 'T'], null);
        $cadastro = $this->banco->inserir('voluntario_cadastro', ['pessoa_id' => $id, 'programa_id' => 'BAJA', 'estado' => 'aprovado', 'origem' => 'importacao', 'criado_em' => '2099-03-01 10:00:00']);
        $this->banco->inserir('voluntario_cadastro_mudanca', ['cadastro_id' => $cadastro, 'para' => 'aprovado', 'origem' => 'importacao', 'motivo' => 'teste', 'criado_em' => '2099-03-01 10:00:00']);
        $this->banco->inserir('voluntario_sigilosa_guardada', ['pessoa_id' => $id, 'programa_id' => 'BAJA', 'pergunta_codigo' => 'b', 'texto_id' => $texto, 'valor_cifrado' => Cifra::fechar(['guardada', $id, 'BAJA', 'b'], 'guardado'), 'criado_em' => '2099-03-01 10:00:00']);
        $opcoes = [['codigo' => 'x', 'rotulo' => 'X']];
        $versao = $s->formularios->salvar('BAJA', 'zz-form', 'F', [['titulo' => 'S', 'perguntas' => [
            ['codigo' => 'a', 'tipo' => 'escolha', 'enunciado' => 'A?', 'opcoes' => $opcoes], ['codigo' => 'b', 'tipo' => 'texto_curto', 'enunciado' => 'B?', 'sensivel' => true, 'texto' => 'zz-texto'],
        ]]], null);
        $s->formularios->publicar($versao, null);
        $item = $s->itens->salvar($rodada, 'zz-item', ['nome' => 'I', 'tipo' => 'perguntas', 'formulario' => 'zz-form'], null);
        $inscricao = (int) $this->banco->valor('SELECT inscricao_id FROM voluntario_candidatura WHERE candidatura_id = ?', [$candidatura]);
        $s->envios->gravar(Dono::inscricao($inscricao), $versao, [], [], rascunho: false);
        $s->envios->gravar(Dono::item($inscricao, $item, $candidatura), $versao, Formularios::perguntas($s->formularios->montar($versao, $campanha)), ['a' => $opcoes[0], 'b' => 'segredo'], rascunho: false);
        $this->banco->inserir('voluntario_item_pessoa', ['item_id' => $item, 'candidatura_id' => $candidatura, 'estado' => 'feito', 'atualizado_em' => '2099-03-01 10:00:00']);
        $this->banco->inserir('voluntario_lembrete', ['item_id' => $item, 'candidatura_id' => $candidatura, 'prazo' => '2099-03-05', 'dias' => 1, 'criado_em' => '2099-03-01 10:00:00']);
    }

    /** The person's part in a selection: what was copied about them, a decision, a line of the demand, and a head judge's request. Then what they were told, both kinds of answer, and the role that came with it. */
    private function selecaoDe(int $id, int $rodada, int $atividade, int $candidatura): void
    {
        $em = ['criado_em' => '2099-03-01 10:00:00'];
        $sha = str_repeat('0', 64);
        $regras = $this->banco->valor('SELECT versao_id FROM voluntario_regra_versao WHERE rodada_id = ?', [$rodada])
            ?? $this->banco->inserir('voluntario_regra_versao', ['rodada_id' => $rodada, 'numero' => 1, 'definicao' => '{}', 'atualizado_em' => '2099-03-01 10:00:00'] + $em);
        $selecao = $this->banco->inserir('voluntario_selecao', [
            'rodada_id' => $rodada, 'estado' => 'aprovada', 'algoritmo' => 1, 'semente' => 'x', 'regra_versao_id' => $regras, 'configuracao' => '{}', 'configuracao_sha256' => $sha, 'entrada_sha256' => $sha, 'resultado_sha256' => $sha,
        ] + $em);
        $this->banco->inserir('voluntario_selecao_candidato', ['selecao_id' => $selecao, 'candidatura_id' => $candidatura, 'dados' => '{}', 'resultado' => 'selecionado', 'motivo' => 'teste']);
        $this->banco->inserir('voluntario_selecao_alteracao', ['selecao_id' => $selecao, 'candidatura_id' => $candidatura, 'decisao' => 'espera', 'motivo' => 'teste'] + $em);
        $demanda = $this->banco->inserir('voluntario_demanda', ['rodada_id' => $rodada, 'dia' => '2099-03-10', 'quantidade' => 1] + $em);
        $this->banco->inserir('voluntario_demanda_atividade', ['demanda_id' => $demanda, 'ordem' => 1, 'atividade_id' => $atividade]);
        $this->banco->inserir('voluntario_alocacao', ['candidatura_id' => $candidatura, 'demanda_id' => $demanda, 'origem' => 'rh', 'motivo' => 'Nota da alocação', 'encerrada_em' => '2099-03-01 11:00:00', 'encerrada_motivo' => 'Nota da saída'] + $em);
        $this->banco->inserir('voluntario_presenca', ['candidatura_id' => $candidatura, 'atividade_id' => $atividade, 'dia' => '2099-03-10', 'marca' => 'parte', 'marcado_em' => '2099-03-10 17:00:00']);
        $dia = ['dia' => '2099-03-10', 'inicio' => '2099-03-10 08:00:00', 'fim' => '2099-03-10 18:00:00', 'atividades' => [['id' => $atividade, 'nome' => 'Projeto'], ['id' => 0, 'nome' => 'Tenda 1', 'topo' => 'Segurança']]];
        $this->banco->inserir('voluntario_inclusao', ['candidatura_id' => $candidatura, 'motivo' => 'Nota da inclusão'] + $em);
        $envio = $this->banco->inserir('voluntario_alocacao_envio', ['candidatura_id' => $candidatura, 'numero' => 1, 'conteudo' => json_encode([$dia]), 'impressao' => $sha] + $em);
        $this->banco->inserir('voluntario_alocacao_resposta', ['envio_id' => $envio, 'resposta' => 'nao_posso', 'dias' => '["2099-03-10"]', 'comentario' => 'Tenho consulta', 'origem' => 'pessoa'] + $em);
        $this->banco->inserir('voluntario_alocacao_resposta', ['envio_id' => $envio, 'resposta' => 'confirmada', 'comentario' => 'Nota do telefonema', 'origem' => 'rh'] + $em);
        $this->banco->inserir('voluntario_papel_dado', ['grant_id' => $this->giveDirectly($this->user("completa$id"), 'judge', ScopeNode::evento('96BR')), 'candidatura_id' => $candidatura] + $em);
        $this->banco->inserir('voluntario_pedido_chefe', ['rodada_id' => $rodada, 'pessoa_id' => $id, 'solicitante' => 'Chefe de teste', 'motivo' => 'teste'] + $em);
    }
}
