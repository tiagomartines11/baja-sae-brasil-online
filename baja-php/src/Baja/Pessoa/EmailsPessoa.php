<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Perfil\Entrada;
use Baja\Rbac\Clock;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Validacao\Email;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;

/**
 * More than one e-mail address (BAJAAPP-135).
 *
 * The main one is the forum's, and is changed there. A person may add others.
 * Each one waits in pessoa_email_pendente, and counts for nothing, until they
 * open the link we send to it: whoever types an address has not proved that
 * they read it.
 *
 * AN ADDRESS HERE MAY BE OF SOMEBODY WHO NEVER HEARD OF US. So the e-mail does
 * not say who asked, there are few of them for each address and for each
 * person, and what nobody proved is deleted after some days.
 */
final class EmailsPessoa
{
    /** Messages one person may ask for in 24 hours, to any address, also the ones they cancelled. */
    private const POR_DIA = 5;
    /** Messages to one address while it waits, on any day. Whoever did not open three will not open the fourth. */
    private const POR_ENDERECO = 3;
    /** One e-mail to the same address in this many minutes. */
    private const ENTRE_LINKS = 15;
    private const VALIDADE = '+2 days';
    private const GUARDAR_DIAS = 7;

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private Fila $fila, private Registro $registro)
    {
    }

    /**
     * An address somebody typed on a page, as it is stored. One rule for
     * every page. (An import is stricter: there, a space may be between two addresses.)
     *
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas email
     */
    public static function digitado(#[\SensitiveParameter] string $email): string
    {
        $valor = Email::validar(Entrada::texto($email, 'email'));
        return Pessoas::email((string) $valor->guardado) ?? throw Entrada::erro('email', $valor->erro ?? 'Confira o e-mail.');
    }

    /**
     * Sends a link to this address. The answer is always the same, also when
     * the address is on another record: the person must not learn that.
     *
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas email: the address is not valid, or it is already theirs
     * @throws Recusado ESTADO when they asked for too many today, or HR did not write this e-mail yet
     */
    public function pedir(int $pessoaId, string $programaId, #[\SensitiveParameter] string $email): void
    {
        $email = self::digitado($email);
        $agora = $this->relogio->now();
        $this->banco->executar(
            // The messages go with it, and the ones of today are still counted (recusarDemais).
            'DELETE FROM pessoa_email_pendente WHERE criado_em < ? AND (expira_em IS NULL OR expira_em < ?)
             AND NOT EXISTS (SELECT 1 FROM voluntario_email e WHERE e.pendente_id = pessoa_email_pendente.pendente_id AND e.criado_em > ?)',
            [$agora->modify('-' . self::GUARDAR_DIAS . ' days')->format('Y-m-d H:i:s'), $agora->format('Y-m-d H:i:s'), $agora->modify('-1 day')->format('Y-m-d H:i:s')]
        );
        $this->banco->transacao(function () use ($pessoaId, $programaId, $email, $agora): void {
            $registros = $this->pessoas->travar($pessoaId);
            $em = Banco::marcas($registros);
            if ($this->banco->valor("SELECT 1 FROM pessoa_email WHERE email = ? AND (confirmado_em IS NOT NULL OR principal = 1) AND pessoa_id IN ($em) LIMIT 1", [$email, ...$registros]) !== null) {
                throw Entrada::erro('email', 'Este e-mail já está no seu perfil.');
            }
            $pendenteId = $this->banco->valor("SELECT pendente_id FROM pessoa_email_pendente WHERE email = ? AND pessoa_id IN ($em) LIMIT 1", [$email, ...$registros]);
            if ($pendenteId === null) {
                $pendenteId = $this->banco->inserir('pessoa_email_pendente', ['pessoa_id' => $registros[0], 'email' => $email, 'criado_em' => $agora->format('Y-m-d H:i:s')]);
            } else {
                // Asked again: it waits again, also when it had been cancelled. A link already sent goes on working until the next one goes.
                $this->banco->executar('UPDATE pessoa_email_pendente SET expira_em = NULL WHERE pendente_id = ? AND expira_em <= ?', [$pendenteId, $agora->format('Y-m-d H:i:s')]);
            }
            $chave = "confirmar_email:$pendenteId:" . intdiv($agora->getTimestamp(), self::ENTRE_LINKS * 60);
            if ($this->banco->valor('SELECT 1 FROM voluntario_email WHERE chave = ?', [$chave]) === null) { // Asked twice in a row is one message.
                $this->recusarDemais((int) $pendenteId, $registros, $agora);
            }
            try {
                $this->fila->colocar($chave, Modelos::CONFIRMAR_EMAIL, $programaId, $registros[0], ['pendente_id' => (int) $pendenteId]);
            } catch (Recusado $e) {
                throw $e->motivo === Recusado::NAO_EXISTE ? new Recusado(Recusado::ESTADO, 'Ainda não dá para adicionar outro e-mail aqui.') : $e;
            }
        }, concorrida: true);
    }

    /**
     * Counts what this person put in the queue, whatever became of it.
     *
     * @param int[] $registros every record of this person
     * @throws Recusado ESTADO when one more message is too many
     */
    private function recusarDemais(int $pendenteId, array $registros, \DateTimeImmutable $agora): void
    {
        if ((int) $this->banco->valor('SELECT COUNT(*) FROM voluntario_email WHERE pendente_id = ?', [$pendenteId]) >= self::POR_ENDERECO) {
            throw new Recusado(Recusado::ESTADO, 'Já enviamos ' . self::POR_ENDERECO . ' mensagens para este e-mail. Procure na caixa de spam, e confira se ele está escrito certo. Daqui a uma semana você pode pedir de novo.');
        }
        $deHoje = $this->banco->valor(
            'SELECT COUNT(*) FROM voluntario_email WHERE pendente_id IS NOT NULL AND criado_em > ? AND pessoa_id IN (' . Banco::marcas($registros) . ')',
            [$agora->modify('-1 day')->format('Y-m-d H:i:s'), ...$registros]
        );
        if ((int) $deHoje >= self::POR_DIA) {
            throw new Recusado(Recusado::ESTADO, 'Você já pediu muitos e-mails hoje. Tente de novo amanhã.');
        }
    }

    /**
     * The secret of the link, made when the e-mail is about to go. Mensagens
     * calls this.
     *
     * @return array{segredo: string, expira_em: \DateTimeImmutable}|null null: they took the address back a moment ago
     */
    public static function criarLink(Banco $banco, \DateTimeImmutable $agora, int $pendenteId): ?array
    {
        $link = ['segredo' => Links::novoSegredo(), 'expira_em' => $agora->modify(self::VALIDADE)];
        // Asked here again: without it, an address cancelled since the message was picked up would wait again.
        $mudou = $banco->executar(
            'UPDATE pessoa_email_pendente SET token_hash = ?, expira_em = ? WHERE pendente_id = ? AND (expira_em IS NULL OR expira_em > ?)',
            [Links::marca($link['segredo']), $link['expira_em']->format('Y-m-d H:i:s'), $pendenteId, $agora->format('Y-m-d H:i:s')]
        );
        return $mudou === 1 ? $link : null;
    }

    /** The message with the link did not go: the address waits for the next one. Not if they took it back meanwhile. */
    public static function desfazerLink(Banco $banco, int $pendenteId): void
    {
        $banco->executar('UPDATE pessoa_email_pendente SET token_hash = NULL, expira_em = NULL WHERE pendente_id = ? AND token_hash IS NOT NULL', [$pendenteId]);
    }

    /**
     * The person opened the link, signed in with this account. It only works
     * for the account of the person who asked for it. Opened twice, it says
     * yes twice.
     *
     * @return int the person
     * @throws Recusado LINK_INVALIDO, whatever the reason
     */
    public function confirmar(#[\SensitiveParameter] string $segredo, ContaForum $conta): int
    {
        return $this->banco->transacao(function () use ($segredo, $conta): int {
            $daConta = $this->pessoas->porConta($conta->id);
            $registros = $daConta === null ? [0] : $this->pessoas->travar($daConta);
            $pendente = $this->banco->linha(
                'SELECT pendente_id, email FROM pessoa_email_pendente WHERE token_hash = ? AND expira_em > ? AND pessoa_id IN (' . Banco::marcas($registros) . ') FOR UPDATE',
                [Links::marca($segredo), $this->agora(), ...$registros]
            ) ?? throw new Recusado(Recusado::LINK_INVALIDO, 'Este link não vale mais, ou é de outra conta do fórum. Peça outro no seu perfil.');
            $outras = array_diff($this->pessoas->porEmail($pendente['email']), $registros);
            $this->registro->pessoa($registros[0], Quem::pessoa(), function () use ($registros, $pendente, $conta): void {
                $this->pessoas->adicionarEmail($registros[0], $pendente['email'], $conta->id);
                $this->banco->executar('UPDATE pessoa_email SET confirmado_em = COALESCE(confirmado_em, ?) WHERE email = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$this->agora(), $pendente['email'], ...$registros]);
            });
            foreach ($outras as $outra) {
                $this->pessoas->apontarDuplicata($registros[0], $outra, ['email']); // For HR. The person is not told.
            }
            return $registros[0];
        }, concorrida: true);
    }

    /** Takes back one that still waits for its link, which stops working. */
    public function cancelar(int $pessoaId, #[\SensitiveParameter] string $email): void
    {
        $registros = $this->pessoas->registros($pessoaId);
        // Not deleted now, or cancelling would be a way around POR_DIA.
        $this->banco->executar('UPDATE pessoa_email_pendente SET token_hash = NULL, expira_em = ? WHERE email = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$this->agora(), (string) Pessoas::email($email), ...$registros]);
    }

    /**
     * Removes any of theirs that is not the main one.
     *
     * @throws Recusado ESTADO for the main one, which is the forum's; NAO_EXISTE
     */
    public function remover(int $pessoaId, #[\SensitiveParameter] string $email): void
    {
        $email = (string) Pessoas::email($email);
        $this->registro->pessoa($pessoaId, Quem::pessoa(), function () use ($pessoaId, $email): void {
            $registros = $this->pessoas->travar($pessoaId);
            if (($this->pessoas->emailPrincipal($registros[0])['email'] ?? null) === $email) {
                throw new Recusado(Recusado::ESTADO, 'Este é o e-mail da sua conta do fórum. Para trocar, mude lá.');
            }
            $this->cancelar($registros[0], $email); // Or its link would bring it back.
            if ($this->banco->executar('DELETE FROM pessoa_email WHERE email = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$email, ...$registros]) === 0) {
                throw new Recusado(Recusado::NAO_EXISTE, 'Este e-mail não está no seu perfil. Recarregue a página.');
            }
        });
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
