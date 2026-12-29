<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Model\User;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Programas;
use Baja\Voluntario\SigilosasGuardadas;

/**
 * Which forum account is which person (BAJAAPP-119).
 *
 * One account belongs to at most one person, and one person has at most one
 * account. Somebody signed in to the forum becomes a person here in one of
 * four ways ("meio"):
 *
 *     inscricao  they are new: criar()
 *     email      the forum confirmed their address (and the account is not
 *                older than the day the program trusts), and exactly one person
 *                without an account has the same one: entrar(), by itself
 *     link       they opened a link we sent to an address on file: usarLink()
 *     rh         HR did it by hand, with a reason: conectar()
 *
 * NEVER by a name or a CPF somebody typed. Whoever types somebody else's CPF
 * must not reach their record, nor learn that it exists. So nothing here
 * tells the visitor whether we know an address: entrar() answers null for
 * "unknown", "known but not proved" and "known twice" alike, and the page
 * then offers both ways, "I am new" and "send me a link".
 *
 * No row is ever created in the judge area's "user" table.
 */
final class Contas
{
    /** One link per person in this many minutes, however many times it is asked for. */
    private const ENTRE_LINKS = 15;

    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Pessoas $pessoas,
        private Links $links,
        private Fila $fila,
        private Programas $programas,
        private AcessoPessoa $acesso,
        private SigilosasGuardadas $guardadas,
        private Registro $registro,
    ) {
    }

    /**
     * Somebody signed in arrives. Connects them if that can be done safely.
     *
     * @param string $programaId whose e-mail templates to use
     * @return array{pessoa_id: int, conectada_agora: bool}|null null: we cannot tell who they are
     */
    public function entrar(ContaForum $conta, string $programaId): ?array
    {
        $pessoaId = $this->pessoas->porConta($conta->id);
        if ($pessoaId !== null) {
            $this->atualizarEmail($pessoaId, $conta, $programaId, Quem::pessoa());
            return ['pessoa_id' => $pessoaId, 'conectada_agora' => false];
        }
        $candidatas = $this->confirmou($conta, $programaId) ? $this->pessoas->porEmail($conta->email) : [];
        if (count($candidatas) !== 1) {
            return null;
        }
        return $this->banco->transacao(function () use ($conta, $candidatas, $programaId): ?array {
            $registros = $this->pessoas->travar($candidatas[0]);
            // Read again now that nobody else can change it.
            if ($this->pessoas->contaForum($registros[0]) !== null || $this->pessoas->porEmail($conta->email) !== [$registros[0]] || $this->rhSeparou($registros, $conta->id)) {
                return null;
            }
            $this->ligar($registros[0], $conta, 'email', $programaId, $this->emailId($registros, $conta->email));
            return ['pessoa_id' => $registros[0], 'conectada_agora' => true];
        }, concorrida: true);
    }

    /**
     * "I am new": a person for this account, or the one it already has.
     *
     * Nobody new before the program is ready. HR imports the old spreadsheets
     * first: somebody who registered before would be there twice.
     *
     * @throws Recusado ESTADO when the program has no "cadastro" yet
     */
    public function criar(ContaForum $conta, #[\SensitiveParameter] string $nome, string $programaId): int
    {
        try {
            return $this->banco->transacao(function () use ($conta, $nome, $programaId): int {
                $jaTem = $this->pessoas->porConta($conta->id);
                if ($jaTem !== null) {
                    return $jaTem;
                }
                $this->programas->cadastro($programaId);
                // Who they may be a duplicate of: for HR to decide. The visitor is not told.
                $parecidas = array_fill_keys($this->pessoas->comNome($nome), ['nome']);
                foreach ($this->pessoas->porEmail($conta->email) as $id) {
                    $parecidas[$id][] = 'email';
                }
                $pessoaId = $this->registro->pessoa(null, Quem::pessoa(), function () use ($nome, $conta, $programaId): int {
                    $id = $this->pessoas->criar(['nome' => $nome], 'inscricao');
                    $this->ligar($id, $conta, 'inscricao', $programaId, null);
                    return $id;
                });
                foreach ($parecidas as $id => $sinais) {
                    $this->pessoas->apontarDuplicata($pessoaId, (int) $id, $sinais);
                }
                return $pessoaId;
            }, concorrida: true);
        } catch (Recusado $e) {
            // Two clicks at once: the other one created the person.
            return $e->motivo === Recusado::BANCO ? $this->pessoas->porConta($conta->id) ?? throw $e : throw $e;
        }
    }

    /**
     * "I volunteered before: send me a link." To the address typed, if it is
     * the only one of a person who has no account yet. Says nothing back: the
     * page always shows the same words.
     *
     * What was typed is read as in the profile (Baja\Validacao\Email), so a
     * space in the middle does not matter.
     *
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas email: this is not an address. It says nothing about who is on file
     */
    public function pedirLink(#[\SensitiveParameter] string $email, string $programaId, ?int $campanhaId = null): void
    {
        $email = EmailsPessoa::digitado($email);
        $semConta = array_values(array_filter($this->pessoas->porEmail($email), fn(int $id) => $this->pessoas->contaForum($id) === null));
        if (count($semConta) !== 1) {
            return;
        }
        $periodo = intdiv($this->relogio->now()->getTimestamp(), self::ENTRE_LINKS * 60);
        $this->fila->colocar("link_conta:$semConta[0]:$periodo", Modelos::LINK_CONTA, $programaId, $semConta[0], [
            'email_id' => $this->emailId($this->pessoas->registros($semConta[0]), $email), 'campanha_id' => $campanhaId,
        ]);
    }

    /**
     * What a link is, without using it, so that the page can ask "this
     * invitation was sent to Ana: is that you?" before connecting anything.
     * Only for somebody signed in to the forum: that is why it takes the
     * account. It never tells more about the person than the first name.
     *
     * @return array{finalidade: string, ja_conectada: bool, campanha: array{campanha_id: int, codigo: string, nome: string}|null, primeiro_nome: string}|null
     *         finalidade: Links::CONVITE or CONTA; ja_conectada: this account is already this person's, so there is nothing to ask.
     *         Null: the link does not work, whatever the reason
     */
    public function lerLink(#[\SensitiveParameter] string $segredo, ContaForum $conta): ?array
    {
        $link = $this->links->ler($segredo);
        $ja = $link !== null && $this->pessoas->contaForum((int) $link['pessoa_id']) === $conta->id;
        if ($link === null || (!$ja && !$this->links->vale($link))) {
            return null;
        }
        $campanha = $link['campanha_id'] === null ? null : $this->banco->linha('SELECT campanha_id, codigo, nome FROM voluntario_campanha WHERE campanha_id = ?', [$link['campanha_id']]);
        return [
            'finalidade' => $link['finalidade'], 'ja_conectada' => $ja,
            'campanha' => $campanha === null ? null : ['campanha_id' => (int) $campanha['campanha_id']] + $campanha,
            'primeiro_nome' => explode(' ', $this->pessoas->nome($this->pessoas->sobrevivente((int) $link['pessoa_id'])))[0],
        ];
    }

    /**
     * The person opened the link we sent, signed in with this account.
     *
     * @return int the person
     * @throws Recusado LINK_INVALIDO or CONTA_EM_USO
     */
    public function usarLink(#[\SensitiveParameter] string $segredo, ContaForum $conta, string $programaId): int
    {
        $resultado = $this->banco->transacao(function () use ($segredo, $conta, $programaId): int|Recusado {
            $link = $this->links->ler($segredo, travar: true);
            $invalido = new Recusado(Recusado::LINK_INVALIDO, 'Este link não vale mais. Peça outro na página de inscrição.');
            if ($link === null) {
                return $invalido;
            }
            $registros = $this->pessoas->travar((int) $link['pessoa_id']);
            $pessoaId = $registros[0];
            $daPessoa = $this->pessoas->contaForum($pessoaId);
            if ($daPessoa === $conta->id) {
                return $pessoaId; // Opened twice, or already connected in another way.
            }
            if (!$this->links->vale($link)) {
                return $invalido;
            }
            $daConta = $this->pessoas->porConta($conta->id);
            if ($daConta !== null || $daPessoa !== null) {
                if ($daConta !== null) {
                    $this->pessoas->apontarDuplicata($daConta, $pessoaId, ['email']);
                }
                return new Recusado(Recusado::CONTA_EM_USO, 'Não foi possível ligar esta conta do fórum por este link. O RH vai conferir.');
            }
            $this->registro->pessoa($pessoaId, Quem::pessoa(), function () use ($pessoaId, $link, $conta, $programaId): void {
                $this->banco->executar('UPDATE pessoa_email SET confirmado_em = COALESCE(confirmado_em, ?) WHERE email_id = ?', [$this->agora(), $link['email_id']]);
                $this->links->marcarUsado((int) $link['link_id'], $conta->id);
                $this->ligar($pessoaId, $conta, 'link', $programaId, (int) $link['email_id']);
            });
            return $pessoaId;
        }, concorrida: true);
        // Thrown only now, so that the possible duplicate stays written down.
        return $resultado instanceof Recusado ? throw $resultado : $resultado;
    }

    /**
     * HR connects by hand. From then on that account sees this person's page,
     * so it needs voluntario.approve, and the diet they had asked to keep
     * (SigilosasGuardadas) is deleted: if HR picked the wrong account, it
     * shows nothing sensitive.
     *
     * @throws Recusado SEM_PERMISSAO, CONTA_EM_USO
     */
    public function conectar(int $pessoaId, ContaForum $conta, string $motivo, User $autor, string $programaId): void
    {
        $this->acesso->exigir($autor, Permission::VOLUNTARIO_APPROVE, $pessoaId);
        $motivo = self::exigirMotivo($motivo);
        $this->registro->pessoa($pessoaId, Quem::usuario($autor->getUserId()), function () use ($pessoaId, $conta, $motivo, $autor, $programaId): void {
            $registros = $this->pessoas->travar($pessoaId);
            if ($this->pessoas->contaForum($registros[0]) !== null || $this->pessoas->porConta($conta->id) !== null) {
                throw new Recusado(Recusado::CONTA_EM_USO, 'Esta pessoa já tem uma conta, ou esta conta já é de alguém. Desligue antes.');
            }
            $this->ligar($registros[0], $conta, 'rh', $programaId, $this->pessoas->emailPrincipal($registros[0])['email_id'] ?? null, $motivo, $autor->getUserId());
            $this->guardadas->apagar($registros[0]);
        });
    }

    /**
     * HR takes the account away. It will not connect again by e-mail: only by
     * a link or by HR. Needs voluntario.approve, and deletes the diet that was
     * kept: whoever had the account may be the one who wrote it, or the next
     * one to see it.
     *
     * @throws Recusado SEM_PERMISSAO, NAO_EXISTE
     */
    public function desconectar(int $pessoaId, string $motivo, User $autor): void
    {
        $this->acesso->exigir($autor, Permission::VOLUNTARIO_APPROVE, $pessoaId);
        $motivo = self::exigirMotivo($motivo);
        $this->registro->pessoa($pessoaId, Quem::usuario($autor->getUserId()), function () use ($pessoaId, $motivo, $autor): void {
            $registros = $this->pessoas->travar($pessoaId);
            $conta = $this->pessoas->contaForum($registros[0]) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Esta pessoa não tem conta do fórum ligada.');
            $this->banco->executar('UPDATE pessoa SET user_id = NULL WHERE forum_user_id = ?', [$conta]);
            $this->soltar($registros, $conta, $motivo, $autor->getUserId());
            $this->guardadas->apagar($registros[0]);
        });
    }

    /**
     * Two records of one person have an account each, and only one can stay
     * (Duplicatas). The judge-area login stays: it is still this person's.
     */
    public function dispensar(int $pessoaId, ?int $autorId): void
    {
        $this->soltar($this->pessoas->registros($pessoaId), (int) $this->pessoas->contaForum($pessoaId), 'Cadastros repetidos: ficou a outra conta.', $autorId);
    }

    private function soltar(array $registros, int $conta, string $motivo, ?int $autorId): void
    {
        $this->banco->executar('UPDATE pessoa SET forum_user_id = NULL, atualizado_em = ? WHERE forum_user_id = ?', [$this->agora(), $conta]);
        $this->links->cancelarTodos($registros);
        $this->anotar($registros[0], 'desconectada', 'rh', $conta, $motivo, $autorId);
    }

    /** @param int|null $avisarEm where to tell the person. Null for somebody new, who has just done it themselves */
    private function ligar(int $pessoaId, ContaForum $conta, string $meio, string $programaId, ?int $avisarEm, ?string $motivo = null, ?int $autorId = null): void
    {
        // The judge-area login of the same username, only if there is one and it is nobody else's.
        // Compared again in PHP: for MySQL, "jose" and "josé" are the same username.
        $logins = $this->banco->linhas('SELECT user_id, username FROM user WHERE username = ? AND user_id NOT IN (SELECT user_id FROM pessoa WHERE user_id IS NOT NULL)', [$conta->usuario]);
        $logins = array_filter($logins, static fn(array $l) => mb_strtolower((string) $l['username']) === mb_strtolower($conta->usuario));
        $login = array_values($logins)[0]['user_id'] ?? null;
        $this->banco->executar('UPDATE pessoa SET forum_user_id = ?, user_id = COALESCE(user_id, ?), atualizado_em = ? WHERE pessoa_id = ?', [$conta->id, $login, $this->agora(), $pessoaId]);
        $mudanca = $this->anotar($pessoaId, 'conectada', $meio, $conta->id, $motivo, $autorId);
        $this->links->cancelarTodos($this->pessoas->registros($pessoaId));
        if ($avisarEm !== null) {
            $this->fila->colocar("conta_ligada:$mudanca", Modelos::CONTA_LIGADA, $programaId, $pessoaId, ['email_id' => $avisarEm]);
        }
        $this->atualizarEmail($pessoaId, $conta, $programaId, $autorId === null ? Quem::pessoa() : Quem::usuario($autorId));
    }

    /** We write to the address the person keeps up to date in the forum. The others stay on file. */
    private function atualizarEmail(int $pessoaId, ContaForum $conta, string $programaId, Quem $quem): void
    {
        $confirmado = $this->confirmou($conta, $programaId);
        $email = Pessoas::email($conta->email);
        if ($email === null) {
            return;
        }
        $registros = $this->pessoas->registros($pessoaId);
        $em = Banco::marcas($registros);
        // Every page the person opens comes by here, and nearly always there is nothing to change.
        if (($this->pessoas->emailPrincipal($pessoaId)['email'] ?? null) === $email
            && (!$confirmado || $this->banco->valor("SELECT 1 FROM pessoa_email WHERE email = ? AND confirmado_em IS NULL AND pessoa_id IN ($em) LIMIT 1", [$email, ...$registros]) === null)) {
            return;
        }
        $this->registro->pessoa($pessoaId, $quem, function () use ($pessoaId, $email, $confirmado, $registros, $em): void {
            $this->pessoas->adicionarEmail($pessoaId, $email);
            $this->pessoas->tornarPrincipal($pessoaId, $email);
            if ($confirmado) {
                $this->banco->executar("UPDATE pessoa_email SET confirmado_em = ? WHERE email = ? AND confirmado_em IS NULL AND pessoa_id IN ($em)", [$this->agora(), $email, ...$registros]);
            }
        });
    }

    private function confirmou(ContaForum $conta, string $programaId): bool
    {
        return $conta->emailConfirmado && $this->programas->contaConfirma($programaId, $conta->criadaEm);
    }

    /** Did HR take this account away from this person, and nobody connected it again since? */
    private function rhSeparou(array $registros, int $forumUserId): bool
    {
        return $this->banco->valor(
            'SELECT acao FROM pessoa_conta_mudanca WHERE forum_user_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY mudanca_id DESC LIMIT 1',
            [$forumUserId, ...$registros]
        ) === 'desconectada';
    }

    private function anotar(int $pessoaId, string $acao, string $meio, int $forumUserId, ?string $motivo, ?int $autorId): int
    {
        return $this->banco->inserir('pessoa_conta_mudanca', [
            'pessoa_id' => $pessoaId, 'acao' => $acao, 'meio' => $meio, 'forum_user_id' => $forumUserId, 'motivo' => $motivo, 'autor_id' => $autorId, 'criado_em' => $this->agora(),
        ]);
    }

    private function emailId(array $registros, #[\SensitiveParameter] string $email): ?int
    {
        $id = $this->banco->valor('SELECT email_id FROM pessoa_email WHERE email = ? AND pessoa_id IN (' . Banco::marcas($registros) . ') LIMIT 1', [Pessoas::email($email), ...$registros]);
        return $id === null ? null : (int) $id;
    }

    private static function exigirMotivo(string $motivo): string
    {
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > 500) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Informe o motivo, com até 500 caracteres.');
        }
        return $motivo;
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
