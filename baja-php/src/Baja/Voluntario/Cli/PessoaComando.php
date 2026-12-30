<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Certificado\Nome;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Voluntario\Servicos;

/**
 * A command about one person (BAJAAPP-119).
 *
 * Who it is about is asked on the terminal, never given as an option: options
 * stay in the shell's history and in the list of running programs.
 */
abstract class PessoaComando extends Comando
{
    /** @var callable(string): string */
    private $perguntar;

    /** @param callable(string): string $perguntar asks, and returns what was typed */
    public function __construct(Servicos $s, callable $saida, callable $perguntar)
    {
        parent::__construct($s, $saida);
        $this->perguntar = $perguntar;
    }

    protected function perguntarQuem(): int
    {
        return $this->procurar($this->perguntar('CPF, e-mail ou código da pessoa: '));
    }

    protected function perguntar(string $pergunta): string
    {
        return trim(($this->perguntar)($pergunta));
    }

    /** Enough to see that it is the right person, and no more: it may be copied to a ticket. */
    protected function apresentar(int $pessoaId): void
    {
        $registros = $this->s->pessoas->registros($pessoaId);
        $codigo = (string) $this->s->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$registros[0]]);
        $iniciais = implode(' ', array_map(static fn(string $p) => mb_strtoupper(mb_substr($p, 0, 1)) . '.', Nome::parts($this->s->pessoas->nome($registros[0]))));
        $this->dizer(sprintf("Pessoa %s (iniciais %s), %d cadastro(s).\n", $codigo, $iniciais, count($registros)));
    }

    private function procurar(#[\SensitiveParameter] string $texto): int
    {
        $pessoas = $this->s->pessoas;
        $achadas = match (true) {
            // Only digits, dots and dashes: an e-mail or a code can have the digits of a valid CPF inside.
            preg_match('/^[\d.\-\s]+$/', $texto) === 1 && CofreCpf::normalizar($texto) !== null => array_filter([$this->s->cpf->buscar($texto)]),
            Pessoas::email($texto) !== null => $pessoas->porEmail($texto),
            default => array_filter([$pessoas->porCodigo($texto)]),
        };
        return match (count($achadas)) {
            1 => array_values($achadas)[0],
            0 => throw new Recusado(Recusado::NAO_EXISTE, 'Ninguém encontrado.'),
            default => throw new Recusado(Recusado::VALOR_INVALIDO, 'Mais de uma pessoa tem este e-mail: use o CPF ou o código.'),
        };
    }
}
