<?php
declare(strict_types=1);

namespace Robos;

use Baja\Pessoa\Banco;

/**
 * The rules that can only be checked inside the database. Each one is two
 * questions: how many things were looked at, and which robots break it.
 *
 * Only about robots: every question starts from "robos", which has nobody
 * else. The answer is a robot's account and never a name.
 *
 * The rules about places are in RegrasDaSelecao.php, and those seen from
 * outside in robos/diario.ts.
 */
final class Regras
{
    /** Every person who is a robot, with the account they are: robo-017. */
    private const ROBOS = "WITH RECURSIVE robos AS (SELECT pessoa_id, MIN(REGEXP_SUBSTR(email, 'robo-[0-9]{3}')) AS robo FROM pessoa_email WHERE email LIKE '%@robos.invalid' GROUP BY pessoa_id),
        cadastros AS (SELECT r.robo, c.* FROM robos r JOIN voluntario_cadastro c USING (pessoa_id)),
        mudancas AS (SELECT c.robo, m.* FROM cadastros c JOIN voluntario_cadastro_mudanca m USING (cadastro_id) WHERE m.origem = 'rh'),
        candidaturas AS (SELECT r.robo, r.pessoa_id, i.campanha_id, i.enviada_em, k.* FROM robos r JOIN voluntario_inscricao i USING (pessoa_id) JOIN voluntario_candidatura k USING (inscricao_id)),
        com_vaga AS (SELECT * FROM candidaturas WHERE estado IN ('selecionado', 'confirmado', 'presente', 'ausente', 'entregue', 'entregue_atrasado', 'nao_entregue')),
        equipes AS (SELECT r.robo, e.*, (SELECT a.resultado FROM pessoa_relacao_avaliacao a WHERE a.relacao_id = e.relacao_id ORDER BY a.avaliacao_id DESC LIMIT 1) AS resultado
                    FROM robos r JOIN pessoa_relacao_equipe e USING (pessoa_id) WHERE e.substituida_em IS NULL),
        mensagens AS (SELECT r.robo, m.codigo, e.* FROM robos r JOIN voluntario_email e USING (pessoa_id) JOIN voluntario_email_modelo m USING (modelo_id))" . RegrasDaSelecao::LISTAS;

    /** @var array<string, array{0: string, 1: string, 2: string}> the rule => what is looked at, who breaks it (column "robo"), what is wrong */
    private const LISTA = [
        'Cada pessoa tem um só cadastro, por mais vezes que tenha apertado' => [
            'SELECT COUNT(*) FROM robos',
            "SELECT r.robo FROM robos r JOIN pessoa p USING (pessoa_id) WHERE p.origem = 'inscricao' GROUP BY r.robo HAVING COUNT(*) > 1",
            'foi criada mais de uma vez',
        ],
        'Só quem mandou o cadastro está inscrito' => [
            'SELECT COUNT(*) FROM candidaturas WHERE enviada_em IS NOT NULL',
            'SELECT robo FROM candidaturas k WHERE enviada_em IS NOT NULL AND NOT EXISTS (SELECT 1 FROM cadastros c WHERE c.robo = k.robo AND c.enviado_em IS NOT NULL)',
            'está inscrita sem ter mandado o cadastro',
        ],
        'Quem se inscreveu tem telefone, formação e resposta sobre equipes no perfil' => [
            'SELECT COUNT(*) FROM candidaturas WHERE enviada_em IS NOT NULL',
            "SELECT k.robo FROM candidaturas k JOIN pessoa p USING (pessoa_id) WHERE k.enviada_em IS NOT NULL AND p.unida_a_id IS NULL
             AND (REGEXP_REPLACE(COALESCE(p.telefone, ''), '[^0-9]', '') NOT REGEXP '^(55)?0?[1-9]{2}9[0-9]{8}$' OR NOT EXISTS (SELECT 1 FROM equipes e WHERE e.robo = k.robo)
                  OR NOT EXISTS (SELECT 1 FROM robos r JOIN pessoa_formacao f USING (pessoa_id) WHERE r.robo = k.robo AND f.concluida IS NOT NULL AND f.ano_conclusao IS NOT NULL AND f.confirmada_em IS NOT NULL))",
            'se inscreveu com o perfil incompleto',
        ],
        'Ninguém tem vaga sem cadastro aprovado' => [
            'SELECT COUNT(*) FROM com_vaga',
            "SELECT robo FROM com_vaga v WHERE NOT EXISTS (SELECT 1 FROM cadastros c WHERE c.robo = v.robo AND c.estado = 'aprovado')",
            'tem vaga, e o cadastro não está aprovado',
        ],
        'Ninguém tem vaga enquanto o RH não leu a resposta sobre equipes, nem se ela impede' => [
            'SELECT COUNT(*) FROM com_vaga',
            "SELECT robo FROM com_vaga WHERE robo IN (SELECT robo FROM equipes WHERE resultado IS NULL OR resultado = 'nao_elegivel')",
            'tem vaga, e a resposta sobre equipes espera ou impede',
        ],
        'A disponibilidade de cada pessoa cai nos dias do evento' => [
            'SELECT COUNT(*) FROM candidaturas JOIN voluntario_disponibilidade USING (candidatura_id)',
            'SELECT k.robo FROM candidaturas k JOIN voluntario_disponibilidade d USING (candidatura_id) JOIN voluntario_rodada r USING (rodada_id) WHERE d.inicio < r.inicio OR d.fim > r.fim + INTERVAL 1 DAY',
            'tem horário fora do evento',
        ],
        'Cada decisão do RH tem autor' => [
            'SELECT (SELECT COUNT(*) FROM mudancas) + (SELECT COUNT(*) FROM equipes WHERE resultado IS NOT NULL)',
            'SELECT robo FROM mudancas WHERE autor_id IS NULL UNION SELECT q.robo FROM equipes q JOIN pessoa_relacao_avaliacao a USING (relacao_id) WHERE a.autor_id IS NULL',
            'tem uma decisão sem autor',
        ],
        'Recusa, devolução e restrição têm o motivo ou o recado que pedem' => [
            "SELECT (SELECT COUNT(*) FROM mudancas WHERE para IN ('recusado', 'falta_informacao')) + (SELECT COUNT(*) FROM equipes WHERE resultado IN ('restrito', 'nao_elegivel'))",
            "SELECT robo FROM mudancas WHERE (para IN ('recusado', 'falta_informacao') AND COALESCE(mensagem, '') = '') OR (para = 'recusado' AND COALESCE(motivo, '') = '')
             UNION SELECT q.robo FROM equipes q JOIN pessoa_relacao_avaliacao a USING (relacao_id) WHERE a.resultado <> 'sem_impedimento' AND COALESCE(a.motivo, '') = ''",
            'tem uma decisão sem motivo ou sem recado',
        ],
        'Quem o RH aprovou tem cargo, e o CPF não é de outra pessoa' => [
            "SELECT COUNT(DISTINCT cadastro_id) FROM mudancas WHERE para = 'aprovado'",
            "SELECT c.robo FROM cadastros c JOIN pessoa p USING (pessoa_id) WHERE c.estado = 'aprovado' AND p.unida_a_id IS NULL AND c.cadastro_id IN (SELECT cadastro_id FROM mudancas WHERE para = 'aprovado')
             AND (p.cpf_situacao = 'em_conflito' OR NOT EXISTS (SELECT 1 FROM pessoa_cargo g WHERE g.pessoa_id = c.pessoa_id))",
            'foi aprovada sem cargo, ou com o CPF de outra pessoa',
        ],
        'O histórico de cada cadastro termina na situação de hoje' => [
            'SELECT COUNT(*) FROM cadastros',
            "SELECT c.robo FROM cadastros c WHERE c.estado <> COALESCE((SELECT m.para FROM voluntario_cadastro_mudanca m WHERE m.cadastro_id = c.cadastro_id ORDER BY m.mudanca_id DESC LIMIT 1), 'rascunho')",
            'mudou de situação sem ninguém anotar',
        ],
        'Cada e-mail entrou na fila uma vez só' => [
            'SELECT COUNT(*) FROM mensagens',
            "SELECT robo FROM mensagens WHERE codigo IN ('convite', 'inscricao_recebida', 'resultado_selecionado', 'resultado_publicado') GROUP BY robo, codigo, campanha_id HAVING COUNT(*) > 1
             UNION SELECT robo FROM mensagens m WHERE codigo = 'cadastro_novidade' GROUP BY robo HAVING COUNT(*) > (SELECT COUNT(*) FROM mudancas d WHERE d.robo = m.robo)",
            'tem um e-mail repetido na fila',
        ],
        'Nenhum e-mail dos robôs ficou preso, e nenhum foi barrado' => [
            'SELECT COUNT(*) FROM mensagens',
            "SELECT robo FROM mensagens WHERE estado IN ('pendente', 'enviando', 'incerto', 'falhou', 'bloqueado')",
            'tem um e-mail que não saiu',
        ],
    ];

    public function __construct(private Banco $banco)
    {
    }

    /** @return list<array{frase: string, vezes: int, da_selecao?: bool, falhas: list<array{robo: string, passo: string, detalhe: string}>}> as robos/relatorio.ts reads it */
    public function conferir(): array
    {
        $regras = [];
        foreach (self::LISTA + RegrasDaSelecao::LISTA as $frase => [$quantas, $quem, $detalhe]) {
            $robos = array_unique($this->banco->coluna(self::ROBOS . $quem));
            sort($robos);
            $regras[] = [
                'frase' => $frase,
                'vezes' => (int) $this->banco->valor(self::ROBOS . $quantas),
                'da_selecao' => isset(RegrasDaSelecao::LISTA[$frase]) || str_starts_with($frase, 'Ninguém tem vaga'),
                'falhas' => array_map(static fn(string $robo): array => ['robo' => $robo, 'passo' => 'no banco, no fim', 'detalhe' => $detalhe], $robos),
            ];
        }
        return [...$regras, $this->ninguemDeFora()];
    }

    /** Of our event, the queue has messages for robots and for nobody else. Here the culprit is not a robot, and is not named. */
    private function ninguemDeFora(): array
    {
        $doEvento = 'FROM voluntario_email e JOIN voluntario_campanha c USING (campanha_id) WHERE c.codigo = ?';
        $deFora = (int) $this->banco->valor(self::ROBOS . "SELECT COUNT(*) $doEvento AND e.pessoa_id NOT IN (SELECT pessoa_id FROM robos)", [Robo::EVENTO]);
        return [
            'frase' => 'Só robôs receberam e-mails sobre o evento dos robôs',
            'vezes' => (int) $this->banco->valor("SELECT COUNT(*) $doEvento", [Robo::EVENTO]),
            'falhas' => $deFora === 0 ? [] : [['robo' => '(ninguém dos robôs)', 'passo' => 'no banco, no fim', 'detalhe' => "$deFora mensagem(ns) para quem não é robô"]],
        ];
    }
}
