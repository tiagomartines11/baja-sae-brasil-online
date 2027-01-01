<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;

/**
 * Tells somebody that HR changed their photo (BAJAAPP-175). As AvisoCpf: the
 * e-mail says only that there is news. The reason is on their page.
 *
 * Nobody waits for this e-mail to go, and nothing fails without it.
 */
final class AvisoFoto
{
    /** The queue's key: this, and the number of the change in pessoa_foto_remocao. */
    private const CHAVE = 'foto:';

    public function __construct(private Banco $banco, private Pessoas $pessoas, private Modelos $modelos, private Fila $fila)
    {
    }

    /** In the transaction of the change. */
    public function avisar(int $mudancaId, int $pessoaId, string $programaId): void
    {
        if ($this->pessoas->emailPrincipal($pessoaId) !== null && $this->modelos->existe($programaId, Modelos::CADASTRO)) {
            $this->fila->colocar(self::CHAVE . $mudancaId, Modelos::CADASTRO, $programaId, $pessoaId);
        }
    }

    /** Is this message about a photo that is not there any more? They sent another before it went, or HR did. */
    public static function passou(Banco $banco, string $chave): bool
    {
        return str_starts_with($chave, self::CHAVE) && $banco->valor(
            'SELECT 1 FROM pessoa_foto_remocao m JOIN pessoa_foto f ON f.codigo = m.codigo_novo WHERE m.remocao_id = ?',
            [(int) substr($chave, strlen(self::CHAVE))]
        ) === null;
    }
}
