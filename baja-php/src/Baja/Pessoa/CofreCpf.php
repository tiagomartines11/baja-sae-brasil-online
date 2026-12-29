<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Certificado\Documento;
use Baja\Model\User;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Util\Encryption;
use SodiumException;

/**
 * The only door to people's CPFs (table pessoa_documento, BAJAAPP-119).
 *
 *     guardar()    writes one
 *     buscar()     whose CPF is this? Answers with a person, never a CPF
 *     mascarado()  "••••••••909", for the person's own page
 *     ler()        the full number: needs voluntario.read_cpf where the person
 *                  has a tie (AcessoPessoa), and writes down who read it and why
 *
 * HOW IT IS STORED. Twice, and never as typed: encrypted, to be read back,
 * and as a keyed fingerprint (HMAC), to find a person by CPF without
 * decrypting anybody. A plain hash would not do: there are few enough CPFs to
 * try them all, so the fingerprint needs a secret. Both keys are derived from
 * STORAGE_ENCRYPTION_KEY, each for its own purpose; there is no new secret.
 *
 * WITHOUT THE KEY everything about people works except this class, which
 * refuses with Recusado::SEM_CHAVE. It refuses the same way when the key is
 * not the one the stored CPFs were written with: otherwise every search would
 * quietly find nobody, and an import would create everyone a second time.
 *
 * A person whose duplicate records were merged is one person here too: a CPF
 * found on any of their records is theirs.
 *
 * What is encrypted is "<pessoa.codigo>|<cpf>", so a value copied to another
 * person's row does not open there.
 */
final class CofreCpf
{
    public const GRAVADO = 'gravado';
    public const IGUAL = 'igual';

    private ?string $chaveCifra = null;
    private ?string $chaveIndice = null;

    public function __construct(private Banco $banco, private Clock $relogio, private AcessoPessoa $acesso, private Pessoas $pessoas, private Registro $registro)
    {
    }

    /** Is there a key, and does it open what is stored? */
    public function disponivel(): bool
    {
        try {
            $this->chaves();
            return true;
        } catch (Recusado) {
            return false;
        }
    }

    /**
     * @return string GRAVADO, or IGUAL when the person already had this CPF
     * @throws Recusado CPF_INVALIDO; EM_USO when it belongs to someone else (the caller must not tell the visitor so)
     */
    public function guardar(int $pessoaId, #[\SensitiveParameter] string $cpf, string $origem): string
    {
        $cpf = self::normalizar($cpf) ?? throw new Recusado(Recusado::CPF_INVALIDO, 'CPF inválido.');
        $indice = $this->indice($cpf);
        $dono = $this->banco->valor('SELECT pessoa_id FROM pessoa_documento WHERE cpf_indice = ?', [$indice]);
        if ($dono !== null) {
            return $this->pessoas->sobrevivente((int) $dono) === $this->pessoas->sobrevivente($pessoaId)
                ? self::IGUAL
                : throw new Recusado(Recusado::EM_USO, 'Não foi possível gravar este CPF. O RH vai conferir.');
        }
        $valores = [$this->cifrar($this->codigo($pessoaId) . '|' . $cpf), $indice, $origem, $this->agora()];
        $mudou = $this->banco->executar(
            'UPDATE pessoa_documento SET cpf_cifrado = ?, cpf_indice = ?, origem = ?, atualizado_em = ? WHERE pessoa_id = ?',
            [...$valores, $pessoaId]
        );
        if ($mudou === 0) {
            $this->banco->inserir('pessoa_documento', ['pessoa_id' => $pessoaId, 'cpf_cifrado' => $valores[0], 'cpf_indice' => $indice, 'origem' => $origem, 'criado_em' => $valores[3]]);
        }
        // One person, one CPF: the new number also replaces the one on a duplicate record.
        $registros = $this->pessoas->registros($pessoaId);
        $this->banco->executar('DELETE FROM pessoa_documento WHERE pessoa_id <> ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$pessoaId, ...$registros]);
        return self::GRAVADO;
    }

    /** The number on file is not theirs. */
    public function apagar(int $pessoaId): void
    {
        $registros = $this->pessoas->registros($pessoaId);
        $this->banco->executar('DELETE FROM pessoa_documento WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
    }

    public function tem(int $pessoaId): bool
    {
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->valor('SELECT 1 FROM pessoa_documento WHERE pessoa_id IN (' . Banco::marcas($registros) . ') LIMIT 1', $registros) !== null;
    }

    /** The id of the person with this CPF, or null. The number itself is not read. */
    public function buscar(#[\SensitiveParameter] string $cpf): ?int
    {
        $cpf = self::normalizar($cpf);
        $id = $cpf === null ? null : $this->banco->valor('SELECT pessoa_id FROM pessoa_documento WHERE cpf_indice = ?', [$this->indice($cpf)]);
        return $id === null ? null : $this->pessoas->sobrevivente((int) $id);
    }

    /** The last digits only, for the person's own page and for HR lists. Not a read: not logged. */
    public function mascarado(int $pessoaId): ?string
    {
        $cpf = $this->abrir($pessoaId);
        return $cpf === null ? null : Documento::mascarar($cpf);
    }

    /**
     * The full CPF. Written down in pessoa_acesso_restrito before it is
     * handed over.
     *
     * @throws Recusado SEM_PERMISSAO
     */
    public function ler(int $pessoaId, ?User $leitor, string $finalidade): ?string
    {
        $this->acesso->exigir($leitor, Permission::VOLUNTARIO_READ_CPF, $pessoaId);
        $cpf = $this->abrir($pessoaId);
        if ($cpf !== null) {
            $this->acesso->registrarLeitura($pessoaId, 'cpf', $finalidade, $leitor);
        }
        return $cpf;
    }

    /**
     * Writes down that someone checked this person's identity against the CPF
     * on file. No copy of any document is kept.
     */
    public function conferirIdentidade(int $pessoaId, string $meio, int $autorId): void
    {
        if (!in_array($meio, ['gov.br', 'e-cpf', 'presencial'], true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Meio de conferência desconhecido.');
        }
        $indice = $this->indiceGravado($pessoaId)
            ?? throw new Recusado(Recusado::NAO_EXISTE, 'Esta pessoa não tem CPF cadastrado para conferir.');
        $this->registro->pessoa($pessoaId, Quem::usuario($autorId), fn() => $this->banco->executar(
            'UPDATE pessoa SET identidade_meio = ?, identidade_conferida_em = ?, identidade_conferida_por = ?, identidade_indice = ? WHERE pessoa_id = ?',
            [$meio, $this->agora(), $autorId, $indice, $this->pessoas->sobrevivente($pessoaId)]
        ));
    }

    /** Somebody has to check the identity again. */
    public function desfazerConferencia(int $pessoaId): void
    {
        $registros = $this->pessoas->registros($pessoaId);
        $this->banco->executar('UPDATE pessoa SET identidade_meio = NULL, identidade_conferida_em = NULL, identidade_conferida_por = NULL, identidade_indice = NULL WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
    }

    /**
     * Checked, and against the CPF that is on file today: a CPF changed
     * afterwards undoes the check. The CPF and the check may be on different
     * records of the same person, when duplicates were merged.
     */
    public function identidadeConferida(int $pessoaId): bool
    {
        $indice = $this->indiceGravado($pessoaId);
        $registros = $this->pessoas->registros($pessoaId);
        return $indice !== null && $this->banco->valor(
            'SELECT 1 FROM pessoa WHERE identidade_conferida_em IS NOT NULL AND identidade_indice = ? AND pessoa_id IN (' . Banco::marcas($registros) . ') LIMIT 1',
            [$indice, ...$registros]
        ) !== null;
    }

    /** Eleven digits with valid check digits, or null. Accepts dots, a dash, and a leading zero a spreadsheet ate. */
    public static function normalizar(#[\SensitiveParameter] string $cpf): ?string
    {
        $cpf = Documento::normalizeCpf($cpf);
        return $cpf !== null && Documento::isValidCpf($cpf) ? $cpf : null;
    }

    /** The CPF row that counts for this person: the surviving record's own, or else the oldest duplicate's. */
    private function linha(int $pessoaId): ?array
    {
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->linha(
            'SELECT d.cpf_cifrado, d.cpf_indice, p.codigo FROM pessoa_documento d JOIN pessoa p ON p.pessoa_id = d.pessoa_id
             WHERE d.pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY p.unida_a_id IS NOT NULL, p.pessoa_id LIMIT 1',
            $registros
        );
    }

    private function indiceGravado(int $pessoaId): ?string
    {
        return $this->linha($pessoaId)['cpf_indice'] ?? null;
    }

    private function abrir(int $pessoaId): ?string
    {
        $linha = $this->linha($pessoaId);
        if ($linha === null) {
            return null;
        }
        $this->chaves();
        [$codigo, $cpf] = explode('|', $this->decifrar((string) $linha['cpf_cifrado']) ?? '|', 2);
        if ($codigo !== $linha['codigo']) {
            throw new Recusado(Recusado::SEM_CHAVE, 'O CPF gravado não pertence a este cadastro.');
        }
        return $cpf;
    }

    private function indice(#[\SensitiveParameter] string $cpf): string
    {
        $this->chaves();
        return hash_hmac('sha256', $cpf, (string) $this->chaveIndice);
    }

    /** Derives the two keys once, and proves them on a stored CPF. */
    private function chaves(): void
    {
        if ($this->chaveIndice !== null) {
            return;
        }
        try {
            $cifra = Encryption::derivedKey(1, 'pess_cpf');
            $indice = Encryption::derivedKey(2, 'pess_cpf');
        } catch (\RuntimeException | SodiumException) {
            throw new Recusado(Recusado::SEM_CHAVE, 'CPFs indisponíveis: falta configurar STORAGE_ENCRYPTION_KEY.');
        }
        $this->chaveCifra = $cifra;
        $amostra = $this->banco->valor('SELECT cpf_cifrado FROM pessoa_documento LIMIT 1');
        if ($amostra !== null && $this->decifrar((string) $amostra) === null) {
            $this->chaveCifra = null;
            throw new Recusado(Recusado::SEM_CHAVE, 'CPFs indisponíveis: STORAGE_ENCRYPTION_KEY não é a chave com que eles foram gravados.');
        }
        $this->chaveIndice = $indice;
    }

    private function cifrar(#[\SensitiveParameter] string $texto): string
    {
        $this->chaves();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($texto, $nonce, (string) $this->chaveCifra));
    }

    private function decifrar(string $cifrado): ?string
    {
        $bytes = (string) base64_decode($cifrado, true);
        if (strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $texto = sodium_crypto_secretbox_open(
            substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            (string) $this->chaveCifra
        );
        return $texto === false ? null : $texto;
    }

    private function codigo(int $pessoaId): string
    {
        return (string) ($this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$pessoaId])
            ?? throw new Recusado(Recusado::NAO_EXISTE, 'Pessoa não encontrada.'));
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
