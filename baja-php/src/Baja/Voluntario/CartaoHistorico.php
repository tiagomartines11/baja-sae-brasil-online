<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Perfil\Cartao;
use Baja\Pessoa\Recusado;

/** What they did at Baja (BAJAAPP-135). Each fact is added and corrected alone, in HistoricoProprio. */
final class CartaoHistorico implements Cartao
{
    public function __construct(private HistoricoProprio $historico)
    {
    }

    public function codigo(): string
    {
        return 'historico';
    }

    public function campos(): array
    {
        return ['fatos' => ['fatos', 'eventos', 'novato', 'nunca_participou']];
    }

    public function ler(int $pessoaId, string $programaId): array
    {
        return $this->historico->ler($pessoaId, $programaId);
    }

    public function opcoes(string $programaId): array
    {
        return [];
    }

    public function vazio(array $dados): bool
    {
        return $dados['fatos'] === [];
    }

    public function problemas(int $pessoaId, string $programaId, array $dados): array
    {
        return $dados['fatos'] !== [] || $dados['eventos'] > 0 || $dados['novato'] ? [] : ['fatos' => ['motivo' => self::FALTA, 'mensagem' => 'Adicione um evento em que você participou, ou marque "Nunca participei".']];
    }

    public function salvar(int $pessoaId, string $programaId, #[\SensitiveParameter] array $dados): array
    {
        throw new Recusado(Recusado::ESTADO, 'O histórico muda um evento de cada vez.');
    }
}
