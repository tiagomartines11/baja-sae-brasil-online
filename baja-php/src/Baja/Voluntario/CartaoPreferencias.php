<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Perfil\Cartao;
use Baja\Perfil\Entrada;

/** Shirt size, invitations, and the diet they asked to keep (BAJAAPP-135). The diet is only shown here: SigilosasGuardadas::apagar() deletes it. */
final class CartaoPreferencias implements Cartao
{
    public const TAMANHOS = ['PP', 'P', 'M', 'G', 'GG', 'XGG'];

    public function __construct(private Banco $banco, private Pessoas $pessoas, private Convites $convites, private SigilosasGuardadas $guardadas)
    {
    }

    public function codigo(): string
    {
        return 'preferencias';
    }

    public function campos(): array
    {
        return ['camiseta' => ['camiseta'], 'recebe_convites' => ['recebe_convites'], 'guardadas' => ['guardadas']];
    }

    public function ler(int $pessoaId, string $programaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        return [
            'camiseta' => $this->pessoas->dados($pessoaId)['camiseta'],
            'recebe_convites' => $this->banco->valor('SELECT 1 FROM pessoa WHERE sem_convites_em IS NOT NULL AND pessoa_id IN (' . Banco::marcas($registros) . ') LIMIT 1', $registros) === null,
            'guardadas' => $this->guardadas->mostrar($pessoaId),
        ];
    }

    public function opcoes(string $programaId): array
    {
        return ['tamanhos' => self::TAMANHOS];
    }

    public function vazio(array $dados): bool
    {
        return $dados['camiseta'] === null;
    }

    public function problemas(int $pessoaId, string $programaId, array $dados): array
    {
        return $dados['camiseta'] === null || in_array($dados['camiseta'], self::TAMANHOS, true) ? [] : ['camiseta' => ['motivo' => self::CORRIGIR, 'mensagem' => 'Escolha um tamanho da lista.']];
    }

    public function salvar(int $pessoaId, string $programaId, #[\SensitiveParameter] array $dados): array
    {
        $atual = $this->ler($pessoaId, $programaId);
        if (array_key_exists('guardadas', $dados)) {
            throw Entrada::erro('guardadas', 'Esta resposta não muda aqui.');
        }
        $v = Entrada::todas([
            'camiseta' => static function () use ($dados, $atual): ?string {
                $tamanho = Entrada::texto($dados['camiseta'] ?? null, 'camiseta');
                return $tamanho === '' ? null : (in_array($tamanho, [...self::TAMANHOS, $atual['camiseta']], true) ? $tamanho : throw Entrada::erro('camiseta', 'Escolha um tamanho da lista.'));
            },
            'recebe_convites' => static fn() => Entrada::simNao($dados['recebe_convites'] ?? $atual['recebe_convites'], 'recebe_convites'),
        ]);
        if (array_key_exists('camiseta', $dados)) {
            $this->pessoas->definir($pessoaId, ['camiseta' => $v['camiseta']]);
        }
        if ($v['recebe_convites'] !== $atual['recebe_convites']) {
            $v['recebe_convites'] ? $this->convites->voltarAConvidar($pessoaId) : $this->convites->pararDe($pessoaId);
        }
        return [];
    }
}
