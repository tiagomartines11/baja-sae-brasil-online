<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * Becoming a volunteer of a program, from the profile (BAJAAPP-135): the
 * person's side. HR's side is AnaliseCadastros. It takes the place of
 * CadastroVoluntario, which had a form of its own.
 *
 * It is done once. After HR approves, the profile may change without another
 * approval; only a changed answer about teams waits for HR again.
 */
final class Voluntariado
{
    /**
     * Where the person is, and what is still missing to ask.
     *
     * @return array{
     *     estado: ?string, rotulo: ?string, mensagem: ?string, pedido_em: ?string, pede_motivacao: bool,
     *     faltas: list<array{cartao: string, campo: string, motivo: string, mensagem: string, porque: string}>
     * } estado: EstadoCadastro, null when they never asked; mensagem: what HR wrote to them; pedido_em: empty for somebody only an import approved;
     *   pede_motivacao: they have no history, so the page may ask why they want to take part (optional);
     *   faltas: motivo is "falta", "corrigir" or "confirmar" (one tap on "Continua igual")
     */
    public function situacao(int $pessoaId, string $programaId): array
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /**
     * Saves these cards and asks HR, all of it or nothing. When HR asked for
     * more information, this sends it again.
     *
     * @param array<string, array{versao: string, dados: array<string, mixed>}> $cartoes by card. Empty when nothing is missing
     * @param string|null $motivacao why they want to take part
     * @return array{estado: string, avisos: string[]} warnings to show, in words
     * @throws RespostasInvalidas the key has the card first: "contato.telefone"
     * @throws Recusado DESATUALIZADO; ESTADO when the notice changed, or HR refused them
     */
    public function pedir(int $pessoaId, string $programaId, int $privacidadeId, #[\SensitiveParameter] array $cartoes = [], #[\SensitiveParameter] ?string $motivacao = null): array
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }
}
