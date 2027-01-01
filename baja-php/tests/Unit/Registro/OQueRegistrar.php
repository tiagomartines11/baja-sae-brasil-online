<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Registro;

use Baja\Registro\Assunto;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * What must be in the record of every change, and what need not, with the
 * reason (BAJAAPP-141).
 *
 * TWO CHECKS USE IT. RegistroCompletoTest reads the code. ComandoVigiado
 * watches what the database tests write. When one of them fails, it names a
 * table or a method: do its work inside $this->registro->mudanca() or
 * pessoa() (see Baja\Registro\Registro), or put it in a list here if it
 * really needs no record.
 */
final class OQueRegistrar
{
    /** The SQL that writes, and to which table. "$" is a name in a variable. */
    public const ESCRITA = '/^\s*(?:INSERT(?: IGNORE)? INTO|REPLACE INTO|UPDATE|DELETE(?: \w+)? FROM)\s+`?(\$|\w+)/';

    /** What we have about a person. Registro::pessoa() writes which of it changed. */
    public const DA_PESSOA = [
        'pessoa', 'pessoa_documento', 'pessoa_email', 'pessoa_area', 'pessoa_formacao', 'pessoa_vinculo', 'pessoa_participacoes', 'pessoa_foto', 'voluntario_sigilosa_guardada',
        'voluntario_cadastro', 'voluntario_inscricao', 'voluntario_disponibilidade', 'voluntario_preferencia', 'voluntario_envio', 'voluntario_resposta', 'voluntario_resposta_item',
    ];

    /** Tables that already say who and when, a row for each change. They were there first, and stay as they are. */
    public const TEM_HISTORICO = [
        'pessoa_cargo' => 'each rank given is a row, with who and why',
        'pessoa_situacao' => 'each standing given is a row, with who and why',
        'pessoa_credencial' => 'each credential given is a row, with who',
        'pessoa_comite' => 'each seat given is a row, with who',
        'pessoa_duplicata' => 'each decision has who and when',
        'pessoa_conta_mudanca' => 'IS the history of the forum account',
        'pessoa_nome_mudanca' => 'IS the history of the name',
        'pessoa_email_correcao' => 'IS the history of the addresses HR corrected, with who and why',
        'pessoa_foto_remocao' => 'IS the history of the photos HR removed or changed, with who and why',
        'pessoa_relacao_equipe' => 'each answer about teams is a row',
        'pessoa_relacao_avaliacao' => 'each evaluation of HR is a row, with who',
        'pessoa_relacao_restricao' => 'belongs to one evaluation',
        'pessoa_acesso_restrito' => 'IS the log of who read a CPF or a sensitive answer',
        'voluntario_historico' => 'only grows: a correction is a new row, with who and why',
        'voluntario_historico_apontamento' => 'what the person said is wrong, and who answered',
        'voluntario_cadastro_mudanca' => 'IS the history of the registration',
        'voluntario_candidatura' => 'its state is where the last row of the next one went to',
        'voluntario_candidatura_mudanca' => 'IS the history of the candidacy',
        'voluntario_texto' => 'each version is a row, with who',
        'voluntario_aceite' => 'each time somebody saw or accepted a text is a row',
        'voluntario_formulario_versao' => 'each version is a row, with who; publishing one is in the record of the form',
        'voluntario_secao' => 'belongs to one version, which never changes', 'voluntario_pergunta' => 'the same', 'voluntario_pergunta_opcao' => 'the same',
        'voluntario_importacao' => 'each spreadsheet brought in is a row, with who',
        'voluntario_registro' => 'IS the record',
        // The selection.
        'voluntario_rodada_mudanca' => 'IS the history of the hours, the limit and the approvals of a round',
        'voluntario_demanda' => 'each change is a row of voluntario_demanda_mudanca, with who', 'voluntario_demanda_atividade' => 'the same', 'voluntario_demanda_mudanca' => 'IS the history of the demand',
        'voluntario_regra_versao' => 'each version is a row, with who',
        'voluntario_pedido_chefe' => 'each request is a row, with who',
        'voluntario_selecao' => 'each run is a row, with who', 'voluntario_selecao_candidato' => 'belongs to one run',
        'voluntario_selecao_alteracao' => 'each change by hand is a row, with who and why', 'voluntario_selecao_aprovacao' => 'each approval is a row, with who',
        // The allocation.
        'voluntario_alocacao' => 'each place is a row, with who gave it and who ended it',
        'voluntario_alocacao_envio' => 'each version sent is a row, with who', 'voluntario_alocacao_resposta' => 'each answer of the person is a row',
        'voluntario_inclusao' => 'each person put in a round without a sign-up is a row, with who and why',
        'voluntario_papel_dado' => 'which roles were given from here: user_role has who gave and who took them',
    ];

    /** Tables that nobody "changes". */
    public const NAO_PRECISA = [
        'voluntario_email' => 'the queue: the system writes it, and each e-mail has its own state and times',
        'voluntario_email_servico' => 'whether the service that sends is running: it says so every few seconds',
        'voluntario_aviso_desligado' => 'whether somebody of the team wants the e-mail about changes: their own choice, which changes nothing else, and the row says since when',
        'voluntario_lembrete' => 'the reminders already sent, so that none goes twice',
        'pessoa_link' => 'one-time links: each has when it was made, used and cancelled, and what using it did is recorded',
        'pessoa_email_pendente' => 'an address not proved yet. When it is, that is recorded',
        'voluntario_cozinha_nome' => 'the kitchen\'s names for food answers, the same: each time HR gives one there is a row "cozinha.nomear", which says who and when and not the name',
        'voluntario_resposta_sigilosa' => 'food answers: health data, which says nothing here. voluntario_envio has when they were deleted, and pessoa_acesso_restrito who read them',
    ];

    /** Methods that write to a recorded table without a row of their own: a test fails when one is here with no need. */
    public const PODEM = [
        'Baja\Pessoa\Banco::inserir' => 'the SQL of any INSERT: who calls it is what counts',
        // The change is in a history of its own.
        'Baja\Pessoa\Contas::ligar' => 'pessoa_conta_mudanca has who and how',
        'Baja\Pessoa\Contas::soltar' => 'pessoa_conta_mudanca has who and why',
        'Baja\Pessoa\FichaPessoa::darCredencial' => 'pessoa_credencial has who',
        'Baja\Pessoa\FichaPessoa::darAssento' => 'pessoa_comite has who',
        'Baja\Voluntario\RegistroCadastro::criar' => 'voluntario_cadastro_mudanca has who and how',
        'Baja\Voluntario\RegistroCadastro::mudar' => 'voluntario_cadastro_mudanca has who and why',
        'Baja\Voluntario\AjustesRodada::mudarHoras' => 'voluntario_rodada_mudanca has who, and before and after',
        'Baja\Voluntario\AjustesRodada::mudar' => 'the same',
        'Baja\Voluntario\LoginsJuizes::garantir' => 'the login that comes with a role: user_role has who gave it',
        // Nothing to say.
        'Baja\Voluntario\Cadastros::arrumarRodada' => 'which activity is above which in a round: it follows from the catalogue and from which activities the round has, and both are recorded',
        'Baja\Pessoa\ExclusaoPessoa::excluir' => 'the person is erased, with their rows of the record; exclusao_pessoa keeps that it happened, and nothing about them',
        'Baja\Voluntario\Inscricoes::inscricao' => 'an empty draft. Sending it is recorded',
        'Baja\Voluntario\Formulario\Rascunhos::salvar' => 'the answers of a draft, the same',
        'Baja\Voluntario\SigilosasPorLugar::apagar' => 'food answers of who has no place: the candidacy\'s history has why, and voluntario_envio when',
    ];

    /** These do record, where the reader of the code cannot see it: a function is written in one method and called, inside a record, by another. ComandoVigiado does see it. */
    public const SO_PARA_QUEM_LE = [
        'Baja\Voluntario\Inscricoes::inscrever' => 'the function it gives to gravar(), which records',
        'Baja\Voluntario\Inclusoes::gravar' => 'the function it gives to Registro::pessoa(), which records',
        'Baja\Voluntario\Importacao\Importador::umaLinha' => 'the function it gives to identificar(), which records',
    ];

    private static ?Escritas $escritas = null;
    /** @var array<string, string>|null */
    private static ?array $pecas = null;

    /** Null: a table whose name is in a variable. It could be any. */
    public static function registrada(?string $tabela): bool
    {
        return $tabela === null || in_array($tabela, self::DA_PESSOA, true) || in_array($tabela, self::dosAssuntos(), true);
    }

    /** @return string[] */
    public static function dosAssuntos(): array
    {
        return array_map(static fn(Assunto $a) => $a->tabela(), Assunto::cases());
    }

    /** Every file that uses the volunteers' classes: services, endpoints, commands and pages. */
    public static function escritas(): Escritas
    {
        if (self::$escritas === null) {
            $arquivos = [];
            foreach (['src/Baja', 'scripts', 'juiz'] as $pasta) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::raiz() . "/$pasta", FilesystemIterator::SKIP_DOTS)) as $arquivo) {
                    $codigo = $arquivo->getExtension() === 'php' ? (string) file_get_contents($arquivo->getPathname()) : '';
                    if (preg_match('/Baja\\\\(Pessoa|Voluntario|Perfil|Registro|Arquivo)\b/', $codigo) === 1) {
                        $arquivos[substr($arquivo->getPathname(), strlen(self::raiz()) + 1)] = $codigo;
                    }
                }
            }
            self::$escritas = new Escritas($arquivos);
        }
        return self::$escritas;
    }

    /** @return array<string, string> the methods that write with no record and are always called by one that records */
    public static function pecas(): array
    {
        return self::$pecas ??= self::escritas()->vazam(self::registrada(...), array_keys(self::PODEM + self::SO_PARA_QUEM_LE));
    }

    public static function raiz(): string
    {
        return dirname(__DIR__, 3);
    }
}
