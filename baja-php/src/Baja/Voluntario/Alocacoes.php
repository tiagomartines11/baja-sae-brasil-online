<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Certificado\Nome;
use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Alocacao\AlcadaLider;
use Baja\Voluntario\Alocacao\Contagem;
use Baja\Voluntario\Alocacao\Conteudo;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\Alocacao\Plano;
use Baja\Voluntario\Alocacao\Retrato;
use Baja\Voluntario\Alocacao\Retratos;
use Baja\Voluntario\Alocacao\Versoes;
use Baja\Voluntario\Selecao\Entrada;
use Baja\Voluntario\Selecao\Motor;
use Closure;
use DateTimeImmutable;

/**
 * Who does what, on which day: HR's work on the allocation (BAJAAPP-119).
 *
 * It starts from the places the selection gave, once the result is published,
 * and is never finished: HR changes it until the last hour of the event.
 *
 * A CHANGE TO ONE PERSON NEVER CHANGES ANOTHER, and nothing here moves anybody
 * by itself. Volunteers see nothing of a change until HR sends it to them: in
 * the same step ($avisar in Mudanca), or later with EnviosAlocacao.
 *
 * ONE PLACE PER PERSON PER DAY. Always refused: a line that is full (but an
 * activity always has room, see Lugar), and an activity that HR keeps the
 * person away from because of a team. Anything else that is not right (outside
 * the days they gave, hours that overlap, without the rank or the credential,
 * an answer about teams that nobody evaluated) is refused with CONFIRMAR: show
 * the message, ask, and send again with $mesmoAssim and a reason.
 *
 * THE FIVE CHANGES are colocar, mover, tirar, trocar and substituir. Each takes
 * a Mudanca and gives the same answer. With $ensaio nothing is saved, so the
 * page shows that answer first, and sends back its "impressao" with the real
 * one. Each names the place the person was on: a page that is out of date is
 * refused.
 *
 * WHO LEADS AN ACTIVITY may use mover and trocar, with Mudanca::doLider() and the
 * limits of AlcadaLider. Who has to be told is told at once. Somebody HR told
 * nothing yet, or who has another change that HR did not send, is not: a new
 * version says all of their days, and it is for HR to say when. AlocacaoLider is
 * the service for their page.
 *
 * WHO HAS TO KNOW OF A CHANGE, HR or who leads the activity, gets an e-mail some
 * minutes later: AvisosMudanca.
 *
 * Seeing and changing needs voluntario.manage, and telling people needs
 * voluntario.approve too. Everything is refused with ESTADO before the result
 * is published.
 *
 * @phpstan-type Feito array{salvou: bool, impressao: string, agora: string, confirmar: string[], a_mao: bool, contagens: list<array{atividade_id: int, atividade: string, antes: ?string, depois: ?string}>, pessoas: list<array{candidatura_id: int, pessoa_id: int, nome: string, apelido: ?string, telefone: ?string, foto: ?string,
 *         antes: list<array>, agora: list<array>, mudancas: list<array>, outras_mudancas: list<array>, confirmar: string[], ate_sugerido: ?string, a_avisar: bool, avisada: bool, nao_avisa: ?string}>}
 *         salvou: false in an ensaio, and also when $avisar was asked and somebody cannot be told: then nothing was saved, and nao_avisa says who and why. Send again with them in $semAvisar.
 *         impressao: to send back. agora: the hour on our clock, "HH:MM". confirmar: what HR has to confirm; empty: nothing. a_mao: it makes an extra place. HR may say why, and does not have to. contagens: for a leader, the count of each activity it touches, as Contagem says it; empty for HR.
 *         A leader gets less: antes, agora and outras_mudancas are empty, foto is null, and telefone too until the person confirmed that they are coming.
 *         pessoas: everybody it touches. antes and agora: all of their days, before and after, as they would read them (see MinhaAlocacao::ler()). mudancas: the days this step changes, and outras_mudancas, the ones that changed before and they were
 *         never told: a new version tells them both. confirmar: what is about this person. ate_sugerido: the place they leave has started, so ask until when they worked there, with this hour filled in; null: do not ask.
 *         a_avisar: telling them would send a new version. Only then may they have a message (Mudanca::$mensagens). avisada: they were sent a new version. nao_avisa: why they cannot be; null also when what they read did not change
 */
final class Alocacoes
{
    public function __construct(private Banco $banco, private Clock $relogio, private Retratos $retratos, private EnviosAlocacao $envios, private AvisosMudanca $avisos)
    {
    }

    /**
     * The whole round on one page, by day and hour. Not in pages: it is the timetable.
     *
     * @return array{linhas: list<array{demanda_id: int, tipo: string, dia: ?string, inicio: ?string, fim: ?string, atividades: list<array{atividade_id: int, codigo: string, nome: string}>, quantidade: ?int, faltam: int,
     *             pessoas: list<array{candidatura_id: int, nome: string, apelido: ?string, incluida: ?array, avisos: string[], impede: bool}>}>,
     *         faltam: list<array{dia: ?string, atividade_id: int, atividade: string, faltam: int}>,
     *         totais: list<array{dia: ?string, atividade_id: int, atividade: string, pedidas: int, ocupadas: int, a_mao: int, no_padrao: int}>, pessoas: int, sem_lugar: int}
     *         tipo: pedida (the demand), mao (an extra place for one person) or padrao (the default activity of the day; quantidade is its maximum, or null). A default of before is here while somebody is on it.
     *         totais: "20 pedidas, mais 1 à mão, mais 14 no lugar padrão". pedidas and ocupadas: places of the demand, and how many of them have somebody. a_mao and no_padrao: people. A line of two activities counts in both
     *         avisos: what is not right now, in words, also when it became so after they were put there. impede: one of them can no longer be confirmed, so they must be moved.
     *         incluida: HR put them in the round without a sign-up: quem, quando, motivo and falta_completar, see MarcasInclusao; null: they signed up.
     *         faltam: places nobody has, by day and activity; a line of two activities counts in both. pessoas: with a place in the round. sem_lugar: of these, on no line
     */
    public function quadro(int $rodadaId, User $leitor): array
    {
        $r = $this->publicada(AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ));
        $retrato = $this->retratos->de($r);
        $gente = $this->retratos->gente($r);
        $naLinha = [];
        foreach (array_keys($gente) as $id) {
            foreach ($retrato->lugares()[$id] ?? [] as $demandaId) {
                $impede = $retrato->impede($id, $demandaId);
                $naLinha[$demandaId][] = [
                    'candidatura_id' => $id, 'nome' => $gente[$id]['nome'], 'apelido' => $gente[$id]['apelido'], 'incluida' => $gente[$id]['incluida'],
                    'avisos' => [...array_filter([$impede]), ...$retrato->avisos($id, $demandaId)], 'impede' => $impede !== null,
                ];
            }
        }
        $linhas = $faltam = $totais = [];
        $agora = $this->agora();
        foreach ($retrato->linhas() as $id => $l) {
            if ($l['estado'] !== 'aberta' && $l['ocupadas'] === 0) {
                continue;
            }
            $pedida = $l['tipo'] === LinhasDemanda::PEDIDA;
            foreach ($l['atividades'] as $a) {
                $t = &$totais["{$l['dia']} {$a['atividade_id']}"];
                $t ??= ['dia' => $l['dia'], 'atividade_id' => $a['atividade_id'], 'atividade' => $a['nome'], 'pedidas' => 0, 'ocupadas' => 0, 'a_mao' => 0, 'no_padrao' => 0];
                $t['pedidas'] += $pedida ? $l['quantidade'] : 0;
                $t[[LinhasDemanda::PEDIDA => 'ocupadas', LinhasDemanda::MAO => 'a_mao', LinhasDemanda::PADRAO => 'no_padrao'][$l['tipo']]] += $l['ocupadas'];
                unset($t);
            }
            $vagas = $pedida ? max(0, $l['quantidade'] - $l['ocupadas']) : 0;
            $linhas[] = array_intersect_key($l, array_flip(['demanda_id', 'tipo', 'dia', 'inicio', 'fim', 'quantidade'])) + [
                'atividades' => self::atividades($l), 'faltam' => $vagas, 'pessoas' => $naLinha[$id] ?? [],
            ];
            foreach ($vagas === 0 || ($l['fim'] !== null && $l['fim'] <= $agora) ? [] : $l['atividades'] as $a) {
                $faltam["{$l['dia']} {$a['atividade_id']}"] ??= ['dia' => $l['dia'], 'atividade_id' => $a['atividade_id'], 'atividade' => $a['nome'], 'faltam' => 0];
                $faltam["{$l['dia']} {$a['atividade_id']}"]['faltam'] += $vagas;
            }
        }
        $semLugar = array_filter(array_keys($gente), static fn(int $id) => ($retrato->lugares()[$id] ?? []) === []);
        return ['linhas' => $linhas, 'faltam' => array_values($faltam), 'totais' => array_values($totais), 'pessoas' => count($gente), 'sem_lugar' => count($semLugar)];
    }

    /**
     * Everybody with a place in the round.
     *
     * @param array{texto?: string, livre_em?: string, sem_lugar?: bool} $filtros texto: part of the name; livre_em: a day (AAAA-MM-DD) on which they can come and have no line; sem_lugar: on no line at all
     * @return Pagina each item: candidatura_id, pessoa_id, nome, apelido, telefone, foto (its code, or null), papel (codigo and nome: what they are at the event, see Papel; or null), cargo (name of the rank), estado (selecionado or confirmado), incluida (as in quadro()), lugares (demanda_id, tipo, dia, inicio, fim, atividades (names), avisos),
     *         livre (days on which they can come, even if only for some hours, and have no line: dia, periodos (inicio, fim, nota))
     */
    public function pessoas(int $rodadaId, array $filtros, User $leitor, int $pagina = 1): Pagina
    {
        $r = $this->publicada(AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ));
        $filtros += ['texto' => '', 'livre_em' => null, 'sem_lugar' => false];
        if (count($filtros) !== 3 || ($filtros['livre_em'] !== null && !in_array($filtros['livre_em'], LinhasDemanda::dias($r), true))) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Filtro desconhecido, ou um dia que não é da rodada.');
        }
        $retrato = $this->retratos->de($r);
        $gente = $this->retratos->gente($r);
        $quando = [];
        foreach ($this->banco->linhas('SELECT d.candidatura_id, d.inicio, d.fim, d.nota FROM voluntario_disponibilidade d JOIN voluntario_candidatura c USING (candidatura_id) WHERE c.rodada_id = ? ORDER BY d.inicio', [$rodadaId]) as $q) {
            $quando[$q['candidatura_id']][] = array_diff_key($q, ['candidatura_id' => 0]);
        }
        $texto = Nome::fold(trim((string) $filtros['texto']));
        $lista = [];
        foreach ($gente as $id => $p) {
            $lugares = $retrato->lugares()[$id] ?? [];
            $livre = self::livre($r, $quando[$id] ?? [], array_map(static fn(int $d) => $retrato->linhas()[$d]['dia'], $lugares));
            if (($texto === '' || str_contains(Nome::fold("{$p['nome']} {$p['apelido']}"), $texto)) && (!$filtros['sem_lugar'] || $lugares === [])
                && ($filtros['livre_em'] === null || in_array($filtros['livre_em'], array_column($livre, 'dia'), true))) {
                $lista[$id] = $p + ['livre' => $livre];
            }
        }
        $pagina = max(1, $pagina);
        return new Pagina(array_map(static fn(array $p) => $p + ['lugares' => array_map(static function (int $d) use ($retrato, $p): array {
            $l = $retrato->linhas()[$d];
            return ['demanda_id' => $d, 'tipo' => $l['tipo'], 'dia' => $l['dia'], 'inicio' => $retrato->inicio($p['candidatura_id'], $d), 'fim' => $l['fim'], 'atividades' => array_column($l['atividades'], 'nome'),
                'avisos' => [...array_filter([$retrato->impede($p['candidatura_id'], $d)]), ...$retrato->avisos($p['candidatura_id'], $d)]];
        }, $retrato->lugares()[$p['candidatura_id']] ?? [])], array_values(array_slice($lista, ($pagina - 1) * Pagina::POR_PAGINA, Pagina::POR_PAGINA))), count($lista), $pagina);
    }

    /**
     * Who could be put on this line: everybody with a place in the round, no line on that day, and nothing that forbids it. Whoever fits comes first, by experience and preference.
     *
     * @return Pagina each item: candidatura_id, nome, apelido, foto, papel, cargo, incluida (as in pessoas()), experiencia (events in these activities), preferencia (their place for it, or null), lugares (how many days they have already), avisos (empty: they fit)
     */
    public function quemPode(int $demandaId, User $leitor, int $pagina = 1): Pagina
    {
        $r = $this->publicada(AcessoRodada::exigir($this->banco, $this->rodadaDaLinha($demandaId), $leitor));
        $retrato = $this->retratos->de($r);
        $linha = $retrato->linhas()[$demandaId];
        $quem = [];
        foreach ($this->retratos->gente($r) as $id => $p) {
            $sabe = $retrato->pessoa($id);
            if ($sabe === null || !self::temLugar($p) || $retrato->linhaDoDia($id, $linha['dia']) !== null || $retrato->impede($id, $demandaId) !== null) {
                continue;
            }
            $preferencia = Motor::preferencia($linha, $sabe);
            $quem[] = ['candidatura_id' => $id, 'nome' => $p['nome'], 'apelido' => $p['apelido'], 'foto' => $p['foto'], 'papel' => $p['papel'], 'cargo' => $p['cargo'], 'incluida' => $p['incluida'], 'experiencia' => Motor::experiencia($linha, $sabe),
                'preferencia' => $preferencia === PHP_INT_MAX ? null : $preferencia, 'lugares' => count($retrato->lugares()[$id] ?? []), 'avisos' => $retrato->avisos($id, $demandaId)];
        }
        $nota = static fn(array $p) => [count($p['avisos']), -$p['experiencia'], $p['preferencia'] ?? PHP_INT_MAX, $p['lugares'], $p['nome'], $p['candidatura_id']];
        usort($quem, static fn(array $a, array $b) => $nota($a) <=> $nota($b));
        $pagina = max(1, $pagina);
        return new Pagina(array_slice($quem, ($pagina - 1) * Pagina::POR_PAGINA, Pagina::POR_PAGINA), count($quem), $pagina);
    }

    /**
     * Gives a place to somebody who has none on that day.
     *
     * @return Feito
     * @throws Recusado as in Plano::por(), and DESATUALIZADO: it is not what the ensaio showed any more. CONFIRMAR: something is not right. VALOR_INVALIDO: also when the reason is missing
     */
    public function colocar(int $candidaturaId, Lugar $para, Mudanca $como): array
    {
        return $this->mudar([$candidaturaId], $como, static fn(Plano $p) => $p->por($candidaturaId, $para));
    }

    /**
     * Off one place and on another, of any day, or neither happens.
     *
     * @return Feito
     * @throws Recusado as in colocar(), and ESTADO: they are not on that place any more
     */
    public function mover(int $candidaturaId, int $deDemandaId, Lugar $para, Mudanca $como): array
    {
        return $this->mudar([$candidaturaId], $como, static function (Plano $p) use ($candidaturaId, $deDemandaId, $para): void {
            $p->tirar($candidaturaId, $deDemandaId);
            $p->por($candidaturaId, $para);
        }, liderPode: true);
    }

    /**
     * Off that place, and to the default activity or to nothing: always ask which. They keep their place in the round.
     *
     * @param Lugar $para Lugar::padrao() or Lugar::nenhum()
     * @return Feito
     */
    public function tirar(int $candidaturaId, int $demandaId, Lugar $para, Mudanca $como): array
    {
        return $para->tipo === 'nenhum' ? $this->mudar([$candidaturaId], $como, static fn(Plano $p) => $p->tirar($candidaturaId, $demandaId)) : $this->mover($candidaturaId, $demandaId, $para, $como);
    }

    /**
     * Two people take each other's place on a day: both or neither.
     *
     * @return Feito
     * @throws Recusado as in mover(), and VALOR_INVALIDO: the two places are not on the same day
     */
    public function trocar(int $candidaturaA, int $demandaA, int $candidaturaB, int $demandaB, Mudanca $como): array
    {
        return $this->mudar([$candidaturaA, $candidaturaB], $como, static function (Plano $p) use ($candidaturaA, $demandaA, $candidaturaB, $demandaB): void {
            $dia = static fn(int $d) => $p->retrato->linhas()[$d]['dia'] ?? null;
            if ($candidaturaA === $candidaturaB || $dia($demandaA) !== $dia($demandaB)) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'A troca é entre duas pessoas, no mesmo dia.');
            }
            $p->tirar($candidaturaA, $demandaA);
            $p->tirar($candidaturaB, $demandaB);
            $p->por($candidaturaA, Lugar::linha($demandaB));
            $p->por($candidaturaB, Lugar::linha($demandaA));
        }, liderPode: true);
    }

    /**
     * Somebody takes the place of somebody else on a day, for example of who did not show up. If they were somewhere else on that day, they leave it, and HR confirms when that leaves a place of the demand empty.
     *
     * @param Lugar $paraQuemSai Lugar::nenhum(), or where the one who leaves goes
     * @return Feito
     * @throws Recusado as in mover()
     */
    public function substituir(int $sai, int $demandaId, int $entra, Lugar $paraQuemSai, Mudanca $como): array
    {
        return $this->mudar([$sai, $entra], $como, static function (Plano $p) use ($sai, $demandaId, $entra, $paraQuemSai): void {
            if ($sai === $entra) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha outra pessoa para entrar.');
            }
            $p->tirar($sai, $demandaId);
            $deixa = $p->retrato->linhaDoDia($entra, $p->retrato->linhas()[$demandaId]['dia']);
            if ($deixa !== null) {
                $p->tirar($entra, $deixa);
                $l = $p->retrato->linhas()[$deixa];
                if ($l['tipo'] === LinhasDemanda::PEDIDA) {
                    $p->perguntar($entra, 'Quem entra deixa vago o seu lugar em ' . LinhasDemanda::nomes($l) . '.');
                }
            }
            $p->por($entra, Lugar::linha($demandaId));
            if ($paraQuemSai->tipo !== 'nenhum') {
                $p->por($sai, $paraQuemSai);
            }
        });
    }

    /**
     * Who has a place in the round and nothing to do on this day, for the default activity. Show the names, and send the chosen ones to colocarQuemSobrou(). Nothing is saved.
     *
     * @param string $dia AAAA-MM-DD
     * @return array{demanda_id: int, atividade: string, maximo: ?int, vagas: ?int, cabem: list<array{candidatura_id: int, nome: string, apelido: ?string, foto: ?string, papel: ?array{codigo: string, nome: string}, cargo: ?string, incluida: ?array}>, nao: list<array{candidatura_id: int, nome: string, apelido: ?string, foto: ?string, papel: ?array{codigo: string, nome: string}, cargo: ?string, incluida: ?array, motivos: string[]}>, outros_dias: int}
     *         vagas: how many more it takes; null: no maximum. nao: can come on this day and does not go there, and why: only part of the day, for example, or kept away from that activity. HR may still place them one by one, when that is possible.
     *         outros_dias: how many cannot come on this day at all. Both lists by name
     * @throws Recusado ESTADO: the day has no default activity
     */
    public function quemSobrou(int $rodadaId, string $dia, User $leitor): array
    {
        $r = $this->publicada(AcessoRodada::exigir($this->banco, $rodadaId, $leitor));
        $retrato = $this->retratos->de($r);
        $linha = current(array_filter($retrato->linhas(), static fn(array $l) => $l['tipo'] === LinhasDemanda::PADRAO && $l['estado'] === 'aberta' && $l['dia'] === $dia))
            ?: throw new Recusado(Recusado::ESTADO, 'Este dia não tem atividade padrão.');
        $sobrou = [
            'demanda_id' => $linha['demanda_id'], 'atividade' => LinhasDemanda::nomes($linha), 'maximo' => $linha['quantidade'], 'vagas' => $linha['quantidade'] === null ? null : max(0, $linha['quantidade'] - $linha['ocupadas']),
            'cabem' => [], 'nao' => [], 'outros_dias' => 0,
        ];
        foreach ($this->retratos->gente($r) as $id => $p) {
            if (!self::temLugar($p) || $retrato->linhaDoDia($id, $dia) !== null) {
                continue;
            }
            $motivos = [...array_filter([$retrato->impede($id, $linha['demanda_id'])]), ...$retrato->avisos($id, $linha['demanda_id'])];
            $quem = array_intersect_key($p, array_flip(['candidatura_id', 'nome', 'apelido', 'foto', 'papel', 'cargo', 'incluida']));
            $vem = array_filter($retrato->pessoa($id)['periodos'] ?? [], static fn(array $q) => $q[0] < $linha['fim'] && $q[1] > $linha['inicio']) !== [];
            match (true) {
                $motivos === [] => $sobrou['cabem'][] = $quem,
                $vem => $sobrou['nao'][] = $quem + ['motivos' => $motivos],
                default => $sobrou['outros_dias']++,
            };
        }
        return $sobrou;
    }

    /**
     * Puts these people on the default activity of the day: all of them or nobody.
     *
     * @param int[] $candidaturaIds from "cabem" of quemSobrou()
     * @return Feito
     * @throws Recusado EM_USO: more than its maximum. DESATUALIZADO: one of them got something to do meanwhile, or does not fit any more
     */
    public function colocarQuemSobrou(int $rodadaId, string $dia, array $candidaturaIds, Mudanca $como): array
    {
        return $this->mudar($candidaturaIds, $como, static function (Plano $p) use ($dia, $candidaturaIds): void {
            $velha = new Recusado(Recusado::DESATUALIZADO, 'Uma destas pessoas não está mais sem atividade neste dia, ou não cabe mais. Veja a lista de novo.');
            foreach (array_unique($candidaturaIds) as $id) {
                if ($p->retrato->linhaDoDia($id, $dia) !== null) {
                    throw $velha; // Before the room: the same list sent twice may have filled it.
                }
                try {
                    $p->por($id, Lugar::padrao($dia), soSeCouber: true);
                } catch (Recusado $recusa) {
                    throw in_array($recusa->motivo, [Recusado::CONFIRMAR, Recusado::VALOR_INVALIDO], true) ? $velha : $recusa;
                }
            }
        }, $rodadaId);
    }

    /** @return list<array{demanda_id: int, tipo: string, dia: ?string, atividades: string[], origem: string, quem: ?string, quando: string, motivo: ?string, trabalhou_de: ?string, trabalhou_ate: ?string, tirada_em: ?string, tirada_por: ?string, tirada_motivo: ?string}> every line they were on, oldest first. trabalhou_de and trabalhou_ate: taken off it after they worked there for a while */
    public function mudancas(int $candidaturaId, User $leitor): array
    {
        $r = AcessoRodada::exigir($this->banco, $this->rodadaDaPessoa($candidaturaId), $leitor);
        $linhas = (new LinhasDemanda($this->banco))->daRodada($r);
        return array_map(static fn(array $a) => ['demanda_id' => (int) $a['demanda_id'], 'tipo' => $linhas[$a['demanda_id']]['tipo'], 'dia' => $linhas[$a['demanda_id']]['dia'], 'atividades' => array_column($linhas[$a['demanda_id']]['atividades'], 'nome')] + $a, $this->banco->linhas(
            'SELECT a.demanda_id, a.origem, u.username AS quem, a.criado_em AS quando, a.motivo, a.trabalhou_de, a.trabalhou_ate, a.encerrada_em AS tirada_em, v.username AS tirada_por, a.encerrada_motivo AS tirada_motivo
             FROM voluntario_alocacao a LEFT JOIN user u ON u.user_id = a.autor_id LEFT JOIN user v ON v.user_id = a.encerrada_por WHERE a.candidatura_id = ? ORDER BY a.alocacao_id',
            [$candidaturaId]
        ));
    }

    /**
     * People for the places nobody has. Only places of the demand. It only suggests, never moves anybody, and only suggests who fits with nothing to confirm. Nothing is saved.
     *
     * @return list<array{candidatura_id: int, nome: string, demanda_id: int, dia: ?string, atividades: string[], experiencia: int, preferencia: ?int}> by day and line, at most one a day for each person
     */
    public function sugerir(int $rodadaId, User $leitor): array
    {
        $r = $this->publicada(AcessoRodada::exigir($this->banco, $rodadaId, $leitor));
        $retrato = $this->retratos->de($r);
        $gente = array_filter($this->retratos->gente($r), self::temLugar(...));
        $agora = $this->agora();
        $porDia = [];
        foreach ($retrato->linhas() as $id => $l) {
            if ($l['tipo'] === LinhasDemanda::PEDIDA && LinhasDemanda::temVaga($l) && ($l['fim'] === null || $l['fim'] > $agora)) {
                $porDia[(string) $l['dia']][] = $id;
            }
        }
        $sugestoes = [];
        foreach ($porDia as $linhas) { // Day by day, because a line that ends after midnight counts on the next one.
            foreach (self::preencher($retrato, $linhas, array_keys($gente)) as $demandaId => $quem) {
                $l = $retrato->linhas()[$demandaId];
                foreach ($quem as $id) {
                    $retrato->por($id, $demandaId);
                    $preferencia = Motor::preferencia($l, $retrato->pessoa($id));
                    $sugestoes[] = ['candidatura_id' => $id, 'nome' => $gente[$id]['nome'], 'demanda_id' => $demandaId, 'dia' => $l['dia'], 'atividades' => array_column($l['atividades'], 'nome'),
                        'experiencia' => Motor::experiencia($l, $retrato->pessoa($id)), 'preferencia' => $preferencia === PHP_INT_MAX ? null : $preferencia];
                }
            }
        }
        return $sugestoes;
    }

    /**
     * Puts people where HR accepted the suggestion. Each one is checked again: what is no longer possible is left out and named, the others go on.
     *
     * @param list<array{candidatura_id: int, demanda_id: int}> $escolhidas
     * @return array{colocadas: int, recusadas: list<array{candidatura_id: int, demanda_id: int, motivo: string}>}
     */
    public function aceitar(int $rodadaId, array $escolhidas, User $autor): array
    {
        return $this->banco->transacao(function () use ($rodadaId, $escolhidas, $autor): array {
            $r = $this->publicada(AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true));
            $estados = $this->travar($r, array_map(static fn(array $e) => (int) $e['candidatura_id'], $escolhidas));
            $quando = $this->agora();
            $plano = new Plano($this->retratos->de($r), new Mudanca($autor), $estados, $quando);
            $feito = ['colocadas' => 0, 'recusadas' => []];
            foreach ($escolhidas as $e) {
                try {
                    $plano->por((int) $e['candidatura_id'], Lugar::linha((int) $e['demanda_id']), soSeCouber: true);
                    $feito['colocadas']++;
                } catch (Recusado $recusa) {
                    $feito['recusadas'][] = ['candidatura_id' => (int) $e['candidatura_id'], 'demanda_id' => (int) $e['demanda_id'], 'motivo' => $recusa->motivo === Recusado::CONFIRMAR ? 'Mudou enquanto você escolhia: agora falta uma confirmação. Coloque esta pessoa à mão.' : $recusa->getMessage()];
                }
            }
            $plano->gravar($this->banco, $rodadaId);
            $this->avisos->avisar($rodadaId, $autor->getUserId(), deLider: false, atividades: $plano->atividades(), quando: $quando);
            return $feito;
        });
    }

    /**
     * As many of these places filled as possible, each by somebody who fits with nothing to confirm. When there is a choice: who did it more often, who asked for it,
     * who has fewer days so far.
     *
     * Places few people can do come first. If everybody who can do one is already on another, one of them changes places when that other one has somebody else (Kuhn's algorithm).
     *
     * @param int[] $linhas of one day
     * @param int[] $pessoas candidatura_id
     * @return array<int, int[]> demanda_id => candidatura_id
     */
    private static function preencher(Retrato $retrato, array $linhas, array $pessoas): array
    {
        $dia = $retrato->linhas()[$linhas[0]]['dia'];
        $livres = array_filter($pessoas, static fn(int $id) => $retrato->pessoa($id) !== null && $retrato->linhaDoDia($id, $dia) === null);
        $cabem = [];
        foreach ($linhas as $demandaId) {
            $l = $retrato->linhas()[$demandaId];
            $notas = [];
            foreach ($livres as $id) {
                if ($retrato->impede($id, $demandaId) === null && $retrato->avisos($id, $demandaId) === []) {
                    $p = $retrato->pessoa($id);
                    $notas[$id] = [-Motor::experiencia($l, $p), Motor::preferencia($l, $p), count($retrato->lugares()[$id] ?? []), $id];
                }
            }
            asort($notas);
            $cabem[$demandaId] = array_keys($notas);
        }
        uksort($cabem, static fn(int $a, int $b) => [count($cabem[$a]), $a] <=> [count($cabem[$b]), $b]);
        $onde = []; // candidatura_id => demanda_id
        $tentar = static function (int $demandaId, array &$vistas) use (&$tentar, &$onde, $cabem): bool {
            foreach ([true, false] as $soLivres) {
                foreach ($cabem[$demandaId] as $id) {
                    if (isset($onde[$id]) === $soLivres || isset($vistas[$id])) {
                        continue;
                    }
                    $vistas[$id] = true;
                    if (!isset($onde[$id]) || $tentar($onde[$id], $vistas)) {
                        $onde[$id] = $demandaId;
                        return true;
                    }
                }
            }
            return false;
        };
        foreach (array_keys($cabem) as $demandaId) {
            for ($i = $retrato->linhas()[$demandaId]['quantidade'] - $retrato->linhas()[$demandaId]['ocupadas']; $i > 0; $i--) {
                $vistas = [];
                if (!$tentar($demandaId, $vistas)) {
                    break;
                }
            }
        }
        $quem = [];
        foreach ($linhas as $demandaId) {
            $quem[$demandaId] = array_values(array_intersect($cabem[$demandaId], array_keys($onde, $demandaId, true)));
        }
        return array_filter($quem);
    }

    /**
     * Makes one change, or with $ensaio only says what it would do.
     *
     * @param int[] $candidaturaIds everybody $passos may touch
     * @param Closure(Plano): void $passos
     * @param bool $liderPode may somebody who leads an activity make this kind of change?
     * @return Feito
     */
    private function mudar(array $candidaturaIds, Mudanca $como, Closure $passos, ?int $rodadaId = null, bool $liderPode = false): array
    {
        $rodadaId ??= $this->rodadaDaPessoa($candidaturaIds[0]);
        return $this->banco->transacao(function () use ($rodadaId, $candidaturaIds, $como, $passos, $liderPode): array {
            $r = AcessoRodada::ler($this->banco, $rodadaId, travar: true) ?? throw AcessoRodada::recusar(); // Everybody who changes the round takes turns.
            $alcada = $this->quemMuda($r, $como, $liderPode);
            $this->publicada($r);
            $estados = $this->travar($r, $candidaturaIds);
            $antes = $this->retratos->de($r);
            $quando = $this->agora();
            $plano = new Plano(clone $antes, $como, $estados, $quando, $alcada);
            $passos($plano);
            $feito = $this->feito($r, $antes, $plano, $alcada);
            $mensagens = array_filter(array_map(Versoes::mensagem(...), $como->mensagens), static fn(?string $m) => $m !== null);
            if ($como->ensaio) {
                return $feito;
            }
            if ($como->impressao !== null && $como->impressao !== $feito['impressao']) {
                throw new Recusado(Recusado::DESATUALIZADO, 'Algo mudou enquanto você conferia. Veja de novo antes de salvar.');
            }
            $plano->conferir();
            if ($alcada !== null) {
                $avisar = array_filter($feito['pessoas'], static fn(array $p) => $p['a_avisar']); // The others stay with HR, in por_avisar.
            } else {
                $avisar = $como->avisar ? array_filter($feito['pessoas'], static fn(array $p) => !in_array($p['candidatura_id'], $como->semAvisar, true)) : [];
                if (array_filter(array_column($avisar, 'nao_avisa')) !== []) {
                    return $feito;
                }
            }
            $plano->gravar($this->banco, $rodadaId);
            $this->avisos->avisar($rodadaId, $como->autor->getUserId(), $alcada !== null, $plano->atividades(), $quando);
            $comoEstao = $this->envios->comoEstao($plano->retrato, array_column($avisar, 'candidatura_id'));
            $mandar = array_column(array_filter($avisar, static fn(array $p) => $comoEstao[$p['candidatura_id']]['por_avisar']), 'pessoa_id', 'candidatura_id');
            if (array_diff_key($mensagens, $mandar) !== []) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'A mensagem só vai junto com um aviso, e uma destas pessoas não vai receber nenhum. Apague a mensagem dela, ou avise essa pessoa também.');
            }
            if ($mandar !== []) {
                $this->envios->mandar($r, $plano->retrato, $mandar, $mensagens, $como->autor);
            }
            return ['salvou' => true, 'pessoas' => array_map(static fn(array $p) => ['avisada' => isset($mandar[$p['candidatura_id']])] + $p, $feito['pessoas'])] + $feito;
        });
    }

    /**
     * May they? HR needs voluntario.manage, and voluntario.approve to tell people.
     *
     * @return AlcadaLider|null the limits of a leader; null: it is HR
     */
    private function quemMuda(array $rodada, Mudanca $como, bool $liderPode): ?AlcadaLider
    {
        if ($como->comoLider) {
            return $liderPode ? AlcadaLider::exigir($this->banco, $rodada, $como->autor, $this->agora()) : throw AcessoRodada::recusar();
        }
        foreach ([Permission::VOLUNTARIO_MANAGE, ...($como->avisar ? [Permission::VOLUNTARIO_APPROVE] : [])] as $permissao) {
            AcessoRodada::pode($rodada, $como->autor, $permissao) || throw AcessoRodada::recusar();
        }
        return null;
    }

    /** @return Feito what the change does, with nothing saved */
    private function feito(array $rodada, Retrato $antes, Plano $plano, ?AlcadaLider $alcada): array
    {
        $gente = $this->retratos->gente($rodada);
        $envios = $this->envios->comoEstao($plano->retrato, array_keys($plano->pessoas()));
        $destinos = $plano->destinos();
        $pessoas = $conferem = [];
        foreach ($plano->pessoas() as $id => $p) {
            [$era, $fica] = [$antes->conteudo($id), $plano->retrato->conteudo($id)];
            $aviso = ['a_avisar' => $envios[$id]['por_avisar'] && $envios[$id]['impede'] === null, 'nao_avisa' => $envios[$id]['impede']];
            if ($alcada !== null) { // Only if this very change is all they would read.
                $muda = $envios[$id]['por_avisar'] && Conteudo::impressao($era) !== Conteudo::impressao($fica);
                $vai = $muda && $aviso['a_avisar'] && ($envios[$id]['versao']['impressao'] ?? null) === Conteudo::impressao($era);
                $aviso = ['a_avisar' => $vai, 'nao_avisa' => $muda && !$vai ? AlcadaLider::NAO_AVISADA : null];
            }
            $quem = array_intersect_key($gente[$id], array_flip(['candidatura_id', 'pessoa_id', 'nome', 'apelido', 'telefone', 'foto']));
            $pessoas[] = ($alcada === null ? $quem + ['antes' => Conteudo::paraLer($era), 'agora' => Conteudo::paraLer($fica), 'outras_mudancas' => Conteudo::mudancas($envios[$id]['versao']['conteudo'] ?? [], $era)] : [
                'foto' => null, 'telefone' => EstadoCandidatura::from($gente[$id]['estado'])->confirmou() ? $quem['telefone'] : null, 'antes' => [], 'agora' => [], 'outras_mudancas' => [],
            ] + $quem) + [
                'mudancas' => Conteudo::mudancas($era, $fica), 'confirmar' => $p['confirmar'], 'ate_sugerido' => $p['ate_sugerido'], 'avisada' => false,
            ] + $aviso;
            // Without the hours until which they worked: the clock goes on between the ensaio and the button.
            $conferem[] = [$id, Conteudo::impressao($era), $destinos[$id] ?? [], $p['confirmar'], $aviso['nao_avisa']];
        }
        $contagens = [];
        if ($alcada !== null) {
            [$era, $fica] = [Contagem::de($antes), Contagem::de($plano->retrato)];
            foreach ($plano->atividades() as $atividadeId) {
                $chave = Contagem::chave($plano->dia(), $atividadeId);
                $contagens[] = ['atividade_id' => $atividadeId, 'atividade' => $antes->atividades()[$atividadeId]['nome'], 'antes' => $era[$chave]['texto'] ?? null, 'depois' => $fica[$chave]['texto'] ?? null];
            }
        }
        return ['salvou' => false, 'impressao' => Entrada::sha([$conferem, $plano->aMao(), $contagens]), 'agora' => substr($this->agora(), 11, 5), 'confirmar' => $plano->confirmar(), 'a_mao' => $plano->aMao(), 'contagens' => $contagens, 'pessoas' => $pessoas];
    }

    /**
     * Where these people are in the round. Locked: they may be giving up their place at this very moment, from their own page.
     *
     * @param int[] $candidaturaIds
     * @return array<int, string>
     */
    private function travar(array $rodada, array $candidaturaIds): array
    {
        $ids = array_unique($candidaturaIds);
        sort($ids);
        return $ids === [] ? [] : array_column($this->banco->linhas('SELECT candidatura_id, estado FROM voluntario_candidatura WHERE rodada_id = ? AND candidatura_id IN (' . Banco::marcas($ids) . ') ORDER BY candidatura_id FOR UPDATE', [$rodada['rodada_id'], ...$ids]), 'estado', 'candidatura_id');
    }

    /** @throws Recusado ESTADO before the result is out: until then the selection may still change everything */
    private function publicada(array $rodada): array
    {
        return $rodada['resultado_publicado_em'] !== null ? $rodada : throw new Recusado(Recusado::ESTADO, 'A alocação começa depois que o resultado da rodada é publicado.');
    }

    private function rodadaDaPessoa(int $candidaturaId): int
    {
        return (int) $this->banco->valor('SELECT rodada_id FROM voluntario_candidatura WHERE candidatura_id = ?', [$candidaturaId]);
    }

    private function rodadaDaLinha(int $demandaId): int
    {
        return (int) $this->banco->valor('SELECT rodada_id FROM voluntario_demanda WHERE demanda_id = ?', [$demandaId]);
    }

    private static function temLugar(array $pessoa): bool
    {
        return in_array(EstadoCandidatura::tryFrom((string) $pessoa['estado']), EstadoCandidatura::COM_LUGAR, true);
    }

    /** @return list<array{atividade_id: int, codigo: string, nome: string}> */
    private static function atividades(array $linha): array
    {
        return array_map(static fn(array $a) => array_diff_key($a, ['atividade_catalogo_id' => 0]), $linha['atividades']);
    }

    /**
     * @param list<array{inicio: string, fim: string, nota: ?string}> $periodos when they can come
     * @param array<?string> $ocupados the days on which they have a line
     * @return list<array{dia: string, periodos: list<array{inicio: string, fim: string, nota: ?string}>}> periodos: only the part of that day
     */
    private static function livre(array $rodada, array $periodos, array $ocupados): array
    {
        $livre = [];
        foreach ($rodada['conclusao'] === 'entrega' ? [] : array_diff(LinhasDemanda::dias($rodada), $ocupados) as $dia) {
            [$de, $ate] = ["$dia 00:00:00", (new DateTimeImmutable($dia))->modify('+1 day')->format('Y-m-d 00:00:00')];
            $nele = array_filter($periodos, static fn(array $p) => $p['inicio'] < $ate && $p['fim'] > $de);
            if ($nele !== []) {
                $livre[] = ['dia' => $dia, 'periodos' => array_map(static fn(array $p) => ['inicio' => max($p['inicio'], $de), 'fim' => min($p['fim'], $ate), 'nota' => $p['nota']], array_values($nele))];
            }
        }
        return $livre;
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
