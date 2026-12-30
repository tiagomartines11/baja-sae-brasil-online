<?php
declare(strict_types=1);

namespace Baja\Pessoa;

/**
 * Is this CPF the one of this person? (BAJAAPP-119)
 *
 * For anything that asks somebody for a CPF and has to know whether it is
 * who they say. It answers with a word, never with a number or with whose
 * the CPF is, and OUTRA must not be explained to the visitor: a page that
 * says "this CPF is somebody else's" tells who is registered here.
 */
final class MesmaPessoa
{
    public const MESMA = 'mesma';
    /** The CPF is on another person's record, or this person has another one. */
    public const OUTRA = 'outra';
    /** Neither the CPF nor this person's own is on file. */
    public const NAO_SEI = 'nao_sei';

    public function __construct(private CofreCpf $cpf, private Pessoas $pessoas)
    {
    }

    /** @throws Recusado CPF_INVALIDO, or SEM_CHAVE without the encryption key */
    public function conferir(int $pessoaId, #[\SensitiveParameter] string $cpf): string
    {
        if (CofreCpf::normalizar($cpf) === null) {
            throw new Recusado(Recusado::CPF_INVALIDO, 'CPF inválido.');
        }
        $donas = $this->cpf->buscar($cpf);
        return match (true) {
            in_array($this->pessoas->sobrevivente($pessoaId), $donas, true) => self::MESMA,
            $donas !== [] || $this->cpf->tem($pessoaId) => self::OUTRA,
            default => self::NAO_SEI,
        };
    }
}
