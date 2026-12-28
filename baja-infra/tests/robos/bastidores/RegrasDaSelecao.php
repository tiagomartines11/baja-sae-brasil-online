<?php
declare(strict_types=1);

namespace Robos;

/**
 * The rules about places: who has one, on which line, and who approved it.
 * Regras.php checks them together with its own, and they are written as there.
 *
 * They look at the result, and never ask the system's own code: if the
 * selection were wrong, that code would find itself right.
 */
final class RegrasDaSelecao
{
    /** More lists for the questions below, after the ones of Regras::ROBOS. */
    public const LISTAS = ", rodadas AS (SELECT r.* FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE c.codigo = '" . Robo::EVENTO . "'),
        com_vaga AS (SELECT * FROM candidaturas WHERE estado IN ('selecionado', 'confirmado')),
        -- Who is counted on a line now, and from when to when it is. Without hours of its own, a line has those of the normal day.
        -- mesmo_assim: HR read what was in the way, and put them there all the same, saying why.
        contados AS (SELECT k.robo, k.pessoa_id, k.candidatura_id, k.estado, a.alocacao_id, a.motivo IS NOT NULL AS mesmo_assim, d.demanda_id, d.tipo, d.dia, d.quantidade, d.cargo_id, d.cargo_exato, d.tipo_credencial_id, r.inicio AS evento_comeca,
                            COALESCE(d.inicio, TIMESTAMP(d.dia, r.dia_comeca)) AS comeca, COALESCE(d.fim, TIMESTAMP(d.dia, r.dia_termina)) AS termina
                     FROM candidaturas k JOIN voluntario_alocacao a USING (candidatura_id) JOIN voluntario_demanda d USING (demanda_id) JOIN rodadas r ON r.rodada_id = d.rodada_id WHERE a.encerrada_em IS NULL),
        -- HR gave them a place without a sign-up. Their registration still waits, and they told no days: both are as the system intends.
        incluidas AS (SELECT k.robo, k.candidatura_id, i.autor_id, i.motivo FROM candidaturas k JOIN voluntario_inclusao i USING (candidatura_id)),
        -- The activities each person must stay away from, with everything under them.
        vetadas AS (SELECT q.robo, x.atividade_catalogo_id AS atividade FROM equipes q JOIN pessoa_relacao_restricao x ON x.avaliacao_id = (SELECT MAX(avaliacao_id) FROM pessoa_relacao_avaliacao a WHERE a.relacao_id = q.relacao_id)
                    WHERE q.resultado = 'restrito' AND x.atividade_catalogo_id IS NOT NULL
                    UNION SELECT v.robo, f.atividade_catalogo_id FROM vetadas v JOIN atividade_catalogo f ON f.parent_id = v.atividade),
        ordens AS (SELECT c.robo, m.* FROM candidaturas c JOIN voluntario_candidatura_mudanca m USING (candidatura_id)),
        aprovadas AS (SELECT s.*, r.aprovacoes_necessarias FROM voluntario_selecao s JOIN rodadas r USING (rodada_id) WHERE s.aprovada_em IS NOT NULL)
        ";

    /** @var array<string, array{0: string, 1: string, 2: string}> as Regras::LISTA. Where the culprit is not a person, it says what it is */
    public const LISTA = [
        'Ninguém tem vaga sem cadastro aprovado, a não ser quem o RH incluiu sem inscrição' => [
            'SELECT COUNT(*) FROM com_vaga',
            "SELECT robo FROM com_vaga v WHERE NOT EXISTS (SELECT 1 FROM cadastros c WHERE c.robo = v.robo AND c.estado = 'aprovado') AND candidatura_id NOT IN (SELECT candidatura_id FROM incluidas)",
            'tem vaga, e o cadastro não está aprovado',
        ],
        'Ninguém tem vaga enquanto o RH não leu a resposta sobre equipes, nem se ela impede' => [
            'SELECT COUNT(*) FROM com_vaga',
            "SELECT robo FROM com_vaga WHERE robo IN (SELECT robo FROM equipes WHERE precisa_avaliar = 1 AND (resultado IS NULL OR resultado = 'nao_elegivel'))",
            'tem vaga, e a resposta sobre equipes espera ou impede',
        ],
        'Só quem tem vaga está contado numa linha' => [
            'SELECT COUNT(*) FROM contados',
            "SELECT robo FROM contados WHERE estado NOT IN ('selecionado', 'confirmado')",
            'está contada numa linha sem ter vaga',
        ],
        'Ninguém está em duas linhas no mesmo dia' => [
            'SELECT COUNT(*) FROM contados',
            'SELECT robo FROM contados GROUP BY robo, candidatura_id, dia HAVING COUNT(*) > 1',
            'está em duas linhas no mesmo dia',
        ],
        'Ninguém está numa linha fora dos dias e horas que informou, a não ser que o RH tenha dito por quê' => [
            'SELECT COUNT(*) FROM contados',
            'SELECT robo FROM contados k WHERE NOT mesmo_assim AND NOT EXISTS (SELECT 1 FROM voluntario_disponibilidade d WHERE d.candidatura_id = k.candidatura_id AND d.inicio <= k.comeca AND d.fim >= k.termina)',
            'está numa linha em que disse não poder',
        ],
        'Quem tem restrição por causa de uma equipe não está contado naquela atividade' => [
            'SELECT COUNT(*) FROM contados WHERE robo IN (SELECT robo FROM vetadas)',
            'SELECT k.robo FROM contados k JOIN voluntario_demanda_atividade l USING (demanda_id) JOIN voluntario_atividade a USING (atividade_id) JOIN vetadas v ON v.robo = k.robo AND v.atividade = a.atividade_catalogo_id',
            'está numa atividade de que o RH a afastou',
        ],
        'Ninguém está numa linha que pede um cargo ou uma credencial que não tem, a não ser que o RH tenha dito por quê' => [
            'SELECT COUNT(*) FROM contados WHERE cargo_id IS NOT NULL OR tipo_credencial_id IS NOT NULL',
            "SELECT k.robo FROM contados k JOIN cargo pedido ON pedido.cargo_id = k.cargo_id WHERE NOT k.mesmo_assim AND NOT EXISTS (
                SELECT 1 FROM pessoa_cargo p JOIN cargo tem USING (cargo_id) WHERE p.pessoa_id = k.pessoa_id AND p.inicio <= k.evento_comeca AND (p.expira_em IS NULL OR p.expira_em >= k.evento_comeca)
                AND IF(k.cargo_exato, tem.cargo_id = pedido.cargo_id, tem.ordem >= pedido.ordem))
             UNION SELECT k.robo FROM contados k WHERE k.tipo_credencial_id IS NOT NULL AND NOT k.mesmo_assim AND NOT EXISTS (
                SELECT 1 FROM pessoa_credencial c WHERE c.pessoa_id = k.pessoa_id AND c.tipo_credencial_id = k.tipo_credencial_id AND c.inicio <= k.evento_comeca AND (c.fim IS NULL OR c.fim >= k.evento_comeca))",
            'está numa linha que pede mais do que ela tem',
        ],
        'Nenhuma linha tem mais gente do que pede' => [
            'SELECT COUNT(*) FROM voluntario_demanda JOIN rodadas USING (rodada_id)',
            "SELECT '(uma linha da demanda)' AS robo FROM contados GROUP BY demanda_id, quantidade HAVING COUNT(*) > quantidade",
            'tem gente demais',
        ],
        'O evento não passou do limite de pessoas' => [
            'SELECT COUNT(*) FROM rodadas WHERE limite_pessoas IS NOT NULL',
            "SELECT '(o evento)' AS robo FROM rodadas r WHERE r.limite_pessoas < (SELECT COUNT(*) FROM candidaturas k WHERE k.rodada_id = r.rodada_id AND k.estado IN ('selecionado', 'confirmado') AND k.candidatura_id NOT IN (SELECT candidatura_id FROM incluidas))",
            'tem mais gente do que o limite',
        ],
        'Uma seleção só valeu com as aprovações pedidas, todas do mesmo resultado' => [
            'SELECT COUNT(*) FROM aprovadas',
            "SELECT '(uma seleção)' AS robo FROM aprovadas s WHERE s.aprovacoes_necessarias > (SELECT COUNT(DISTINCT p.autor_id) FROM voluntario_selecao_aprovacao p WHERE p.selecao_id = s.selecao_id AND p.resultado_sha256 = s.resultado_sha256)",
            'valeu sem as aprovações pedidas',
        ],
        'Cada decisão da seleção tem autor, e motivo quando foi de uma pessoa' => [
            "SELECT (SELECT COUNT(*) FROM ordens WHERE origem IN ('rh', 'selecao')) + (SELECT COUNT(*) FROM candidaturas JOIN voluntario_selecao_alteracao USING (candidatura_id))",
            "SELECT robo FROM ordens WHERE origem IN ('rh', 'selecao') AND (autor_id IS NULL OR (origem = 'rh' AND COALESCE(motivo, '') = ''))
             UNION SELECT k.robo FROM candidaturas k JOIN voluntario_selecao_alteracao a USING (candidatura_id) WHERE a.autor_id IS NULL OR a.motivo = ''
             UNION SELECT k.robo FROM candidaturas k JOIN voluntario_alocacao a USING (candidatura_id) WHERE a.autor_id IS NULL",
            'tem uma decisão sem autor ou sem motivo',
        ],
        'O histórico de cada inscrição termina na situação de hoje' => [
            'SELECT COUNT(*) FROM candidaturas',
            'SELECT c.robo FROM candidaturas c WHERE NOT (c.estado <=> (SELECT m.para FROM voluntario_candidatura_mudanca m WHERE m.candidatura_id = c.candidatura_id ORDER BY m.mudanca_id DESC LIMIT 1))',
            'mudou de situação na seleção sem ninguém anotar',
        ],
        'O e-mail "você foi selecionado" foi para quem tem vaga, e só para quem já teve uma' => [
            "SELECT COUNT(*) FROM mensagens WHERE codigo = 'resultado_selecionado'",
            "SELECT k.robo FROM candidaturas k JOIN rodadas r USING (rodada_id) WHERE r.resultado_publicado_em IS NOT NULL AND k.estado IN ('selecionado', 'confirmado') AND k.robo NOT IN (SELECT robo FROM mensagens WHERE codigo = 'resultado_selecionado') AND k.candidatura_id NOT IN (SELECT candidatura_id FROM incluidas)
             UNION SELECT robo FROM mensagens WHERE codigo = 'resultado_selecionado' AND robo NOT IN (SELECT robo FROM ordens WHERE para = 'selecionado')",
            'recebeu o e-mail errado, ou nenhum',
        ],
    ];
}
