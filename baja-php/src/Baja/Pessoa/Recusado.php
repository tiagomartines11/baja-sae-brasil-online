<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use RuntimeException;

/**
 * Something about a person or a volunteer that a rule refused (BAJAAPP-119).
 * Nothing was written.
 *
 * $motivo is one of the constants, for code and tests to tell the cases
 * apart; $codigo names a few cases that a page treats in its own way, whatever
 * the $motivo; the message is in Portuguese, for a page to show as it is. It never
 * holds personal data: messages end up in logs.
 */
final class Recusado extends RuntimeException
{
    public const NAO_EXISTE = 'nao_existe';
    public const VALOR_INVALIDO = 'valor_invalido';
    public const SEM_PERMISSAO = 'sem_permissao';
    /** The new parent is the item itself or something below it. */
    public const LACO = 'laco';
    public const JA_CORRIGIDO = 'ja_corrigido';
    public const CPF_INVALIDO = 'cpf_invalido';
    /** STORAGE_ENCRYPTION_KEY is missing, or is not the key the stored CPFs were written with. */
    public const SEM_CHAVE = 'sem_chave';
    public const EM_USO = 'em_uso';
    /** The person still holds roles in the judge area. */
    public const TEM_PAPEIS = 'tem_papeis';
    /** The one-time link does not exist, expired, was cancelled or was used by another account: always the same words. */
    public const LINK_INVALIDO = 'link_invalido';
    /** The forum account belongs to another person, or this person already has another account. */
    public const CONTA_EM_USO = 'conta_em_uso';
    /** The forum's database did not answer. */
    public const FORUM = 'forum';
    /** Not possible from the state it is in now. */
    public const ESTADO = 'estado';
    /** Possible, but only if somebody says that they know what the message warns about. */
    public const CONFIRMAR = 'confirmar';
    /** Something newer was saved meanwhile, on another device or in another tab. */
    public const DESATUALIZADO = 'desatualizado';
    /** The campaign is not receiving sign-ups. */
    public const FECHADA = 'fechada';
    /** The database refused a write. The message has the table and the SQLSTATE, never the values. */
    public const BANCO = 'banco';

    /** For $codigo: the round is not linked to an event yet, and this needs it. */
    public const SEM_EVENTO = 'sem_evento';

    public function __construct(public readonly string $motivo, string $mensagem, public readonly ?string $codigo = null)
    {
        parent::__construct($mensagem);
    }
}
