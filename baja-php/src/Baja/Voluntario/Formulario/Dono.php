<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

/** Whose filled in form it is: a registration, a sign-up, or an item of one candidacy (BAJAAPP-119). */
final class Dono
{
    private function __construct(public readonly ?int $cadastroId, public readonly ?int $inscricaoId, public readonly ?int $itemId, public readonly ?int $candidaturaId)
    {
    }

    public static function cadastro(int $cadastroId): self
    {
        return new self($cadastroId, null, null, null);
    }

    public static function inscricao(int $inscricaoId): self
    {
        return new self(null, $inscricaoId, null, null);
    }

    public static function item(int $inscricaoId, int $itemId, int $candidaturaId): self
    {
        return new self(null, $inscricaoId, $itemId, $candidaturaId);
    }

    /** Columns of voluntario_envio => values. */
    public function colunas(): array
    {
        return ['cadastro_id' => $this->cadastroId, 'inscricao_id' => $this->inscricaoId, 'item_id' => $this->itemId, 'candidatura_id' => $this->candidaturaId];
    }

    /** For a WHERE, with colunas() as its values. The first condition that is not empty uses an index. */
    public static function condicao(string $tabela): string
    {
        return "$tabela.cadastro_id <=> ? AND $tabela.inscricao_id <=> ? AND $tabela.item_id <=> ? AND $tabela.candidatura_id <=> ?";
    }
}
