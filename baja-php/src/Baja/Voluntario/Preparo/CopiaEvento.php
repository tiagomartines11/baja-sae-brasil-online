<?php
declare(strict_types=1);

namespace Baja\Voluntario\Preparo;

use Baja\Model\User;
use Baja\Perfil\Busca;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AjustesRodada;
use Baja\Voluntario\Campanhas;
use Baja\Voluntario\Demandas;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Formulario\Formularios;
use Baja\Voluntario\Itens;
use Baja\Voluntario\LinhasDemanda;
use Baja\Voluntario\LugaresPadrao;
use Baja\Voluntario\Publico;
use Baja\Voluntario\Rodadas;
use Baja\Voluntario\Selecao\Regras;
use Baja\Voluntario\Selecao\RegrasInvalidas;
use Baja\Voluntario\Textos;
use DateTimeImmutable;

/**
 * A new event from a previous one (BAJAAPP-134).
 *
 * WHAT COMES ALONG
 *
 *     campaign   who it is for, the privacy notice, its own e-mails, and a
 *                copy of its form
 *     round      its activities (names, notes, the role each one asks for),
 *                its items with copies of their forms, the hours of a normal
 *                day, the limit, how many approve, the default activity of
 *                each day, the rules as a draft and, if HR wants, the open
 *                lines of the demand
 *
 * NOTHING ABOUT PEOPLE: no sign-ups, exceptions, leaders, requests of head
 * judges, selection, allocation or WhatsApp links.
 *
 * THE FORMS ARE COPIED, and not shared, because a new text for this year is a
 * new version of the form that asks to accept it. Sharing one would change the
 * form of another event whose sign-up is open.
 *
 * CODES. A campaign and a form get new ones, from the new name. A round and an
 * item keep theirs: the questions of the form name the round by its code.
 *
 * DAYS MOVE WITH THE ROUND: what was on its second day is on its second day
 * again. When the new round is shorter, what was on the days that are not
 * there any more stays behind, and is told in "avisos".
 *
 * All of it is created, or nothing is. It starts as a draft: nobody sees it.
 */
final class CopiaEvento
{
    public function __construct(
        private Banco $banco,
        private Grupos $grupos,
        private Campanhas $campanhas,
        private Rodadas $rodadas,
        private Formularios $formularios,
        private Textos $textos,
        private Itens $itens,
        private Modelos $modelos,
        private Regras $regras,
        private AjustesRodada $ajustes,
        private LugaresPadrao $lugaresPadrao,
        private Demandas $demandas,
    ) {
    }

    /**
     * What there is to copy, with the dates of last time.
     *
     * @return array{nome: string, campanhas: list<array{campanha_id: int, nome: string, publico: string, abre_em: ?string, fecha_em: ?string, emails: int,
     *         rodadas: list<array{rodada_id: int, nome: string, conclusao: string, inicio: string, fim: string, atividades: int, regras: bool, itens: list<array{item_id: int, nome: string, tipo: string, prazo: ?string}>, demanda: list<array{dia: ?string, linhas: int, lugares: int}>}>}>}
     * @throws Recusado SEM_PERMISSAO
     */
    public function previa(int $campanhaId, User $leitor): array
    {
        $grupo = $this->grupos->de($campanhaId, $leitor);
        return ['nome' => $grupo['nome'], 'campanhas' => array_map(fn(array $c) => [
            'campanha_id' => (int) $c['campanha_id'], 'nome' => $c['nome'], 'publico' => $c['publico'], 'abre_em' => $c['abre_em'], 'fecha_em' => $c['fecha_em'],
            'emails' => count($this->emailsDa((int) $c['campanha_id'])),
            'rodadas' => array_map(fn(array $r) => [
                'rodada_id' => $id = (int) $r['rodada_id'], 'nome' => $r['nome'], 'conclusao' => $r['conclusao'], 'inicio' => $r['inicio'], 'fim' => $r['fim'],
                'atividades' => (int) $this->banco->valor('SELECT COUNT(*) FROM voluntario_atividade WHERE rodada_id = ?', [$id]), 'regras' => $this->regrasDa($id) !== null,
                'itens' => array_map(static fn(array $i) => ['item_id' => (int) $i['item_id'], 'nome' => $i['nome'], 'tipo' => $i['tipo'], 'prazo' => $i['prazo']], $this->itensDa($id)),
                'demanda' => array_map(static fn(array $d) => ['dia' => $d['dia'], 'linhas' => (int) $d['linhas'], 'lugares' => (int) $d['lugares']], $this->banco->linhas(
                    "SELECT dia, COUNT(*) AS linhas, SUM(quantidade) AS lugares FROM voluntario_demanda WHERE rodada_id = ? AND tipo = 'pedida' AND estado = 'aberta' GROUP BY dia ORDER BY dia",
                    [$id]
                )),
            ], $c['rodadas']),
        ], $grupo['campanhas'])];
    }

    /**
     * Creates it, in draft.
     *
     * @param string $nome the event: "Nacional 2028"
     * @param list<array{campanha_id: int, nome: string, abre_em: ?string, fecha_em: ?string, rodadas: array<int, array{inicio: string, fim: string}>, prazos: array<int, ?string>}> $campanhas
     *        the ones to copy, all of one event. rodadas: by the number of the old one, and every round of it is there. prazos: by the number of the old item; one that is not here has no deadline
     * @param bool $comDemanda bring the open lines of the demand too
     * @return array{campanhas: int[], avisos: string[]} the new ones; and what could not come along, in words
     * @throws Recusado SEM_PERMISSAO; VALOR_INVALIDO, with what to correct
     */
    public function criar(string $nome, array $campanhas, bool $comDemanda, User $autor): array
    {
        if ($campanhas === []) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha pelo menos uma inscrição para copiar.');
        }
        $nome = trim($nome);
        return $this->banco->transacao(function () use ($nome, $campanhas, $comDemanda, $autor): array {
            $grupo = $this->grupos->de((int) $campanhas[0]['campanha_id'], $autor);
            Grupos::exigir($grupo['programa_id'], $autor, Permission::VOLUNTARIO_MANAGE);
            foreach ($this->grupos->todos($grupo['programa_id'], $autor) as $outro) {
                if ($outro['programa_id'] === $grupo['programa_id'] && mb_strtolower($outro['nome']) === mb_strtolower($nome)) {
                    throw new Recusado(Recusado::EM_USO, "Já existe o evento \"{$outro['nome']}\". Escolha outro nome.");
                }
            }
            $daqui = array_column($grupo['campanhas'], null, 'campanha_id');
            $novas = $novasRodadas = $codigos = $avisos = [];
            foreach ($campanhas as $c) {
                $de = $daqui[$c['campanha_id']] ?? throw new Recusado(Recusado::VALOR_INVALIDO, 'Copie só inscrições de um mesmo evento.');
                $novas[] = $this->campanha($de, $c, $nome, $autor, $novasRodadas, $codigos);
            }
            // The rules name rounds, of this event too: only now all of them exist.
            foreach ($novasRodadas as [$de, $para]) {
                $avisos = [...$avisos, ...$this->regras($de, $para, $codigos, $autor), ...($comDemanda ? $this->demanda($de, $para, $autor) : [])];
            }
            return ['campanhas' => $novas, 'avisos' => $avisos];
        });
    }

    /**
     * @param array<string, mixed> $de  the old one, with "rodadas"
     * @param array<string, mixed> $c   what HR chose, as in criar()
     * @param list<array{0: array<string, mixed>, 1: array<string, mixed>}> $novasRodadas gets the old and the new row of each round
     * @param array<string, string> $codigos gets "old campaign/round" => "new campaign/round"
     */
    private function campanha(array $de, array $c, string $evento, User $autor, array &$novasRodadas, array &$codigos): int
    {
        [$programa, $quem] = [(string) $de['programa_id'], $autor->getUserId()];
        $nome = trim($c['nome']);
        if ($nome === '' || mb_strlen($nome) > 120) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Cada inscrição precisa de um nome, com até 120 letras.');
        }
        foreach (['abre_em', 'fecha_em'] as $quando) {
            if ($c[$quando] !== null && !Itens::momento($c[$quando])) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "Confira a data em que as inscrições de \"$nome\" abrem e fecham.");
            }
        }
        if ($c['abre_em'] !== null && $c['fecha_em'] !== null && $c['fecha_em'] <= $c['abre_em']) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "\"$nome\": as inscrições fecham antes de abrir.");
        }
        $codigo = $this->codigoLivre('voluntario_campanha', $nome);
        $id = $this->rodadas->salvarCampanha($programa, $codigo, $nome, $c['abre_em'], $c['fecha_em'], $quem);
        $this->campanhas->gravarNomeDoEvento($id, $evento, $quem);
        $this->campanhas->gravarPublico($id, Publico::from($de['publico']), $quem);
        $copias = [];
        $copiar = function (?int $formularioId) use (&$copias, $programa, $de, $codigo, $quem): ?string {
            if ($formularioId === null) {
                return null;
            }
            if (!isset($copias[$formularioId])) {
                // "inscricao-nacional-2027" was already a copy: its own part of the name is "inscricao".
                $antigo = (string) $this->banco->valor('SELECT codigo FROM voluntario_formulario WHERE formulario_id = ?', [$formularioId]);
                $base = str_ends_with($antigo, "-{$de['codigo']}") ? substr($antigo, 0, -strlen("-{$de['codigo']}")) : $antigo;
                $copias[$formularioId] = $this->codigoLivre('voluntario_formulario', "$base-$codigo", $programa);
                $this->formularios->copiar($formularioId, $programa, $copias[$formularioId], $quem);
            }
            return $copias[$formularioId];
        };
        $privacidade = $de['privacidade_texto_id'] === null ? null : $this->nomeDoTexto((int) $de['privacidade_texto_id']);
        $this->campanhas->configurar($id, $copiar($de['formulario_id'] === null ? null : (int) $de['formulario_id']), $privacidade, $quem);
        foreach ($this->emailsDa((int) $de['campanha_id']) as $e) {
            $this->modelos->salvar($programa, $e['codigo'], $e['assunto'], $e['corpo'], $quem, $id);
        }
        $destas = [];
        foreach ($de['rodadas'] as $r) {
            $datas = $c['rodadas'][(int) $r['rodada_id']] ?? throw new Recusado(Recusado::VALOR_INVALIDO, "Faltam as datas de \"{$r['nome']}\".");
            $destas[] = [$r, $this->rodada($id, $r, $datas, $quem)];
            $codigos["{$de['codigo']}/{$r['codigo']}"] = "$codigo/{$r['codigo']}";
        }
        // The form of an item may ask about another round: the items come when all the rounds are there.
        foreach ($destas as [$r, $nova]) {
            $this->itensEHoras($r, $nova, $c['prazos'], $copiar, $autor);
        }
        $novasRodadas = [...$novasRodadas, ...$destas];
        return $id;
    }

    /** The round with its activities. @return array<string, mixed> its row */
    private function rodada(int $campanhaId, array $de, array $datas, ?int $quem): array
    {
        $id = $this->rodadas->salvarRodada($campanhaId, $de['codigo'], ['inicio' => $datas['inicio'], 'fim' => $datas['fim']] + $de, $quem);
        $this->rodadas->clonarAtividades((int) $de['rodada_id'], $id, $quem);
        // Offered as soon as sign-up opens. One that was never open stays closed.
        $this->campanhas->mudarEstadoDaRodada($id, $de['estado'] === 'rascunho' ? 'rascunho' : 'aberta', $quem);
        return $this->rodadas->rodada($id);
    }

    /** Its items, the hours of a normal day and the default activities. */
    private function itensEHoras(array $de, array $nova, array $prazos, callable $copiar, User $autor): void
    {
        [$id, $quem] = [(int) $nova['rodada_id'], $autor->getUserId()];
        foreach ($this->itensDa((int) $de['rodada_id']) as $i) {
            $prazo = $prazos[(int) $i['item_id']] ?? null;
            $this->itens->salvar($id, $i['codigo'], [
                'nome' => $i['nome'], 'tipo' => $i['tipo'], 'ajuda' => $i['ajuda'], 'ordem' => (int) $i['ordem'], 'prazo' => $prazo, 'lembretes' => $prazo === null ? null : $i['lembretes'],
                'dias_para_chamados' => $prazo === null || $i['dias_para_chamados'] === null ? null : (int) $i['dias_para_chamados'],
                'formulario' => $copiar($i['formulario_id'] === null ? null : (int) $i['formulario_id']), 'texto' => $i['texto_id'] === null ? null : $this->nomeDoTexto((int) $i['texto_id']),
            ], $quem);
        }
        if ($de['dia_comeca'] !== null) {
            $this->ajustes->mudarHoras($id, substr($de['dia_comeca'], 0, 5), substr($de['dia_termina'], 0, 5), $autor);
        }
        $atividades = $this->atividadesNovas((int) $de['rodada_id'], $id);
        foreach ($de['conclusao'] === 'entrega' ? [] : $this->lugaresPadrao->ler((int) $de['rodada_id'], $autor) as $d) {
            $dia = self::mover($d['dia'], $de, $nova);
            if ($d['atual'] !== null && $dia !== null) {
                $this->lugaresPadrao->definir($id, $dia, $atividades[$d['atual']['atividade_id']], $d['atual']['maximo'], $autor);
            }
        }
    }

    /** @return string[] what did not come along */
    private function regras(array $de, array $para, array $codigos, User $autor): array
    {
        $regras = $this->regrasDa((int) $de['rodada_id']);
        if ($regras === null) {
            return [];
        }
        $daqui = array_search("{$this->campanhas->ler((int) $para['campanha_id'])['codigo']}/{$para['codigo']}", $codigos, true);
        $a = $regras['ajustes'];
        $dias = array_values(array_filter(array_map(static fn(string $dia) => self::mover($dia, $de, $para), $a['dias_escassos'] ?? [])));
        $regras['ajustes'] = [
            // "Who was left out last time" is now about the round this one is a copy of.
            'rodada_anterior' => ($a['rodada_anterior'] ?? null) === null ? null : $daqui,
            'rodadas_de_relatorio' => ($a['rodadas_de_relatorio'] ?? null) === null ? null : array_map(static fn(string $r) => $codigos[$r] ?? $r, $a['rodadas_de_relatorio']),
            'dias_escassos' => $dias, 'dias_minimos' => min($a['dias_minimos'] ?? 1, count(LinhasDemanda::dias($para))),
        ] + $a;
        try {
            $this->regras->conferir($para, $regras); // Apart from saving: a refusal in there would undo the whole copy.
            $this->regras->salvar((int) $para['rodada_id'], $regras, $autor);
            return [];
        } catch (RegrasInvalidas $e) {
            return ["{$para['nome']}: as regras da seleção não vieram, porque hoje não seriam aceitas (" . implode(' ', $e->erros) . '). Escreva-as de novo.'];
        }
    }

    /** @return string[] what did not come along */
    private function demanda(array $de, array $para, User $autor): array
    {
        $atividades = $this->atividadesNovas((int) $de['rodada_id'], (int) $para['rodada_id']);
        $fora = 0;
        foreach ((new LinhasDemanda($this->banco))->daRodada($de, soAbertas: true, tipos: [LinhasDemanda::PEDIDA]) as $l) {
            $dia = $l['dia'] === null ? null : self::mover($l['dia'], $de, $para);
            if ($l['dia'] !== null && $dia === null) {
                $fora++;
                continue;
            }
            $this->demandas->salvar((int) $para['rodada_id'], null, [
                'atividades' => array_map(static fn(array $a) => $atividades[$a['atividade_id']], $l['atividades']), 'quantidade' => $l['quantidade'], 'dia' => $dia,
                'inicio' => $l['horas_proprias'] ? substr($l['inicio'], 11, 5) : null, 'fim' => $l['horas_proprias'] ? substr($l['fim'], 11, 5) : null,
                'comite' => $l['comite'], 'cargo_id' => $l['cargo']['cargo_id'] ?? null, 'cargo_exato' => $l['cargo']['exato'] ?? true, 'tipo_credencial_id' => $l['credencial']['tipo_credencial_id'] ?? null, 'nota' => $l['nota'],
            ], $autor);
        }
        return $fora === 0 ? [] : ["{$para['nome']}: $fora linha(s) da demanda não vieram, porque eram de dias que a rodada nova não tem."];
    }

    /** The same day of the new round, counted from its first; null when it has fewer days. */
    private static function mover(string $dia, array $de, array $para): ?string
    {
        $dias = (new DateTimeImmutable($de['inicio']))->diff(new DateTimeImmutable($dia))->days;
        $novo = (new DateTimeImmutable($para['inicio']))->modify("+$dias days")->format('Y-m-d');
        return $novo <= $para['fim'] ? $novo : null;
    }

    /** @return array<int, int> the old activity => the new one */
    private function atividadesNovas(int $deRodadaId, int $paraRodadaId): array
    {
        return array_map('intval', array_column($this->banco->linhas(
            'SELECT a.atividade_id AS de, b.atividade_id AS para FROM voluntario_atividade a JOIN voluntario_atividade b USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND b.rodada_id = ?',
            [$deRodadaId, $paraRodadaId]
        ), 'para', 'de'));
    }

    /** The rules that applied or, if none was published, the draft. */
    private function regrasDa(int $rodadaId): ?array
    {
        return ($this->regras->publicada($rodadaId) ?? $this->regras->maisNova($rodadaId))['definicao'] ?? null;
    }

    /** @return list<array<string, mixed>> the ones in use */
    private function itensDa(int $rodadaId): array
    {
        return $this->banco->linhas('SELECT * FROM voluntario_item WHERE rodada_id = ? AND ativo = 1 ORDER BY ordem, item_id', [$rodadaId]);
    }

    /** @return list<array{codigo: string, assunto: string, corpo: string}> the ones that are only of this campaign */
    private function emailsDa(int $campanhaId): array
    {
        return $this->banco->linhas('SELECT codigo, assunto, corpo FROM voluntario_email_modelo WHERE campanha_id = ? ORDER BY modelo_id', [$campanhaId]);
    }

    private function nomeDoTexto(int $textoId): string
    {
        $t = $this->textos->ler($textoId);
        return "{$t['codigo']}@{$t['versao']}";
    }

    /** A code from a name: "Nacional 2028, não formados" is nacional-2028-nao-formados, and a second one ends in -2. */
    private function codigoLivre(string $tabela, string $nome, ?string $programa = null): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', Busca::codigo($nome)), '-');
        $base = rtrim(substr($base === '' ? 'evento' : $base, 0, 36), '-');
        for ($codigo = $base, $n = 2; ; $codigo = "$base-$n", $n++) {
            if ($this->banco->valor("SELECT 1 FROM $tabela WHERE codigo = ?" . ($programa === null ? '' : ' AND programa_id = ?'), [$codigo, ...($programa === null ? [] : [$programa])]) === null) {
                return $codigo;
            }
        }
    }
}
