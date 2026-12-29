<?php
declare(strict_types=1);

namespace Baja\Registro;

/**
 * What a change can be about (Registro::mudanca()), and what is written down
 * of each one: its table, its fields, and what they are called.
 *
 * A NEW COLUMN of one of these tables goes here, or RegistroCompletoTest says
 * why not; that test fails until then. Each field is SQL, with "a" for the
 * table, so that the record has codes people know and not numbers.
 *
 * VALUES. Of a field in semValor(), only that it was added, changed or
 * removed is written: a secret link, or something written about a person.
 */
enum Assunto: string
{
    case CAMPANHA = 'campanha';
    case RODADA = 'rodada';
    case ATIVIDADE = 'atividade';
    case LIDER = 'lider';
    case ITEM = 'item';
    case ITEM_PESSOA = 'item_pessoa';
    case PRESENCA = 'presenca';
    case EXCECAO = 'excecao';
    case FORMULARIO = 'formulario';
    case EMAIL = 'email';
    case REMETENTE = 'remetente';
    case PROGRAMA = 'programa';
    case RETENCAO = 'retencao';
    case AREA = 'area_atuacao';
    // The lists of Cadastros, by the name of their table.
    case CARGO = 'cargo';
    case TIPO_CREDENCIAL = 'tipo_credencial';
    case COMITE = 'comite';
    case COMITE_FUNCAO = 'comite_funcao';
    case CURSO = 'curso';
    case ATIVIDADE_CATALOGO = 'atividade_catalogo';
    case TIPO_VINCULO = 'tipo_vinculo';

    private const DA_CAMPANHA = '(SELECT c.codigo FROM voluntario_campanha c WHERE c.campanha_id = a.campanha_id)';
    /** "campanha/rodada" of a row with a rodada_id. */
    private const DA_RODADA = "(SELECT CONCAT(c.codigo, '/', r.codigo) FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE r.rodada_id = a.rodada_id)";
    private const PROGRAMA_DA_RODADA = '(SELECT c.programa_id FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE r.rodada_id = a.rodada_id)';
    private const FORMULARIO_DELE = '(SELECT f.codigo FROM voluntario_formulario f WHERE f.formulario_id = a.formulario_id)';

    public function tabela(): string
    {
        return match ($this) {
            self::CAMPANHA => 'voluntario_campanha',
            self::RODADA => 'voluntario_rodada',
            self::ATIVIDADE => 'voluntario_atividade',
            self::LIDER => 'voluntario_atividade_lider',
            self::ITEM => 'voluntario_item',
            self::ITEM_PESSOA => 'voluntario_item_pessoa',
            self::PRESENCA => 'voluntario_presenca',
            self::EXCECAO => 'voluntario_campanha_excecao',
            self::FORMULARIO => 'voluntario_formulario',
            self::EMAIL => 'voluntario_email_modelo',
            self::REMETENTE => 'voluntario_remetente',
            self::PROGRAMA => 'voluntario_programa',
            self::RETENCAO => 'voluntario_retencao',
            default => $this->value,
        };
    }

    /** @return string[] the columns that say which row; the caller gives their values in this order */
    public function chave(): array
    {
        return match ($this) {
            self::ATIVIDADE => ['atividade_id'],
            self::LIDER => ['atividade_id', 'pessoa_id'],
            self::ITEM_PESSOA => ['item_id', 'candidatura_id'],
            self::PRESENCA => ['candidatura_id', 'atividade_id', 'dia'],
            self::EXCECAO => ['campanha_id', 'pessoa_id'],
            self::EMAIL => ['modelo_id'],
            self::REMETENTE, self::PROGRAMA => ['programa_id'],
            self::RETENCAO => ['tipo'],
            self::AREA => ['area_id'],
            default => ["{$this->value}_id"],
        };
    }

    /** @return array{alvo: string, programa: string, pessoa: string} which one it is, in codes; its program; and the person it is about */
    public function sobre(): array
    {
        [$alvo, $programa, $pessoa] = match ($this) {
            self::RODADA => ['CONCAT(' . self::DA_CAMPANHA . ", '/', a.codigo)", '(SELECT c.programa_id FROM voluntario_campanha c WHERE c.campanha_id = a.campanha_id)', 'NULL'],
            self::ATIVIDADE => ['CONCAT(' . self::DA_RODADA . ", '/', (SELECT k.codigo FROM atividade_catalogo k WHERE k.atividade_catalogo_id = a.atividade_catalogo_id))", self::PROGRAMA_DA_RODADA, 'NULL'],
            self::ITEM => ['CONCAT(' . self::DA_RODADA . ", '/', a.codigo)", self::PROGRAMA_DA_RODADA, 'NULL'],
            self::LIDER => [
                "(SELECT CONCAT(c.codigo, '/', r.codigo, '/', k.codigo) FROM voluntario_atividade v JOIN atividade_catalogo k USING (atividade_catalogo_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE v.atividade_id = a.atividade_id)",
                '(SELECT c.programa_id FROM voluntario_atividade v JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE v.atividade_id = a.atividade_id)', 'a.pessoa_id',
            ],
            self::ITEM_PESSOA => [
                "(SELECT CONCAT(c.codigo, '/', r.codigo, '/', i.codigo) FROM voluntario_item i JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE i.item_id = a.item_id)",
                '(SELECT c.programa_id FROM voluntario_item i JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE i.item_id = a.item_id)',
                '(SELECT s.pessoa_id FROM voluntario_candidatura d JOIN voluntario_inscricao s USING (inscricao_id) WHERE d.candidatura_id = a.candidatura_id)',
            ],
            self::PRESENCA => [
                "(SELECT CONCAT(c.codigo, '/', r.codigo, '/', k.codigo, '/', a.dia) FROM voluntario_atividade v JOIN atividade_catalogo k USING (atividade_catalogo_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE v.atividade_id = a.atividade_id)",
                '(SELECT c.programa_id FROM voluntario_atividade v JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE v.atividade_id = a.atividade_id)',
                '(SELECT s.pessoa_id FROM voluntario_candidatura d JOIN voluntario_inscricao s USING (inscricao_id) WHERE d.candidatura_id = a.candidatura_id)',
            ],
            self::EXCECAO => [self::DA_CAMPANHA, '(SELECT c.programa_id FROM voluntario_campanha c WHERE c.campanha_id = a.campanha_id)', 'a.pessoa_id'],
            self::EMAIL => ["CONCAT_WS('/', " . self::DA_CAMPANHA . ', a.codigo)', 'a.programa_id', 'NULL'],
            self::REMETENTE, self::PROGRAMA => ['a.programa_id', 'a.programa_id', 'NULL'],
            self::RETENCAO => ['a.tipo', 'NULL', 'NULL'],
            self::AREA => ['a.nome', 'NULL', 'NULL'],
            self::TIPO_VINCULO, self::COMITE_FUNCAO => ['a.codigo', 'NULL', 'NULL'],
            default => ['a.codigo', 'a.programa_id', 'NULL'],
        };
        return ['alvo' => $alvo, 'programa' => $programa, 'pessoa' => $pessoa];
    }

    /** @return array<string, string> field => its SQL */
    public function campos(): array
    {
        $iguais = static fn(string ...$colunas) => array_combine($colunas, array_map(static fn(string $c) => "a.$c", $colunas));
        $texto = static fn(string $coluna) => "(SELECT CONCAT(t.codigo, ' ', t.versao) FROM voluntario_texto t WHERE t.texto_id = a.$coluna)";
        $versao = static fn(string $o, string $onde = '') => "(SELECT $o FROM voluntario_formulario_versao v WHERE v.formulario_id = a.formulario_id$onde ORDER BY v.numero DESC LIMIT 1)";
        return match ($this) {
            self::CAMPANHA => $iguais('nome', 'evento_nome', 'estado', 'abre_em', 'fecha_em', 'publico') + ['formulario' => self::FORMULARIO_DELE, 'privacidade' => $texto('privacidade_texto_id')],
            self::RODADA => $iguais('nome', 'ordem', 'conclusao', 'inicio', 'fim', 'limite_pessoas', 'aprovacoes_necessarias', 'estado', 'resultado_publicado_em') + ['evento' => 'a.evento_id', 'copiada_de' => "(SELECT CONCAT(c.codigo, '/', r.codigo) FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE r.rodada_id = a.copiada_de_id)"],
            self::ATIVIDADE => $iguais('nome', 'ordem', 'mostrar_ao_voluntario', 'avalia_equipes', 'grupo_whatsapp') + ['prova' => 'a.prova_id', 'fila' => 'a.fila_id', 'papel' => '(SELECT p.code FROM role p WHERE p.role_id = a.papel_id)', 'nota' => 'a.orientacao'],
            self::LIDER => [],
            self::ITEM => $iguais('nome', 'ajuda', 'tipo', 'ordem', 'prazo', 'dias_para_chamados', 'lembretes', 'ativo') + ['formulario' => self::FORMULARIO_DELE, 'texto' => $texto('texto_id')],
            self::ITEM_PESSOA => $iguais('estado', 'prazo', 'endereco', 'recebido_em'),
            self::PRESENCA => $iguais('marca'),
            self::EXCECAO => $iguais('motivo'),
            self::FORMULARIO => $iguais('nome') + ['ultima_versao' => $versao('v.numero'), 'conteudo' => $versao('LEFT(v.conteudo_sha256, 12)'), 'versao_publicada' => $versao('v.numero', ' AND v.publicada_em IS NOT NULL')],
            self::EMAIL => $iguais('assunto', 'corpo'),
            self::REMETENTE => $iguais('nome', 'responder_a'),
            self::PROGRAMA => ['privacidade' => $texto('privacidade_texto_id'), 'regras' => $texto('regras_texto_id')] + $iguais('foto', 'contas_confirmadas_desde'),
            self::RETENCAO => $iguais('dias'),
            self::AREA, self::TIPO_CREDENCIAL, self::TIPO_VINCULO => $iguais('nome', 'ativo'),
            self::CARGO => $iguais('nome', 'ordem', 'inicial_para', 'ativo'),
            self::COMITE_FUNCAO => $iguais('nome', 'ordem', 'ativo'),
            self::CURSO => $iguais('nome', 'siglas', 'ordem', 'ativo'),
            self::COMITE => $iguais('nome', 'abrangencia', 'ativo') + ['acima' => '(SELECT s.codigo FROM comite s WHERE s.comite_id = a.parent_id)'],
            self::ATIVIDADE_CATALOGO => $iguais('nome', 'pede_qual', 'ordem', 'ativo') + ['acima' => '(SELECT s.codigo FROM atividade_catalogo s WHERE s.atividade_catalogo_id = a.parent_id)'],
        };
    }

    /** @return string[] the fields whose values are never written */
    public function semValor(): array
    {
        return match ($this) {
            self::ATIVIDADE => ['grupo_whatsapp'], // Whoever has the link is in the group.
            self::ITEM_PESSOA => ['endereco'], // The person's own copy of a document.
            self::EXCECAO => ['motivo'],
            default => [],
        };
    }
}
