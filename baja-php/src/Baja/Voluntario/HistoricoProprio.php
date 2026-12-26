<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * What the person did at Baja, on their own page (BAJAAPP-135).
 *
 * What they add is "declarado": they said so, and nobody checked. They may
 * correct or remove only what they added. About what we recorded they can
 * say "this is wrong", which HR reads and which changes nothing by itself.
 */
final class HistoricoProprio
{
    /**
     * @return array{
     *     fatos: list<array{historico_id: int, evento: string, ano: int, dia: ?string, atividade: string, certeza: string, certeza_rotulo: string, resultado: ?string, minha: bool, apontada: bool, conferida: bool}>,
     *     eventos: int, novato: bool, nunca_participou: bool
     * } the newest first; minha: they wrote it, and may change or remove it; apontada: they said it is wrong and HR has not answered; conferida: HR answered that it is right;
     *   eventos: in how many they took part: the larger of the number they declared before and the events here;
     *   novato: nothing here, no number declared before, and "Nunca participei" ticked; nunca_participou: that box
     */
    public function ler(int $pessoaId, string $programaId): array
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /**
     * What to choose from.
     *
     * @return array{eventos: list<array{codigo: string, nome: string, ano: int}>, atividades: list<array{atividade_catalogo_id: int, nome: string, nivel: int}>}
     *         eventos: past ones, the newest first; atividades: a tree in order, nivel 0 for one with nothing above it
     */
    public function opcoes(string $programaId): array
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /**
     * @param array{evento?: ?string, evento_texto?: ?string, ano?: int|string|null, atividade: int} $fato
     *        evento: a code of opcoes(); or evento_texto and ano, for one that is not there
     * @return int historico_id
     * @throws RespostasInvalidas evento, evento_texto, ano or atividade. The same event, year and activity only once
     */
    public function adicionar(int $pessoaId, string $programaId, array $fato): int
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /**
     * Only what they added. $fato is whole, as in adicionar().
     *
     * @return int the new historico_id
     * @throws Recusado NAO_EXISTE also when it is ours, or somebody else's
     * @throws RespostasInvalidas
     */
    public function corrigir(int $pessoaId, string $programaId, int $historicoId, array $fato): int
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /** Only what they added. @throws Recusado NAO_EXISTE */
    public function remover(int $pessoaId, int $historicoId): void
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /**
     * "Nunca participei": asked once, of somebody with nothing on record.
     * Adding something takes the mark away.
     *
     * @throws Recusado ESTADO when there is something on record
     */
    public function nuncaParticipei(int $pessoaId, string $programaId, bool $nunca): void
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /**
     * "This is wrong", about something we recorded. Sent again, the new text
     * takes the place of the one HR has not answered.
     *
     * @throws Recusado NAO_EXISTE
     * @throws RespostasInvalidas texto: empty, or longer than 500 characters
     */
    public function apontarErro(int $pessoaId, int $historicoId, #[\SensitiveParameter] string $texto): void
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /**
     * HR read it. $corrigido: they corrected the fact, with Historico; or it
     * is right as it is, and the person sees that somebody looked. Needs
     * voluntario.manage in the program of the activity.
     *
     * @throws Recusado SEM_PERMISSAO
     */
    public function responder(int $apontamentoId, bool $corrigido, User $autor): void
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }
}
