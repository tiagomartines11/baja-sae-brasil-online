<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Logger;
use Baja\Rbac\Clock;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Programas;

/**
 * Which forum account is which person (BAJAAPP-119).
 *
 * One account belongs to at most one person, and one person has at most one
 * account. Somebody signed in to the forum becomes a person here in one of
 * three ways ("meio"):
 *
 *     inscricao  they are new: criar()
 *     email      the forum confirmed their address (and the account is not
 *                older than the day the program trusts), and exactly one person
 *                without an account has the same one: entrar(), by itself
 *     link       they opened a link we sent to an address on file: usarLink()
 *
 * The person does it, always. HR neither connects nor disconnects an account.
 * What HR can do is correct an old address (CorrecaoEmail), and the link goes
 * there. An account on the wrong record is taken off by a platform
 * administrator, on the server (SoltarConta). "rh" is in old rows, and where
 * two records were joined.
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
    /** Links one person on file gets in 24 hours because somebody asked on the page. */
    private const LINKS_POR_DIA = 3;

    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Pessoas $pessoas,
        private Links $links,
        private Fila $fila,
        private Programas $programas,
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
            $this->atualizarEmail($pessoaId, $conta, $programaId);
            return ['pessoa_id' => $pessoaId, 'conectada_agora' => false];
        }
        $candidatas = $this->confirmou($conta, $programaId) ? $this->pessoas->porEmail($conta->email) : [];
        if (count($candidatas) !== 1) {
            return null;
        }
        return $this->banco->transacao(function () use ($conta, $candidatas, $programaId): ?array {
            $registros = $this->pessoas->travar($candidatas[0]);
            // Read again now that nobody else can change it.
            if ($this->pessoas->contaForum($registros[0]) !== null || $this->pessoas->porEmail($conta->email) !== [$registros[0]] || $this->naoVoltaSozinha($registros, $conta->id)) {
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
     * page always shows the same words, also when they asked too often today,
     * or HR did not write this e-mail yet.
     *
     * At most LINKS_POR_DIA for one person. Each one that goes takes the place
     * of the ones before (Mensagens).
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
        $agora = $this->relogio->now();
        $periodo = intdiv($agora->getTimestamp(), self::ENTRE_LINKS * 60);
        try {
            $this->banco->transacao(function () use ($semConta, $email, $programaId, $campanhaId, $agora, $periodo): void {
                $registros = $this->pessoas->travar($semConta[0]); // Two requests at once count one after the other.
                $hoje = (int) $this->banco->valor(
                    "SELECT COUNT(*) FROM voluntario_email WHERE chave REGEXP '^link_conta:[0-9]+:[0-9]+$' AND criado_em > ? AND pessoa_id IN (" . Banco::marcas($registros) . ')',
                    [$agora->modify('-1 day')->format('Y-m-d H:i:s'), ...$registros]
                );
                if ($hoje < self::LINKS_POR_DIA) {
                    $this->fila->colocar("link_conta:$registros[0]:$periodo", Modelos::LINK_CONTA, $programaId, $registros[0], [
                        'email_id' => $this->emailId($registros, $email), 'campanha_id' => $campanhaId,
                    ]);
                }
            }, concorrida: true);
        } catch (Recusado $e) {
            if ($e->motivo !== Recusado::NAO_EXISTE) {
                throw $e;
            }
            Logger::warning('Volunteers: somebody asked for a link, and this e-mail has no text yet', ['program' => $programaId]);
        }
    }

    /**
     * What a link is, without using it, so that the page can ask "this
     * invitation was sent to Ana: is that you?" before connecting anything.
     * Only for somebody signed in to the forum: that is why it takes the
     * account. It never tells more about the person than the first name.
     *
     * @return array{finalidade: string, ja_conectada: bool, tem_cadastro: bool, campanha: array{campanha_id: int, codigo: string, nome: string}|null, primeiro_nome: string}|null
     *         finalidade: Links::CONVITE or CONTA; ja_conectada: this account is already this person's, so there is nothing to ask.
     *         tem_cadastro: this account has another record, so saying "it is me" is about joining the two
     *         Null: the link does not work, whatever the reason
     */
    public function lerLink(#[\SensitiveParameter] string $segredo, ContaForum $conta): ?array
    {
        $link = $this->links->ler($segredo);
        if ($link === null) {
            return null;
        }
        $ja = $this->pessoas->contaForum((int) $link['pessoa_id']) === $conta->id;
        $temCadastro = $this->pessoas->porConta($conta->id) !== null;
        $vale = $this->links->vale($link) || ($temCadastro && $this->links->abertoPor($link, $conta->id));
        if (!$ja && (!$vale || $this->separada($this->pessoas->registros((int) $link['pessoa_id']), $conta->id))) {
            return null;
        }
        $campanha = $link['campanha_id'] === null ? null : $this->banco->linha('SELECT campanha_id, codigo, nome FROM voluntario_campanha WHERE campanha_id = ?', [$link['campanha_id']]);
        return [
            'finalidade' => $link['finalidade'], 'ja_conectada' => $ja, 'tem_cadastro' => $temCadastro,
            'campanha' => $campanha === null ? null : ['campanha_id' => (int) $campanha['campanha_id']] + $campanha,
            'primeiro_nome' => explode(' ', $this->pessoas->nome($this->pessoas->sobrevivente((int) $link['pessoa_id'])))[0],
        ];
    }

    /**
     * The person opened the link we sent, signed in with this account.
     *
     * When the account already has another record, nothing is connected: the
     * link is marked as opened by it, which is the proof that joining the two
     * needs (ConfirmacaoUniao), and HR gets the pair. Duplicatas::usarLink()
     * goes on from there, and is the one to call.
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
            $daConta = $this->pessoas->porConta($conta->id);
            $vale = $this->links->vale($link);
            if ($this->separada($registros, $conta->id) || (!$vale && !($daConta !== null && $this->links->abertoPor($link, $conta->id)))) {
                return $invalido;
            }
            if ($daConta !== null || $daPessoa !== null) {
                if ($daConta !== null && $vale) {
                    $this->links->marcarUsado((int) $link['link_id'], $conta->id);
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
     * This account was on the wrong record, and never connects to it again:
     * not by an equal address, not by a link (SoltarConta, which has checked
     * who asks).
     *
     * @param int[] $registros locked, every record of the person
     * @return int the account
     * @throws Recusado NAO_EXISTE the person has no account
     */
    public function soltarDeVez(array $registros, string $motivo, int $autorId): int
    {
        $conta = $this->pessoas->contaForum($registros[0]) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Esta pessoa não tem conta do fórum ligada.');
        // The login came with the account. One of another account, from two joined records, stays.
        $this->banco->executar(
            'UPDATE pessoa SET user_id = NULL WHERE user_id IN (SELECT user_id FROM user WHERE forum_user_id = ? OR forum_user_id IS NULL) AND pessoa_id IN (' . Banco::marcas($registros) . ')',
            [$conta, ...$registros]
        );
        $this->soltar($registros, $conta, self::exigirMotivo($motivo), $autorId, 'separada');
        return $conta;
    }

    /** Was this account taken off this record for good? @param int[] $registros every record of the person */
    public function separada(array $registros, int $forumUserId): bool
    {
        return $this->banco->valor(
            "SELECT 1 FROM pessoa_conta_mudanca WHERE acao = 'separada' AND forum_user_id = ? AND pessoa_id IN (" . Banco::marcas($registros) . ') LIMIT 1',
            [$forumUserId, ...$registros]
        ) !== null;
    }

    /**
     * A link to connect an account, to an address on file, because HR asked
     * for it and not the person: it does not count in the day's limit.
     *
     * @param string $qual what makes it another message: "correcao:12"
     */
    public function mandarLink(int $pessoaId, int $emailId, string $programaId, string $qual): void
    {
        $this->fila->colocar("link_conta:$qual", Modelos::LINK_CONTA, $programaId, $pessoaId, ['email_id' => $emailId]);
    }

    /**
     * Two records of one person have an account each, and only one can stay
     * (Duplicatas). The judge-area login stays: it is still this person's.
     */
    public function dispensar(int $pessoaId, ?int $autorId): void
    {
        $this->soltar($this->pessoas->registros($pessoaId), (int) $this->pessoas->contaForum($pessoaId), 'Cadastros repetidos: ficou a outra conta.', $autorId);
    }

    private function soltar(array $registros, int $conta, string $motivo, ?int $autorId, string $acao = 'desconectada'): void
    {
        $this->banco->executar('UPDATE pessoa SET forum_user_id = NULL, atualizado_em = ? WHERE forum_user_id = ?', [$this->agora(), $conta]);
        $this->links->cancelarTodos($registros);
        $this->pessoas->naoEsperar($registros);
        $this->anotar($registros[0], $acao, 'rh', $conta, $motivo, $autorId);
    }

    /** @param int|null $avisarEm where to tell the person. Null for somebody new, who has just done it themselves */
    private function ligar(int $pessoaId, ContaForum $conta, string $meio, string $programaId, ?int $avisarEm): void
    {
        // The judge-area login of this same account, by its number, only if there is one and it is nobody else's.
        $login = $this->banco->valor('SELECT user_id FROM user WHERE forum_user_id = ? AND user_id NOT IN (SELECT user_id FROM pessoa WHERE user_id IS NOT NULL)', [$conta->id]);
        $this->banco->executar('UPDATE pessoa SET forum_user_id = ?, user_id = COALESCE(user_id, ?), atualizado_em = ? WHERE pessoa_id = ?', [$conta->id, $login, $this->agora(), $pessoaId]);
        // Before atualizarEmail(), which makes the forum's address the main one.
        $mudanca = $this->anotar($pessoaId, 'conectada', $meio, $conta->id, null, null, $this->pessoas->emailPrincipal($pessoaId)['email_id'] ?? null);
        $this->links->cancelarTodos($this->pessoas->registros($pessoaId));
        $this->pessoas->naoEsperar($this->pessoas->registros($pessoaId));
        if ($avisarEm !== null) {
            $this->fila->colocar("conta_ligada:$mudanca", Modelos::CONTA_LIGADA, $programaId, $pessoaId, ['email_id' => $avisarEm]);
        }
        $this->atualizarEmail($pessoaId, $conta, $programaId);
    }

    /** We write to the address the person keeps up to date in the forum. The others stay on file. */
    private function atualizarEmail(int $pessoaId, ContaForum $conta, string $programaId): void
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
        $this->registro->pessoa($pessoaId, Quem::pessoa(), function () use ($pessoaId, $conta, $email, $confirmado, $registros, $em): void {
            $this->pessoas->adicionarEmail($pessoaId, $email, $conta->id);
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

    /** This account was taken away from this person, and nobody connected it again since: an equal address is not enough. */
    private function naoVoltaSozinha(array $registros, int $forumUserId): bool
    {
        return $this->separada($registros, $forumUserId) || $this->banco->valor(
            'SELECT acao FROM pessoa_conta_mudanca WHERE forum_user_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY mudanca_id DESC LIMIT 1',
            [$forumUserId, ...$registros]
        ) === 'desconectada';
    }

    private function anotar(int $pessoaId, string $acao, string $meio, int $forumUserId, ?string $motivo, ?int $autorId, ?int $emailAntesId = null): int
    {
        return $this->banco->inserir('pessoa_conta_mudanca', [
            'pessoa_id' => $pessoaId, 'acao' => $acao, 'meio' => $meio, 'forum_user_id' => $forumUserId, 'motivo' => $motivo, 'autor_id' => $autorId, 'criado_em' => $this->agora(),
            'email_antes_id' => $emailAntesId,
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
