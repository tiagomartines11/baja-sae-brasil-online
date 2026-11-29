<?php

namespace Baja\Certificado\Requerimento;

use Baja\Certificado\Certificado;
use Baja\Certificado\Funcao;
use Baja\Model\CertificadoRequerimento;

/**
 * "O que você fez no evento?" on a report of a missing certificate
 * (BAJAAPP-104, addendum 3).
 *
 * A missing certificate has no row behind it, so the role is the one thing
 * staff need first and could not see: whether to look among the judges, the
 * volunteers or a team's members. The other two cases already reach it
 * through the certificate they point at (participantes.funcao, shown as
 * "Participação").
 *
 * The answers are the role codes certificates use, labelled the same way
 * (Baja\Certificado\Funcao, the list behind Certificado::getFuncaoLabel()),
 * so what the person picks reads exactly like the certificate they are
 * missing would. Deprecated roles are included: the person may be missing an
 * old certificate issued under one. "Outra" covers anything else, and then
 * the description says what.
 */
final class FuncaoInformada
{
    /** The answer for a role not on the list. */
    public const OUTRA = 'outra';

    /**
     * What the dropdown offers, code => label, in the certificates' order.
     *
     * @return array<string, string>
     */
    public static function opcoes(): array
    {
        return Funcao::labels() + [self::OUTRA => 'Outra'];
    }

    public static function valida(string $codigo): bool
    {
        return array_key_exists($codigo, self::opcoes());
    }

    /**
     * How a stored answer reads on the staff page: the certificates' label,
     * "Outra" pointing at the description, or '' for no answer.
     */
    public static function rotulo(?string $codigo): string
    {
        if ($codigo === null || $codigo === '') {
            return '';
        }

        if ($codigo === self::OUTRA) {
            return 'Outra (descrita pelo participante)';
        }

        return Funcao::label($codigo);
    }

    /**
     * The role a report is about, for the staff page: what the person
     * answered, for a missing certificate; the certificate's own role,
     * for the two cases that point at one. '' when neither is known (a
     * report filed before the question existed, or a certificate that no
     * longer resolves).
     */
    public static function doRequerimento(CertificadoRequerimento $requerimento, ?Certificado $certificado): string
    {
        if ((string) $requerimento->getCaso() === Caso::AUSENTE) {
            return self::rotulo($requerimento->getFuncao());
        }

        return $certificado !== null ? $certificado->getFuncaoLabel() : '';
    }
}
