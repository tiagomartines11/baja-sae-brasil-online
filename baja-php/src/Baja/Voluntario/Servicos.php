<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\AcessoPessoa;
use Baja\Pessoa\Banco;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\ExclusaoPessoa;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Clock;
use Baja\Rbac\SystemClock;

/**
 * The volunteer classes, already wired to each other (BAJAAPP-119). A page,
 * a script or a test starts here:
 *
 *     $servicos = Servicos::daAplicacao();
 *     $servicos->pessoas->porEmail(...)
 */
final class Servicos
{
    public readonly AcessoPessoa $acesso;
    public readonly Pessoas $pessoas;
    public readonly CofreCpf $cpf;
    public readonly Cadastros $cadastros;
    public readonly FichaPessoa $ficha;
    public readonly Historico $historico;
    public readonly Rodadas $rodadas;
    public readonly Candidaturas $candidaturas;
    public readonly ExclusaoPessoa $exclusao;

    public function __construct(public readonly Banco $banco, public readonly Clock $relogio)
    {
        $this->acesso = new AcessoPessoa($banco, $relogio);
        $this->pessoas = new Pessoas($banco, $relogio);
        $this->cpf = new CofreCpf($banco, $relogio, $this->acesso, $this->pessoas);
        $this->cadastros = new Cadastros($banco);
        $this->ficha = new FichaPessoa($banco, $relogio, $this->cadastros, $this->acesso, $this->pessoas);
        $this->historico = new Historico($banco, $relogio);
        $this->rodadas = new Rodadas($banco, $relogio, $this->cadastros);
        $this->candidaturas = new Candidaturas($banco, $relogio);
        $this->exclusao = new ExclusaoPessoa($banco, $relogio);
    }

    public static function daAplicacao(): self
    {
        return new self(Banco::daAplicacao(), new SystemClock());
    }
}
