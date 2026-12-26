<?php
declare(strict_types=1);

namespace Baja\Voluntario\Selecao;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Cadastros;

/**
 * The rules of a round (BAJAAPP-119): versions of a definition, see
 * DefinicaoRegras for what one has. A draft can be tried in a run as often as
 * HR likes. A run can only be approved with a PUBLISHED version, which never
 * changes: another wording is another version.
 *
 * Writing needs voluntario.manage, publishing voluntario.approve.
 */
final class Regras
{
    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros)
    {
    }

    /**
     * What a formula may use, for the page where rules are written.
     *
     * @return list<array{codigo: string, nome: string, tipo: string, explicacao: string}> codigo: written as $codigo in a formula. tipo: sim_nao, numero or texto
     */
    public function fatos(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * @return array{rascunho: ?array{versao_id: int, numero: int, definicao: array, atualizado_em: string}, publicada: ?array{versao_id: int, numero: int, definicao: array, publicada_em: string, por: ?string}}
     */
    public function ler(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * Writes the draft: the one there is, or a new one.
     *
     * @return int versao_id
     * @throws RegrasInvalidas with a message for each block that needs correcting
     */
    public function salvar(int $rodadaId, array $definicao, User $autor): int
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /** From now on this version applies, and people may read its public texts. */
    public function publicar(int $versaoId, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * The rules that keep somebody out, in plain words, for the sign-up page. No login needed.
     *
     * @return string[] empty while no version is published
     */
    public function publicas(int $rodadaId): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }
}
