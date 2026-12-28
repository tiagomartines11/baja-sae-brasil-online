<?php
declare(strict_types=1);

namespace Baja\Fila;

/** What a line of fila_historico says was done (fila_historico.acao). */
final class History
{
    public const TAKEN = 'tirou';
    public const GAVE_UP = 'desistiu';
    /** On the old number; the new one gets a line of its own, TAKEN. */
    public const SWAPPED = 'trocou';
    public const STATUS = 'status';
    public const UNDONE = 'desfez';
    public const CREATED = 'criou';
    public const CONFIGURED = 'configurou';
    public const DELETED = 'apagou';
    public const ACCESS = 'acesso';

    /** The words the API uses. */
    public const WORDS = [
        self::TAKEN => 'taken',
        self::GAVE_UP => 'gave_up',
        self::SWAPPED => 'swapped',
        self::STATUS => 'status',
        self::UNDONE => 'undone',
        self::CREATED => 'created',
        self::CONFIGURED => 'configured',
        self::DELETED => 'deleted',
        self::ACCESS => 'access',
    ];
}
