<?php
declare(strict_types=1);

namespace Robos;

use Baja\Arquivo\Armazens;
use Baja\Pessoa\Banco;

/**
 * The rules that can only be checked inside the database. Each one is two
 * questions: how many things were looked at, and which robots break it.
 *
 * Only about robots: every question starts from "robos", which has nobody
 * else. The answer is a robot's account and never a name.
 *
 * The rules seen from outside are in robos/diario.ts. The ones about places and
 * about who works where are in RegrasDaSelecao.php and RegrasDaAlocacao.php.
 */
final class Regras
{
    /** Every person who is a robot, with the account they are: robo-017. */
    private const ROBOS = "WITH RECURSIVE robos AS (SELECT pessoa_id, MIN(REGEXP_SUBSTR(email, 'robo-[0-9]{3}')) AS robo FROM pessoa_email WHERE email LIKE '%@robos.invalid' GROUP BY pessoa_id),
        registros AS (SELECT * FROM robos UNION SELECT p.pessoa_id, r.robo FROM pessoa p JOIN robos r ON p.unida_a_id = r.pessoa_id),
        pede AS (SELECT foto, regras_texto_id FROM voluntario_programa WHERE programa_id = '" . Robo::PROGRAMA . "'),
        cadastros AS (SELECT r.robo, c.* FROM robos r JOIN voluntario_cadastro c USING (pessoa_id)),
        mudancas AS (SELECT c.robo, m.* FROM cadastros c JOIN voluntario_cadastro_mudanca m USING (cadastro_id) WHERE m.origem = 'rh'),
        candidaturas AS (SELECT r.robo, r.pessoa_id, i.campanha_id, i.enviada_em, i.estado AS da_inscricao, k.* FROM robos r JOIN voluntario_inscricao i USING (pessoa_id) JOIN voluntario_candidatura k USING (inscricao_id)),
        pedidos AS (SELECT c.robo FROM registros r JOIN voluntario_cadastro v USING (pessoa_id) JOIN cadastros c ON c.robo = r.robo WHERE v.origem = 'inscricao' AND v.enviado_em IS NOT NULL),
        comida AS (SELECT r.robo, i.inscricao_id, i.estado, s.valor_cifrado FROM registros r JOIN voluntario_inscricao i USING (pessoa_id) JOIN voluntario_envio e USING (inscricao_id) JOIN voluntario_resposta_sigilosa s USING (envio_id)),
        equipes AS (SELECT r.robo, e.*, (SELECT a.resultado FROM pessoa_relacao_avaliacao a WHERE a.relacao_id = e.relacao_id ORDER BY a.avaliacao_id DESC LIMIT 1) AS resultado
                    FROM robos r JOIN pessoa_relacao_equipe e USING (pessoa_id) WHERE e.substituida_em IS NULL),
        mensagens AS (SELECT r.robo, m.codigo, e.* FROM robos r JOIN voluntario_email e USING (pessoa_id) JOIN voluntario_email_modelo m USING (modelo_id))" . RegrasDaSelecao::LISTAS . RegrasDaAlocacao::LISTAS;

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
        'Ninguém mandou o cadastro sem uma foto (o RH pode ter retirado depois)' => [
            "SELECT COUNT(*) FROM pedidos JOIN pede ON foto = 'obrigatoria'",
            "SELECT p.robo FROM pedidos p JOIN pede ON foto = 'obrigatoria' WHERE NOT EXISTS (SELECT 1 FROM registros r JOIN pessoa_foto USING (pessoa_id) WHERE r.robo = p.robo)
             AND NOT EXISTS (SELECT 1 FROM registros r JOIN pessoa_foto_remocao m USING (pessoa_id) WHERE r.robo = p.robo)",
            'mandou o cadastro e não tem foto',
        ],
        'Quem mandou o cadastro ou se inscreveu marcou que leu as regras' => [
            'SELECT COUNT(*) FROM (SELECT robo FROM pedidos UNION SELECT robo FROM candidaturas WHERE enviada_em IS NOT NULL) q JOIN pede ON regras_texto_id IS NOT NULL',
            "SELECT q.robo FROM (SELECT robo FROM pedidos UNION SELECT robo FROM candidaturas WHERE enviada_em IS NOT NULL) q JOIN pede ON regras_texto_id IS NOT NULL
             WHERE NOT EXISTS (SELECT 1 FROM registros r JOIN voluntario_aceite a USING (pessoa_id) WHERE r.robo = q.robo AND a.tipo = 'aceite' AND a.texto_id = pede.regras_texto_id)",
            'está aqui sem ter marcado que leu as regras',
        ],
        'Um "não" sobre equipes só espera o RH quando tomou o lugar de outra resposta' => [
            'SELECT COUNT(*) FROM equipes WHERE tem_vinculo = 0',
            'SELECT e.robo FROM equipes e WHERE e.tem_vinculo = 0 AND e.precisa_avaliar <> EXISTS (SELECT 1 FROM registros r JOIN pessoa_relacao_equipe a USING (pessoa_id) WHERE r.robo = e.robo AND a.relacao_id < e.relacao_id AND NOT (a.tem_vinculo <=> 0))',
            'espera o RH sem precisar, ou não espera e devia',
        ],
        'Só está em um evento quem pode estar: no segundo, ninguém que já é formado' => [
            'SELECT COUNT(*) FROM candidaturas WHERE enviada_em IS NOT NULL',
            "SELECT k.robo FROM candidaturas k JOIN voluntario_campanha c USING (campanha_id) WHERE k.enviada_em IS NOT NULL AND c.publico = 'nao_formados'
             AND EXISTS (SELECT 1 FROM registros r JOIN pessoa_formacao f USING (pessoa_id) WHERE r.robo = k.robo AND (f.nivel IN ('especializacao', 'mestrado', 'doutorado') OR (f.nivel = 'graduacao' AND f.concluida = 1)))",
            'está em um evento que não é para ela',
        ],
        'Ninguém leu a resposta sobre comida de quem não tem vaga' => [
            'SELECT COUNT(DISTINCT robo) FROM comida WHERE robo NOT IN (SELECT robo FROM com_vaga)',
            "SELECT r.robo FROM registros r JOIN pessoa_acesso_restrito a USING (pessoa_id) WHERE a.tipo = 'resposta_sigilosa' AND r.robo NOT IN (SELECT robo FROM com_vaga)",
            'teve a resposta sobre comida lida por alguém',
        ],
        'A resposta sobre comida só existe cifrada' => [
            'SELECT COUNT(*) FROM comida',
            "SELECT r.robo FROM registros r JOIN voluntario_inscricao i USING (pessoa_id) JOIN voluntario_envio e USING (inscricao_id) JOIN voluntario_resposta a USING (envio_id) JOIN voluntario_pergunta p USING (pergunta_id) WHERE p.sensivel = 1 OR a.texto LIKE '%comida do robo-%'
             UNION SELECT robo FROM comida WHERE valor_cifrado LIKE '%comida do robo-%'",
            'tem a resposta sobre comida sem cifrar',
        ],
        'De quem cancelou a inscrição, a resposta sobre comida foi apagada' => [
            "SELECT COUNT(DISTINCT inscricao_id) FROM candidaturas WHERE da_inscricao = 'cancelada' AND EXISTS (SELECT 1 FROM comida)",
            "SELECT robo FROM comida WHERE estado = 'cancelada'",
            'cancelou, e a resposta continua guardada',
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
        'Um CPF que o RH conferiu ficou com uma pessoa só' => [
            'SELECT COUNT(*) FROM registros JOIN pessoa_documento USING (pessoa_id) WHERE conferido = 1',
            'SELECT r.robo FROM registros r JOIN pessoa p USING (pessoa_id) JOIN pessoa_documento d USING (pessoa_id)
             JOIN pessoa_documento c ON c.cpf_indice = d.cpf_indice AND c.conferido = 1 AND c.pessoa_id <> d.pessoa_id JOIN pessoa dona ON dona.pessoa_id = c.pessoa_id
             WHERE COALESCE(p.unida_a_id, p.pessoa_id) <> COALESCE(dona.unida_a_id, dona.pessoa_id)',
            'ficou com um CPF que o RH conferiu com outra pessoa',
        ],
        'Quem foi chamado a escrever o CPF de novo recebeu um e-mail só' => [
            "SELECT COUNT(*) FROM mensagens WHERE chave LIKE 'cpf:%'",
            "SELECT robo FROM mensagens WHERE chave LIKE 'cpf:%' GROUP BY robo HAVING COUNT(*) > 1",
            'recebeu mais de um e-mail para escrever o CPF',
        ],
        'O histórico de cada cadastro termina na situação de hoje' => [
            'SELECT COUNT(*) FROM cadastros',
            "SELECT c.robo FROM cadastros c WHERE c.estado <> COALESCE((SELECT m.para FROM voluntario_cadastro_mudanca m WHERE m.cadastro_id = c.cadastro_id ORDER BY m.mudanca_id DESC LIMIT 1), 'rascunho')",
            'mudou de situação sem ninguém anotar',
        ],
        'Cada e-mail entrou na fila uma vez só' => [
            'SELECT COUNT(*) FROM mensagens',
            "SELECT robo FROM mensagens WHERE codigo IN ('convite', 'inscricao_recebida', 'resultado_selecionado', 'resultado_publicado') GROUP BY robo, codigo, campanha_id HAVING COUNT(*) > 1
             UNION SELECT robo FROM mensagens m WHERE codigo = 'cadastro_novidade' AND chave NOT LIKE 'cpf:%' GROUP BY robo HAVING COUNT(*) > (SELECT COUNT(*) FROM mudancas d WHERE d.robo = m.robo)",
            'tem um e-mail repetido na fila',
        ],
        'Um e-mail novo recebeu 3 links no máximo, e cada pessoa pediu 5 por dia no máximo' => [
            'SELECT COUNT(*) FROM mensagens WHERE pendente_id IS NOT NULL',
            'SELECT robo FROM mensagens WHERE pendente_id IS NOT NULL GROUP BY robo, pendente_id HAVING COUNT(*) > 3
             UNION SELECT robo FROM mensagens m WHERE pendente_id IS NOT NULL
                   AND (SELECT COUNT(*) FROM mensagens n WHERE n.robo = m.robo AND n.pendente_id IS NOT NULL AND n.criado_em > m.criado_em - INTERVAL 1 DAY AND n.criado_em <= m.criado_em) > 5',
            'pediu mais links para confirmar um e-mail do que pode',
        ],
        'Duas fichas só viraram uma depois de a pessoa abrir o link mandado à ficha antiga' => [
            'SELECT COUNT(*) FROM registros JOIN pessoa USING (pessoa_id) WHERE unida_a_id IS NOT NULL',
            'SELECT r.robo FROM registros r JOIN pessoa p USING (pessoa_id) WHERE p.unida_a_id IS NOT NULL
             AND NOT EXISTS (SELECT 1 FROM pessoa_link l WHERE l.pessoa_id = p.pessoa_id AND l.usado_por_conta IS NOT NULL)',
            'teve duas fichas juntadas sem ter confirmado',
        ],
        'Cada ficha recebeu 3 links para entrar por dia no máximo' => [
            "SELECT COUNT(*) FROM mensagens WHERE codigo = 'link_conta'",
            "SELECT robo FROM mensagens m WHERE codigo = 'link_conta' AND (SELECT COUNT(*) FROM mensagens n WHERE n.pessoa_id = m.pessoa_id AND n.codigo = 'link_conta'
                   AND SUBSTRING_INDEX(n.chave, ':', 2) = SUBSTRING_INDEX(m.chave, ':', 2) AND n.criado_em > m.criado_em - INTERVAL 1 DAY AND n.criado_em <= m.criado_em) > 3",
            'recebeu mais links para entrar do que pode',
        ],
        'Cada e-mail que o RH corrigiu tem autor e motivo, e um aviso só para o endereço antigo' => [
            'SELECT COUNT(*) FROM robos JOIN pessoa_email_correcao USING (pessoa_id)',
            "SELECT r.robo FROM robos r JOIN pessoa_email_correcao c USING (pessoa_id) WHERE c.autor_id IS NULL OR c.motivo = ''
             OR (SELECT COUNT(*) FROM voluntario_email e WHERE e.pessoa_id = c.pessoa_id AND e.chave = CONCAT('email_corrigido:', c.correcao_id)) <> 1",
            'teve o e-mail corrigido sem autor, sem motivo, ou sem um aviso',
        ],
        'Nenhum e-mail dos robôs ficou preso, e nenhum foi barrado' => [
            'SELECT COUNT(*) FROM mensagens',
            "SELECT robo FROM mensagens WHERE estado IN ('pendente', 'enviando', 'incerto', 'falhou', 'bloqueado')",
            'tem um e-mail que não saiu',
        ],
    ];

    private FotosEmDisco $fotos;

    public function __construct(private Banco $banco, Armazens $armazens)
    {
        $this->fotos = new FotosEmDisco($banco, $armazens);
    }

    /** @return list<array{frase: string, vezes: int, da_temporada: bool, falhas: list<array{robo: string, passo: string, detalhe: string}>}> as robos/relatorio.ts reads it. da_temporada: only a whole season gets there */
    public function conferir(): array
    {
        $regras = [];
        foreach (self::LISTA + RegrasDaSelecao::LISTA + RegrasDaAlocacao::LISTA as $frase => [$quantas, $quem, $detalhe]) {
            $robos = array_unique($this->banco->coluna(self::ROBOS . $quem));
            sort($robos);
            $regras[] = [
                'frase' => $frase,
                'vezes' => (int) $this->banco->valor(self::ROBOS . $quantas),
                'da_temporada' => !isset(self::LISTA[$frase]),
                'falhas' => array_map(static fn(string $robo): array => ['robo' => $robo, 'passo' => 'no banco, no fim', 'detalhe' => $detalhe], $robos),
            ];
        }
        return [...$regras, $this->fotosNoLugar(), $this->ninguemDeFora()];
    }

    /** Each photo has its two files, and they are the drawing of that very robot. */
    private function fotosNoLugar(): array
    {
        $linhas = $this->banco->linhas(self::ROBOS . 'SELECT r.robo, f.armazem, f.codigo FROM registros r JOIN pessoa_foto f USING (pessoa_id) ORDER BY r.robo');
        $erradas = array_filter($linhas, fn(array $f): bool => $this->fotos->robo($f['armazem'], $f['codigo']) !== $f['robo']);
        return [
            'frase' => 'A foto guardada de cada pessoa é a que ela mandou, nos dois tamanhos',
            'vezes' => count($linhas),
            'da_temporada' => false,
            'falhas' => array_map(static fn(array $f): array => ['robo' => $f['robo'], 'passo' => 'no disco, no fim', 'detalhe' => 'falta um arquivo da foto, ou é a de outra pessoa'], array_values($erradas)),
        ];
    }

    /** Of our events, the queue has messages for robots and for nobody else. Here the culprit is not a robot, and is not named. */
    private function ninguemDeFora(): array
    {
        $dosEventos = 'FROM voluntario_email e JOIN voluntario_campanha c USING (campanha_id) WHERE c.codigo IN (' . Banco::marcas(Robo::EVENTOS) . ')';
        $deFora = (int) $this->banco->valor(self::ROBOS . "SELECT COUNT(*) $dosEventos AND e.pessoa_id NOT IN (SELECT pessoa_id FROM registros)", Robo::EVENTOS);
        return [
            'frase' => 'Só robôs receberam e-mails sobre os eventos dos robôs',
            'vezes' => (int) $this->banco->valor("SELECT COUNT(*) $dosEventos", Robo::EVENTOS),
            'da_temporada' => false,
            'falhas' => $deFora === 0 ? [] : [['robo' => '(ninguém dos robôs)', 'passo' => 'no banco, no fim', 'detalhe' => "$deFora mensagem(ns) para quem não é robô"]],
        ];
    }
}
