<?php
declare(strict_types=1);

namespace Baja\Perfil;

/**
 * One card of the profile (BAJAAPP-135): what it shows, what is wrong in it,
 * and how it is saved. Perfil does what is the same for all of them: who may
 * see which, the version, the transaction, the privacy notice.
 */
interface Cartao
{
    /** Something is missing. */
    public const FALTA = 'falta';
    /** Something is there, usually from an old spreadsheet, and is not right. */
    public const CORRIGIR = 'corrigir';
    /** It looks right, but the person has to say so ("Continua igual"). */
    public const CONFIRMAR = 'confirmar';

    /** To be shown, and never to stop anybody: it is our fault and not theirs. */
    public const AVISO = 'aviso';

    /** contato, identificacao... */
    public function codigo(): string;

    /** Its fields, and the keys of ler() that belong to each. @return array<string, string[]> */
    public function campos(): array;

    /**
     * What to show. The keys are the names of the fields.
     *
     * @return array<string, mixed>
     */
    public function ler(int $pessoaId, string $programaId): array;

    /** The lists to choose from: name => options. Not part of the version. @return array<string, mixed> */
    public function opcoes(string $programaId): array;

    /** Is there nothing in it yet? @param array<string, mixed> $dados from ler() */
    public function vazio(array $dados): bool;

    /**
     * What is on file and is missing, wrong or waiting for "Continua igual".
     *
     * @param array<string, mixed> $dados from ler()
     * @return array<string, array{motivo: string, mensagem: string}> field => one of the constants above, and what to show. In a list: "formacoes.0.ano"
     */
    public function problemas(int $pessoaId, string $programaId, array $dados): array;

    /**
     * Saves what the person sent. A field that is not in $dados stays as it
     * is, and so does a wrong old value sent back untouched. Whether something
     * required is missing afterwards is for Perfil to see. Runs inside a
     * transaction, with the person locked.
     *
     * @param array<string, mixed> $dados
     * @return array<string, string> field => a version that looks more right, to offer
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas
     */
    public function salvar(int $pessoaId, string $programaId, #[\SensitiveParameter] array $dados): array;
}
