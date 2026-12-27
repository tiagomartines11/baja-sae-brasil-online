<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;

/**
 * The rules for volunteers of a program, which people must agree with before
 * they send their registration or a sign-up (BAJAAPP-141).
 *
 * ONCE FOR EACH VERSION. Whoever accepted this version is not asked again.
 * When the program points to a new one, people are asked the next time they
 * send something. Until then nothing happens to them: an approval, a sign-up
 * or a place never depends on it.
 *
 * What was accepted, which version and when, stays in voluntario_aceite.
 */
final class AceiteRegras
{
    /** The name of the field, in the errors. */
    public const CAMPO = 'regras';

    public function __construct(private Programas $programas, private Textos $textos, private Pessoas $pessoas)
    {
    }

    /**
     * @return array{texto_id: int, codigo: string, versao: string, titulo: string, endereco: string, corpo: string, aceita: bool, mudaram: bool}|null
     *         aceita: this person accepted this version; mudaram: only an earlier one; null: the program has no rules
     */
    public function ler(int $pessoaId, string $programaId): ?array
    {
        $regras = $this->programas->regras($programaId);
        return $regras === null ? null : $regras + $this->textos->aceitas($this->pessoas->registros($pessoaId), (int) $regras['texto_id']);
    }

    /**
     * @param int|null $regrasId the version they ticked; null: they ticked nothing
     * @return array<string, string> the error, by field, when the tick is missing; empty when all is well
     * @throws Recusado ESTADO when they ticked a version that is not the current one
     */
    public function conferir(int $pessoaId, string $programaId, ?int $regrasId): array
    {
        $regras = $this->ler($pessoaId, $programaId);
        if ($regras === null) {
            return [];
        }
        if ($regrasId !== null && $regrasId !== (int) $regras['texto_id']) {
            throw new Recusado(Recusado::ESTADO, 'As regras para voluntários mudaram enquanto você respondia. Recarregue a página e leia as novas.');
        }
        return $regras['aceita'] || $regrasId !== null ? [] : [self::CAMPO => 'Leia as regras para voluntários e marque que você leu e concorda.'];
    }

    /** Writes it down, once for each version. After conferir(), in the transaction that saves the rest, with the person locked. */
    public function registrar(int $pessoaId, string $programaId, ?int $regrasId): void
    {
        $regras = $regrasId === null ? null : $this->ler($pessoaId, $programaId);
        if ($regras !== null && !$regras['aceita']) {
            $this->textos->registrar($pessoaId, $regrasId, 'aceite', null); // Of the person, and not of one sign-up.
        }
    }
}
