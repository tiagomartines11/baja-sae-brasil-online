<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Arquivo\Armazens;
use Baja\Arquivo\Vagas;
use Baja\Auth\PhpbbContas;
use Baja\Perfil\CartaoContato;
use Baja\Perfil\CartaoFormacao;
use Baja\Perfil\CartaoIdentificacao;
use Baja\Perfil\CartaoTrabalho;
use Baja\Perfil\ListasFormacao;
use Baja\Perfil\Perfil;
use Baja\Pessoa\AcessoPessoa;
use Baja\Pessoa\AvisoCpf;
use Baja\Pessoa\Banco;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\Contas;
use Baja\Pessoa\ContasForum;
use Baja\Pessoa\ConfirmacaoUniao;
use Baja\Pessoa\CorrecaoEmail;
use Baja\Pessoa\CpfInformado;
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
use Baja\Registro\Registro;
use Baja\Voluntario\Alocacao\Retratos;
use Baja\Voluntario\Alocacao\Versoes;
use Baja\Voluntario\Email\CotaDiaria;
use Baja\Voluntario\Email\Despacho;
use Baja\Voluntario\Email\EstadoServico;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Mensagens;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Formulario\Envios;
use Baja\Voluntario\Formulario\NomesCozinha;
use Baja\Voluntario\Formulario\Formularios;
use Baja\Voluntario\Formulario\Rascunhos;
use Baja\Voluntario\Formulario\ValoresConhecidos;
use Baja\Voluntario\Preparo\AtividadesRodada;
use Baja\Voluntario\Preparo\CopiaEvento;
use Baja\Voluntario\Preparo\DatasEvento;
use Baja\Voluntario\Preparo\Grupos;
use Baja\Voluntario\Preparo\ItensRodada;
use Baja\Voluntario\Preparo\Situacao;
use Baja\Voluntario\Preparo\TextosEvento;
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
    public readonly CpfInformado $cpfInformado;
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
    public readonly ItensRh $itensRh;
    public readonly Cozinha $cozinha;
    public readonly Modelos $modelos;
    public readonly Fila $fila;
    public readonly Despacho $despacho;
    public readonly EstadoServico $estadoEmails;
    public readonly Campanhas $campanhas;
    public readonly Programas $programas;
    public readonly RegistroCadastro $registroCadastro;
    public readonly RelacoesEquipe $relacoes;
    public readonly Contas $contas;
    public readonly CorrecaoEmail $correcaoEmail;
    public readonly SoltarConta $soltarConta;
    public readonly Duplicatas $duplicatas;
    public readonly AnaliseCadastros $analiseCadastros;
    public readonly AnaliseInscricoes $analiseInscricoes;
    public readonly Inscricoes $inscricoes;
    public readonly Publicacao $publicacao;
    public readonly AjustesRodada $ajustes;
    public readonly Demandas $demandas;
    public readonly LugaresPadrao $lugaresPadrao;
    public readonly Lideres $lideres;
    public readonly Regras $regras;
    public readonly PedidosChefe $pedidosChefe;
    public readonly Selecoes $selecoes;
    public readonly Candidatos $candidatos;
    public readonly Alocacoes $alocacoes;
    public readonly AlocacaoLider $alocacaoLider;
    public readonly MudancasAlocacao $mudancasAlocacao;
    public readonly AvisosMudanca $avisosMudanca;
    public readonly EnviosAlocacao $enviosAlocacao;
    public readonly Inclusoes $inclusoes;
    public readonly MinhaAlocacao $minhaAlocacao;
    public readonly OrientacoesAtividade $orientacoes;
    public readonly PapeisAlocacao $papeisAlocacao;
    public readonly Presencas $presencas;
    public readonly HistoricoAlocacao $historicoAlocacao;
    public readonly SigilosasGuardadas $guardadas;
    public readonly Lembretes $lembretes;
    public readonly Convites $convites;
    public readonly Retencao $retencao;
    public readonly Perfil $perfil;
    public readonly EmailsPessoa $emailsPessoa;
    public readonly HistoricoProprio $historicoProprio;
    public readonly HistoricoRh $historicoRh;
    public readonly Voluntariado $voluntariado;
    public readonly ListasFormacao $formacao;
    public readonly Fotos $fotos;
    public readonly Registro $registro;
    public readonly Grupos $grupos;
    public readonly CopiaEvento $copiaEvento;
    public readonly Situacao $situacao;
    public readonly DatasEvento $datasEvento;
    public readonly ItensRodada $itensRodada;
    public readonly AtividadesRodada $atividadesRodada;
    public readonly TextosEvento $textosEvento;

    public function __construct(public readonly Banco $banco, public readonly Clock $relogio, public readonly ContasForum $forum = new PhpbbContas())
    {
        $this->acesso = new AcessoPessoa($banco, $relogio);
        $this->pessoas = new Pessoas($banco, $relogio);
        $this->registro = new Registro($banco, $relogio, $this->pessoas);
        $this->cadastros = new Cadastros($banco, $this->registro);
        $this->modelos = new Modelos($banco, $relogio, $this->cadastros, $this->registro);
        $this->fila = new Fila($banco, $relogio, $this->modelos);
        $this->cpf = new CofreCpf($banco, $relogio, $this->acesso, $this->pessoas, $this->registro, new AvisoCpf($banco, $this->pessoas, $this->modelos, $this->fila));
        $this->mesmaPessoa = new MesmaPessoa($this->cpf, $this->pessoas);
        $this->ficha = new FichaPessoa($banco, $relogio, $this->cadastros, $this->acesso, $this->pessoas);
        $this->historico = new Historico($banco, $relogio, $this->cadastros);
        $this->rodadas = new Rodadas($banco, $relogio, $this->cadastros, $this->registro);
        $porLugar = new SigilosasPorLugar($banco, $relogio);
        $nomesCozinha = new NomesCozinha($banco);
        $this->mudancasAlocacao = new MudancasAlocacao($banco);
        $this->avisosMudanca = new AvisosMudanca($banco, $relogio, $this->pessoas, $this->cadastros, $this->modelos, $this->fila, $this->mudancasAlocacao);
        $this->candidaturas = new Candidaturas($banco, $relogio, $porLugar, $this->avisosMudanca);
        $this->fotos = new Fotos($banco, $relogio, $this->pessoas, $this->acesso, new Armazens(), $this->registro, new Vagas($banco, 'foto', quantas: 2, esperar: 8), new AvisoFoto($banco, $this->pessoas, $this->modelos, $this->fila));
        $this->exclusao = new ExclusaoPessoa($banco, $relogio, $this->fotos);

        $this->links = new Links($banco, $relogio);
        $this->textos = new Textos($banco, $relogio, $this->cadastros);
        $this->formularios = new Formularios($banco, $relogio, $this->cadastros, $this->textos, $this->registro);
        $this->programas = new Programas($banco, $relogio, $this->cadastros, $this->textos, $this->registro);
        $this->relacoes = new RelacoesEquipe($banco, $relogio, $this->pessoas, $this->cadastros, $this->programas, $this->acesso);
        $this->guardadas = new SigilosasGuardadas($banco, $relogio, $this->pessoas, $this->registro);
        $this->envios = new Envios($banco, $relogio, $this->textos, $this->acesso, $this->guardadas, $porLugar, $nomesCozinha);
        $this->exportacao = new ExportacaoPessoa($banco, $this->pessoas, $this->cpf, $this->ficha, $this->envios, $this->guardadas, $this->acesso, $this->fotos);
        $rascunhos = new Rascunhos($this->envios);
        $conhecidos = new ValoresConhecidos($banco, $this->pessoas, $this->envios);
        $this->cpfInformado = new CpfInformado($banco, $relogio, $this->pessoas, $this->cpf, $this->registro);
        $versoes = new Versoes($banco);
        $this->itens = new Itens($banco, $relogio, $this->pessoas, $this->candidaturas, $this->formularios, $this->envios, $this->textos, $conhecidos, $this->guardadas, $versoes, $porLugar, $this->registro);
        $publicos = new Publicos($banco, $relogio, $this->pessoas);
        $this->cozinha = new Cozinha($banco, $relogio, $this->acesso, $this->envios, $nomesCozinha, $this->itens, $this->registro);
        $this->itensRh = new ItensRh($banco, $relogio, $this->itens, $this->cozinha);
        $marcas = new MarcasInclusao($banco, $this->programas);
        $confirmacao = new ConfirmacaoUniao($banco, $relogio, $this->pessoas, $this->links, $this->fila, $this->programas);
        $this->despacho = new Despacho($banco, $relogio, new Mensagens($banco, $relogio, $this->pessoas, $this->links, $this->modelos, $this->itens, $publicos, $marcas, $confirmacao, $this->cpfInformado, $this->avisosMudanca), new CotaDiaria($banco, $relogio));
        $this->estadoEmails = new EstadoServico($banco, $relogio);
        $this->registroCadastro = new RegistroCadastro($banco, $relogio, $this->pessoas, $this->cadastros, $this->programas, $this->registro);
        $this->campanhas = new Campanhas($banco, $relogio, $this->cadastros, $this->textos, $this->formularios, $this->modelos, $this->programas, $this->pessoas, $publicos, $this->registro);
        $this->contas = new Contas($banco, $relogio, $this->pessoas, $this->links, $this->fila, $this->programas, $this->registro);
        $this->correcaoEmail = new CorrecaoEmail($banco, $relogio, $this->pessoas, $this->acesso, $this->links, $this->contas, $this->fila, $this->registro);
        $this->duplicatas = new Duplicatas($banco, $relogio, $this->pessoas, $this->cpf, $this->acesso, $this->contas, $this->candidaturas, $this->registro, $confirmacao, $this->correcaoEmail, $this->links, $this->guardadas);
        $this->analiseInscricoes = new AnaliseInscricoes($banco, $relogio, $this->pessoas, $this->acesso, $this->cadastros, $this->programas, $this->fila, $this->estadoEmails, $porLugar);
        $this->regras = new Regras($banco, $relogio, $this->cadastros);
        $entrada = new Entrada($banco, $relogio, $this->cadastros, $this->programas);
        $retratos = new Retratos($banco, $this->cadastros, $entrada, $this->regras, $versoes, $this->fotos, $marcas);
        $this->ajustes = new AjustesRodada($banco, $relogio, $retratos);
        $this->demandas = new Demandas($banco, $relogio, $this->cadastros, $retratos);
        $this->lugaresPadrao = new LugaresPadrao($banco, $relogio);
        $logins = new LoginsJuizes($banco, $this->pessoas, $forum);
        $this->soltarConta = new SoltarConta($banco, $relogio, $this->pessoas, $this->contas, $logins, $this->guardadas, $porLugar, $this->registro);
        $this->lideres = new Lideres($banco, $relogio, $this->pessoas, $this->acesso, $logins, $this->registro);
        $this->pedidosChefe = new PedidosChefe($banco, $relogio, $this->pessoas, $this->regras);
        $this->selecoes = new Selecoes($banco, $relogio, $entrada, $this->regras, $this->rodadas, $this->candidaturas);
        $this->publicacao = new Publicacao($banco, $relogio, $this->selecoes, $this->candidaturas, $this->fila, $porLugar, $this->registro);
        $this->candidatos = new Candidatos($banco, $relogio, $this->cadastros, $this->candidaturas, $this->itens, $this->fila, $entrada, $this->regras, $marcas, $this->avisosMudanca);
        $this->enviosAlocacao = new EnviosAlocacao($banco, $relogio, $this->candidaturas, $this->itens, $this->fila, $retratos, $versoes);
        $this->alocacoes = new Alocacoes($banco, $relogio, $retratos, $this->enviosAlocacao, $this->avisosMudanca);
        $this->alocacaoLider = new AlocacaoLider($banco, $relogio, $retratos, $this->demandas, $this->alocacoes);
        $this->inclusoes = new Inclusoes(
            $banco, $relogio, $this->pessoas, $this->acesso, $this->cpf, $this->cpfInformado, $this->ficha, $this->registroCadastro, $this->relacoes, $this->candidaturas, $this->alocacoes, $this->itens, $publicos, $this->links, $this->fila, $marcas, $this->correcaoEmail, $this->registro
        );
        $this->papeisAlocacao = new PapeisAlocacao($banco, $relogio, $this->pessoas, $logins, $retratos, $versoes, $this->registro);
        $this->presencas = new Presencas($banco, $relogio, $retratos, $this->registro);
        $this->historicoAlocacao = new HistoricoAlocacao($banco, $relogio, $this->historico, $retratos, $this->presencas);
        $this->lembretes = new Lembretes($banco, $relogio, $this->itens, $this->fila);
        $this->convites = new Convites($banco, $relogio, $this->pessoas, $this->ficha, $this->cadastros, $this->campanhas, $this->links, $this->fila, $publicos, $this->registro, $this->registroCadastro);
        $this->retencao = new Retencao($banco, $relogio, $porLugar, $this->fotos, $this->exclusao, $this->registro, $this->links);
        $this->emailsPessoa = new EmailsPessoa($banco, $relogio, $this->pessoas, $this->fila, $this->registro);
        $this->historicoProprio = new HistoricoProprio($banco, $relogio, $this->pessoas, $this->cadastros, $this->historico, $this->registroCadastro, $this->modelos, $this->registro);
        $this->historicoRh = new HistoricoRh($banco, $relogio, $this->pessoas, $this->cadastros, $this->historico, $this->historicoProprio, $this->programas);
        $this->formacao = new ListasFormacao($banco, $this->cadastros);
        $equipes = new CartaoEquipes($banco, $this->pessoas, $this->relacoes, $this->programas);
        $voluntarios = new ParteVoluntarios($relogio, $this->registroCadastro, $this->ficha, $this->programas, [
            new CartaoFoto($this->fotos),
            new CartaoHistorico($this->historicoProprio), $equipes, new CartaoPreferencias($banco, $this->pessoas, $this->convites, $this->guardadas),
        ]);
        $this->perfil = new Perfil($banco, $this->pessoas, $this->textos, $this->programas, $this->registro, [
            new CartaoContato($banco, $relogio, $this->pessoas), new CartaoIdentificacao($banco, $relogio, $this->pessoas, $this->cpf, $this->cpfInformado), new CartaoFormacao($banco, $relogio, $this->pessoas, $this->formacao), new CartaoTrabalho($banco, $this->pessoas),
        ], [$voluntarios]);
        $aceite = new AceiteRegras($this->programas, $this->textos, $this->pessoas);
        $this->voluntariado = new Voluntariado($banco, $relogio, $this->pessoas, $this->perfil, $voluntarios, $this->registroCadastro, $this->historicoProprio, $this->cpfInformado, $this->modelos, $aceite, $this->registro);
        $this->inscricoes = new Inscricoes($banco, $relogio, $this->pessoas, $this->campanhas, $this->candidaturas, $this->formularios, $this->envios, $this->textos, $this->fila, $conhecidos, $this->modelos, $rascunhos, $publicos, $this->perfil, $voluntarios, $equipes, $this->relacoes, $this->registroCadastro, $aceite, $porLugar, $this->registro);
        $this->orientacoes = new OrientacoesAtividade($banco, $this->demandas, $this->registro);
        $this->minhaAlocacao = new MinhaAlocacao($banco, $relogio, $this->inscricoes, $this->candidaturas, $versoes, $retratos, $this->orientacoes);
        $this->grupos = new Grupos($banco, $this->cadastros);
        $this->copiaEvento = new CopiaEvento($banco, $this->grupos, $this->campanhas, $this->rodadas, $this->formularios, $this->textos, $this->itens, $this->modelos, $this->regras, $this->ajustes, $this->lugaresPadrao, $this->demandas);
        $this->situacao = new Situacao($banco, $relogio, $this->grupos, $this->campanhas, $this->modelos);
        $this->itensRodada = new ItensRodada($banco, $relogio, $this->grupos, $this->itens, $this->formularios, $this->situacao);
        $this->datasEvento = new DatasEvento($banco, $relogio, $this->grupos, $this->campanhas, $this->rodadas, $this->regras, $this->itensRodada, $this->situacao);
        $this->atividadesRodada = new AtividadesRodada($banco, $this->grupos, $this->cadastros, $this->rodadas, $this->situacao, $this->registro);
        $this->textosEvento = new TextosEvento($banco, $this->grupos, $this->campanhas, $this->modelos, $this->textos, $this->formularios, $this->programas, $this->itensRodada, $this->situacao, $relogio);
        $this->analiseCadastros = new AnaliseCadastros(
            $banco, $relogio, $this->pessoas, $this->acesso, $this->cpf, $this->ficha, $this->duplicatas, $this->cadastros, $this->programas, $this->registroCadastro, $this->fila, $this->relacoes, $this->perfil, $voluntarios, $this->registro
        );
    }

    public static function daAplicacao(): self
    {
        return new self(Banco::daAplicacao(), new SystemClock());
    }
}
