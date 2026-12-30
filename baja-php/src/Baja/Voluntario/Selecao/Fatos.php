<?php
declare(strict_types=1);

namespace Baja\Voluntario\Selecao;

/**
 * What a formula of the rules may ask about a person (BAJAAPP-119). Entrada
 * fills them in. docs/voluntarios.md has the same list.
 *
 * "Yes" is 1, "no" is 0, and null is "we do not know": then the person goes
 * to "needs a decision".
 */
final class Fatos
{
    /** @var array<string, array{0: string, 1: string, 2: string}> code => name, type, explanation */
    public const LISTA = [
        'formado' => ['Já se formou', 'sim_nao', 'Tem uma graduação concluída.'],
        'anos_formado' => ['Anos desde a formatura', 'numero', 'Ano da rodada menos o ano da formatura. 0 para quem não se formou. Só o ano é conhecido: para "há pelo menos N anos", use o bloco próprio, que separa os casos de fronteira.'],
        'ano_formatura' => ['Ano da formatura', 'numero', '0 para quem não se formou.'],
        'situacao' => ['Situação no programa', 'texto', '"regular", "probatorio", "observacao" ou "suspenso". Sem nada registrado, "regular".'],
        'cargo' => ['Cargo', 'texto', 'O código do cargo, como "assessor".'],
        'cargo_ordem' => ['Altura do cargo', 'numero', 'A ordem do cargo no programa: quanto maior, mais alto.'],
        'comite_nacional' => ['Está num comitê nacional', 'sim_nao', 'Tem um assento num comitê ou subcomitê nacional no primeiro dia da rodada.'],
        'comite_regional' => ['Está num comitê regional', 'sim_nao', 'O mesmo, num comitê regional.'],
        'eventos' => ['Eventos em que trabalhou', 'numero', 'O maior entre o histórico, com os níveis de certeza que as regras aceitam, e o número que a pessoa declarou em anos anteriores. Faltas não contam.'],
        'eventos_confirmados' => ['Eventos confirmados', 'numero', 'Só com presença registrada no evento.'],
        'participacoes_declaradas' => ['Participações que declarou', 'numero', 'O número que a pessoa disse em anos anteriores. 0 se nada disse.'],
        'novato' => ['É novato', 'sim_nao', 'Nada no histórico, nenhuma participação declarada antes, e marcou "Nunca participei". Desconhecido para quem não tem nada e não marcou.'],
        'relatorios_designados' => ['Rodadas de relatórios em que foi designado', 'numero', 'Entre as que as regras dizem, ou as que já terminaram nesta campanha.'],
        'relatorios_no_prazo' => ['Rodadas de relatórios entregues no prazo', 'numero', ''],
        'relatorios_em_dia' => ['Entregou todos os relatórios no prazo', 'sim_nao', 'Em todas as rodadas em que foi designado, e em pelo menos uma. Desconhecido se falta o resultado de alguma.'],
        'dias_disponiveis' => ['Dias em que pode trabalhar', 'numero', 'Dias da rodada em que pode trabalhar em algum horário.'],
        'dias_inteiros' => ['Dias inteiros em que pode trabalhar', 'numero', 'Dias em que pode trabalhar durante todo o dia normal da rodada.'],
        'dias_escassos' => ['Dias escassos em que pode trabalhar', 'numero', 'Entre os dias que as regras marcam como escassos.'],
        'ficou_de_fora' => ['Ficou de fora da última vez', 'sim_nao', 'Inscreveu-se na rodada anterior que as regras dizem, e não teve lugar.'],
        'pedido_do_chefe' => ['Um chefe pediu', 'sim_nao', 'Há um pedido registrado para esta pessoa.'],
        'sae_associado' => ['É associado da SAE BRASIL', 'sim_nao', 'Como a pessoa declarou.'],
    ];

    /** The fact that says whether somebody has a credential: "equipe-local" is $credencial_equipe_local. */
    public static function daCredencial(string $codigo): string
    {
        return 'credencial_' . str_replace('-', '_', $codigo);
    }

    /**
     * @param array<string, string> $credenciais of the program: code => name
     * @return array<string, array{0: string, 1: string, 2: string}> the list above, and one for each credential
     */
    public static function todos(array $credenciais): array
    {
        $delas = [];
        foreach ($credenciais as $codigo => $nome) {
            $delas[self::daCredencial((string) $codigo)] = ["Tem a credencial $nome", 'sim_nao', 'Válida no primeiro dia da rodada.'];
        }
        return self::LISTA + $delas;
    }
}
