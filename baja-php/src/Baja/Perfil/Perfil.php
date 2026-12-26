<?php
declare(strict_types=1);

namespace Baja\Perfil;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * "Meu perfil": what we know about the person who is signed in, in cards that
 * are saved one by one (BAJAAPP-135).
 *
 * Every function takes the person who is signed in, and works only on what is
 * theirs. A page must never take that number from outside.
 */
final class Perfil
{
    /**
     * The whole page.
     *
     * @return array{
     *     topo: array{nome: string, chamar: string, iniciais: string, papeis: string[]},
     *     privacidade: array{texto_id: int, titulo: string, endereco: ?string, corpo: ?string, vista: bool},
     *     cartoes: list<array{codigo: string, versao: string, vazio: bool, dados: array<string, mixed>, campos: array<string, array{obrigatorio: bool, porque: string}>, corrigir: array<string, string>}>
     * } chamar: the nickname, or the first name; vista: they were already shown this version of the notice; cartoes: only the ones this person should see, in order; corrigir: field => message
     * @throws Recusado NAO_EXISTE; ESTADO when the program has no privacy notice yet
     */
    public function ler(int $pessoaId, string $programaId): array
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /**
     * One card, as in ler().
     *
     * @return array{codigo: string, versao: string, vazio: bool, dados: array<string, mixed>, campos: array<string, array{obrigatorio: bool, porque: string}>, corrigir: array<string, string>}
     * @throws Recusado NAO_EXISTE when this person does not have that card
     */
    public function cartao(int $pessoaId, string $programaId, string $cartao): array
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /**
     * Saves one card, and nothing else. A field that is not in $dados stays
     * as it is. An old value that is wrong and was not touched only stops it
     * when the field is required.
     *
     * @param string $versao        "versao" of the card the page read
     * @param int    $privacidadeId the notice the page showed: "texto_id" of ler()
     * @param array<string, mixed> $dados
     * @return array{codigo: string, versao: string, vazio: bool, dados: array<string, mixed>, campos: array<string, array{obrigatorio: bool, porque: string}>, corrigir: array<string, string>, sugestoes: array<string, string>}
     *         the card as it is now; sugestoes: field => a version that looks more right, only to offer
     * @throws RespostasInvalidas the key is the field, or "formacoes.1.ano" inside a list
     * @throws Recusado DESATUALIZADO when the card changed after the page read it; ESTADO when the notice changed; NAO_EXISTE
     */
    public function salvar(int $pessoaId, string $programaId, string $cartao, string $versao, int $privacidadeId, #[\SensitiveParameter] array $dados): array
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }
}
