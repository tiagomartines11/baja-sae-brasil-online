<?php
declare(strict_types=1);

namespace Robos;

/**
 * The rules about who works where on each day, and about what each person was
 * told of it. Regras.php checks them together with its own, and they are
 * written as there. They use the lists of RegrasDaSelecao.php too.
 *
 * What cannot be seen here is what somebody could read BEFORE being told:
 * that is asked from outside, on their own page (robos/alocacao.ts).
 */
final class RegrasDaAlocacao
{
    public const LISTAS = ",
        -- Where each person is or was, and from when to when. HR may move somebody in the middle of a day: then the new place only begins when the old one ended.
        presencas AS (SELECT k.robo, k.candidatura_id, k.alocacao_id, k.termina,
                             GREATEST(k.comeca, COALESCE((SELECT MAX(a.trabalhou_ate) FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE a.candidatura_id = k.candidatura_id AND d.dia = k.dia), k.comeca)) AS comeca
                      FROM contados k
                      UNION ALL SELECT k.robo, k.candidatura_id, a.alocacao_id, a.trabalhou_ate, a.trabalhou_de FROM candidaturas k JOIN voluntario_alocacao a USING (candidatura_id) WHERE a.trabalhou_ate IS NOT NULL),
        -- What each person was told: one row for each version.
        avisos AS (SELECT k.robo, k.estado AS da_pessoa, v.* FROM candidaturas k JOIN voluntario_alocacao_envio v USING (candidatura_id)),
        -- Who leads each activity, or one above it. Also who led it before.
        lideradas AS (SELECT g.user_id, a.atividade_id FROM user_role g JOIN voluntario_atividade a ON g.scope_type = 'atividade' AND g.scope_id = CAST(a.atividade_id AS CHAR) JOIN rodadas USING (rodada_id)
                      UNION SELECT l.user_id, f.atividade_id FROM lideradas l JOIN voluntario_atividade f ON f.parent_id = l.atividade_id),
        -- Every place somebody has or had, with its hours, as in contados.
        todos AS (SELECT k.robo, a.*, d.dia, COALESCE(d.inicio, TIMESTAMP(d.dia, r.dia_comeca)) AS comeca, COALESCE(d.fim, TIMESTAMP(d.dia, r.dia_termina)) AS termina
                  FROM candidaturas k JOIN voluntario_alocacao a USING (candidatura_id) JOIN voluntario_demanda d USING (demanda_id) JOIN rodadas r ON r.rodada_id = d.rodada_id),
        -- What somebody who leads changed: the new place, and the one left in that same change.
        de_lider AS (SELECT t.robo, t.autor_id, t.demanda_id AS para, f.demanda_id AS de FROM todos t
                     LEFT JOIN todos f ON f.candidatura_id = t.candidatura_id AND f.encerrada_em = t.criado_em AND f.encerrada_por = t.autor_id AND f.alocacao_id < t.alocacao_id AND f.comeca = t.comeca AND f.termina = t.termina
                     WHERE t.origem = 'lider'),
        a_mao AS (SELECT d.* FROM voluntario_demanda d JOIN rodadas USING (rodada_id) WHERE d.tipo = 'mao')
        ";

    /** @var array<string, array{0: string, 1: string, 2: string}> as Regras::LISTA. Where the culprit is not a person, it says what it is */
    public const LISTA = [
        'Ninguém está em dois lugares ao mesmo tempo, nem quem mudou de lugar no meio do dia' => [
            'SELECT COUNT(*) FROM presencas',
            'SELECT p.robo FROM presencas p JOIN presencas q ON q.candidatura_id = p.candidatura_id AND q.alocacao_id > p.alocacao_id AND p.comeca < q.termina AND q.comeca < p.termina',
            'está em dois lugares ao mesmo tempo',
        ],
        // Nobody has to say why. Only who was put there first: somebody may take that place later, in a swap, and it is not a new one.
        'Cada lugar a mais, feito à mão, tem o nome de quem o fez' => [
            'SELECT COUNT(*) FROM a_mao',
            'SELECT k.robo FROM a_mao d JOIN voluntario_alocacao a USING (demanda_id) JOIN candidaturas k USING (candidatura_id)
             WHERE (d.autor_id IS NULL OR a.autor_id IS NULL) AND a.alocacao_id = (SELECT MIN(x.alocacao_id) FROM voluntario_alocacao x WHERE x.demanda_id = a.demanda_id)',
            'está num lugar a mais, e não se sabe quem o fez',
        ],
        'Quem lidera só mudou alguém de um lugar da sua área para outro, no mesmo dia e nas mesmas horas' => [
            'SELECT COUNT(*) FROM de_lider',
            'SELECT robo FROM de_lider WHERE de IS NULL
             UNION SELECT m.robo FROM de_lider m JOIN voluntario_demanda_atividade l ON l.demanda_id IN (m.de, m.para) WHERE NOT EXISTS (SELECT 1 FROM lideradas x WHERE x.user_id = m.autor_id AND x.atividade_id = l.atividade_id)',
            'foi mudada por quem não lidera aquele lugar, ou para outro dia ou outras horas',
        ],
        'O e-mail sobre mudanças na alocação só foi a quem lidera alguma atividade' => [
            "SELECT COUNT(*) FROM mensagens WHERE codigo = 'mudancas_alocacao'",
            "SELECT robo FROM mensagens WHERE codigo = 'mudancas_alocacao' AND robo NOT IN (SELECT u.username FROM lideradas JOIN user u USING (user_id))",
            'não lidera nada, e recebeu o e-mail de quem lidera',
        ],
        'Quem o RH incluiu sem inscrição tem o motivo e o nome de quem a incluiu' => [
            'SELECT COUNT(*) FROM incluidas',
            "SELECT robo FROM incluidas WHERE autor_id IS NULL OR TRIM(motivo) = ''",
            'não se sabe quem a incluiu, ou por quê',
        ],
        'Cada aviso de atividade teve um e-mail, e não houve e-mail sem aviso' => [
            'SELECT COUNT(*) FROM avisos',
            "SELECT v.robo FROM avisos v WHERE (SELECT COUNT(*) FROM mensagens m WHERE m.codigo = 'alocacao' AND m.chave = CONCAT('alocacao:', v.envio_id)) <> 1
             UNION SELECT m.robo FROM mensagens m WHERE m.codigo = 'alocacao' AND NOT EXISTS (SELECT 1 FROM avisos v WHERE v.robo = m.robo AND m.chave = CONCAT('alocacao:', v.envio_id))",
            'foi avisada sem e-mail, ou recebeu um e-mail sem aviso',
        ],
        // The fingerprint has no names: another name for the same work is something new.
        'Ninguém foi avisado de novo sem nada de novo para ler' => [
            'SELECT COUNT(*) FROM avisos WHERE numero > 1',
            'SELECT v.robo FROM avisos v JOIN avisos antes ON antes.candidatura_id = v.candidatura_id AND antes.numero = v.numero - 1 AND antes.encerrado_em IS NULL AND antes.impressao = v.impressao AND antes.conteudo = v.conteudo',
            'recebeu duas vezes o mesmo aviso',
        ],
        // "Aparece na inscrição" is only about the sign-up form: here it changes nothing.
        'Cada pessoa lê as atividades em que o RH a pôs, pelo nome de cada uma, e nunca “a combinar com o RH”' => [
            'SELECT COUNT(*) FROM avisos',
            "SELECT v.robo FROM avisos v JOIN JSON_TABLE(CAST(v.conteudo AS JSON), '$[*]' COLUMNS (dia DATE PATH '$.dia', NESTED PATH '$.atividades[*]' COLUMNS (nome VARCHAR(255) PATH '$.nome'))) lida
             WHERE lida.nome IS NOT NULL AND NOT EXISTS (
                SELECT 1 FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) JOIN voluntario_demanda_atividade USING (demanda_id) JOIN voluntario_atividade t USING (atividade_id) JOIN atividade_catalogo k ON k.atividade_catalogo_id = t.atividade_catalogo_id
                WHERE a.candidatura_id = v.candidatura_id AND d.dia <=> lida.dia AND COALESCE(t.nome, k.nome) COLLATE utf8mb4_bin = lida.nome)",
            'lê um nome que não é o de um lugar em que o RH a pôs',
        ],
        'O motivo que o RH escreveu para si não está em nenhum aviso' => [
            'SELECT COUNT(*) FROM avisos',
            "SELECT robo FROM avisos WHERE CONCAT(conteudo, COALESCE(mensagem, '')) LIKE '%NOTA-INTERNA-DO-RH%'",
            'recebeu o motivo interno do RH',
        ],
        'Quem perdeu a vaga não tem mais nenhum aviso valendo' => [
            "SELECT COUNT(DISTINCT candidatura_id) FROM avisos WHERE da_pessoa NOT IN ('selecionado', 'confirmado')",
            "SELECT robo FROM avisos WHERE da_pessoa NOT IN ('selecionado', 'confirmado') AND encerrado_em IS NULL",
            'não tem vaga, e a página ainda mostra atividades',
        ],
    ];
}
