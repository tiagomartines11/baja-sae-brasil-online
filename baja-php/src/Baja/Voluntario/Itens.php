<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Alocacao\Conteudo;
use Baja\Voluntario\Alocacao\Versoes;
use Baja\Voluntario\Formulario\Dono;
use Baja\Voluntario\Formulario\Envios;
use Baja\Voluntario\Formulario\Fatos;
use Baja\Voluntario\Formulario\Formularios;
use Baja\Voluntario\Formulario\Respostas;
use Baja\Voluntario\Formulario\ValoresConhecidos;

/**
 * What each selected person still has to do, or to be given (BAJAAPP-119).
 * Every round has its own list, which starts when the round's result is
 * published (Publicacao): before that, somebody selected is treated exactly
 * like somebody who was not. Five kinds ("tipo"):
 *
 *     perguntas    the person answers a form: diet, shirt, hotel nights
 *     confirmacao  the person confirms their place
 *     alocacao     the person confirms the activities and days they were last sent
 *                  (MinhaAlocacao). Not on the list before the first is sent.
 *                  Whoever said that they cannot has answered: HR has to decide
 *     documento    a text to sign; staff write down where it is and when it came back
 *     equipe       staff tick it: "got the shirt"
 *
 * WHETHER AN ITEM IS DONE is worked out, not stored, for the three the person
 * answers: the answers are there, or the candidacy is "confirmado", or the
 * last version is confirmed. So it
 * cannot say "done" when the answers are gone (see Envios about restores).
 *
 * A DEADLINE only starts reminders and puts the person on HR's list of late
 * ones. Nothing is cancelled by itself, and a late answer is still taken.
 */
final class Itens
{
    public const TIPOS = ['perguntas', 'confirmacao', 'alocacao', 'documento', 'equipe'];
    private const DOCUMENTO = ['pendente', 'enviado', 'assinado', 'recusado'];

    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Pessoas $pessoas,
        private Candidaturas $candidaturas,
        private Formularios $formularios,
        private Envios $envios,
        private Textos $textos,
        private ValoresConhecidos $conhecidos,
        private SigilosasGuardadas $guardadas,
        private Versoes $versoes,
        private SigilosasPorLugar $porLugar,
        private Registro $registro,
    ) {
    }

    /**
     * Creates an item of the round, or updates the one with this code.
     *
     * @param array<string, mixed> $dados nome, tipo; ajuda, ordem, prazo, lembretes ("7,3,1"), ativo, formulario or texto (codes); dias_para_chamados: how many
     *        days somebody called from the waitlist has, or for the kind alocacao somebody who is sent another version, when their deadline is sooner than that or gone
     */
    public function salvar(int $rodadaId, string $codigo, array $dados, ?int $autorId): int
    {
        $dados += ['ajuda' => null, 'ordem' => 0, 'prazo' => null, 'lembretes' => null, 'ativo' => true, 'formulario' => null, 'texto' => null, 'dias_para_chamados' => null];
        $erro = static fn(string $m) => new Recusado(Recusado::VALOR_INVALIDO, "Item $codigo: $m.");
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $codigo) !== 1 || !is_string($dados['nome'] ?? null) || trim($dados['nome']) === '' || mb_strlen($dados['nome']) > 120) {
            throw $erro('precisa de um código (letras minúsculas, números, "-" e "_") e de um nome');
        }
        if (!in_array($dados['tipo'] ?? null, self::TIPOS, true)) {
            throw $erro('o tipo deve ser um destes: ' . implode(', ', self::TIPOS));
        }
        if (($dados['formulario'] !== null) !== ($dados['tipo'] === 'perguntas') || ($dados['texto'] !== null) !== ($dados['tipo'] === 'documento')) {
            throw $erro('"formulario" é para o tipo perguntas, e "texto" para o tipo documento');
        }
        if ($dados['prazo'] !== null && !self::momento($dados['prazo'])) {
            throw $erro('o prazo precisa ser AAAA-MM-DD HH:MM:SS');
        }
        if ($dados['lembretes'] !== null && ($dados['prazo'] === null || preg_match('/^\d{1,2}(,\d{1,2}){0,9}$/', $dados['lembretes']) !== 1)) {
            throw $erro('"lembretes" são os dias antes do prazo, como "7,3,1", e precisam de um prazo');
        }
        if ($dados['dias_para_chamados'] !== null && ($dados['prazo'] === null || !is_int($dados['dias_para_chamados']) || $dados['dias_para_chamados'] < 1 || $dados['dias_para_chamados'] > 90)) {
            throw $erro('"dias_para_chamados" é um número de 1 a 90, e precisa de um prazo');
        }
        $rodada = $this->rodada($rodadaId);
        $valores = [
            'nome' => $dados['nome'], 'ajuda' => $dados['ajuda'], 'tipo' => $dados['tipo'], 'ordem' => $dados['ordem'], 'prazo' => $dados['prazo'], 'lembretes' => $dados['lembretes'], 'ativo' => (int) $dados['ativo'],
            'dias_para_chamados' => $dados['dias_para_chamados'],
            'formulario_id' => $dados['formulario'] === null ? null : $this->formularios->id($rodada['programa_id'], $dados['formulario']),
            'texto_id' => $dados['texto'] === null ? null : $this->textos->id($rodada['programa_id'], $dados['texto']),
        ];
        if ($valores['formulario_id'] !== null && $valores['ativo']) {
            $this->formularios->montar($this->formularios->versaoAtual($valores['formulario_id']), (int) $rodada['campanha_id']); // Refused now, and not when somebody opens it.
        }
        $atual = $this->banco->linha('SELECT item_id, tipo, texto_id FROM voluntario_item WHERE rodada_id = ? AND codigo = ?', [$rodadaId, $codigo]);
        if ($atual !== null && ($atual['tipo'] !== $valores['tipo'] || $atual['texto_id'] !== $valores['texto_id'])
            && $this->banco->valor("SELECT 1 FROM voluntario_item_pessoa WHERE item_id = ? AND estado <> 'pendente' UNION SELECT 1 FROM voluntario_envio WHERE item_id = ? LIMIT 1", [$atual['item_id'], $atual['item_id']]) !== null) {
            throw new Recusado(Recusado::EM_USO, "Item $codigo: alguém já respondeu ou assinou, então o tipo e o texto não podem mudar. Crie outro item.");
        }
        return $this->registro->mudanca(Assunto::ITEM, $atual['item_id'] ?? null, Quem::usuario($autorId), function () use ($atual, $rodadaId, $codigo, $valores): int {
            if ($atual === null) {
                return $this->banco->inserir('voluntario_item', ['rodada_id' => $rodadaId, 'codigo' => $codigo] + $valores);
            }
            $atribuicoes = implode(', ', array_map(static fn(string $c) => "`$c` = ?", array_keys($valores)));
            $this->banco->executar("UPDATE voluntario_item SET $atribuicoes WHERE item_id = ?", [...array_values($valores), $atual['item_id']]);
            return (int) $atual['item_id'];
        });
    }

    /**
     * The list of one person in one round, for their page and for HR's.
     * Empty while they have no place in the round, or it was not published.
     *
     * @return list<array{item_id: int, codigo: string, nome: string, ajuda: ?string, tipo: string, prazo: ?string, feito: bool, atrasado: bool, estado: string, endereco: ?string, recebido_em: ?string, texto_id: ?int, lembretes: ?string}>
     */
    public function da(int $candidaturaId): array
    {
        $this->candidatura($candidaturaId); // It must exist.
        return $this->listas([$candidaturaId])[$candidaturaId] ?? [];
    }

    /**
     * The lists of many people at once: the same few queries for one person or for 400.
     *
     * @param int[] $candidaturaIds
     * @return array<int, list<array<string, mixed>>> see da(). estado is also nao_pode, for the kind alocacao; who has no place, or no published result, is left out
     */
    public function listas(array $candidaturaIds): array
    {
        if ($candidaturaIds === []) {
            return [];
        }
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        $estados = array_column(EstadoCandidatura::COM_LUGAR, 'value');
        $linhas = $this->banco->linhas(
            'SELECT i.*, c.candidatura_id, c.estado AS da_candidatura, p.estado, COALESCE(p.prazo, i.prazo) AS prazo, p.endereco, p.recebido_em
             FROM voluntario_candidatura c JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_item i USING (rodada_id)
             LEFT JOIN voluntario_item_pessoa p ON p.item_id = i.item_id AND p.candidatura_id = c.candidatura_id
             WHERE c.candidatura_id IN (' . Banco::marcas($candidaturaIds) . ') AND c.estado IN (' . Banco::marcas($estados) . ') AND r.resultado_publicado_em IS NOT NULL AND i.ativo = 1 ORDER BY i.ordem, i.item_id',
            [...$candidaturaIds, ...$estados]
        );
        $respondidos = $this->envios->respondidos($candidaturaIds);
        $versoes = in_array('alocacao', array_column($linhas, 'tipo'), true) ? array_map(static fn(array $v) => $v[0], $this->versoes->de($candidaturaIds)) : [];
        $listas = [];
        foreach ($linhas as $i) {
            $versao = $versoes[$i['candidatura_id']] ?? null;
            if ($i['tipo'] === 'alocacao' && $versao === null) {
                continue;
            }
            $feito = match ($i['tipo']) {
                'perguntas' => isset($respondidos[$i['candidatura_id']][$i['item_id']]),
                'confirmacao' => $i['da_candidatura'] === EstadoCandidatura::CONFIRMADO->value,
                'alocacao' => Conteudo::aFazer($versao['conteudo']) === [] || Versoes::confirmou($versao),
                'documento' => $i['estado'] === 'assinado',
                'equipe' => $i['estado'] === 'feito',
            };
            $naoPode = $i['tipo'] === 'alocacao' && !$feito && $versao['respostas'] !== [];
            $listas[(int) $i['candidatura_id']][] = [
                'item_id' => (int) $i['item_id'], 'codigo' => $i['codigo'], 'nome' => $i['nome'], 'ajuda' => $i['ajuda'], 'tipo' => $i['tipo'], 'prazo' => $i['prazo'],
                'feito' => $feito, 'atrasado' => !$feito && !$naoPode && $i['prazo'] !== null && $i['prazo'] < $agora, 'estado' => $feito ? 'feito' : ($naoPode ? 'nao_pode' : $i['estado'] ?? 'pendente'),
                'endereco' => $i['endereco'], 'recebido_em' => $i['recebido_em'], 'texto_id' => $i['texto_id'] === null ? null : (int) $i['texto_id'], 'lembretes' => $i['lembretes'],
            ];
        }
        return $listas;
    }

    /** The questions of an item, as shown to this person. */
    public function formulario(int $itemId, int $candidaturaId): array
    {
        [$item, $c] = $this->abertoPara($itemId, $candidaturaId, 'perguntas');
        return $this->formularios->montar($this->formularios->versaoAtual((int) $item['formulario_id']), (int) $c['campanha_id']);
    }

    /**
     * What to fill in beforehand, only for the person's OWN page: the caller
     * has checked that the candidacy is theirs (Inscricoes::exigirDona).
     *
     * "sigilosas" has the diet, which nobody else may be shown: what they
     * answered here, or else when they signed up, or else what they kept from
     * another event. The last two count as confirmed only once they send them
     * here, with the consent given again.
     *
     * @return array{valores: array<string, mixed>, sigilosas: array<string, mixed>, sigilosas_de: ?string, pode_guardar: bool}
     *         valores: by question code, as responder() takes them;
     *         sigilosas: by question code, what goes in "valor"; sigilosas_de: "este_evento", "inscricao", "guardadas" or null;
     *         pode_guardar: offer "Guardar para o próximo evento", always unticked
     */
    public function preenchimento(int $itemId, int $candidaturaId): array
    {
        [, $c] = $this->abertoPara($itemId, $candidaturaId, 'perguntas');
        $perguntas = Formularios::perguntas($this->formulario($itemId, $candidaturaId));
        $pessoaId = $this->pessoas->sobrevivente((int) $c['pessoa_id']);
        $envio = $this->envios->ultimo(Dono::item((int) $c['inscricao_id'], $itemId, $candidaturaId));
        $dadas = $envio === null ? [] : $this->envios->sigilosasDaPropriaPessoa((int) $envio['envio_id']);
        $sensiveis = array_filter($perguntas, static fn(array $p) => $p['sensivel']);
        $sigilosas = [];
        foreach ($sensiveis as $p) {
            $valor = ValoresConhecidos::paraEntrada($p, $dadas[$p['codigo']] ?? null);
            $sigilosas += $valor === null ? [] : [$p['codigo'] => $valor];
        }
        $de = $dadas !== [] ? 'este_evento' : null; // Also when they left it blank for this event: that is their answer.
        if ($de === null && $sensiveis !== []) {
            $daInscricao = $this->envios->daInscricao((int) $c['campanha_id'], [$pessoaId], array_column($sensiveis, 'codigo'))[$pessoaId]['valores'] ?? [];
            foreach ($sensiveis as $p) {
                $valor = isset($daInscricao[$p['codigo']]) ? ValoresConhecidos::inteira($p, $daInscricao[$p['codigo']]) : null; // An option that is not there any more: asked again.
                $sigilosas += $valor === null ? [] : [$p['codigo'] => $valor];
            }
            $de = $sigilosas === [] ? null : 'inscricao';
        }
        if ($de === null && $sensiveis !== []) {
            $sigilosas = $this->guardadas->daPropriaPessoa($pessoaId, (string) $c['programa_id'], $perguntas);
            $de = $sigilosas === [] ? null : 'guardadas';
        }
        return [
            'valores' => $this->conhecidos->para($perguntas, $pessoaId, (int) $c['campanha_id'], $envio),
            'sigilosas' => $sigilosas, 'sigilosas_de' => $de,
            'pode_guardar' => $sensiveis !== [] && $this->guardadas->oferece(),
        ];
    }

    /**
     * The person answers. The caller has checked that the candidacy is theirs
     * (Inscricoes::exigirDona). Answering again replaces the answer.
     *
     * @param bool $guardar they ticked "Guardar para o próximo evento". Not ticked: what was kept before is deleted
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas
     */
    public function responder(int $itemId, int $candidaturaId, int $versaoId, #[\SensitiveParameter] array $entrada, bool $guardar = false): void
    {
        [, $c] = $this->abertoPara($itemId, $candidaturaId, 'perguntas');
        $formulario = $this->formulario($itemId, $candidaturaId);
        if ($formulario['versao_id'] !== $versaoId) {
            throw new Recusado(Recusado::ESTADO, 'As perguntas mudaram enquanto você respondia. Recarregue a página e confira suas respostas.');
        }
        $perguntas = Formularios::perguntas($formulario);
        $pessoaId = $this->pessoas->sobrevivente((int) $c['pessoa_id']);
        $respostas = Respostas::conferir($perguntas, $entrada);
        $this->registro->pessoa($pessoaId, Quem::pessoa(), function () use ($c, $itemId, $candidaturaId, $versaoId, $perguntas, $respostas, $pessoaId, $guardar): void {
            $this->envios->gravar(Dono::item((int) $c['inscricao_id'], $itemId, $candidaturaId), $versaoId, $perguntas, $respostas, rascunho: false);
            $this->porLugar->respondeu((int) $c['inscricao_id']);
            $this->guardadas->trocar($pessoaId, (string) $c['programa_id'], $perguntas, $respostas, $guardar);
            $fatos = Fatos::em($perguntas, $respostas);
            if ($fatos['camiseta'] !== null) {
                $this->pessoas->definir($pessoaId, ['camiseta' => $fatos['camiseta']]);
            }
            if (array_key_exists($c['rodada_id'], $fatos['disponibilidade'])) {
                $this->candidaturas->gravarDisponibilidade($candidaturaId, $fatos['disponibilidade'][$c['rodada_id']]);
            }
            if (array_key_exists($c['rodada_id'], $fatos['preferencia'])) {
                $this->candidaturas->gravarPreferencias($candidaturaId, (int) $c['rodada_id'], $fatos['preferencia'][$c['rodada_id']]);
            }
        });
    }

    /** The person confirms their place. */
    public function confirmar(int $itemId, int $candidaturaId): void
    {
        $this->abertoPara($itemId, $candidaturaId, 'confirmacao');
        try {
            $this->candidaturas->mudar($candidaturaId, EstadoCandidatura::CONFIRMADO, 'pessoa');
        } catch (Recusado $e) {
            // The original words name the internal states.
            throw $e->motivo === Recusado::ESTADO ? new Recusado(Recusado::ESTADO, 'Não dá mais para confirmar por aqui. Recarregue a página.') : $e;
        }
    }

    /** Staff tick, or untick, an item of theirs. Who and when stay written down. */
    public function marcar(int $itemId, int $candidaturaId, bool $feito, ?int $autorId): void
    {
        $this->abertoPara($itemId, $candidaturaId, 'equipe');
        $this->anotar($itemId, $candidaturaId, ['estado' => $feito ? 'feito' : 'pendente'], $autorId);
    }

    /**
     * Where the person's document is.
     *
     * @param string      $estado     pendente, enviado (to be signed), assinado or recusado
     * @param string|null $endereco   the person's own copy, in the signing service
     * @param string|null $recebidoEm the day the signed one came back; needed for assinado
     */
    public function documento(int $itemId, int $candidaturaId, string $estado, ?string $endereco, ?string $recebidoEm, ?int $autorId): void
    {
        $this->abertoPara($itemId, $candidaturaId, 'documento');
        if (!in_array($estado, self::DOCUMENTO, true) || ($endereco !== null && !self::enderecoWeb($endereco)) || ($recebidoEm !== null) !== ($estado === 'assinado') || ($recebidoEm !== null && !Datas::valida($recebidoEm))) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Confira o estado (' . implode(', ', self::DOCUMENTO) . '), o endereço (https://) e a data de recebimento, que é só para o assinado.');
        }
        $this->anotar($itemId, $candidaturaId, ['estado' => $estado, 'endereco' => $endereco, 'recebido_em' => $recebidoEm], $autorId);
    }

    /** A deadline for one person only; null goes back to everybody's. A new deadline has its own reminders. */
    public function mudarPrazo(int $itemId, int $candidaturaId, ?string $prazo, ?int $autorId): void
    {
        $this->abertoPara($itemId, $candidaturaId, null);
        if ($prazo !== null && !self::momento($prazo)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O prazo precisa ser AAAA-MM-DD HH:MM:SS.');
        }
        $this->anotar($itemId, $candidaturaId, ['prazo' => $prazo], $autorId);
    }

    /**
     * Somebody called two days before the event, or sent another allocation then, cannot answer by a deadline of last month: each item says how many days they have. Never less than they had.
     *
     * @param string|null $tipo only items of this kind
     */
    public function darPrazo(int $rodadaId, int $candidaturaId, ?int $autorId, ?string $tipo = null): void
    {
        foreach ($this->banco->linhas(
            'SELECT i.item_id, COALESCE(p.prazo, i.prazo) AS prazo, i.dias_para_chamados FROM voluntario_item i LEFT JOIN voluntario_item_pessoa p ON p.item_id = i.item_id AND p.candidatura_id = ?
             WHERE i.rodada_id = ? AND i.ativo = 1 AND i.prazo IS NOT NULL AND i.dias_para_chamados IS NOT NULL' . ($tipo === null ? '' : ' AND i.tipo = ?'),
            [$candidaturaId, $rodadaId, ...($tipo === null ? [] : [$tipo])]
        ) as $i) {
            $ate = $this->relogio->now()->modify("+{$i['dias_para_chamados']} days")->format('Y-m-d 23:59:59');
            if ($ate > $i['prazo']) {
                $this->mudarPrazo((int) $i['item_id'], $candidaturaId, $ate, $autorId);
            }
        }
    }

    /**
     * Who passed a deadline, for HR to decide what to do.
     *
     * @return list<array{candidatura_id: int, pessoa_id: int, nome: string, itens: list<array<string, mixed>>}>
     */
    public function atrasados(int $rodadaId): array
    {
        $lista = [];
        $pessoas = $this->comLugar($rodadaId);
        $listas = $this->listas(array_column($pessoas, 'candidatura_id'));
        foreach ($pessoas as $c) {
            $itens = array_values(array_filter($listas[$c['candidatura_id']] ?? [], static fn(array $i) => $i['atrasado']));
            if ($itens !== []) {
                $lista[] = ['candidatura_id' => (int) $c['candidatura_id'], 'pessoa_id' => (int) $c['pessoa_id'], 'nome' => $c['nome'], 'itens' => $itens];
            }
        }
        return $lista;
    }

    /** What is still to do and can be reminded of: the person's part, with a deadline that has not passed. */
    public function aLembrar(int $pessoaId, int $campanhaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $candidaturas = $this->banco->coluna(
            'SELECT c.candidatura_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN voluntario_rodada r USING (rodada_id)
             WHERE i.campanha_id = ? AND i.pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY r.ordem, r.rodada_id',
            [$campanhaId, ...$registros]
        );
        $listas = $this->listas($candidaturas);
        return array_merge(...array_map(static fn($id) => array_values(array_filter($listas[$id] ?? [], self::daParaLembrar(...))), $candidaturas));
    }

    /** Is it up to the person, not done, and still in time? A tick of the staff's is not theirs to be reminded of. */
    public static function daParaLembrar(array $item): bool
    {
        return !$item['feito'] && $item['estado'] !== 'nao_pode' && !$item['atrasado'] && $item['prazo'] !== null && $item['lembretes'] !== null && $item['tipo'] !== 'equipe';
    }

    /**
     * Totals with no names, of everybody with a place in the round. It does not check who asks: ItensRh::totais() does.
     *
     * @return array{responderam: int, sem_resposta: int, nao_confirmadas: int, perguntas: array<string, mixed>}
     *         nao_confirmadas: people who answered a sensitive question when they signed up, and have not confirmed it here. They are counted in "perguntas" (see Envios::totais());
     *         sem_resposta: people who said nothing at all, in either place
     */
    public function totais(int $itemId): array
    {
        $item = $this->item($itemId);
        $comLugar = $this->comLugar((int) $item['rodada_id']);
        $pessoas = array_column($comLugar, 'candidatura_id');
        $envios = array_filter(array_map(static fn(array $porItem) => $porItem[$itemId] ?? null, $this->envios->respondidos($pessoas)));
        $faltam = array_filter($comLugar, static fn(array $c) => !isset($envios[$c['candidatura_id']]));
        $sensiveis = $this->sensiveis($item);
        $naoConfirmadas = $this->envios->daInscricao((int) $this->rodada((int) $item['rodada_id'])['campanha_id'], array_map(intval(...), array_values(array_column($faltam, 'pessoa_id'))), array_map(strval(...), array_keys($sensiveis)));
        return [
            'responderam' => count($envios), 'sem_resposta' => count($faltam) - count($naoConfirmadas), 'nao_confirmadas' => count($naoConfirmadas),
            'perguntas' => $this->envios->totais(array_values($envios), array_column($naoConfirmadas, 'valores'), $sensiveis),
        ];
    }

    /** Does this item ask what people cannot eat? Then Cozinha has the whole list, and totais() leaves out what few people answered. */
    public function ehDaCozinha(int $itemId): bool
    {
        return $this->sensiveis($this->item($itemId)) !== [];
    }

    /** @return array<string, string> the sensitive questions of an item: code => words */
    private function sensiveis(array $item): array
    {
        return $item['formulario_id'] === null ? [] : array_column($this->banco->linhas(
            'SELECT codigo, enunciado FROM voluntario_pergunta WHERE sensivel = 1 AND versao_id = ?', [$this->formularios->versaoAtual((int) $item['formulario_id'])]
        ), 'enunciado', 'codigo');
    }

    /**
     * Who has a place in the round; nobody before its result is published.
     *
     * @return list<array<string, mixed>> candidatura_id, inscricao_id, pessoa_id, nome
     */
    public function comLugar(int $rodadaId): array
    {
        $estados = array_column(EstadoCandidatura::COM_LUGAR, 'value');
        $linhas = $this->banco->linhas(
            'SELECT c.candidatura_id, c.inscricao_id, i.pessoa_id, p.nome, p.unida_a_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN pessoa p USING (pessoa_id) JOIN voluntario_rodada r USING (rodada_id)
             WHERE c.rodada_id = ? AND r.resultado_publicado_em IS NOT NULL AND c.estado IN (' . Banco::marcas($estados) . ') ORDER BY p.nome, c.candidatura_id',
            [$rodadaId, ...$estados]
        );
        return array_map(function (array $l): array {
            if ($l['unida_a_id'] !== null) { // They signed up with a record that was joined to another since.
                $l['pessoa_id'] = $this->pessoas->sobrevivente((int) $l['pessoa_id']);
                $l['nome'] = $this->pessoas->nome($l['pessoa_id']);
            }
            return array_diff_key($l, ['unida_a_id' => 0]);
        }, $linhas);
    }

    /** A web address, https only: people will click on it. */
    public static function enderecoWeb(string $endereco): bool
    {
        return strlen($endereco) <= 500 && preg_match('/[\s"<>]/', $endereco) !== 1 && filter_var($endereco, FILTER_VALIDATE_URL) !== false && str_starts_with(strtolower($endereco), 'https://');
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} the item and the candidacy, once they go together */
    private function abertoPara(int $itemId, int $candidaturaId, ?string $tipo): array
    {
        $item = $this->item($itemId);
        $c = $this->candidatura($candidaturaId);
        if ((int) $item['rodada_id'] !== (int) $c['rodada_id'] || !$item['ativo'] || ($tipo !== null && $item['tipo'] !== $tipo)) {
            throw new Recusado(Recusado::NAO_EXISTE, 'Este item não é desta inscrição.');
        }
        if ($c['resultado_publicado_em'] === null || !in_array($c['estado'], EstadoCandidatura::COM_LUGAR, true)) {
            // One message for the two: the other would tell them the result.
            throw new Recusado(Recusado::ESTADO, 'Este item é só para quem tem lugar no evento.');
        }
        return [$item, $c];
    }

    private function anotar(int $itemId, int $candidaturaId, array $valores, ?int $autorId): void
    {
        $valores += ['autor_id' => $autorId, 'atualizado_em' => $this->relogio->now()->format('Y-m-d H:i:s')];
        $novos = implode(', ', array_map(static fn(string $c) => "`$c` = VALUES(`$c`)", array_keys($valores)));
        $linha = ['item_id' => $itemId, 'candidatura_id' => $candidaturaId] + $valores + ['estado' => 'pendente'];
        $this->registro->mudanca(Assunto::ITEM_PESSOA, [$itemId, $candidaturaId], Quem::usuario($autorId), fn() => $this->banco->executar(
            'INSERT INTO voluntario_item_pessoa (`' . implode('`, `', array_keys($linha)) . '`) VALUES (' . Banco::marcas($linha) . ") ON DUPLICATE KEY UPDATE $novos",
            array_values($linha)
        ));
    }

    private function item(int $itemId): array
    {
        return $this->banco->linha('SELECT * FROM voluntario_item WHERE item_id = ?', [$itemId]) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Item não encontrado.');
    }

    /** Its row, with the person, the campaign and the program; "estado" as an EstadoCandidatura. */
    private function candidatura(int $candidaturaId): array
    {
        $c = $this->banco->linha(
            'SELECT c.*, i.pessoa_id, i.campanha_id, k.programa_id, r.resultado_publicado_em FROM voluntario_candidatura c JOIN voluntario_rodada r USING (rodada_id)
             JOIN voluntario_inscricao i USING (inscricao_id) JOIN voluntario_campanha k ON k.campanha_id = i.campanha_id WHERE c.candidatura_id = ?',
            [$candidaturaId]
        ) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Inscrição não encontrada.');
        return ['estado' => EstadoCandidatura::from($c['estado'])] + $c;
    }

    private function rodada(int $rodadaId): array
    {
        return $this->banco->linha('SELECT r.campanha_id, c.programa_id FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE r.rodada_id = ?', [$rodadaId])
            ?? throw new Recusado(Recusado::NAO_EXISTE, 'Parte do evento não encontrada.');
    }

    /** A moment as it is stored: AAAA-MM-DD HH:MM:SS. */
    public static function momento(string $texto): bool
    {
        $lido = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $texto);
        return $lido !== false && $lido->format('Y-m-d H:i:s') === $texto;
    }
}
