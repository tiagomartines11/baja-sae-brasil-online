<?php
declare(strict_types=1);

namespace Baja\Voluntario;

/**
 * Registering as a volunteer of a program (BAJAAPP-119): the person's side.
 * HR's side is AnaliseCadastros.
 *
 * It comes before signing up to an event, and is done once. It asks who the
 * person is; the campaign's form only asks about the event. Both use the same
 * form engine, and the answers have the format described in Respostas.
 *
 * Every function takes the person who is signed in, and works only on what is
 * theirs. $programaId may be a program under the one that keeps the
 * registration: BAJA's also serves BAJA_SU.
 */
final class CadastroVoluntario
{
    /**
     * Everything to show. "valores" is what we already know, by question
     * code, in the format enviar() takes; the CPF is only in "cpf", masked.
     *
     * @return array{programa_id: string, formulario: array, privacidade: array<string, mixed>, valores: array<string, mixed>, cpf: ?string}
     * @throws \Baja\Pessoa\Recusado ESTADO when the program has no registration form yet
     */
    public function formulario(string $programaId, int $pessoaId): array
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }

    /**
     * As they type; nothing is required yet.
     *
     * @param array<string, mixed> $entrada see Respostas
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas
     */
    public function salvarRascunho(string $programaId, int $pessoaId, #[\SensitiveParameter] array $entrada): void
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }

    /**
     * Sends it to HR, or corrects it. An approved one stays approved.
     *
     * @param int $versaoId      the version of the form the person had on screen
     * @param int $privacidadeId the version of the privacy notice they were shown
     * @return array{cadastro_id: int, estado: string, avisos: string[]} warnings to show, in words
     * @throws \Baja\Pessoa\Recusado ESTADO when the form changed meanwhile, or the registration was refused
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas
     */
    public function enviar(string $programaId, int $pessoaId, int $versaoId, int $privacidadeId, #[\SensitiveParameter] array $entrada): array
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }

    /**
     * The person's registration; null when there is none. "mensagem" is what
     * HR wrote to them. "enviado_em" is empty while they never sent the form:
     * somebody from the old spreadsheets may be approved and still have to
     * confirm their data once.
     *
     * @return array{cadastro_id: int, programa_id: string, estado: string, enviado_em: ?string, mensagem: ?string}|null
     */
    public function ler(string $programaId, int $pessoaId): ?array
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }
}
