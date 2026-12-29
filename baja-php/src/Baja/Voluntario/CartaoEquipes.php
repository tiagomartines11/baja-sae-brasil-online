<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Perfil\Cartao;
use Baja\Perfil\Entrada;

/**
 * "Você tem algum vínculo com alguma equipe de baja" (BAJAAPP-135): "não", or
 * "sim" with a text, which only HR reads. RelacoesEquipe says which answers
 * wait for HR.
 */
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
        return ['texto' => ['tem_vinculo', 'texto', 'respondida_em']]; // One question, so one field.
    }

    public function ler(int $pessoaId, string $programaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $r = $this->banco->linha(
            'SELECT tem_vinculo, texto, criado_em AS respondida_em FROM pessoa_relacao_equipe WHERE programa_id = ? AND substituida_em IS NULL AND pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY relacao_id DESC LIMIT 1',
            [$this->programas->doCadastro($programaId), ...$registros]
        );
        return $r === null ? ['tem_vinculo' => null, 'texto' => null, 'respondida_em' => null] : ['tem_vinculo' => RelacoesEquipe::escolha($r['tem_vinculo'])] + $r;
    }

    public function opcoes(string $programaId): array
    {
        return [];
    }

    public function vazio(array $dados): bool
    {
        return $dados['tem_vinculo'] === null && $dados['texto'] === null;
    }

    public function problemas(int $pessoaId, string $programaId, array $dados): array
    {
        return $this->vazio($dados) ? ['texto' => ['motivo' => self::FALTA, 'mensagem' => 'Responda se você tem algum vínculo com alguma equipe.']] : [];
    }

    public function salvar(int $pessoaId, string $programaId, #[\SensitiveParameter] array $dados): array
    {
        if (array_key_exists('tem_vinculo', $dados) || array_key_exists('texto', $dados)) {
            $this->relacoes->declarar($pessoaId, $programaId, ...self::conferir($dados + array_filter($this->ler($pessoaId, $programaId), static fn(mixed $v) => $v !== null && $v !== false)));
        }
        return [];
    }

    /**
     * The answer, for RelacoesEquipe::declarar(). A text without a choice is
     * taken as words only, and waits for HR: the pages send it until they have
     * the choice.
     *
     * @param array<string, mixed> $dados tem_vinculo, texto
     * @return array{0: ?bool, 1: ?string}
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas
     */
    public static function conferir(#[\SensitiveParameter] array $dados): array
    {
        $tem = ($dados['tem_vinculo'] ?? null) === null ? null : Entrada::simNao($dados['tem_vinculo'], 'tem_vinculo');
        if ($tem === false) {
            return [false, null];
        }
        $texto = Entrada::texto($dados['texto'] ?? null, 'texto');
        return match (true) {
            $texto === '' && $tem === null && array_key_exists('tem_vinculo', $dados) => throw Entrada::erro('tem_vinculo', 'Escolha sim ou não.'),
            $texto === '' => throw Entrada::erro('texto', 'Conte com qual equipe, e qual é o vínculo.'),
            mb_strlen($texto) > self::MAXIMO => throw Entrada::erro('texto', 'Use até ' . self::MAXIMO . ' letras.'),
            default => [$tem, $texto],
        };
    }
}
