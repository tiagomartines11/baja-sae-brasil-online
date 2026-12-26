<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Auth\PhpbbContas;
use Baja\Perfil\CartaoContato;
use Baja\Perfil\CartaoFormacao;
use Baja\Perfil\CartaoIdentificacao;
use Baja\Perfil\CartaoTrabalho;
use Baja\Perfil\Perfil;
use Baja\Pessoa\AcessoPessoa;
use Baja\Pessoa\Banco;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\CpfInformado;
use Baja\Pessoa\Contas;
use Baja\Pessoa\ContasForum;
use Baja\Pessoa\Duplicatas;
use Baja\Pessoa\EmailsPessoa;
use Baja\Pessoa\ExclusaoPessoa;
use Baja\Pessoa\ExportacaoPessoa;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Links;
use Baja\Pessoa\MesmaPessoa;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Clock;
use Baja\Rbac\SystemClock;
use Baja\Voluntario\Alocacao\Retratos;
use Baja\Voluntario\Alocacao\Versoes;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Mensagens;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Formulario\Envios;
use Baja\Voluntario\Formulario\Fatos;
use Baja\Voluntario\Formulario\Formularios;
use Baja\Voluntario\Formulario\Rascunhos;
use Baja\Voluntario\Formulario\ValoresConhecidos;
use Baja\Voluntario\Selecao\Entrada;
use Baja\Voluntario\Selecao\Regras;
use Baja\Voluntario\Selecao\Selecoes;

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
    public readonly MesmaPessoa $mesmaPessoa;
    public readonly Cadastros $cadastros;
    public readonly FichaPessoa $ficha;
    public readonly Historico $historico;
    public readonly Rodadas $rodadas;
    public readonly Candidaturas $candidaturas;
    public readonly ExclusaoPessoa $exclusao;
    public readonly ExportacaoPessoa $exportacao;
    public readonly Links $links;
    public readonly Textos $textos;
    public readonly Formularios $formularios;
    public readonly Envios $envios;
    public readonly Itens $itens;
    public readonly Modelos $modelos;
    public readonly Fila $fila;
    public readonly Campanhas $campanhas;
    public readonly Programas $programas;
    public readonly RegistroCadastro $registroCadastro;
    public readonly RelacoesEquipe $relacoes;
    public readonly Contas $contas;
    public readonly Duplicatas $duplicatas;
    public readonly CadastroVoluntario $cadastroVoluntario;
    public readonly MeusDados $meusDados;
    public readonly AnaliseCadastros $analiseCadastros;
    public readonly AnaliseInscricoes $analiseInscricoes;
    public readonly Inscricoes $inscricoes;
    public readonly Publicacao $publicacao;
    public readonly AjustesRodada $ajustes;
    public readonly Demandas $demandas;
    public readonly Lideres $lideres;
    public readonly Regras $regras;
    public readonly PedidosChefe $pedidosChefe;
    public readonly Selecoes $selecoes;
    public readonly Candidatos $candidatos;
    public readonly Alocacoes $alocacoes;
    public readonly EnviosAlocacao $enviosAlocacao;
    public readonly MinhaAlocacao $minhaAlocacao;
    public readonly PapeisAlocacao $papeisAlocacao;
    public readonly HistoricoAlocacao $historicoAlocacao;
    public readonly SigilosasGuardadas $guardadas;
    public readonly Lembretes $lembretes;
    public readonly Convites $convites;
    public readonly Retencao $retencao;
    public readonly Perfil $perfil;
    public readonly EmailsPessoa $emailsPessoa;
    public readonly HistoricoProprio $historicoProprio;
    public readonly Voluntariado $voluntariado;

    public function __construct(public readonly Banco $banco, public readonly Clock $relogio, public readonly ContasForum $forum = new PhpbbContas())
    {
        $this->acesso = new AcessoPessoa($banco, $relogio);
        $this->pessoas = new Pessoas($banco, $relogio);
        $this->cpf = new CofreCpf($banco, $relogio, $this->acesso, $this->pessoas);
        $this->mesmaPessoa = new MesmaPessoa($this->cpf, $this->pessoas);
        $this->cadastros = new Cadastros($banco);
        $this->ficha = new FichaPessoa($banco, $relogio, $this->cadastros, $this->acesso, $this->pessoas);
        $this->historico = new Historico($banco, $relogio);
        $this->rodadas = new Rodadas($banco, $relogio, $this->cadastros);
        $this->candidaturas = new Candidaturas($banco, $relogio);
        $this->exclusao = new ExclusaoPessoa($banco, $relogio);

        $this->links = new Links($banco, $relogio);
        $this->textos = new Textos($banco, $relogio, $this->cadastros);
        $this->formularios = new Formularios($banco, $relogio, $this->cadastros, $this->textos);
        $this->programas = new Programas($banco, $relogio, $this->cadastros, $this->formularios, $this->textos);
        $this->relacoes = new RelacoesEquipe($banco, $relogio, $this->pessoas, $this->cadastros, $this->programas);
        $this->guardadas = new SigilosasGuardadas($banco, $relogio, $this->pessoas);
        $this->envios = new Envios($banco, $relogio, $this->textos, $this->acesso, $this->guardadas);
        $this->exportacao = new ExportacaoPessoa($banco, $this->pessoas, $this->cpf, $this->ficha, $this->envios, $this->guardadas, $this->acesso);
        $rascunhos = new Rascunhos($this->envios);
        $conhecidos = new ValoresConhecidos($banco, $this->pessoas, $this->cpf, $this->envios, $this->relacoes);
        $cpfInformado = new CpfInformado($banco, $this->pessoas, $this->cpf);
        $fatos = new Fatos($banco, $relogio, $this->pessoas, $cpfInformado, $this->ficha, $this->cadastros, $this->relacoes);
        $versoes = new Versoes($banco);
        $this->itens = new Itens($banco, $relogio, $this->pessoas, $this->cpf, $this->candidaturas, $this->formularios, $this->envios, $fatos, $this->textos, $conhecidos, $this->guardadas, $versoes);
        $publicos = new Publicos($banco, $relogio, $this->pessoas);
        $this->modelos = new Modelos($banco, $relogio, $this->cadastros);
        $this->fila = new Fila($banco, $relogio, $this->modelos, new Mensagens($banco, $relogio, $this->pessoas, $this->links, $this->modelos, $this->itens, $publicos));
        $this->registroCadastro = new RegistroCadastro($banco, $relogio, $this->pessoas, $this->cadastros, $this->programas);
        $this->campanhas = new Campanhas($banco, $relogio, $this->cadastros, $this->textos, $this->formularios, $this->modelos, $this->programas, $this->pessoas, $publicos);
        $this->contas = new Contas($banco, $relogio, $this->pessoas, $this->links, $this->fila, $this->programas, $this->acesso, $this->guardadas);
        $this->duplicatas = new Duplicatas($banco, $relogio, $this->pessoas, $this->cpf, $this->acesso, $this->contas, $this->candidaturas);
        $this->cadastroVoluntario = new CadastroVoluntario($banco, $relogio, $this->pessoas, $this->cpf, $this->programas, $this->registroCadastro, $this->formularios, $this->envios, $fatos, $conhecidos, $this->textos, $rascunhos, $cpfInformado);
        $this->meusDados = new MeusDados($banco, $this->pessoas, $this->cpf, $this->registroCadastro, $conhecidos, $this->guardadas, $this->relacoes);
        $this->analiseInscricoes = new AnaliseInscricoes($banco, $relogio, $this->pessoas, $this->acesso, $this->cadastros, $this->programas, $this->fila);
        $this->regras = new Regras($banco, $relogio, $this->cadastros);
        $entrada = new Entrada($banco, $relogio, $this->cadastros, $this->programas);
        $retratos = new Retratos($banco, $this->cadastros, $entrada, $this->regras, $versoes);
        $this->ajustes = new AjustesRodada($banco, $relogio, $retratos);
        $this->demandas = new Demandas($banco, $relogio, $this->cadastros, $retratos);
        $logins = new LoginsJuizes($banco, $this->pessoas, $forum);
        $this->lideres = new Lideres($banco, $relogio, $this->pessoas, $this->acesso, $logins);
        $this->pedidosChefe = new PedidosChefe($banco, $relogio, $this->pessoas, $this->regras);
        $this->selecoes = new Selecoes($banco, $relogio, $entrada, $this->regras, $this->rodadas, $this->candidaturas);
        $this->publicacao = new Publicacao($banco, $relogio, $this->selecoes, $this->candidaturas, $this->fila);
        $this->candidatos = new Candidatos($banco, $relogio, $this->cadastros, $this->candidaturas, $this->itens, $this->fila, $entrada, $this->regras);
        $this->alocacoes = new Alocacoes($banco, $relogio, $retratos);
        $this->enviosAlocacao = new EnviosAlocacao($banco, $relogio, $this->candidaturas, $this->itens, $this->fila, $retratos, $versoes);
        $this->papeisAlocacao = new PapeisAlocacao($banco, $relogio, $this->pessoas, $logins, $retratos, $versoes);
        $this->historicoAlocacao = new HistoricoAlocacao($banco, $relogio, $this->historico, $retratos);
        $this->lembretes = new Lembretes($banco, $relogio, $this->itens, $this->fila);
        $this->convites = new Convites($banco, $relogio, $this->pessoas, $this->ficha, $this->cadastros, $this->campanhas, $this->links, $this->fila, $publicos);
        $this->retencao = new Retencao($banco, $relogio, $this->exclusao);
        $this->emailsPessoa = new EmailsPessoa($banco, $relogio, $this->pessoas, $this->fila);
        $this->historicoProprio = new HistoricoProprio($banco, $relogio, $this->pessoas, $this->cadastros, $this->historico, $this->registroCadastro, $this->modelos);
        $equipes = new CartaoEquipes($banco, $this->pessoas, $this->relacoes, $this->programas);
        $voluntarios = new ParteVoluntarios($relogio, $this->registroCadastro, $this->ficha, [
            new CartaoHistorico($this->historicoProprio), $equipes, new CartaoPreferencias($banco, $this->pessoas, $this->convites, $this->guardadas),
        ]);
        $this->perfil = new Perfil($banco, $this->pessoas, $this->textos, $this->programas, [
            new CartaoContato($banco, $relogio, $this->pessoas), new CartaoIdentificacao($banco, $relogio, $this->pessoas, $this->cpf, $cpfInformado), new CartaoFormacao($banco, $relogio, $this->pessoas), new CartaoTrabalho($banco, $this->pessoas),
        ], [$voluntarios]);
        $this->voluntariado = new Voluntariado($banco, $relogio, $this->pessoas, $this->perfil, $voluntarios, $this->registroCadastro, $this->historicoProprio, $cpfInformado, $this->modelos);
        $this->inscricoes = new Inscricoes($banco, $relogio, $this->pessoas, $this->campanhas, $this->candidaturas, $this->formularios, $this->envios, $fatos, $this->textos, $this->fila, $this->cadastroVoluntario, $conhecidos, $this->modelos, $rascunhos, $publicos, $this->perfil, $voluntarios, $equipes, $this->relacoes, $this->registroCadastro);
        $this->minhaAlocacao = new MinhaAlocacao($banco, $relogio, $this->inscricoes, $this->candidaturas, $versoes);
        $this->analiseCadastros = new AnaliseCadastros(
            $banco, $relogio, $this->pessoas, $this->acesso, $this->cpf, $this->ficha, $this->duplicatas, $this->cadastros, $this->programas, $this->registroCadastro, $this->envios, $this->fila, $this->relacoes, $this->perfil, $voluntarios
        );
    }

    public static function daAplicacao(): self
    {
        return new self(Banco::daAplicacao(), new SystemClock());
    }
}
