<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Model\User;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Formulario\Envios;
use Baja\Voluntario\Fotos;
use Baja\Voluntario\SigilosasGuardadas;

/**
 * A copy of everything these tables hold about one person, for when they ask
 * for it, which the law (LGPD) lets them do (BAJAAPP-119).
 *
 * COMPLETE, OR NOT AT ALL. It has the CPF and the sensitive answers too, so
 * it needs the three permissions in every program, and the encryption key.
 * Each of those reads is written down, as anywhere else.
 *
 * WHAT HR WROTE FOR ITSELF (the reasons of a refusal, of a standing, of an
 * evaluation) comes out only when whoever makes the copy asks for it. The
 * person never reads these on their page, so the copy does not hand them over
 * by accident: it says that a note exists, and how many. The same for the
 * result of a round that was not published yet.
 *
 * WHAT IS LEFT OUT, on purpose:
 *   - who in the staff wrote or decided something: that is about them;
 *   - that another record looks like this one (pessoa_duplicata), or was
 *     joined to it by mistake: it would tell the person about somebody else;
 *   - that the CPF they typed is on another record, for the same reason, and
 *     the last digits we keep only in that case;
 *   - the fingerprints of the CPF and of one-time links, which are only
 *     useful to the system.
 * ExportacaoPessoaTest fails when a new column about a person is in neither
 * the copy nor its list of what is left out.
 *
 * NOT HERE: certificates, the judge-area login, the forum account. The
 * command says so.
 */
final class ExportacaoPessoa
{
    /**
     * Title => query. "{em}" is every record of the person. A column named
     * "#..." has a code of ours, to be written in words, "?..." is yes or no,
     * "%..." is the fields a change touched (Registro), and "!..." is what HR
     * wrote for itself.
     */
    private const SECOES = [
        // A CPF that is on another record reads as given, nothing more: the other person is not their business.
        'Cadastro' => 'SELECT p.nome AS "Nome", p.apelido AS "Apelido", p.telefone AS "Telefone", p.empresa AS "Empresa", p.empresa_cidade AS "Cidade da empresa", p.outras_areas AS "Outras áreas", p.usuario_forum AS "Usuário do fórum informado",
            p.forum_user_id AS "Número da conta do fórum ligada", u.username AS "Login na área de juízes", p.sae_associado AS "?Associação à SAE BRASIL", p.identidade_meio AS "#Identidade conferida por", p.identidade_conferida_em AS "Identidade conferida em",
            p.origem AS "#Origem do cadastro", p.criado_em AS "Criado em", p.atualizado_em AS "Atualizado em", p.sem_convites_em AS "Pediu para não receber convites em", p.camiseta AS "Tamanho da camiseta",
            IF(p.cpf_situacao = "em_conflito", "informado", p.cpf_situacao) AS "#O que você disse do CPF", p.codigo AS "Código"
            FROM pessoa p LEFT JOIN user u USING (user_id) WHERE p.pessoa_id IN ({em}) ORDER BY p.unida_a_id IS NOT NULL, p.pessoa_id',
        'E-mails' => 'SELECT email AS "E-mail", principal AS "?É para onde escrevemos", confirmado_em AS "Confirmado em", trazido_por_conta AS "Veio da conta do fórum de número", criado_em AS "Guardado em" FROM pessoa_email WHERE pessoa_id IN ({em}) ORDER BY email_id',
        'E-mails que o RH corrigiu' => 'SELECT email_antigo AS "Antes", motivo AS "!Motivo", criado_em AS "Quando" FROM pessoa_email_correcao WHERE pessoa_id IN ({em}) ORDER BY correcao_id',
        'E-mails que esperam a sua confirmação' => 'SELECT email AS "E-mail", criado_em AS "Pedido em", expira_em AS "O link vale até" FROM pessoa_email_pendente WHERE pessoa_id IN ({em}) ORDER BY pendente_id',
        'Mudanças do seu nome' => 'SELECT nome_antes AS "Antes", nome_depois AS "Depois", criado_em AS "Quando", decidido_em AS "Conferida pelo RH em" FROM pessoa_nome_mudanca WHERE pessoa_id IN ({em}) ORDER BY mudanca_id',
        'Conta do fórum: ligações' => 'SELECT criado_em AS "Quando", acao AS "#O quê", meio AS "#Como", forum_user_id AS "Número da conta", motivo AS "!Motivo" FROM pessoa_conta_mudanca WHERE pessoa_id IN ({em}) ORDER BY mudanca_id',
        'Foto' => 'SELECT enviada_em AS "Enviada em" FROM pessoa_foto WHERE pessoa_id IN ({em}) ORDER BY enviada_em DESC, foto_id DESC LIMIT 1',
        'Fotos que o RH retirou ou trocou' => 'SELECT criado_em AS "Quando", IF(codigo_novo IS NULL, "Retirou", "Trocou por outra") AS "O quê", motivo AS "Motivo", trocada_em AS "Substituída por outra em" FROM pessoa_foto_remocao WHERE pessoa_id IN ({em}) ORDER BY remocao_id',
        'Formação' => 'SELECT nivel AS "#Nível", curso AS "Curso", escola AS "Escola", ano_conclusao AS "Ano de conclusão", concluida AS "?Concluída", confirmada_em AS "Você confirmou em" FROM pessoa_formacao WHERE pessoa_id IN ({em}) ORDER BY formacao_id',
        'Áreas de atuação' => 'SELECT a.nome AS "Área" FROM pessoa_area p JOIN area_atuacao a USING (area_id) WHERE p.pessoa_id IN ({em}) ORDER BY a.nome',
        'Vínculos com equipes' => 'SELECT t.nome AS "Tipo", v.equipe AS "Equipe", v.escola AS "Escola", g.nome AS "Programa", v.inicio AS "Início", v.fim AS "Fim", v.origem AS "#Origem", v.criado_em AS "Guardado em"
            FROM pessoa_vinculo v JOIN tipo_vinculo t USING (tipo_vinculo_id) LEFT JOIN programa g USING (programa_id) WHERE v.pessoa_id IN ({em}) ORDER BY v.vinculo_id',
        'Vínculo com equipes: o que você respondeu' => 'SELECT r.tem_vinculo AS "?Você escolheu", r.texto AS "Resposta", g.nome AS "Programa", r.criado_em AS "Respondido em", r.substituida_em AS "Trocada por outra em"
            FROM pessoa_relacao_equipe r JOIN programa g USING (programa_id) WHERE r.pessoa_id IN ({em}) ORDER BY r.relacao_id',
        'Vínculo com equipes: como avaliamos' => 'SELECT COALESCE(r.texto, "Não") AS "Resposta", a.resultado AS "#Resultado", a.motivo AS "!Motivo", a.criado_em AS "Avaliado em",
            (SELECT GROUP_CONCAT(COALESCE(x.equipe, k.nome) ORDER BY x.restricao_id SEPARATOR ", ") FROM pessoa_relacao_restricao x LEFT JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE x.avaliacao_id = a.avaliacao_id) AS "Fica fora de"
            FROM pessoa_relacao_avaliacao a JOIN pessoa_relacao_equipe r USING (relacao_id) WHERE r.pessoa_id IN ({em}) ORDER BY a.avaliacao_id',
        'Participações que você informou' => 'SELECT g.nome AS "Programa", p.quantidade AS "Quantas", p.declarado_em AS "Informado em" FROM pessoa_participacoes p JOIN programa g USING (programa_id) WHERE p.pessoa_id IN ({em}) ORDER BY g.nome',
        'Cargos' => 'SELECT c.nome AS "Cargo", g.nome AS "Programa", p.inicio AS "Desde", p.expira_em AS "Até", p.motivo AS "!Motivo", p.criado_em AS "Guardado em"
            FROM pessoa_cargo p JOIN cargo c USING (cargo_id) JOIN programa g USING (programa_id) WHERE p.pessoa_id IN ({em}) ORDER BY p.inicio, p.pessoa_cargo_id',
        'Credenciais' => 'SELECT t.nome AS "Credencial", p.inicio AS "Desde", p.fim AS "Até", p.criado_em AS "Guardado em" FROM pessoa_credencial p JOIN tipo_credencial t USING (tipo_credencial_id) WHERE p.pessoa_id IN ({em}) ORDER BY p.inicio, p.credencial_id',
        'Comitês' => 'SELECT c.nome AS "Comitê", f.nome AS "Função", p.inicio AS "Desde", p.fim AS "Até", p.criado_em AS "Guardado em"
            FROM pessoa_comite p JOIN comite c USING (comite_id) JOIN comite_funcao f USING (comite_funcao_id) WHERE p.pessoa_id IN ({em}) ORDER BY p.inicio, p.pessoa_comite_id',
        'Histórico de atividades' => 'SELECT h.historico_id AS "Registro", h.tipo AS "#Tipo", h.substitui_id AS "Corrige o registro", a.nome AS "Atividade", h.atividade_texto AS "Qual", h.ano AS "Ano", COALESCE(h.evento_id, h.evento_texto) AS "Evento", h.dia AS "Dia", r.nome AS "Etapa",
            h.certeza AS "#Certeza", h.da_pessoa AS "?Escrito por você", h.resultado AS "#Resultado", h.motivo AS "!Motivo da correção", h.criado_em AS "Guardado em"
            FROM voluntario_historico h JOIN atividade_catalogo a USING (atividade_catalogo_id) LEFT JOIN voluntario_rodada r USING (rodada_id) WHERE h.pessoa_id IN ({em}) ORDER BY h.historico_id',
        'Histórico: o que você disse que está errado' => 'SELECT p.historico_id AS "Registro", p.texto AS "O que você escreveu", p.criado_em AS "Quando", p.respondido_em AS "Conferido pelo RH em", p.corrigido AS "?Foi corrigido"
            FROM voluntario_historico_apontamento p JOIN voluntario_historico h USING (historico_id) WHERE h.pessoa_id IN ({em}) ORDER BY p.apontamento_id',
        'Atividades que você lidera' => 'SELECT COALESCE(a.nome, k.nome) AS "Atividade", r.nome AS "Etapa", l.criado_em AS "Desde"
            FROM voluntario_atividade_lider l JOIN voluntario_atividade a USING (atividade_id) JOIN atividade_catalogo k USING (atividade_catalogo_id) JOIN voluntario_rodada r USING (rodada_id) WHERE l.pessoa_id IN ({em}) ORDER BY l.criado_em',
        'Cadastro de voluntário' => 'SELECT g.nome AS "Programa", c.estado AS "#Situação", c.origem AS "#Origem", c.enviado_em AS "Enviado em",
            c.motivacao AS "Por que quer participar", c.nunca_participou_em AS "Disse que nunca participou em", k.nome AS "Cargo que a planilha sugeriu", c.criado_em AS "Criado em"
            FROM voluntario_cadastro c JOIN programa g USING (programa_id) LEFT JOIN cargo k ON k.cargo_id = c.cargo_sugerido_id WHERE c.pessoa_id IN ({em}) ORDER BY c.cadastro_id',
        'Cadastro de voluntário: cada mudança' => 'SELECT g.nome AS "Programa", m.criado_em AS "Quando", m.de AS "#De", m.para AS "#Para", m.origem AS "#Por", m.mensagem AS "Mensagem para você", m.motivo AS "!Motivo"
            FROM voluntario_cadastro_mudanca m JOIN voluntario_cadastro c USING (cadastro_id) JOIN programa g USING (programa_id) WHERE c.pessoa_id IN ({em}) ORDER BY m.mudanca_id',
        'Inscrições' => 'SELECT c.nome AS "Evento", i.estado AS "#Situação", i.origem AS "#Origem", i.enviada_em AS "Enviada em", i.equipes_confirmada_em AS "Conferiu a resposta sobre equipes em", i.criado_em AS "Criada em" FROM voluntario_inscricao i JOIN voluntario_campanha c USING (campanha_id) WHERE i.pessoa_id IN ({em}) ORDER BY i.inscricao_id',
        'Eventos em que você desligou o e-mail sobre mudanças' => 'SELECT c.nome AS "Evento", x.criado_em AS "Desde" FROM voluntario_aviso_desligado x JOIN voluntario_campanha c USING (campanha_id) WHERE x.pessoa_id IN ({em}) ORDER BY x.criado_em, x.campanha_id',
        'Eventos abertos para você' => 'SELECT c.nome AS "Evento", x.criado_em AS "Desde", x.motivo AS "!Motivo" FROM voluntario_campanha_excecao x JOIN voluntario_campanha c USING (campanha_id) WHERE x.pessoa_id IN ({em}) ORDER BY x.criado_em, x.campanha_id',
        'Suas inscrições: cada mudança' => 'SELECT k.nome AS "Evento", r.nome AS "Etapa", m.criado_em AS "Quando", m.de AS "#De", m.para AS "#Para", m.origem AS "#Por", m.motivo AS "!Motivo"
            FROM voluntario_candidatura_mudanca m JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha k USING (campanha_id) JOIN voluntario_inscricao i USING (inscricao_id)
            WHERE i.pessoa_id IN ({em}) AND (r.resultado_publicado_em IS NOT NULL OR m.origem IN ("pessoa", "importacao") OR m.para = "desistiu") ORDER BY m.mudanca_id',
        'Quando a equipe incluiu você sem inscrição' => 'SELECT k.nome AS "Evento", r.nome AS "Etapa", n.criado_em AS "Quando", n.motivo AS "!Motivo"
            FROM voluntario_inclusao n JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha k USING (campanha_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id IN ({em}) ORDER BY n.inclusao_id',
        'Resultados que ainda não saíram' => 'SELECT DISTINCT k.nome AS "Evento", r.nome AS "Etapa", "O resultado ainda não foi publicado. Depois dele, peça outra cópia." AS "Aviso"
            FROM voluntario_candidatura c JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha k USING (campanha_id) JOIN voluntario_inscricao i USING (inscricao_id)
            WHERE i.pessoa_id IN ({em}) AND r.resultado_publicado_em IS NULL AND EXISTS (SELECT 1 FROM voluntario_candidatura_mudanca m WHERE m.candidatura_id = c.candidatura_id AND m.origem NOT IN ("pessoa", "importacao")
                UNION ALL SELECT 1 FROM voluntario_selecao_candidato x WHERE x.candidatura_id = c.candidatura_id) ORDER BY k.nome, r.nome',
        // Only the run that took effect: the others are drafts, with the same facts.
        'Como a seleção decidiu' => 'SELECT k.nome AS "Evento", r.nome AS "Etapa", s.aprovada_em AS "Aprovada em", x.resultado AS "#Resultado", x.ordem AS "Lugar na ordem", x.faixa AS "Prioridade", IF(x.reservado = 1, 1, NULL) AS "?Vaga reservada para novatos",
            x.explicacao AS "Explicação", x.motivo AS "!Motivo"
            FROM voluntario_selecao_candidato x JOIN voluntario_selecao s USING (selecao_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha k USING (campanha_id) JOIN voluntario_candidatura c USING (candidatura_id)
            JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id IN ({em}) AND s.estado = "aprovada" AND r.resultado_publicado_em IS NOT NULL ORDER BY s.selecao_id',
        'Decisões da equipe na seleção' => 'SELECT k.nome AS "Evento", r.nome AS "Etapa", a.criado_em AS "Quando", a.decisao AS "#Decisão", a.regra AS "Regra número", a.motivo AS "!Motivo", a.desfeita_em AS "Desfeita em"
            FROM voluntario_selecao_alteracao a JOIN voluntario_selecao s USING (selecao_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha k USING (campanha_id) JOIN voluntario_candidatura c USING (candidatura_id)
            JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id IN ({em}) AND s.estado = "aprovada" AND r.resultado_publicado_em IS NOT NULL ORDER BY a.alteracao_id',
        'Pedidos de juízes chefes por você' => 'SELECT r.nome AS "Etapa", p.criado_em AS "Quando", p.motivo AS "!Motivo", p.retirado_em AS "Retirado em" FROM voluntario_pedido_chefe p JOIN voluntario_rodada r USING (rodada_id) WHERE p.pessoa_id IN ({em}) ORDER BY p.pedido_id',
        // One row for each day they read. It is kept as they read it, so the names come from there, with the activity at the top in brackets.
        'Suas atividades no evento' => 'SELECT k.nome AS "Evento", r.nome AS "Etapa", e.numero AS "Envio número", e.criado_em AS "Enviado em", IF(JSON_LENGTH(e.conteudo) = 0, "Sem atividades por enquanto", NULL) AS "Aviso",
            d.dia AS "Dia", d.inicio AS "De", d.fim AS "Até", (SELECT GROUP_CONCAT(CONCAT(x.nome, COALESCE(CONCAT(" (", x.topo, ")"), "")) ORDER BY x.n SEPARATOR ", ") FROM JSON_TABLE(d.atividades, "$[*]" COLUMNS (n FOR ORDINALITY, nome VARCHAR(255) PATH "$.nome", topo VARCHAR(255) PATH "$.topo")) x) AS "Atividades",
            (SELECT GROUP_CONCAT(CONCAT(x.nome, COALESCE(CONCAT(" (", x.topo, ")"), "")), ", das ", SUBSTR(x.inicio, 12, 5), " às ", SUBSTR(x.fim, 12, 5) ORDER BY x.n, x.m SEPARATOR "; ") FROM JSON_TABLE(d.feito, "$[*]" COLUMNS (n FOR ORDINALITY, inicio VARCHAR(19) PATH "$.inicio", fim VARCHAR(19) PATH "$.fim", NESTED PATH "$.atividades[*]" COLUMNS (m FOR ORDINALITY, nome VARCHAR(255) PATH "$.nome", topo VARCHAR(255) PATH "$.topo"))) x) AS "O que você já tinha feito no dia",
            IF(COALESCE(d.n, 1) = 1, e.mensagem, NULL) AS "Mensagem da equipe para você", e.encerrado_em AS "Deixou de valer em"
            FROM voluntario_alocacao_envio e JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha k USING (campanha_id) JOIN voluntario_inscricao i USING (inscricao_id)
            LEFT JOIN JSON_TABLE(e.conteudo, "$[*]" COLUMNS (n FOR ORDINALITY, dia VARCHAR(10) PATH "$.dia", inicio VARCHAR(19) PATH "$.inicio", fim VARCHAR(19) PATH "$.fim", atividades JSON PATH "$.atividades", feito JSON PATH "$.feito")) d ON TRUE
            WHERE i.pessoa_id IN ({em}) ORDER BY e.envio_id, d.n',
        'Suas atividades: o que você respondeu' => 'SELECT k.nome AS "Evento", r.nome AS "Etapa", e.numero AS "Sobre o envio número", a.criado_em AS "Quando", a.resposta AS "#Resposta",
            (SELECT GROUP_CONCAT(DATE_FORMAT(x.dia, "%d/%m/%Y") ORDER BY x.dia SEPARATOR ", ") FROM JSON_TABLE(a.dias, "$[*]" COLUMNS (dia DATE PATH "$")) x) AS "Dias em que não pode",
            IF(a.origem = "pessoa", a.comentario, NULL) AS "Comentário", a.origem AS "#Por", IF(a.origem = "rh", a.comentario, NULL) AS "!O que a equipe anotou"
            FROM voluntario_alocacao_resposta a JOIN voluntario_alocacao_envio e USING (envio_id) JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha k USING (campanha_id) JOIN voluntario_inscricao i USING (inscricao_id)
            WHERE i.pessoa_id IN ({em}) ORDER BY a.resposta_id',
        // What HR is still changing and nobody was told. That it exists, and not what it is.
        'Suas atividades: ainda em preparo' => 'SELECT DISTINCT k.nome AS "Evento", r.nome AS "Etapa", "A equipe ainda está preparando as suas atividades. Depois que elas forem enviadas, peça outra cópia." AS "Aviso"
            FROM voluntario_alocacao a JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha k USING (campanha_id) JOIN voluntario_inscricao i USING (inscricao_id)
            WHERE i.pessoa_id IN ({em}) AND r.resultado_publicado_em IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM voluntario_alocacao_envio e WHERE e.candidatura_id = a.candidatura_id AND e.criado_em >= COALESCE(a.encerrada_em, a.criado_em)) ORDER BY k.nome, r.nome',
        'Suas atividades: anotações da equipe' => 'SELECT k.nome AS "Evento", r.nome AS "Etapa", a.motivo AS "!Ao dar uma atividade", a.encerrada_motivo AS "!Ao tirar uma atividade"
            FROM voluntario_alocacao a JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha k USING (campanha_id) JOIN voluntario_inscricao i USING (inscricao_id)
            WHERE i.pessoa_id IN ({em}) AND r.resultado_publicado_em IS NOT NULL AND (a.motivo IS NOT NULL OR a.encerrada_motivo IS NOT NULL) ORDER BY a.alocacao_id',
        'Acessos que as atividades lhe deram' => 'SELECT k.nome AS "Evento", r.nome AS "Etapa", o.name AS "Papel na área de juízes", x.criado_em AS "Desde", g.valid_until AS "Até", g.revoked_at AS "Retirado em"
            FROM voluntario_papel_dado x JOIN user_role g USING (grant_id) JOIN role o USING (role_id) JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha k USING (campanha_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id IN ({em}) ORDER BY x.grant_id',
        'Sua presença nas atividades' => 'SELECT k.nome AS "Evento", r.nome AS "Etapa", m.dia AS "Dia", COALESCE(a.nome, t.nome) AS "Atividade", m.marca AS "#Presença", m.marcado_em AS "Marcada em"
            FROM voluntario_presenca m JOIN voluntario_atividade a USING (atividade_id) JOIN atividade_catalogo t USING (atividade_catalogo_id) JOIN voluntario_rodada r ON r.rodada_id = a.rodada_id JOIN voluntario_campanha k USING (campanha_id)
            JOIN voluntario_candidatura c ON c.candidatura_id = m.candidatura_id JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id IN ({em}) ORDER BY m.dia, a.ordem, m.atividade_id',
        'Disponibilidade' => 'SELECT r.nome AS "Etapa", d.inicio AS "De", d.fim AS "Até", d.nota AS "Observação"
            FROM voluntario_disponibilidade d JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id IN ({em}) ORDER BY d.inicio',
        'Preferências' => 'SELECT r.nome AS "Etapa", p.ordem AS "Ordem", COALESCE(a.nome, k.nome) AS "Atividade" FROM voluntario_preferencia p JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_rodada r USING (rodada_id)
            JOIN voluntario_atividade a ON a.atividade_id = p.atividade_id JOIN atividade_catalogo k USING (atividade_catalogo_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id IN ({em}) ORDER BY r.rodada_id, p.ordem',
        'Itens da seleção' => 'SELECT r.nome AS "Etapa", t.nome AS "Item", p.estado AS "#Situação", p.prazo AS "Prazo só para você", p.endereco AS "Documento", p.recebido_em AS "Recebido em", p.atualizado_em AS "Atualizado em"
            FROM voluntario_item_pessoa p JOIN voluntario_item t USING (item_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id IN ({em}) ORDER BY p.atualizado_em',
        'Lembretes' => 'SELECT t.nome AS "Item", l.prazo AS "Prazo", l.dias AS "Dias antes", l.criado_em AS "Lembrete de"
            FROM voluntario_lembrete l JOIN voluntario_item t USING (item_id) JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id IN ({em}) ORDER BY l.criado_em, l.dias DESC',
        'Textos que você viu ou aceitou' => 'SELECT t.titulo AS "Texto", t.versao AS "Versão", t.endereco AS "Endereço", a.tipo AS "#O quê", a.criado_em AS "Quando", a.retirado_em AS "Retirado em" FROM voluntario_aceite a JOIN voluntario_texto t USING (texto_id) WHERE a.pessoa_id IN ({em}) ORDER BY a.aceite_id',
        'E-mails que mandamos' => 'SELECT m.assunto AS "Modelo", c.nome AS "Evento", COALESCE(d.email, q.email) AS "Para", e.estado AS "#Situação", e.erro AS "#Problema", e.tentativas AS "Tentativas", e.enviado_em AS "Enviado em", e.criado_em AS "Criado em", IF(e.estado = \'pendente\', e.enviar_apos, NULL) AS "Sai depois de"
            FROM voluntario_email e JOIN voluntario_email_modelo m USING (modelo_id) LEFT JOIN voluntario_campanha c ON c.campanha_id = e.campanha_id LEFT JOIN pessoa_email d ON d.email_id = e.email_id LEFT JOIN pessoa_email_pendente q ON q.pendente_id = e.pendente_id WHERE e.pessoa_id IN ({em}) ORDER BY e.email_fila_id',
        'Links de acesso' => 'SELECT l.finalidade AS "#Para quê", c.nome AS "Evento", d.email AS "Mandado para", l.criado_em AS "Criado em",
            IF(l.finalidade = "convite" AND c.estado = "aberta", GREATEST(l.expira_em, COALESCE(c.fecha_em, l.expira_em)), l.expira_em) AS "Vale até", l.usado_em AS "Usado em", l.usado_por_conta AS "Usado pela conta do fórum número", l.cancelado_em AS "Cancelado em"
            FROM pessoa_link l JOIN pessoa_email d USING (email_id) LEFT JOIN voluntario_campanha c ON c.campanha_id = l.campanha_id WHERE l.pessoa_id IN ({em}) ORDER BY l.link_id',
        // Mostly which fields changed: what they had before was never kept (Baja\Registro\Registro).
        'Mudanças no seu cadastro' => 'SELECT r.criado_em AS "Quando", r.acao AS "#O quê", r.quem AS "#Por",
            (SELECT c.nome FROM voluntario_campanha c WHERE c.programa_id = r.programa_id AND c.codigo = SUBSTRING_INDEX(r.alvo, "/", 1)) AS "Evento",
            IF(r.acao LIKE "lider.%", (SELECT k.nome FROM atividade_catalogo k WHERE k.programa_id = r.programa_id AND k.codigo = SUBSTRING_INDEX(r.alvo, "/", -1)), NULL) AS "Atividade",
            IF(r.acao LIKE "presenca.%", (SELECT CONCAT(k.nome, " em ", DATE_FORMAT(SUBSTRING_INDEX(r.alvo, "/", -1), "%d/%m/%Y")) FROM atividade_catalogo k
                WHERE k.programa_id = r.programa_id AND k.codigo = SUBSTRING_INDEX(SUBSTRING_INDEX(r.alvo, "/", -2), "/", 1)), NULL) AS "Presença",
            IF(r.acao LIKE "item_pessoa.%", (SELECT i.nome FROM voluntario_item i JOIN voluntario_rodada o USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id)
                WHERE c.programa_id = r.programa_id AND CONCAT(c.codigo, "/", o.codigo, "/", i.codigo) = r.alvo), NULL) AS "Item",
            IF(JSON_LENGTH(r.campos) = 0, NULL, JSON_OBJECT("campos", r.campos, "antes", r.antes, "depois", r.depois)) AS "%O que mudou"
            FROM voluntario_registro r WHERE r.pessoa_id IN ({em}) AND r.acao NOT IN ("pessoa.separar", "pessoa.diferente")
              AND NOT (r.acao = "pessoa.unir" AND (SELECT p.unida_a_id FROM pessoa p WHERE p.pessoa_id = r.pessoa_id) IS NULL) ORDER BY r.registro_id',
        // The last one, so that it has the reads made for this very copy.
        'Quando lemos seu CPF ou seus dados sensíveis' => 'SELECT criado_em AS "Quando", tipo AS "#O quê", finalidade AS "Para quê" FROM pessoa_acesso_restrito WHERE pessoa_id IN ({em}) ORDER BY acesso_id',
    ];

    /** Codes that are not just the word without its accents and spaces. */
    private const PALAVRAS = [
        'alocado' => 'Alocação nos nossos registros, sem conferência', 'aceite' => 'Aceitou', 'anulacao' => 'Anulação', 'ciencia' => 'Viu', 'consentimento' => 'Consentiu', 'convite' => 'Convite', 'conta' => 'Ligar a conta', 'separada' => 'Tirada de vez',
        'cpf' => 'CPF', 'declarado' => 'Você informou', 'e-cpf' => 'e-CPF', 'elegivel' => 'Elegível', 'email' => 'Pelo e-mail', 'especializacao' => 'Especialização', 'gov.br' => 'gov.br', 'graduacao' => 'Graduação',
        'importacao' => 'Planilha de anos anteriores', 'inscricao' => 'Inscrição', 'motivo_situacao' => 'Motivo de uma situação', 'nao_elegivel' => 'Não elegível', 'nao_entregue' => 'Não entregue', 'nao_selecionado' => 'Não selecionado',
        'pessoa' => 'Você', 'resposta_sigilosa' => 'Respostas sensíveis', 'rh' => 'Equipe de RH', 'em_analise' => 'Em análise', 'falta_informacao' => 'Falta informação', 'medio' => 'Ensino médio', 'nao_tem' => 'Não tem', 'nao_guardado' => 'Não guardado', 'de_novo' => 'Pedimos para você escrever de novo', 'contato' => 'E-mail e telefone', 'confirmacao' => 'Confirmação', 'uniao' => 'União de cadastros', 'selecao' => 'Seleção', 'confirmada' => 'Confirmou', 'nao_posso' => 'Disse que não pode', 'concorrer' => 'Concorrer com os outros', 'espera' => 'Fim da lista de espera', 'tecnico' => 'Técnico', 'probatorio' => 'Probatório', 'observacao' => 'Em observação', 'endereco_recusado' => 'Endereço recusado',
        'usuario' => 'Equipe de RH', 'desconhecido' => 'Não ficou registrado', 'pessoa.criar' => 'Cadastro criado', 'pessoa.mudar' => 'Cadastro mudado', 'pessoa.unir' => 'Dois cadastros seus viraram um', 'pessoa.informar_cpf' => 'Você escreveu o seu CPF',
        'lider.criar' => 'Você virou líder de uma atividade', 'lider.apagar' => 'Você deixou de ser líder de uma atividade', 'item_pessoa.criar' => 'Item da seleção marcado', 'item_pessoa.mudar' => 'Item da seleção mudado', 'item_pessoa.apagar' => 'Item da seleção desmarcado',
        'inclusao' => 'Completar o cadastro', 'manual' => 'Escrito pela equipe', 'inclusao.incluir' => 'A equipe incluiu você em um evento, sem inscrição', 'inclusao.reenviar' => 'Mandamos outro link para você completar o cadastro',
        'cozinha.nomear' => 'A equipe deu um nome, para a cozinha, ao que você escreveu sobre comida', 'cozinha.tirar_nome' => 'A equipe tirou o nome que tinha dado para a cozinha',
        'veio' => 'Veio', 'parte' => 'Veio em parte do dia', 'faltou' => 'Não veio', 'presenca.criar' => 'Presença marcada', 'presenca.mudar' => 'Presença corrigida', 'presenca.apagar' => 'Marca de presença retirada',
        'excecao.criar' => 'Evento aberto para você', 'excecao.mudar' => 'Evento aberto para você: motivo mudado', 'excecao.apagar' => 'Evento deixou de estar aberto para você',
    ];

    /** The fields of a change (Registro::pessoa(), Assunto::campos()), in words. */
    private const CAMPOS = [
        'nome' => 'Nome', 'apelido' => 'Apelido', 'telefone' => 'Telefone', 'empresa' => 'Empresa', 'cidade' => 'Cidade da empresa', 'camiseta' => 'Tamanho da camiseta', 'usuario_forum' => 'Usuário do fórum',
        'sae_associado' => 'Associação à SAE BRASIL', 'sem_convites' => 'Não receber convites', 'identidade' => 'Conferência da identidade', 'cpf' => 'CPF', 'emails' => 'E-mails', 'formacao' => 'Formação', 'areas' => 'Áreas de atuação', 'outras_areas' => 'Outras áreas',
        'vinculos' => 'Vínculos com equipes', 'participacoes' => 'Participações que você informou', 'foto' => 'Foto', 'guardadas' => 'Resposta guardada para o próximo evento', 'inscricoes' => 'Inscrições', 'itens' => 'Respostas enviadas depois da inscrição', 'dias' => 'Dias em que você pode ajudar', 'preferencias' => 'Atividades preferidas', 'pedido' => 'Pedido para ser voluntário',
        'motivacao' => 'Por que quer participar', 'nunca_participou' => 'Nunca participou', 'cargo_sugerido' => 'Cargo que a planilha sugeriu',
        'estado' => 'Situação', 'prazo' => 'Prazo', 'endereco' => 'Documento', 'recebido_em' => 'Recebido em', 'motivo' => 'Motivo', 'marca' => 'Presença',
    ];

    /** How a picture is written inside a page: this, and its bytes in letters. */
    private const IMAGEM = 'data:image/jpeg;base64,';

    /** In the place of what HR wrote for itself, when the copy goes without it. */
    public const ANOTACAO = '(anotação interna da equipe, que não está nesta cópia)';

    public function __construct(private Banco $banco, private Pessoas $pessoas, private CofreCpf $cpf, private FichaPessoa $ficha, private Envios $envios, private SigilosasGuardadas $guardadas, private AcessoPessoa $acesso, private Fotos $fotos)
    {
    }

    /**
     * @param string $pedido the request's reference: it goes into the log of restricted reads
     * @param bool $comAnotacoes also what HR wrote for itself
     * @return array<string, list<array<string, string>>> section => rows of label => value, without what is empty
     * @throws Recusado SEM_PERMISSAO, SEM_CHAVE
     */
    public function montar(int $pessoaId, User $leitor, string $pedido, bool $comAnotacoes = false): array
    {
        self::exigirPermissao($leitor);
        ExclusaoPessoa::exigirPedido($pedido);
        $registros = $this->pessoas->registros($pessoaId);
        $finalidade = "Pedido $pedido: cópia dos dados";
        $cpf = $this->cpf->ler($pessoaId, $leitor, $finalidade);
        $partes = [];
        foreach (self::SECOES as $titulo => $sql) {
            if ($titulo === array_key_last(self::SECOES)) {
                $partes += $this->situacoes($registros, $leitor, $finalidade, $comAnotacoes) + $this->respostas($registros, $leitor, $finalidade) + $this->guardada($pessoaId, $leitor, $finalidade);
            }
            $partes[$titulo] = array_map(static fn(array $l) => self::emPalavras($l, $comAnotacoes), $this->banco->linhas(str_replace('{em}', Banco::marcas($registros), $sql), $registros));
            if ($titulo === 'Cadastro' && $cpf !== null) {
                $partes['CPF'] = [['CPF' => $cpf]];
            }
            if ($titulo === 'Foto' && $partes[$titulo] !== []) {
                $partes[$titulo][0]['Foto'] = self::IMAGEM . base64_encode((string) $this->fotos->conteudo($pessoaId));
            }
        }
        return array_filter($partes);
    }

    /** How many notes of HR were left out of this copy. */
    public static function anotacoesDeFora(array $partes): int
    {
        return array_sum(array_map(static fn(array $linhas) => array_sum(array_map(static fn(array $l) => count(array_keys($l, self::ANOTACAO, true)), $linhas)), $partes));
    }

    public static function exigirPermissao(User $leitor): void
    {
        foreach ([Permission::VOLUNTARIO_MANAGE, Permission::VOLUNTARIO_READ_CPF, Permission::VOLUNTARIO_READ_SENSITIVE] as $permissao) {
            if (!Authorization::canEverywhere($leitor, $permissao)) {
                throw new Recusado(Recusado::SEM_PERMISSAO, "A cópia tem todos os dados da pessoa, e para isso falta a permissão {$permissao->value} em todos os programas.");
            }
        }
    }

    /** The copy as a page that opens in any browser, with nothing loaded from anywhere. */
    public static function pagina(array $partes, string $data): string
    {
        $e = static fn(string $texto) => nl2br(htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $html = '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Seus dados no sistema de voluntários</title>'
            . '<style>body{font:16px/1.5 sans-serif;max-width:50rem;margin:2rem auto;padding:0 1rem}h2{margin-top:2rem;border-bottom:1px solid #999}dl{margin:1rem 0;padding-left:1rem;border-left:3px solid #ccc}dt{font-weight:bold}dd{margin:0 0 .4rem;overflow-wrap:anywhere}img{max-width:20rem}</style></head><body>'
            . "<h1>Seus dados no sistema de voluntários</h1><p>Cópia feita em {$e($data)}. Aqui está o que o sistema de voluntários guarda sobre você.</p>"
            . (self::anotacoesDeFora($partes) === 0 ? '' : '<p>Onde está escrito "anotação interna", a equipe anotou algo para uso dela. Se quiser saber mais, responda a quem lhe entregou esta cópia.</p>');
        foreach ($partes as $titulo => $linhas) {
            $html .= "<h2>{$e($titulo)}</h2>";
            foreach ($linhas as $linha) {
                $html .= '<dl>';
                foreach ($linha as $rotulo => $valor) {
                    $html .= "<dt>{$e((string) $rotulo)}</dt><dd>" . (str_starts_with($valor, self::IMAGEM) ? "<img src=\"{$e($valor)}\" alt=\"\">" : $e($valor)) . '</dd>';
                }
                $html .= '</dl>';
            }
        }
        return $html . "</body></html>\n";
    }

    /** @return array<string, list<array<string, string>>> */
    private function situacoes(array $registros, User $leitor, string $finalidade, bool $comAnotacoes): array
    {
        $linhas = $this->banco->linhas(
            'SELECT s.situacao_id, s.situacao AS "#Situação", g.nome AS "Programa", s.inicio AS "Desde", s.expira_em AS "Até", s.criado_em AS "Guardado em" FROM pessoa_situacao s JOIN programa g USING (programa_id)
             WHERE s.pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY s.inicio, s.situacao_id',
            $registros
        );
        return ['Situação' => array_map(
            // Read, and written down as read, only when it goes into the copy.
            fn(array $l) => self::emPalavras(array_diff_key($l, ['situacao_id' => 0])) + ['Motivo' => $comAnotacoes ? $this->ficha->lerMotivoDaSituacao((int) $l['situacao_id'], $leitor, $finalidade) : self::ANOTACAO],
            $linhas
        )];
    }

    /** Every form they filled in, each a section, with the questions as they were asked. @return array<string, list<array<string, string>>> */
    private function respostas(array $registros, User $leitor, string $finalidade): array
    {
        $partes = [];
        $envios = $this->banco->linhas(
            'SELECT e.*, f.nome, c.nome AS onde FROM voluntario_envio e JOIN voluntario_formulario_versao v USING (versao_id) JOIN voluntario_formulario f USING (formulario_id)
             JOIN voluntario_inscricao i ON i.inscricao_id = e.inscricao_id JOIN voluntario_campanha c USING (campanha_id)
             WHERE i.pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY e.envio_id',
            $registros
        );
        foreach ($envios as $n => $e) {
            $respostas = $this->envios->ler((int) $e['envio_id']);
            $escondidas = array_map(static fn(array $v) => $v['valor'], $this->envios->escondidas((int) $e['envio_id']));
            $linhas = [self::emPalavras(['#Situação' => $e['estado'], 'Enviado em' => $e['enviado_em'], 'Começado em' => $e['criado_em'], 'Atualizado em' => $e['atualizado_em'], 'Respostas sensíveis apagadas em' => $e['sensiveis_apagadas_em']])];
            $nomes = $this->envios->nomesDaCozinha((int) $e['envio_id']);
            foreach ($respostas as $r) {
                if ($r['sensivel']) {
                    $this->acesso->registrarLeitura($registros[0], 'resposta_sigilosa', $finalidade, $leitor);
                }
                $valor = self::texto($escondidas[$r['codigo']] ?? $r['valor']);
                $linhas[] = ['Pergunta' => $r['enunciado'], 'Resposta' => $valor === '' ? '(em branco)' : $valor] + (isset($nomes[$r['codigo']]) ? ['Como a cozinha leu' => implode(', ', $nomes[$r['codigo']])] : []);
            }
            $partes[sprintf('Formulário %d: %s, %s', $n + 1, $e['nome'], $e['onde'])] = $linhas;
        }
        return $partes;
    }

    /** @return array<string, list<array<string, string>>> the sensitive answer they asked us to keep for next time */
    private function guardada(int $pessoaId, User $leitor, string $finalidade): array
    {
        $guardadas = $this->guardadas->todas($pessoaId);
        if ($guardadas !== []) {
            $this->acesso->registrarLeitura($pessoaId, 'resposta_sigilosa', $finalidade, $leitor);
        }
        return ['Guardado para o próximo evento, a seu pedido' => array_map(static fn(array $g) => self::emPalavras(['Pergunta' => $g['pergunta'], 'Resposta' => $g['resposta'], 'Guardado em' => $g['guardada_em']]), $guardadas)];
    }

    /** An answer of any type, as Envios gives it. */
    private static function texto(mixed $valor): string
    {
        return match (true) {
            is_bool($valor) => $valor ? 'Sim' : 'Não',
            !is_array($valor) => self::data((string) $valor),
            isset($valor['rotulo']) => (string) $valor['rotulo'],
            isset($valor['inicio']) => 'de ' . self::data($valor['inicio']) . ' a ' . self::data($valor['fim']) . (($valor['nota'] ?? null) === null ? '' : " ({$valor['nota']})"),
            default => implode("\n", array_map(self::texto(...), $valor)),
        };
    }

    /** @return array<string, string> without the empty ones */
    private static function emPalavras(array $linha, bool $comAnotacoes = false): array
    {
        $pronta = [];
        foreach ($linha as $rotulo => $valor) {
            if ($valor === null || $valor === '') {
                continue;
            }
            $pronta[ltrim($rotulo, '#?!%')] = match ($rotulo[0]) {
                '#' => self::PALAVRAS[$valor] ?? ucfirst(str_replace('_', ' ', (string) $valor)),
                '?' => $valor ? 'Sim' : 'Não',
                '!' => $comAnotacoes ? (string) $valor : self::ANOTACAO,
                '%' => self::campos(json_decode((string) $valor, true, flags: JSON_THROW_ON_ERROR)),
                default => self::data((string) $valor),
            };
        }
        return $pronta;
    }

    /** @param array{campos: array<string, string>, antes: ?array<string, mixed>, depois: ?array<string, mixed>} $mudanca as Registro wrote it. A line for each field, with its values when it has them */
    private static function campos(array $mudanca): string
    {
        $linhas = [];
        foreach ($mudanca['campos'] as $campo => $oQue) {
            $valor = static fn(?array $de): ?string => !isset($de[$campo]) ? null : (self::PALAVRAS[$de[$campo]] ?? ucfirst(str_replace('_', ' ', self::data((string) $de[$campo]))));
            $valores = array_filter(['antes' => $valor($mudanca['antes']), 'depois' => $valor($mudanca['depois'])]);
            $linhas[] = self::CAMPOS[$campo] . ': ' . $oQue . ($valores === [] ? '' : ' (' . implode(', ', array_map(static fn(string $q, string $v) => "$q: $v", array_keys($valores), $valores)) . ')');
        }
        return implode("\n", $linhas);
    }

    /** A date of the database as it is written in Brazil; anything else as it is. */
    private static function data(string $texto): string
    {
        return preg_match('/^(\d{4})-(\d\d)-(\d\d)(?: (\d\d:\d\d):\d\d)?$/', $texto, $p) === 1 ? "$p[3]/$p[2]/$p[1]" . (isset($p[4]) ? " $p[4]" : '') : $texto;
    }
}
