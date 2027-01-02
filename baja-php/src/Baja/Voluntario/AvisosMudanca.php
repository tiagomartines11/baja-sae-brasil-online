<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Url;
use Baja\Voluntario\Alocacao\AlcadaLider;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Mensagens;
use Baja\Voluntario\Email\Modelos;
use DateTimeImmutable;

/**
 * The e-mail that says "somebody else changed the allocation" (BAJAAPP-174).
 * It has how many changes, in which activities, and the link to the list
 * (MudancasAlocacao). Never the name of a volunteer.
 *
 * WHO GETS IT
 *
 *     who changed it                  HR    who leads that activity, or one above it
 *     somebody who leads              yes   yes
 *     HR, also from the waitlist      no    yes
 *     the person, who gave up         no    yes
 *
 * Never the one who did it. HR is who has the role volunteer_hr in the program:
 * an admin without it gets nothing. Nobody gets it before HR's first sending,
 * nor after the round's last day.
 *
 * ONE MESSAGE FOR MANY CHANGES. The first change puts a message in the queue,
 * which goes 5 minutes later. The changes that come while it waits are in it
 * too: they are counted when it goes. The next one goes 30 minutes after that at
 * the earliest, of whatever round.
 *
 *     10:00  Leo moves Ana       in the queue, to go at 10:05
 *     10:02  Leo moves Bia       nothing to do: that one waits
 *     10:05                      goes: "2 mudanças"
 *     10:06  Leo moves Caio      in the queue, to go at 10:35
 *
 * NO CHANGE IS LOST. Each message remembers the moment it counts from, and that
 * is in its key. One that the mail server refused for good leaves its moment to
 * the next one.
 *
 * NOTHING DEPENDS ON IT. Without the text of the e-mail, or without an address,
 * the change is made and is in the list. Each person may turn it off, for one
 * campaign.
 */
final class AvisosMudanca
{
    /** Seconds: between the first change and the message, and between two messages to the same person. */
    private const PRIMEIRO = 5 * 60;
    private const ENTRE_DOIS = 30 * 60;
    /** The queue's key: this, the round, the person, the moment it counts from, and the number of their message before this one. */
    private const CHAVE = 'mudancas:';
    private const MOMENTO = 'YmdHis';
    private const PAPEL_RH = 'volunteer_hr';
    public const PAGINA_RH = '/gestao/voluntarios/selecao/alocacao/mudancas';
    public const PAGINA_LIDER = '/voluntarios/lideranca';

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private Cadastros $cadastros, private Modelos $modelos, private Fila $fila, private MudancasAlocacao $mudancas)
    {
    }

    /**
     * Somebody changed the allocation. In the transaction of the change.
     *
     * @param int|null $autorId who did it; null: the person, who gave up
     * @param bool $deLider somebody who leads an activity did it, and not HR
     * @param int[] $atividades every activity it touches
     * @param string $quando AAAA-MM-DD HH:MM:SS, as it is written in the change, or earlier
     */
    public function avisar(int $rodadaId, ?int $autorId, bool $deLider, array $atividades, string $quando): void
    {
        // Two changes at the same time would each put a message in the queue. Nearly always this transaction has the round already.
        $r = AcessoRodada::ler($this->banco, $rodadaId, travar: true);
        if ($atividades === [] || $r === null || $r['resultado_publicado_em'] === null || AlcadaLider::porqueNaoAgora($this->banco, $r, $quando) !== null
            || !$this->modelos->existe((string) $r['programa_id'], Modelos::MUDANCAS, (int) $r['campanha_id'])) {
            return;
        }
        $desligaram = $this->desligaram((int) $r['campanha_id']);
        foreach ($this->equipe($r) as $pessoaId => $p) {
            $interessa = ($deLider && $p['rh']) || array_intersect($p['atividades'], $atividades) !== [];
            if ($interessa && !in_array($autorId, $p['logins'], true) && !in_array($pessoaId, $desligaram, true) && $this->pessoas->emailPrincipal($pessoaId) !== null) {
                $this->colocar($r, $pessoaId, $quando);
            }
        }
    }

    private function colocar(array $rodada, int $pessoaId, string $quando): void
    {
        $registros = $this->pessoas->registros($pessoaId);
        $em = Banco::marcas($registros);
        // FOR UPDATE: as it is now. Another change may have put it there since this transaction began, and the service may be sending it.
        $ultima = $this->banco->linha(
            "SELECT email_fila_id, chave, estado FROM voluntario_email WHERE pessoa_id IN ($em) AND chave LIKE ? ORDER BY email_fila_id DESC LIMIT 1 FOR UPDATE",
            [...$registros, self::CHAVE . "{$rodada['rodada_id']}:%"]
        );
        if (($ultima['estado'] ?? null) === 'pendente') {
            return; // This change goes with it.
        }
        $desde = ($ultima['estado'] ?? null) === 'falhou' ? self::desde($ultima['chave']) : $quando;
        $outra = $this->banco->valor("SELECT MAX(enviar_apos) FROM voluntario_email WHERE pessoa_id IN ($em) AND chave LIKE ? AND estado IN ('pendente', 'enviando', 'enviado', 'incerto')", [...$registros, self::CHAVE . '%']);
        $esperar = $outra === null ? 0 : (new DateTimeImmutable($outra))->getTimestamp() + self::ENTRE_DOIS - (new DateTimeImmutable($this->agora()))->getTimestamp();
        $this->fila->colocar(
            self::CHAVE . "{$rodada['rodada_id']}:$pessoaId:" . (new DateTimeImmutable($desde))->format(self::MOMENTO) . ':' . ($ultima['email_fila_id'] ?? 0),
            Modelos::MUDANCAS, (string) $rodada['programa_id'], $pessoaId, ['campanha_id' => (int) $rodada['campanha_id'], 'esperar' => max(self::PRIMEIRO, $esperar)]
        );
    }

    /**
     * What the message says, now that its turn has come.
     *
     * @param string $chave its key in the queue
     * @param int $pessoaId who it is for
     * @return array<string, string>|string the values of Modelos::MUDANCAS, or why it must not go, as a code
     */
    public function valores(string $chave, int $pessoaId): array|string
    {
        $r = AcessoRodada::ler($this->banco, (int) explode(':', $chave)[1]);
        $p = $r === null ? null : $this->equipe($r)[$pessoaId] ?? null;
        if ($p === null) {
            return 'nao_e_da_equipe'; // Any more.
        }
        if (in_array($pessoaId, $this->desligaram((int) $r['campanha_id']), true)) {
            return 'desligou';
        }
        $novas = $this->novas($r, $pessoaId, $p, self::desde($chave));
        if ($novas === []) {
            return 'nada_de_novo';
        }
        $porAtividade = [];
        foreach ($novas as $e) {
            $nomes = array_column([...($e['de']['atividades'] ?? []), ...($e['para']['atividades'] ?? [])], 'nome', 'atividade_id');
            foreach ($p['rh'] ? $nomes : array_intersect_key($nomes, array_flip($p['atividades'])) as $nome) {
                $porAtividade[$nome] = ($porAtividade[$nome] ?? 0) + 1;
            }
        }
        ksort($porAtividade, SORT_NATURAL);
        return [
            'rodada' => $r['nome'], 'quantas' => count($novas) === 1 ? '1 mudança' : count($novas) . ' mudanças',
            'atividades' => implode("\n", array_map(static fn(string|int $nome, int $quantas) => "- $nome: $quantas", array_keys($porAtividade), $porAtividade)),
            'link' => Url::subdomain('app', $p['rh'] ? self::PAGINA_RH . "?prog={$r['programa_id']}&rodada={$r['rodada_id']}" : self::PAGINA_LIDER . "?rodada={$r['rodada_id']}&ver=mudancas"),
        ];
    }

    /**
     * The changes since then that somebody else made and that this person should know of, each one once.
     *
     * @param array{logins: int[], rh: bool, atividades: int[]} $p see equipe()
     * @return list<array<string, mixed>> see MudancasAlocacao, "Evento"
     */
    private function novas(array $rodada, int $pessoaId, array $p, string $desde): array
    {
        $deLideres = $p['rh'] ? array_filter($this->mudancas->eventos($rodada, $desde), static fn(array $e) => $e['por'] === 'lider') : [];
        $nasSuas = $p['atividades'] === [] ? [] : $this->mudancas->quePodeLer($rodada, $p['atividades']);
        $registros = $this->pessoas->registros($pessoaId);
        $eDela = $this->banco->coluna('SELECT c.candidatura_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) WHERE c.rodada_id = ? AND i.pessoa_id IN (' . Banco::marcas($registros) . ')', [$rodada['rodada_id'], ...$registros]);
        return array_values(array_filter(
            array_column([...$deLideres, ...$nasSuas], null, 'id'),
            static fn(array $e) => $e['quando'] >= $desde && ($e['por'] === 'pessoa' ? !in_array($e['candidatura_id'], array_map(intval(...), $eDela), true) : !in_array($e['autor_id'], $p['logins'], true))
        ));
    }

    /**
     * Does this user get the e-mail, for their own page?
     *
     * @return array{recebe: bool, ligado: bool, email: ?string, motivo: ?string} ligado: they did not turn it off. motivo: why they get none, although it is on; null: they do, or they turned it off themselves:
     *         sem_papel      they are neither HR of this program nor lead anything here
     *         sem_cadastro   nobody's record is connected to this login, so there is no address. They create one on the volunteers' page
     *         sem_email      their record has no address
     *         sem_texto      the program does not have the text of this e-mail
     * @throws Recusado SEM_PERMISSAO
     */
    public function situacao(int $rodadaId, User $usuario): array
    {
        $r = $this->exigir($rodadaId, $usuario);
        $pessoaId = $this->quem($r, $usuario);
        $email = $pessoaId === null ? null : $this->pessoas->emailPrincipal($pessoaId)['email'] ?? null;
        $motivo = match (true) {
            !isset($this->papeis($r)[(int) $usuario->getUserId()]) => 'sem_papel',
            $pessoaId === null => 'sem_cadastro',
            $email === null => 'sem_email',
            !$this->modelos->existe((string) $r['programa_id'], Modelos::MUDANCAS, (int) $r['campanha_id']) => 'sem_texto',
            default => null,
        };
        $ligado = $pessoaId === null || !in_array($pessoaId, $this->desligaram((int) $r['campanha_id']), true);
        return ['recebe' => $motivo === null && $ligado, 'ligado' => $ligado, 'email' => $email, 'motivo' => $motivo];
    }

    /**
     * On or off, for every round of this campaign.
     *
     * @throws Recusado SEM_PERMISSAO. ESTADO: they have no record, so there is nothing to turn off
     */
    public function ligar(int $rodadaId, User $usuario, bool $ligado): void
    {
        $r = $this->exigir($rodadaId, $usuario);
        $pessoaId = $this->quem($r, $usuario) ?? throw new Recusado(Recusado::ESTADO, 'Você não recebe este e-mail: não há um cadastro ligado à sua conta.');
        if ($ligado) {
            $registros = $this->pessoas->registros($pessoaId);
            $this->banco->executar('DELETE FROM voluntario_aviso_desligado WHERE campanha_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$r['campanha_id'], ...$registros]);
        } else {
            $this->banco->executar('INSERT INTO voluntario_aviso_desligado (campanha_id, pessoa_id, criado_em) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE criado_em = criado_em', [$r['campanha_id'], $pessoaId, $this->agora()]);
        }
    }

    /** Whoever may read one of the two lists of changes. @return array<string, mixed> the round's row */
    private function exigir(int $rodadaId, User $usuario): array
    {
        $r = AcessoRodada::ler($this->banco, $rodadaId);
        if ($r === null || (!AcessoRodada::pode($r, $usuario, Permission::VOLUNTARIO_MANAGE) && AlcadaLider::suas($this->banco, $r, $usuario) === [])) {
            throw AcessoRodada::recusar();
        }
        return $r;
    }

    /** The person of this login; null: none. */
    private function quem(array $rodada, User $usuario): ?int
    {
        return array_key_first($this->pessoasDe([(int) $usuario->getUserId()]));
    }

    /**
     * HR, and who leads something in the round. Somebody who is both, or has two
     * logins, is here once: that is why they get one message.
     *
     * @return array<int, array{logins: int[], rh: bool, atividades: int[]}> by person. atividades: the ones they lead, and the ones below
     */
    private function equipe(array $rodada): array
    {
        $papeis = $this->papeis($rodada);
        $arvore = AlcadaLider::arvore($this->banco, $rodada);
        $equipe = [];
        foreach ($this->pessoasDe(array_keys($papeis)) as $pessoaId => $logins) {
            $lidera = array_merge(...array_map(static fn(int $l) => $papeis[$l]['lidera'], $logins));
            $equipe[$pessoaId] = [
                'logins' => $logins, 'rh' => in_array(true, array_map(static fn(int $l) => $papeis[$l]['rh'], $logins), true),
                'atividades' => array_values(array_unique(array_merge($lidera, ...array_map($arvore->abaixoDe(...), $lidera)))),
            ];
        }
        return $equipe;
    }

    /**
     * Read from the table and not from Authorization, which remembers: the service that sends runs for days.
     *
     * @return array<int, array{rh: bool, lidera: int[]}> by login
     */
    private function papeis(array $rodada): array
    {
        $programas = $this->cadastros->programaEAcima((string) $rodada['programa_id']);
        $papeis = [];
        foreach ($this->banco->linhas(
            "SELECT g.user_id, g.scope_type, g.scope_id FROM user_role g JOIN role p USING (role_id)
             WHERE g.revoked_at IS NULL AND (g.valid_until IS NULL OR g.valid_until > ?) AND (
                (p.code = ? AND g.scope_type = 'programa' AND g.scope_id IN (" . Banco::marcas($programas) . "))
                OR (p.code = ? AND g.scope_type = 'atividade' AND g.scope_id IN (SELECT CAST(a.atividade_id AS CHAR) FROM voluntario_atividade a WHERE a.rodada_id = ?)))",
            [$this->agora(), self::PAPEL_RH, ...$programas, Lideres::PAPEL, $rodada['rodada_id']]
        ) as $g) {
            $papeis[(int) $g['user_id']] ??= ['rh' => false, 'lidera' => []];
            if ($g['scope_type'] === 'programa') {
                $papeis[(int) $g['user_id']]['rh'] = true;
            } else {
                $papeis[(int) $g['user_id']]['lidera'][] = (int) $g['scope_id'];
            }
        }
        return $papeis;
    }

    /** The people of these logins, by the login their record points to or by their forum account, as in LoginsJuizes::todos(). @param int[] $logins @return array<int, int[]> person => which of these logins */
    private function pessoasDe(array $logins): array
    {
        if ($logins === []) {
            return [];
        }
        $em = Banco::marcas($logins);
        $pessoas = [];
        foreach ($this->banco->linhas(
            Pessoas::DONO . " SELECT DISTINCT d.raiz, l.user_id FROM (
                SELECT p.pessoa_id, p.user_id FROM pessoa p WHERE p.user_id IN ($em)
                UNION SELECT p.pessoa_id, u.user_id FROM user u JOIN pessoa p ON p.forum_user_id = u.forum_user_id WHERE u.user_id IN ($em)
             ) l JOIN dono d USING (pessoa_id) ORDER BY d.raiz, l.user_id",
            [...$logins, ...$logins]
        ) as $l) {
            $pessoas[(int) $l['raiz']][] = (int) $l['user_id'];
        }
        return $pessoas;
    }

    /** @return int[] who does not want it in this campaign */
    private function desligaram(int $campanhaId): array
    {
        return array_map(intval(...), $this->banco->coluna(Pessoas::DONO . ' SELECT d.raiz FROM voluntario_aviso_desligado x JOIN dono d USING (pessoa_id) WHERE x.campanha_id = ?', [$campanhaId]));
    }

    /** The moment in a key, AAAA-MM-DD HH:MM:SS. */
    private static function desde(string $chave): string
    {
        return DateTimeImmutable::createFromFormat(self::MOMENTO, explode(':', $chave)[3])->format('Y-m-d H:i:s');
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
