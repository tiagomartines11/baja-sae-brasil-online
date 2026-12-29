<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

/** Whose filled in form it is: a sign-up, or an item of one candidacy (BAJAAPP-119). */
final class Dono
{
    private function __construct(public readonly int $inscricaoId, public readonly ?int $itemId, public readonly ?int $candidaturaId)
    {
    }

    public static function inscricao(int $inscricaoId): self
    {
        return new self($inscricaoId, null, null);
    }

    public static function item(int $inscricaoId, int $itemId, int $candidaturaId): self
    {
        return new self($inscricaoId, $itemId, $candidaturaId);
    }

    /** Columns of voluntario_envio => values. */
    public function colunas(): array
    {
        return ['inscricao_id' => $this->inscricaoId, 'item_id' => $this->itemId, 'candidatura_id' => $this->candidaturaId];
    }

    /** For a WHERE, with colunas() as its values. The first condition uses an index. */
    public static function condicao(string $tabela): string
    {
        return "$tabela.inscricao_id = ? AND $tabela.item_id <=> ? AND $tabela.candidatura_id <=> ?";
    }
}
