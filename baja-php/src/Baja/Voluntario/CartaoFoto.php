<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Perfil\Cartao;
use Baja\Perfil\Entrada;

/** The person's photo, in the profile (BAJAAPP-141). It is not saved with the card: Fotos::salvar() takes the file. */
final class CartaoFoto implements Cartao
{
    public function __construct(private Fotos $fotos)
    {
    }

    public function codigo(): string
    {
        return 'foto';
    }

    public function campos(): array
    {
        return ['foto' => ['codigo', 'enviada_em', 'removida', 'trocada']];
    }

    public function ler(int $pessoaId, string $programaId): array
    {
        return $this->fotos->ler($pessoaId);
    }

    public function opcoes(string $programaId): array
    {
        return [];
    }

    public function vazio(array $dados): bool
    {
        return $dados['codigo'] === null;
    }

    public function problemas(int $pessoaId, string $programaId, array $dados): array
    {
        return match (true) {
            $dados['codigo'] !== null => [],
            $dados['removida'] !== null => ['foto' => ['motivo' => self::FALTA, 'mensagem' => 'O RH retirou a sua foto. Leia o motivo e envie outra.']],
            default => ['foto' => ['motivo' => self::FALTA, 'mensagem' => 'Envie uma foto sua.']],
        };
    }

    public function salvar(int $pessoaId, string $programaId, #[\SensitiveParameter] array $dados): array
    {
        return $dados === [] ? [] : throw Entrada::erro('foto', 'A foto é enviada à parte.');
    }
}
