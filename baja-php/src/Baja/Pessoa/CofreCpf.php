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
 *     buscar()     whose CPF is this? Answers with people, never a CPF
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
 * TYPED, OR CHECKED. Two people may type the same number: one of them made a
 * mistake, and nobody knows which. So both keep it, and neither is told.
 * When HR compares a document with it (conferirIdentidade), it belongs to that
 * person: the others lose it, and nobody else may type it any more. The
 * database keeps this too, with a unique key on the checked ones.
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

    public function __construct(private Banco $banco, private Clock $relogio, private AcessoPessoa $acesso, private Pessoas $pessoas, private Registro $registro, private AvisoCpf $aviso)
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
     * @throws Recusado CPF_INVALIDO; EM_USO when HR checked that it is someone else's (the caller must not tell the visitor so)
     */
    public function guardar(int $pessoaId, #[\SensitiveParameter] string $cpf, string $origem): string
    {
        $cpf = self::normalizar($cpf) ?? throw new Recusado(Recusado::CPF_INVALIDO, 'CPF inválido.');
        $indice = $this->indice($cpf);
        $donos = $this->donos($indice);
        if (isset($donos[$this->pessoas->sobrevivente($pessoaId)])) {
            return self::IGUAL;
        }
        if (in_array(true, $donos, true)) {
            throw new Recusado(Recusado::EM_USO, 'Não foi possível gravar este CPF. O RH vai conferir.');
        }
        $this->desfazerConferencia($pessoaId); // It was about another number.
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

    /**
     * The people with this CPF. One, when HR checked it (identidadeConferida);
     * otherwise everybody who typed it. The number itself is not read.
     *
     * @return int[]
     */
    public function buscar(#[\SensitiveParameter] string $cpf): array
    {
        $cpf = self::normalizar($cpf);
        return $cpf === null ? [] : array_keys($this->donos($this->indice($cpf)));
    }

    /** Who else has the same number as this person. @return int[] */
    public function quemMais(int $pessoaId): array
    {
        $indice = $this->indiceGravado($pessoaId);
        return $indice === null ? [] : array_values(array_diff(array_keys($this->donos($indice)), [$this->pessoas->sobrevivente($pessoaId)]));
    }

    /** Do both have a CPF, and not the same? */
    public function diferentes(int $umaId, int $outraId): bool
    {
        [$um, $outro] = [$this->indiceGravado($umaId), $this->indiceGravado($outraId)];
        return $um !== null && $outro !== null && $um !== $outro;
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
     *
     * From now on the number is of this person only. Whoever else had typed it
     * loses it, and their profile asks for it again (CpfInformado::DE_NOVO).
     * They get an e-mail that says there is news there (AvisoCpf).
     *
     * @return int how many others
     */
    public function conferirIdentidade(int $pessoaId, string $meio, int $autorId): int
    {
        if (!in_array($meio, ['gov.br', 'e-cpf', 'presencial'], true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Meio de conferência desconhecido.');
        }
        return $this->banco->transacao(function () use ($pessoaId, $meio, $autorId): int {
            [$esta] = $this->pessoas->travar($pessoaId);
            $linha = $this->linha($esta) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Esta pessoa não tem CPF cadastrado para conferir.');
            // Whoever is typing the same number at this instant waits here, or in guardar().
            $donos = $this->donos($linha['cpf_indice']);
            unset($donos[$esta]);
            if (in_array(true, $donos, true)) {
                throw new Recusado(Recusado::EM_USO, 'Este CPF já foi conferido com outra pessoa.'); // Two records that were one, and were told apart.
            }
            $outras = array_keys($donos);
            $this->registro->pessoa($esta, Quem::usuario($autorId), function () use ($esta, $linha, $meio, $autorId): void {
                $this->desfazerConferencia($esta);
                $this->banco->executar('UPDATE pessoa_documento SET conferido = 1 WHERE pessoa_id = ?', [$linha['pessoa_id']]);
                $this->banco->executar(
                    'UPDATE pessoa SET identidade_meio = ?, identidade_conferida_em = ?, identidade_conferida_por = ?, identidade_indice = ? WHERE pessoa_id = ?',
                    [$meio, $this->agora(), $autorId, $linha['cpf_indice'], $esta]
                );
            });
            foreach ($outras as $outra) {
                $this->pessoas->apontarDuplicata($esta, $outra, ['cpf']); // If they typed it at the same instant, nobody did this yet.
                $this->registro->pessoa($outra, Quem::usuario($autorId), function () use ($outra): void {
                    $this->apagar($outra);
                    $registros = $this->pessoas->registros($outra);
                    $this->banco->executar('UPDATE pessoa SET cpf_situacao = NULL WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
                    $this->banco->executar('UPDATE pessoa SET cpf_situacao = ? WHERE pessoa_id = ?', [CpfInformado::DE_NOVO, $outra]);
                });
                $this->aviso->avisar($outra);
            }
            return count($outras);
        }, concorrida: true);
    }

    /** Somebody has to check the identity again. */
    public function desfazerConferencia(int $pessoaId): void
    {
        $registros = $this->pessoas->registros($pessoaId);
        $this->banco->executar('UPDATE pessoa_documento SET conferido = NULL WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
        $this->banco->executar('UPDATE pessoa SET identidade_meio = NULL, identidade_conferida_em = NULL, identidade_conferida_por = NULL, identidade_indice = NULL WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
    }

    /**
     * Checked, and against the CPF that is on file today. Another number
     * undoes the check for good, also if the first one comes back.
     */
    public function identidadeConferida(int $pessoaId): bool
    {
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->valor('SELECT 1 FROM pessoa_documento WHERE conferido = 1 AND pessoa_id IN (' . Banco::marcas($registros) . ') LIMIT 1', $registros) !== null;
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
            'SELECT d.pessoa_id, d.cpf_cifrado, d.cpf_indice, p.codigo FROM pessoa_documento d JOIN pessoa p ON p.pessoa_id = d.pessoa_id
             WHERE d.pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY p.unida_a_id IS NOT NULL, p.pessoa_id LIMIT 1',
            $registros
        );
    }

    /**
     * Whose this number is. Inside a transaction, their rows are locked: HR
     * may be checking one of them at this instant.
     *
     * @return array<int, bool> by person: did HR check it?
     */
    private function donos(string $indice): array
    {
        $donos = [];
        $travar = $this->banco->con->inTransaction() ? ' FOR UPDATE' : '';
        foreach ($this->banco->linhas("SELECT pessoa_id, conferido FROM pessoa_documento WHERE cpf_indice = ? ORDER BY pessoa_id$travar", [$indice]) as $l) {
            $id = $this->pessoas->sobrevivente((int) $l['pessoa_id']);
            $donos[$id] = ($donos[$id] ?? false) || $l['conferido'] !== null;
        }
        return $donos;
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
