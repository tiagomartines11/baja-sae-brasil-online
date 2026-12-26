<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;

/**
 * HR and the registrations of volunteers (BAJAAPP-119). The person's side is
 * CadastroVoluntario.
 *
 * Every function checks who is asking: seeing needs voluntario.manage on the
 * program, deciding needs voluntario.approve. Without it: Recusado
 * SEM_PERMISSAO.
 *
 * TWO TEXTS. "motivo" is what HR writes for itself. "mensagem" is what the
 * person reads. Neither is ever used as the other.
 */
final class AnaliseCadastros
{
    /**
     * @param array{estado?: string, texto?: string, cargo?: string, identidade?: string, cpf?: string} $filtros
     *        estado: see EstadoCadastro; texto: part of a name, nickname or e-mail; cargo: code, or "sem";
     *        identidade: "conferida" or "nao_conferida"; cpf: "informado", "nao_tem", "em_conflito" or "nao_guardado"
     * @return Pagina each item: cadastro_id, pessoa_id, nome, apelido, estado, origem, enviado_em, cpf, identidade_conferida (bool),
     *         cargo (codigo and nome, or null), formado (bool or null), duplicatas (pairs waiting for a decision)
     */
    public function listar(string $programaId, array $filtros, User $leitor, int $pagina = 1): Pagina
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }

    /**
     * One registration, for the page where HR decides.
     *
     * @return array<string, mixed> what listar() gives, and: cpf_mascarado, dados (Pessoas::dados), emails, formacoes, vinculos, historico,
     *         respostas (Envios::ler), cargo_sugerido (cargo_id, codigo, nome or null), mudancas (de, para, quando, quem, motivo, mensagem),
     *         pares (Duplicatas: par, sinais, pessoa_id, or only "de_outro_programa")
     */
    public function ler(int $cadastroId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }

    /** Asks the person for something. They get an e-mail saying that there is news, and read the message on their page. */
    public function pedirInformacao(int $cadastroId, string $mensagem, User $autor, ?string $motivo = null): void
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }

    /**
     * Approves, and gives the rank.
     *
     * @param int|null $cargoId needed unless the person already has a rank in the program
     * @param bool     $semCpf  HR accepts that there is no CPF (a foreigner)
     * @throws \Baja\Pessoa\Recusado EM_USO: the CPF they typed is on another record. VALOR_INVALIDO: no rank, or no CPF without $semCpf
     */
    public function aprovar(int $cadastroId, ?int $cargoId, User $autor, bool $semCpf = false, ?string $motivo = null): void
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }

    /** @param string $mensagem what the person reads */
    public function recusar(int $cadastroId, string $motivo, string $mensagem, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }

    /** Back to em_analise: a refusal or an approval was a mistake, or things changed. */
    public function reabrir(int $cadastroId, string $motivo, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }

    /**
     * Approved people with the first rank of a student who say they have
     * graduated. Nothing is promoted by itself.
     *
     * @return Pagina each item: pessoa_id, nome, cargo (codigo, nome), sugerido (cargo_id, codigo, nome), ano_conclusao
     */
    public function promocoesSugeridas(string $programaId, User $leitor, int $pagina = 1): Pagina
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }

    /** Another rank, from today. */
    public function promover(int $pessoaId, int $cargoId, string $motivo, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }
}
