<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Certificado\Insercao\Texto;
use Baja\Certificado\Token;
use Baja\Rbac\Clock;
use Baja\Util\Mailer;

/**
 * Creating, finding and completing people (table pessoa, BAJAAPP-119).
 *
 * One permanent record per person, shared by every program. Nobody needs a
 * login to exist here. CPFs are not in this class: see CofreCpf.
 *
 * Looking somebody up always answers with the SURVIVING record: a record
 * marked as a duplicate of another (unida_a_id) is never returned itself.
 */
final class Pessoas
{
    /** The columns a form or an import may fill in, with their longest value. */
    public const CAMPOS = [
        'nome' => 200, 'apelido' => 60, 'telefone' => 30, 'empresa' => 120, 'empresa_cidade' => 100,
        'usuario_forum' => 100, 'sae_associado' => null, 'camiseta' => 8, 'outras_areas' => 200,
    ];

    /** Start of a query: "dono" says who each record belongs to (raiz: the surviving record). For lists, where registros() would be one query per person. */
    public const DONO = self::RAIZES . self::UNIDOS;
    private const RAIZES = 'WITH RECURSIVE dono AS (
                SELECT pessoa_id, pessoa_id AS raiz FROM pessoa WHERE unida_a_id IS NULL';
    private const UNIDOS = '
                UNION ALL SELECT p.pessoa_id, d.raiz FROM pessoa p JOIN dono d ON p.unida_a_id = d.pessoa_id
            )';

    /**
     * DONO with only these people in it. What a list says about one person can
     * then be read with the list's own SQL, without going through everybody.
     *
     * @param int[] $pessoaIds their surviving records
     */
    public static function donoDe(array $pessoaIds): string
    {
        return self::RAIZES . ' AND pessoa_id IN (' . implode(', ', array_map(intval(...), $pessoaIds)) . ')' . self::UNIDOS;
    }

    /**
     * The filter "part of a name, nickname or e-mail" of a list that starts
     * with DONO and calls itself "lista", on any record of each person.
     *
     * @return array{0: string, 1: string[]} the condition and its values
     */
    public static function comTexto(#[\SensitiveParameter] string $texto): array
    {
        $parte = '%' . addcslashes(trim($texto), '%_\\') . '%';
        return [
            'EXISTS (SELECT 1 FROM dono x JOIN pessoa q ON q.pessoa_id = x.pessoa_id LEFT JOIN pessoa_email e ON e.pessoa_id = q.pessoa_id
                     WHERE x.raiz = lista.pessoa_id AND (q.nome LIKE ? OR q.apelido LIKE ? OR e.email LIKE ?))',
            [$parte, $parte, mb_strtolower($parte)], // Addresses are stored in lower case, and compared exactly.
        ];
    }

    public const ORIGENS = ['inscricao', 'importacao', 'manual'];

    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /**
     * @param array<string, mixed> $dados  some of CAMPOS; nome is required
     * @param string|null          $chave  chave_importacao, for a row a person decided is someone new
     */
    public function criar(#[\SensitiveParameter] array $dados, string $origem, ?int $importacaoId = null, ?string $chave = null): int
    {
        $dados = self::validar($dados);
        if (($dados['nome'] ?? null) === null) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O nome é obrigatório.');
        }
        if (!in_array($origem, self::ORIGENS, true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Origem desconhecida.');
        }
        return $this->banco->inserir('pessoa', $dados + [
            'codigo' => Token::generate(),
            'origem' => $origem,
            'importacao_id' => $importacaoId,
            'chave_importacao' => $chave,
            'criado_em' => $this->agora(),
        ]);
    }

    /**
     * Fills in what is still empty and NEVER replaces what is there: an old
     * spreadsheet must not undo what the person corrected later.
     *
     * @return array{preenchidos: list<string>, diferentes: list<string>} column names: filled in now; already there with another value
     */
    public function completar(int $pessoaId, #[\SensitiveParameter] array $dados): array
    {
        $cadastros = $this->cadastros($pessoaId);
        $novos = [];
        $diferentes = [];
        foreach (self::validar($dados) as $campo => $valor) {
            if ($valor === null) {
                continue;
            }
            $atuais = array_filter(array_column($cadastros, $campo), static fn(mixed $v) => $v !== null);
            if ($atuais === []) {
                $novos[$campo] = $valor;
            } elseif (array_filter($atuais, static fn(mixed $v) => self::mesmoValor($v, $valor)) === []) {
                $diferentes[] = $campo;
            }
        }
        if ($novos !== []) {
            $atribuicoes = implode(', ', array_map(static fn(string $c) => "`$c` = ?", array_keys($novos)));
            $this->banco->executar(
                "UPDATE pessoa SET $atribuicoes, atualizado_em = ? WHERE pessoa_id = ?",
                [...array_values($novos), $this->agora(), $pessoaId]
            );
        }
        return ['preenchidos' => array_keys($novos), 'diferentes' => $diferentes];
    }

    /**
     * What the person decides on their own profile: exactly this, and null
     * clears it. Cleared on every record of theirs, or dados() would bring the
     * old value back from a duplicate.
     */
    public function definir(int $pessoaId, #[\SensitiveParameter] array $dados): void
    {
        $dados = self::validar($dados);
        if ($dados === []) {
            return;
        }
        $registros = $this->registros($pessoaId);
        $vazios = array_keys($dados, null, true);
        if ($vazios !== []) {
            $this->banco->executar('UPDATE pessoa SET ' . implode(', ', array_map(static fn(string $c) => "`$c` = NULL", $vazios)) . ' WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
        }
        $this->banco->executar(
            'UPDATE pessoa SET ' . implode('', array_map(static fn(string $c) => "`$c` = ?, ", array_keys($dados))) . 'atualizado_em = ? WHERE pessoa_id = ?',
            [...array_values($dados), $this->agora(), $registros[0]]
        );
    }

    /** Something of theirs was saved now, in whatever table: whoever uses the site is not erased as inactive (Retencao). */
    public function marcarAtualizada(int $pessoaId): void
    {
        $this->banco->executar('UPDATE pessoa SET atualizado_em = ? WHERE pessoa_id = ?', [$this->agora(), $this->registros($pessoaId)[0]]);
    }

    /**
     * What we know about the person: CAMPOS, each from the surviving record,
     * or from a duplicate when it is empty there.
     *
     * @return array<string, mixed>
     */
    public function dados(int $pessoaId): array
    {
        $dados = array_fill_keys(array_keys(self::CAMPOS), null);
        foreach ($this->cadastros($pessoaId) as $cadastro) {
            foreach ($dados as $campo => $valor) {
                $dados[$campo] = $valor ?? $cadastro[$campo];
            }
        }
        return $dados;
    }

    /**
     * @param int|null $conta the forum account that brings it, when it is one
     * @return bool false when the person already had this address
     */
    public function adicionarEmail(int $pessoaId, #[\SensitiveParameter] string $email, ?int $conta = null): bool
    {
        $email = self::email($email) ?? throw new Recusado(Recusado::VALOR_INVALIDO, 'E-mail inválido.');
        $registros = $this->registros($pessoaId);
        $tem = $this->banco->coluna('SELECT email FROM pessoa_email WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
        if (in_array($email, $tem, true)) {
            return false;
        }
        $this->banco->inserir('pessoa_email', [
            'pessoa_id' => $pessoaId, 'email' => $email, 'principal' => $tem === [], 'criado_em' => $this->agora(), 'trazido_por_conta' => $conta,
        ]);
        return true;
    }

    /**
     * The people with exactly this address, byte for byte once in lower case.
     * An equal address connects a forum account, so "almost equal" (an accent
     * more or less) must never count: MySQL compares exactly (utf8mb4_bin),
     * and PHP compares again in case the column is ever changed.
     *
     * @return int[] more than one is possible, and is for a person to sort out
     */
    public function porEmail(#[\SensitiveParameter] string $email): array
    {
        $email = self::email($email);
        if ($email === null) {
            return [];
        }
        $linhas = $this->banco->linhas('SELECT pessoa_id, email FROM pessoa_email WHERE email = ?', [$email]);
        return $this->finais(array_column(array_filter($linhas, static fn(array $l) => $l['email'] === $email), 'pessoa_id'));
    }

    /** @return int[] by the username typed in a spreadsheet, or by a connected account's */
    public function porUsuarioForum(#[\SensitiveParameter] string $usuario): array
    {
        return $this->finais($this->banco->coluna('SELECT pessoa_id FROM pessoa WHERE usuario_forum = ?', [Texto::limpar($usuario)]));
    }

    /**
     * People with this name, whatever the accents and capitals (the column's
     * collation). A name NEVER identifies anyone: this only feeds the list of
     * possible duplicates.
     *
     * @return int[]
     */
    public function comNome(#[\SensitiveParameter] string $nome): array
    {
        return $this->finais($this->banco->coluna('SELECT pessoa_id FROM pessoa WHERE nome = ?', [Texto::normalizarEspacos(Texto::limpar($nome))]));
    }

    public function porCodigo(string $codigo): ?int
    {
        return $this->finais($this->banco->coluna('SELECT pessoa_id FROM pessoa WHERE codigo = ?', [$codigo]))[0] ?? null;
    }

    public function porChaveImportacao(string $chave): ?int
    {
        return $this->finais($this->banco->coluna('SELECT pessoa_id FROM pessoa WHERE chave_importacao = ?', [$chave]))[0] ?? null;
    }

    public function nome(int $pessoaId): string
    {
        return (string) ($this->banco->valor('SELECT nome FROM pessoa WHERE pessoa_id = ?', [$pessoaId])
            ?? throw new Recusado(Recusado::NAO_EXISTE, 'Pessoa não encontrada.'));
    }

    /** @return string[] the name on each of the person's records, the surviving one's first */
    public function nomes(int $pessoaId): array
    {
        return array_column($this->cadastros($pessoaId), 'nome');
    }

    /**
     * Every record of the same person: the surviving one first, then the
     * duplicates merged into it, at any depth.
     *
     * @return int[]
     */
    public function registros(int $pessoaId): array
    {
        $todos = $this->finais([$pessoaId]);
        for ($i = 0; $i < count($todos); $i++) {
            foreach ($this->banco->coluna('SELECT pessoa_id FROM pessoa WHERE unida_a_id = ?', [$todos[$i]]) as $id) {
                if (!in_array((int) $id, $todos, true)) {
                    $todos[] = (int) $id;
                }
            }
        }
        return $todos;
    }

    /** The surviving record of the same person: itself, unless it was merged into another. */
    public function sobrevivente(int $pessoaId): int
    {
        return $this->finais([$pessoaId])[0];
    }

    /**
     * The address we write to, whichever record it is on. Two records just
     * joined may have one each: then it is the surviving one's.
     *
     * @return array{email_id: int, email: string}|null
     */
    public function emailPrincipal(int $pessoaId): ?array
    {
        $registros = $this->registros($pessoaId);
        return $this->banco->linha(
            'SELECT email_id, email FROM pessoa_email WHERE pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY principal DESC, pessoa_id = ? DESC, email_id LIMIT 1',
            [...$registros, $registros[0]]
        );
    }

    /** From now on we write to this address, which the person already has. */
    public function tornarPrincipal(int $pessoaId, #[\SensitiveParameter] string $email): void
    {
        $registros = $this->registros($pessoaId);
        $this->banco->executar('UPDATE pessoa_email SET principal = (email = ?) WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', [$email, ...$registros]);
    }

    /** The forum account connected to this person, on whichever record. */
    public function contaForum(int $pessoaId): ?int
    {
        $registros = $this->registros($pessoaId);
        $id = $this->banco->valor('SELECT forum_user_id FROM pessoa WHERE forum_user_id IS NOT NULL AND pessoa_id IN (' . Banco::marcas($registros) . ') LIMIT 1', $registros);
        return $id === null ? null : (int) $id;
    }

    /** The person this forum account is connected to. */
    public function porConta(int $forumUserId): ?int
    {
        return $this->finais($this->banco->coluna('SELECT pessoa_id FROM pessoa WHERE forum_user_id = ?', [$forumUserId]))[0] ?? null;
    }

    /** Locks every record of the person until the transaction ends, and gives them back as they are now. */
    public function travar(int $pessoaId): array
    {
        $registros = $this->registros($pessoaId);
        $this->banco->coluna('SELECT pessoa_id FROM pessoa WHERE pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY pessoa_id FOR UPDATE', $registros);
        return $registros;
    }

    /**
     * Two records that may be the same person. Asked once: a pair already
     * decided is left alone, and one still waiting only gains the new signs.
     * What was decided about one record of a person holds for all of them.
     *
     * One exception: "two people", decided before anybody knew that both use
     * the same CPF, is asked again.
     *
     * @return bool true for a new pair
     */
    public function apontarDuplicata(int $umaId, int $outraId, array $sinais): bool
    {
        [$a, $b] = [min($umaId, $outraId), max($umaId, $outraId)];
        [$umas, $outras] = [$this->registros($a), $this->registros($b)];
        if ($umas[0] === $outras[0]) {
            return false;
        }
        $pares = $this->paresEntre($umas, $outras);
        if ($pares !== []) {
            $linhas = $this->banco->linhas('SELECT duplicata_id, sinais, decisao FROM pessoa_duplicata WHERE duplicata_id IN (' . Banco::marcas($pares) . ') ORDER BY decisao IS NOT NULL, duplicata_id', $pares);
            $novos = array_diff($sinais, ...array_map(static fn(array $l) => explode(',', $l['sinais']), $linhas));
            if ($novos !== [] && ($linhas[0]['decisao'] === null || in_array('cpf', $novos, true))) {
                $this->banco->executar(
                    'UPDATE pessoa_duplicata SET sinais = ?, decisao = NULL, decidido_por = NULL, decidido_em = NULL WHERE duplicata_id = ?',
                    [implode(',', [$linhas[0]['sinais'], ...$novos]), $linhas[0]['duplicata_id']]
                );
            }
            return false;
        }
        $this->banco->inserir('pessoa_duplicata', [
            'pessoa_a_id' => $a, 'pessoa_b_id' => $b, 'sinais' => implode(',', $sinais), 'criado_em' => $this->agora(),
        ]);
        return true;
    }

    /**
     * Something about these records changed, such as the account: what HR
     * decided about them and still waits for the person (ConfirmacaoUniao)
     * is forgotten. Those pairs are on HR's list again.
     *
     * @param int[] $registros
     */
    public function naoEsperar(array $registros): void
    {
        $em = Banco::marcas($registros);
        $this->banco->executar(
            "UPDATE pessoa_duplicata SET espera_decisao = NULL, espera_fica_id = NULL, espera_conta = NULL, espera_por = NULL, espera_em = NULL WHERE espera_conta IS NOT NULL AND (pessoa_a_id IN ($em) OR pessoa_b_id IN ($em))",
            [...$registros, ...$registros]
        );
    }

    /**
     * The pairs already listed between two people, whichever records they are about.
     *
     * @param int[] $umas   every record of one of them
     * @param int[] $outras every record of the other
     * @return int[] duplicata_id
     */
    public function paresEntre(array $umas, array $outras): array
    {
        [$u, $o] = [Banco::marcas($umas), Banco::marcas($outras)];
        return array_map('intval', $this->banco->coluna(
            "SELECT duplicata_id FROM pessoa_duplicata WHERE (pessoa_a_id IN ($u) AND pessoa_b_id IN ($o)) OR (pessoa_a_id IN ($o) AND pessoa_b_id IN ($u)) ORDER BY duplicata_id",
            [...$umas, ...$outras, ...$outras, ...$umas]
        ));
    }

    /** The address in the form it is stored and compared in, or null when it is not one. */
    public static function email(#[\SensitiveParameter] string $email): ?string
    {
        $email = mb_strtolower(Texto::limpar($email), 'UTF-8');
        return Mailer::enderecoValido($email) ? $email : null;
    }

    /** @return array<string, mixed> only known columns, trimmed, empty as null */
    private static function validar(#[\SensitiveParameter] array $dados): array
    {
        $limpos = [];
        foreach ($dados as $campo => $valor) {
            if (!array_key_exists($campo, self::CAMPOS)) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "Campo desconhecido: $campo.");
            }
            if ($campo === 'sae_associado') {
                $limpos[$campo] = $valor === null ? null : (int) (bool) $valor;
                continue;
            }
            $valor = Texto::normalizarEspacos(Texto::limpar((string) $valor));
            if (mb_strlen($valor) > self::CAMPOS[$campo]) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "O campo $campo passa de " . self::CAMPOS[$campo] . ' caracteres.');
            }
            $limpos[$campo] = $valor === '' ? null : $valor;
        }
        return $limpos;
    }

    private static function mesmoValor(mixed $a, mixed $b): bool
    {
        return \Baja\Certificado\Nome::chave((string) $a) === \Baja\Certificado\Nome::chave((string) $b);
    }

    /** @return list<array<string, mixed>> the pessoa row of each record, the surviving one's first */
    private function cadastros(int $pessoaId): array
    {
        $registros = $this->registros($pessoaId);
        $linhas = $this->banco->linhas('SELECT * FROM pessoa WHERE pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY pessoa_id = ? DESC, pessoa_id', [...$registros, $registros[0]]);
        return $linhas === [] ? throw new Recusado(Recusado::NAO_EXISTE, 'Pessoa não encontrada.') : $linhas;
    }

    /** @param array<mixed> $ids @return int[] each id's surviving record, once */
    private function finais(array $ids): array
    {
        $finais = [];
        foreach ($ids as $id) {
            $visto = [];
            $id = (int) $id;
            while (!isset($visto[$id])) {
                $visto[$id] = true;
                $acima = $this->banco->valor('SELECT unida_a_id FROM pessoa WHERE pessoa_id = ?', [$id]);
                $id = $acima === null ? $id : (int) $acima;
            }
            $finais[$id] = $id;
        }
        return array_values($finais);
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
