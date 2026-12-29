<?php
declare(strict_types=1);

namespace Baja\Voluntario\Preparo;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Campanhas;
use Baja\Voluntario\Datas;
use Baja\Voluntario\Itens;
use Baja\Voluntario\LinhasDemanda;
use Baja\Voluntario\Rodadas;
use Baja\Voluntario\Selecao\Regras;
use DateTimeImmutable;

/**
 * The names, the dates and the deadlines of an event, all of them at once
 * (BAJAAPP-134).
 *
 * WHAT A CHANGE DOES is said before it is saved (previa), one line for each
 * thing that happens to somebody. A line that "impede" refuses the whole
 * change. gravar() works the lines out again, and refuses when they are not
 * the ones HR read.
 *
 * DAYS. A day may always be added, also after the result is out. One leaves
 * only when nobody has a place on it and no open line of the demand asks for
 * people there. People who only SAID they could come that day do not hold it:
 * HR reads how many they are.
 *
 * AN EVENT THAT MOVES. While nobody signed up, a round that starts on another
 * day and has as many days takes its demand along: what was on the second day
 * stays on the second day. After that people said which days they can work, and
 * nothing moves by itself.
 */
final class DatasEvento
{
    private const MAIS_DIAS = 60;

    public function __construct(private Banco $banco, private Clock $relogio, private Grupos $grupos, private Campanhas $campanhas, private Rodadas $rodadas, private Regras $regras, private ItensRodada $itens, private Situacao $situacao)
    {
    }

    /**
     * What saving would do. Nothing is saved.
     *
     * @param array{nome?: string, campanhas?: array<int, array{nome: string, abre_em: ?string, fecha_em: ?string}>, rodadas?: array<int, array{nome: string, inicio: string, fim: string}>, prazos?: array<int, ?string>} $pedido
     *        by campanha_id, rodada_id and item_id. What is not there stays as it is
     * @return array{efeitos: list<array{onde: ?string, texto: string, impede: bool}>, impede: bool, marca: string} marca: for gravar()
     * @throws Recusado SEM_PERMISSAO; VALOR_INVALIDO, with what to correct
     */
    public function previa(int $campanhaId, array $pedido, User $leitor): array
    {
        return $this->examinar($this->grupos->de($campanhaId, $leitor), $pedido, $leitor)['lido'];
    }

    /**
     * @param array<string, mixed> $pedido as in previa()
     * @param string $marca what previa() said, so that nothing HR did not read happens
     * @throws Recusado as previa(); DESATUALIZADO: something changed since; ESTADO: a line refuses it
     */
    public function gravar(int $campanhaId, array $pedido, string $marca, User $autor): void
    {
        $ids = array_map('intval', array_column($this->grupos->de($campanhaId, $autor)['campanhas'], 'campanha_id'));
        sort($ids);
        $this->banco->transacao(function () use ($campanhaId, $ids, $pedido, $marca, $autor): void {
            $this->banco->linhas('SELECT campanha_id FROM voluntario_campanha WHERE campanha_id IN (' . Banco::marcas($ids) . ') ORDER BY campanha_id FOR UPDATE', $ids);
            $this->banco->linhas('SELECT rodada_id FROM voluntario_rodada WHERE campanha_id IN (' . Banco::marcas($ids) . ') ORDER BY rodada_id FOR UPDATE', $ids);
            ['lido' => $lido, 'mudam' => $mudam] = $this->examinar($this->grupos->de($campanhaId, $autor), $pedido, $autor);
            if (!hash_equals($lido['marca'], $marca)) {
                throw new Recusado(Recusado::DESATUALIZADO, 'Alguém mudou algo antes. Nada foi salvo. Confira de novo o que isto muda.');
            }
            if ($lido['impede']) {
                throw new Recusado(Recusado::ESTADO, implode(' ', array_column(array_filter($lido['efeitos'], static fn(array $e) => $e['impede']), 'texto')));
            }
            $this->aplicar($mudam, $autor);
        });
    }

    /** @throws Recusado VALOR_INVALIDO: not real days, or a mistyped year that would make a round of a hundred years */
    public static function exigirDias(string $nome, string $inicio, string $fim): void
    {
        if (!Datas::valida($inicio) || !Datas::valida($fim) || $fim < $inicio) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "\"$nome\": confira os dias. O último não pode ser antes do primeiro.");
        }
        if ((new DateTimeImmutable($inicio))->diff(new DateTimeImmutable($fim))->days >= self::MAIS_DIAS) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "\"$nome\": são mais de " . self::MAIS_DIAS . ' dias. Confira as datas.');
        }
    }

    /**
     * @return array{lido: array{efeitos: list<array{onde: ?string, texto: string, impede: bool}>, impede: bool, marca: string}, mudam: array<string, mixed>}
     *         mudam: only what is different. nome: ?string; campanhas: list<array{0: row, 1: what HR asked}>; rodadas: the same, and in 2 how many days the demand moves, or null; itens: list<array{0: row, 1: deadline}>; tocadas: int[], the campaigns
     */
    private function examinar(array $grupo, array $pedido, User $quem): array
    {
        $campanhas = array_column($grupo['campanhas'], null, 'campanha_id');
        $rodadas = array_column(array_merge(...array_column($grupo['campanhas'], 'rodadas')), null, 'rodada_id');
        $itens = $rodadas === [] ? [] : array_column($this->banco->linhas('SELECT * FROM voluntario_item WHERE rodada_id IN (' . Banco::marcas($rodadas) . ') ORDER BY rodada_id, ordem, item_id', array_keys($rodadas)), null, 'item_id');
        if (array_diff_key($pedido['campanhas'] ?? [], $campanhas) + array_diff_key($pedido['rodadas'] ?? [], $rodadas) + array_diff_key($pedido['prazos'] ?? [], $itens) !== []) {
            throw Grupos::recusar();
        }
        $mudam = ['nome' => null, 'campanhas' => [], 'rodadas' => [], 'itens' => [], 'tocadas' => []];
        $efeitos = [];
        if (isset($pedido['nome']) && trim($pedido['nome']) !== $grupo['nome']) {
            $mudam['nome'] = self::nome($pedido['nome'], 'O evento');
            $this->grupos->exigirNomeLivre($mudam['nome'], $grupo['programa_id'], $quem, (int) $grupo['campanhas'][0]['campanha_id']);
            $mudam['tocadas'] = array_keys($campanhas);
        }
        foreach ($pedido['campanhas'] ?? [] as $id => $para) {
            $para['nome'] = self::nome($para['nome'], 'Cada inscrição');
            $c = $campanhas[$id];
            if ([$c['nome'], $c['abre_em'], $c['fecha_em']] !== [$para['nome'], $para['abre_em'], $para['fecha_em']]) {
                $mudam['campanhas'][] = [$c, $para];
                $mudam['tocadas'][] = $id;
                $efeitos = [...$efeitos, ...self::em($c['nome'], $this->daCampanha($c, $para))];
            }
        }
        foreach ($pedido['rodadas'] ?? [] as $id => $para) {
            $para['nome'] = self::nome($para['nome'], 'Cada parte');
            self::exigirDias($para['nome'], $para['inicio'], $para['fim']);
            $r = $rodadas[$id];
            if ([$r['nome'], $r['inicio'], $r['fim']] !== [$para['nome'], $para['inicio'], $para['fim']]) {
                [$linhas, $dias] = $this->daRodada($r, $para);
                $mudam['rodadas'][] = [$r, $para, $dias];
                $mudam['tocadas'][] = (int) $r['campanha_id'];
                $efeitos = [...$efeitos, ...self::em($r['nome'], $linhas)];
            }
        }
        $contas = [];
        foreach ($pedido['prazos'] ?? [] as $id => $prazo) {
            $i = $itens[$id];
            if ($prazo !== null && !Itens::momento($prazo)) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "Confira o prazo de \"{$i['nome']}\".");
            }
            if ($prazo !== $i['prazo']) {
                $r = $rodadas[$i['rodada_id']];
                $contas[$r['rodada_id']] ??= $this->itens->contas((int) $r['rodada_id']);
                $mudam['itens'][] = [$i, $prazo];
                $mudam['tocadas'][] = (int) $r['campanha_id'];
                $efeitos = [...$efeitos, ...self::em($r['nome'], array_map(static fn(string $texto) => [$texto, false], $this->itens->efeitosDoPrazo($i, $prazo, $contas[$r['rodada_id']][$id] ?? null)))];
            }
        }
        $mudam['tocadas'] = array_values(array_unique($mudam['tocadas']));
        foreach ($mudam['tocadas'] as $id) {
            if (!Grupos::podeMudar($campanhas[$id], $quem)) {
                throw new Recusado(Recusado::SEM_PERMISSAO, "As inscrições de \"{$campanhas[$id]['nome']}\" já foram abertas: agora só o RH de voluntários pode mudar isto.");
            }
        }
        $estado = [$pedido, $efeitos, array_map(static fn(array $c) => [$c['nome'], $c['evento_nome'], $c['estado'], $c['abre_em'], $c['fecha_em']], $campanhas), array_map(static fn(array $r) => [$r['nome'], $r['inicio'], $r['fim']], $rodadas), array_column($itens, 'prazo', 'item_id')];
        return ['lido' => ['efeitos' => $efeitos, 'impede' => in_array(true, array_column($efeitos, 'impede'), true), 'marca' => hash('sha256', json_encode($estado, JSON_THROW_ON_ERROR))], 'mudam' => $mudam];
    }

    /** @return list<array{0: string, 1: bool}> what happens, and whether it refuses the change */
    private function daCampanha(array $c, array $para): array
    {
        $nome = $para['nome'];
        foreach (['abre_em', 'fecha_em'] as $quando) {
            if ($para[$quando] !== null && !Itens::momento($para[$quando])) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "Confira a data em que as inscrições de \"$nome\" abrem e fecham.");
            }
        }
        [$abre, $fecha] = [$para['abre_em'], $para['fecha_em']];
        if ($abre !== null && $fecha !== null && $fecha <= $abre) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "\"$nome\": as inscrições fecham antes de abrir.");
        }
        ['inscritas' => $inscritas, 'em_rascunho' => $rascunhos] = $this->situacao->quantas((int) $c['campanha_id']);
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        $efeitos = $nome !== $c['nome'] && $inscritas + $rascunhos > 0 ? [['Quem já se inscreveu passa a ler o nome novo.', false]] : [];
        if ($c['estado'] !== 'aberta') {
            return $efeitos; // The dates only count while it is open.
        }
        $comecou = $c['abre_em'] === null || $c['abre_em'] <= $agora;
        $tinhaFechado = $c['fecha_em'] !== null && $c['fecha_em'] <= $agora;
        $abreJa = $abre === null || $abre <= $agora;
        if ($comecou && !$abreJa) {
            $efeitos[] = $inscritas + $rascunhos > 0
                ? ['As inscrições já começaram, e ' . self::pessoas($inscritas + $rascunhos, 'já entrou', 'já entraram') . '. A abertura não pode ir para o futuro. Para parar, encerre as inscrições.', true]
                : ['As inscrições saem do ar, e abrem sozinhas em ' . Datas::hora($abre) . '.', false];
        } elseif (!$comecou && $abre !== $c['abre_em']) {
            $efeitos[] = [$abreJa ? 'As inscrições começam assim que você salvar.' : 'As inscrições abrem sozinhas em ' . Datas::hora($abre) . '.', false];
        }
        if ($fecha === $c['fecha_em'] || !$abreJa) {
            return $efeitos;
        }
        $fechaJa = $fecha !== null && $fecha <= $agora;
        if ($fechaJa && !$tinhaFechado) {
            $efeitos[] = ['As inscrições fecham assim que você salvar.' . ($rascunhos > 0 ? ' ' . self::pessoas($rascunhos, 'começou e não enviou, e não vai mais poder enviar', 'começaram e não enviaram, e não vão mais poder enviar') . '.' : ''), false];
        } elseif (!$fechaJa && array_filter(array_column($c['rodadas'], 'resultado_publicado_em')) !== []) {
            $efeitos[] = ['O resultado já foi publicado, então as inscrições não podem abrir de novo.', true];
        } elseif (!$fechaJa) {
            $efeitos[] = [($tinhaFechado ? 'As inscrições voltam a abrir' : 'As inscrições ficam abertas') . ($fecha === null ? ', sem data para fechar.' : ' até ' . Datas::hora($fecha) . '.'), false];
            if ($this->banco->valor('SELECT 1 FROM voluntario_selecao JOIN voluntario_rodada USING (rodada_id) WHERE campanha_id = ? LIMIT 1', [$c['campanha_id']]) !== null) {
                $efeitos[] = ['Uma seleção já rodou. Quem se inscrever a partir de agora só entra se ela rodar de novo.', false];
            }
        }
        return $efeitos;
    }

    /** @return array{0: list<array{0: string, 1: bool}>, 1: ?int} what happens; and how many days the demand moves, when it moves with the round */
    private function daRodada(array $r, array $para): array
    {
        $id = (int) $r['rodada_id'];
        $inscritas = (int) $this->banco->valor("SELECT COUNT(*) FROM voluntario_candidatura JOIN voluntario_inscricao i USING (inscricao_id) WHERE rodada_id = ? AND i.estado = 'enviada'", [$id]);
        $efeitos = $para['nome'] !== $r['nome'] && $inscritas > 0 ? [['Quem já se inscreveu passa a ler o nome novo.', false]] : [];
        if ($r['conclusao'] === 'entrega' || [$r['inicio'], $r['fim']] === [$para['inicio'], $para['fim']]) {
            return [$efeitos, null];
        }
        [$antes, $depois] = [LinhasDemanda::dias($r), LinhasDemanda::dias($para)];
        $linhas = "SELECT COUNT(*) FROM voluntario_demanda WHERE rodada_id = ? AND estado = 'aberta'";
        $andam = null;
        if ($para['inicio'] !== $r['inicio'] && count($antes) === count($depois) && $this->banco->valor('SELECT 1 FROM voluntario_candidatura WHERE rodada_id = ? LIMIT 1', [$id]) === null) {
            $andam = (int) (new DateTimeImmutable($r['inicio']))->diff(new DateTimeImmutable($para['inicio']))->format('%r%a');
            if ((int) $this->banco->valor($linhas, [$id]) > 0) {
                $efeitos[] = ['A demanda e as atividades padrão andam junto: o que era de ' . Datas::curta($antes[0]) . ' passa para ' . Datas::curta($depois[0]) . '.', false];
            }
        } else {
            $efeitos = [...$efeitos, ...$this->diasQueSaem($r, array_values(array_diff($antes, $depois)), $depois), ...$this->diasQueEntram(array_values(array_diff($depois, $antes)), $inscritas)];
        }
        $regras = array_filter(array_column([$this->regras->publicada($id), $andam === null ? $this->regras->maisNova($id) : null], 'definicao'));
        foreach ($regras as $d) {
            if (array_diff($d['ajustes']['dias_escassos'] ?? [], $depois) !== [] || ($d['ajustes']['dias_minimos'] ?? 1) > count($depois)) {
                $efeitos[] = ['As regras da seleção falam de dias que não vão mais existir. Mude-as também.', false];
                break;
            }
        }
        $evento = $r['evento_id'] === null ? null : $this->banco->linha('SELECT data_inicio, data_fim FROM evento WHERE evento_id = ?', [$r['evento_id']]);
        if ($evento !== null && $evento['data_inicio'] !== null && $evento['data_fim'] !== null && ($para['inicio'] < $evento['data_inicio'] || $para['fim'] > $evento['data_fim'])) {
            $efeitos[] = ['No site, o evento vai de ' . Datas::curta($evento['data_inicio']) . ' a ' . Datas::curta($evento['data_fim']) . '.', false];
        }
        return [$efeitos, $andam];
    }

    /** @param string[] $dias @param string[] $ficam @return list<array{0: string, 1: bool}> */
    private function diasQueSaem(array $r, array $dias, array $ficam): array
    {
        if ($dias === []) {
            return [];
        }
        $porDia = fn(string $sql): array => array_column($this->banco->linhas(sprintf($sql, Banco::marcas($dias)), [$r['rodada_id'], ...$dias]), 'n', 'dia');
        $lugares = $porDia('SELECT d.dia, COUNT(DISTINCT a.candidatura_id) AS n FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ? AND a.encerrada_em IS NULL AND d.dia IN (%s) GROUP BY d.dia');
        $linhas = $porDia("SELECT dia, COUNT(*) AS n FROM voluntario_demanda WHERE rodada_id = ? AND tipo = 'pedida' AND estado = 'aberta' AND dia IN (%s) GROUP BY dia");
        $padrao = $porDia("SELECT dia, COUNT(*) AS n FROM voluntario_demanda WHERE rodada_id = ? AND tipo = 'padrao' AND estado = 'aberta' AND dia IN (%s) GROUP BY dia");
        // Who said they could come on each day. The end of a whole day is 00:00 of the next one.
        $podem = [];
        foreach ($this->banco->linhas("SELECT d.candidatura_id, d.inicio, d.fim FROM voluntario_disponibilidade d JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE c.rodada_id = ? AND i.estado = 'enviada'", [$r['rodada_id']]) as $p) {
            foreach ([...$dias, ...$ficam] as $dia) {
                if ($p['inicio'] < "$dia 24:00:00" && $p['fim'] > "$dia 00:00:00") {
                    $podem[$dia][$p['candidatura_id']] = true;
                }
            }
        }
        $efeitos = [];
        foreach ($dias as $dia) {
            $nome = Datas::curta($dia);
            if (isset($lugares[$dia]) || isset($linhas[$dia])) {
                $tem = array_filter([isset($lugares[$dia]) ? self::pessoas((int) $lugares[$dia], 'tem lugar', 'têm lugar') : null, isset($linhas[$dia]) ? $linhas[$dia] . ((int) $linhas[$dia] === 1 ? ' linha aberta na demanda' : ' linhas abertas na demanda') : null]);
                $efeitos[] = ["$nome não pode sair: " . implode(' e ', $tem) . '. Resolva isso antes.', true];
                continue;
            }
            $quantas = count($podem[$dia] ?? []);
            $efeitos[] = ["$nome sai." . (isset($padrao[$dia]) ? ' A atividade padrão desse dia também.' : '') . ($quantas > 0 ? ' ' . self::pessoas($quantas, 'disse que podia nesse dia', 'disseram que podiam nesse dia') . '.' : ''), false];
        }
        $restam = array_replace([], ...array_values(array_intersect_key($podem, array_flip($ficam))));
        $semDia = count(array_diff_key(array_replace([], ...array_values(array_intersect_key($podem, array_flip($dias)))), $restam));
        if ($semDia > 0) {
            $efeitos[] = [self::pessoas($semDia, 'só podia', 'só podiam') . ' nos dias que saem, e fica' . ($semDia === 1 ? '' : 'm') . ' sem nenhum dia.', false];
        }
        return $efeitos;
    }

    /** @param string[] $dias @return list<array{0: string, 1: bool}> */
    private function diasQueEntram(array $dias, int $inscritas): array
    {
        if ($dias === [] || $inscritas === 0) {
            return [];
        }
        return [[implode(' e ', array_map(Datas::curta(...), $dias)) . (count($dias) === 1 ? ' entra. ' : ' entram. ') . self::pessoas($inscritas, 'já se inscreveu e não disse', 'já se inscreveram e não disseram') . ' se pode' . ($inscritas === 1 ? '' : 'm') . ' nesse' . (count($dias) === 1 ? ' dia' : 's dias') . '.', false]];
    }

    private function aplicar(array $mudam, User $autor): void
    {
        $quem = $autor->getUserId();
        if ($mudam['nome'] !== null) {
            foreach ($mudam['tocadas'] as $id) {
                $this->campanhas->gravarNomeDoEvento($id, $mudam['nome'], $quem);
            }
        }
        foreach ($mudam['campanhas'] as [$c, $para]) {
            $this->rodadas->salvarCampanha((string) $c['programa_id'], $c['codigo'], $para['nome'], $para['abre_em'], $para['fecha_em'], $quem);
        }
        foreach ($mudam['rodadas'] as [$r, $para, $dias]) {
            $this->rodada($r, $para, $dias, $autor);
        }
        foreach ($mudam['itens'] as [$i, $prazo]) {
            $this->itens->trocar($i, ['prazo' => $prazo], $quem);
        }
        foreach ($mudam['tocadas'] as $id) {
            $this->situacao->exigirInteira($id);
        }
    }

    private function rodada(array $r, array $para, ?int $dias, User $autor): void
    {
        $id = (int) $r['rodada_id'];
        $linhas = new LinhasDemanda($this->banco);
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        $this->rodadas->salvarRodada((int) $r['campanha_id'], $r['codigo'], $para + $r, $autor->getUserId());
        $nova = $para + $r;
        if ($dias !== null) {
            $linhas->mover($r, $nova, $dias, $autor->getUserId(), $agora);
            $rascunho = $this->regras->maisNova($id);
            if ($rascunho !== null && $rascunho['publicada_em'] === null && ($rascunho['definicao']['ajustes']['dias_escassos'] ?? []) !== []) {
                $d = $rascunho['definicao'];
                $d['ajustes']['dias_escassos'] = array_map(static fn(string $dia) => (new DateTimeImmutable($dia))->modify("$dias days")->format('Y-m-d'), $d['ajustes']['dias_escassos']);
                $this->regras->salvar($id, $d, $autor);
            }
            return;
        }
        // A default activity on a day that left. Nobody is on it: diasQueSaem() refuses that.
        $ficam = $r['conclusao'] === 'entrega' ? [] : LinhasDemanda::dias($para);
        foreach ($r['conclusao'] === 'entrega' ? [] : $linhas->daRodada($r, soAbertas: true, tipos: [LinhasDemanda::PADRAO]) as $l) {
            if (!in_array($l['dia'], $ficam, true)) {
                $this->banco->executar("UPDATE voluntario_demanda SET estado = 'fechada' WHERE demanda_id = ?", [$l['demanda_id']]);
                $linhas->registrar($nova, $l['demanda_id'], $l, $autor->getUserId(), $agora);
            }
        }
    }

    /** @param list<array{0: string, 1: bool}> $linhas @return list<array{onde: ?string, texto: string, impede: bool}> */
    private static function em(string $onde, array $linhas): array
    {
        return array_map(static fn(array $l) => ['onde' => $onde, 'texto' => $l[0], 'impede' => $l[1]], $linhas);
    }

    private static function pessoas(int $n, string $uma, string $varias): string
    {
        return $n === 1 ? "1 pessoa $uma" : "$n pessoas $varias";
    }

    private static function nome(string $nome, string $quem): string
    {
        $nome = trim($nome);
        return $nome !== '' && mb_strlen($nome) <= 120 ? $nome : throw new Recusado(Recusado::VALOR_INVALIDO, "$quem precisa de um nome, com até 120 letras.");
    }
}
