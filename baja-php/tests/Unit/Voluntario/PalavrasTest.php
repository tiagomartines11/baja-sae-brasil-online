<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The messages a volunteer may read use everyday words (BAJAAPP-119).
 *
 * The code calls one part of an event "rodada", the sign-up period
 * "campanha", and the sign-up to one part "candidatura". Nobody outside the
 * team knows what those mean: on the pages they are "parte do evento",
 * "evento" and "inscrição".
 *
 * This test reads the source of the classes behind the volunteer's pages and
 * looks at every sentence in it: a text in quotes with a space in it that is
 * not a database query.
 */
final class PalavrasTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function classes(): array
    {
        $classes = ['Pessoa/ExportacaoPessoa', 'Pessoa/Contas', 'Pessoa/Links', 'Pessoa/Pessoas', 'Voluntario/Inscricoes', 'Voluntario/Itens', 'Voluntario/CadastroVoluntario', 'Voluntario/RegistroCadastro', 'Voluntario/Programas', 'Voluntario/MeusDados', 'Voluntario/Convites', 'Voluntario/MinhaAlocacao', 'Voluntario/Alocacao/Versoes', 'Voluntario/Alocacao/Conteudo',
            'Voluntario/SigilosasGuardadas', 'Voluntario/Textos', 'Voluntario/EstadoPublico', 'Voluntario/EstadoCadastro', 'Voluntario/RelacoesEquipe', 'Voluntario/Disponibilidade', 'Voluntario/Formulario/Formularios',
            'Voluntario/Formulario/Envios', 'Perfil/Perfil', 'Perfil/Entrada', 'Perfil/CartaoContato', 'Perfil/CartaoIdentificacao', 'Perfil/CartaoFormacao', 'Perfil/CartaoTrabalho', 'Pessoa/CpfInformado', 'Voluntario/CartaoEquipes', 'Voluntario/CartaoHistorico', 'Voluntario/CartaoPreferencias', 'Voluntario/ParteVoluntarios', 'Pessoa/EmailsPessoa', 'Voluntario/HistoricoProprio', 'Voluntario/Voluntariado', 'Voluntario/Publico', 'Validacao/Ano', 'Validacao/Cpf', 'Validacao/Email', 'Validacao/NomePessoa', 'Validacao/Telefone', 'Voluntario/Formulario/Rascunhos', 'Voluntario/Formulario/Respostas', 'Voluntario/Formulario/ValoresConhecidos', 'Voluntario/Formulario/Fatos'];
        return array_combine($classes, array_map(static fn(string $c) => [$c], $classes));
    }

    #[DataProvider('classes')]
    public function testNoInternalWords(string $classe): void
    {
        $this->assertSame([], self::frasesCom((string) file_get_contents(dirname(__DIR__, 3) . "/src/Baja/$classe.php")));
    }

    /**
     * "Escreva para o RH" does not say where to. The messages take the address
     * from the program's settings (Modelos::escrevaPara), so nobody writes one
     * like this again.
     */
    #[DataProvider('classes')]
    public function testNobodyIsToldToWriteWithoutAnAddress(string $classe): void
    {
        $this->assertDoesNotMatchRegularExpression('/(escreva|fale|contato) (para|com) (o|a) (RH|equipe|organização)/iu', (string) file_get_contents(dirname(__DIR__, 3) . "/src/Baja/$classe.php"));
    }

    /**
     * Next to a field, the page says why we ask. That is a promise about what
     * SAE does with the data, so it may only say what SAE confirmed. The CPF
     * once said "é usado no seguro", and nobody had said so.
     */
    public function testTheCpfSaysOnlyWhatSaeConfirmed(): void
    {
        $src = dirname(__DIR__, 3);
        $porque = 'Identifica você de um ano para o outro, e é usado nos certificados.';
        $this->assertStringContainsString("'identificacao.cpf' => [true, '$porque']", (string) file_get_contents("$src/src/Baja/Voluntario/ParteVoluntarios.php"));
        $exemplo = (string) file_get_contents("$src/scripts/voluntarios-exemplos/inscricao.json");
        $this->assertStringContainsString($porque, $exemplo);
        $this->assertStringNotContainsStringIgnoringCase('no seguro', $exemplo);
    }

    /** The search itself finds a bad sentence, and leaves queries, codes and comments alone. */
    public function testTheSearchWorks(): void
    {
        $codigo = '<?php /* A rodada é interna. */ $a = [\'rodada\', "SELECT rodada_id FROM voluntario_rodada r WHERE x = 1", \'Escolha uma rodada.\', "A campanha $x fechou.", \'r.rodada_id = ?\'];';
        $this->assertCount(2, self::frasesCom($codigo));
    }

    /** @return string[] */
    private static function frasesCom(string $codigo): array
    {
        $frases = [];
        foreach (\PhpToken::tokenize($codigo) as $t) {
            if ($t->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && preg_match('/\b(rodadas?|campanhas?|candidaturas?)\b/iu', $t->text) === 1
                && str_contains(trim($t->text, " '\""), ' ') && preg_match('/\b(SELECT|FROM|JOIN|WHERE|UPDATE|INSERT|DELETE|AND|IN|ORDER)\b|[?]\s*[\'"]?$|_id\b/', $t->text) !== 1) {
                $frases[] = "linha $t->line: $t->text";
            }
        }
        return $frases;
    }
}
