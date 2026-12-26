<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Perfil\Cartao;
use Baja\Perfil\Entrada;

/** "Você tem algum vínculo com alguma equipe de baja" (BAJAAPP-135): one free text, which only HR reads. A changed answer waits for HR again (RelacoesEquipe). */
final class CartaoEquipes implements Cartao
{
    public const MAXIMO = 2000;

    public function __construct(private Banco $banco, private Pessoas $pessoas, private RelacoesEquipe $relacoes, private Programas $programas)
    {
    }

    public function codigo(): string
    {
        return 'equipes';
    }

    public function campos(): array
    {
        return ['texto' => ['texto', 'respondida_em']];
    }

    public function ler(int $pessoaId, string $programaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->linha(
            'SELECT texto, criado_em AS respondida_em FROM pessoa_relacao_equipe WHERE programa_id = ? AND substituida_em IS NULL AND pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY relacao_id DESC LIMIT 1',
            [$this->programas->doCadastro($programaId), ...$registros]
        ) ?? ['texto' => null, 'respondida_em' => null];
    }

    public function opcoes(string $programaId): array
    {
        return [];
    }

    public function vazio(array $dados): bool
    {
        return $dados['texto'] === null;
    }

    public function problemas(int $pessoaId, string $programaId, array $dados): array
    {
        return $dados['texto'] === null ? ['texto' => ['motivo' => self::FALTA, 'mensagem' => 'Responda se você tem algum vínculo com alguma equipe.']] : [];
    }

    public function salvar(int $pessoaId, string $programaId, #[\SensitiveParameter] array $dados): array
    {
        if (array_key_exists('texto', $dados)) {
            $this->relacoes->declarar($pessoaId, $programaId, self::conferir($dados['texto'], 'texto'));
        }
        return [];
    }

    /** The answer, which may be "Não" and cannot be empty. */
    public static function conferir(#[\SensitiveParameter] mixed $texto, string $campo): string
    {
        $texto = Entrada::texto($texto, $campo);
        return match (true) {
            $texto === '' => throw Entrada::erro($campo, 'Escreva a sua resposta. Se não tiver nenhum vínculo, escreva isso.'),
            mb_strlen($texto) > self::MAXIMO => throw Entrada::erro($campo, 'Use até ' . self::MAXIMO . ' letras.'),
            default => $texto,
        };
    }
}
