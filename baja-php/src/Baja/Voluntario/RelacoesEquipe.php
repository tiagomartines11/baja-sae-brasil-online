<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;

/**
 * What people answer about their relations with teams, and what HR decides
 * about each answer (BAJAAPP-119).
 *
 * The registration form has one free text for it. NOTHING READS THAT TEXT BY
 * ITSELF, not even a "Não": every answer waits until a person of HR reads it.
 *
 * ONE ROW FOR EACH TEXT. Another answer is another row, which waits again,
 * even when the person goes back to words they used before. The same answer,
 * in a form sent again, keeps its row and what HR decided about it.
 *
 * Joined records may have an answer on each, until the person sends the form
 * again. One that still waits comes first, then the strictest result, and
 * the restrictions of all of them count.
 *
 * Deciding needs voluntario.approve on the program that keeps the registration.
 */
final class RelacoesEquipe
{
    /** What the filter of a list takes, besides the results: still to be read by HR, and never answered. */
    public const AGUARDA = 'aguarda';
    public const NENHUMA = 'nenhuma';
    /** What a person HR called "não elegível" reads when a result is published. What HR wrote about them is never shown. */
    public const TEXTO_PUBLICO = 'A organização avaliou o vínculo com equipe que você informou. Enquanto ele existir, você não pode participar como voluntário. Se isso mudou, atualize o seu cadastro.';

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private Cadastros $cadastros, private Programas $programas)
    {
    }

    /**
     * The person answered. Fatos calls this when a form is sent, inside its
     * transaction and with the person locked.
     */
    public function declarar(int $pessoaId, string $programaId, #[\SensitiveParameter] string $texto): void
    {
        $programaId = $this->programas->doCadastro($programaId);
        $registros = $this->pessoas->registros($pessoaId);
        $atuais = $this->banco->linhas(
            'SELECT relacao_id, texto FROM pessoa_relacao_equipe WHERE programa_id = ? AND substituida_em IS NULL AND pessoa_id IN (' . Banco::marcas($registros) . ') FOR UPDATE',
            [$programaId, ...$registros]
        );
        if ($atuais !== [] && array_unique(array_column($atuais, 'texto')) === [$texto]) {
            return;
        }
        foreach (array_column($atuais, 'relacao_id') as $id) {
            // One HR never decided about says nothing any more. The others stay, with the text HR read.
            $this->banco->valor('SELECT 1 FROM pessoa_relacao_avaliacao WHERE relacao_id = ? LIMIT 1', [$id]) === null
                ? $this->banco->executar('DELETE FROM pessoa_relacao_equipe WHERE relacao_id = ?', [$id])
                : $this->banco->executar('UPDATE pessoa_relacao_equipe SET substituida_em = ? WHERE relacao_id = ?', [$this->agora(), $id]);
        }
        $this->banco->inserir('pessoa_relacao_equipe', ['pessoa_id' => $registros[0], 'programa_id' => $programaId, 'texto' => $texto, 'criado_em' => $this->agora()]);
    }

    /** What the person said last, for their own page and to fill in the form; null when they were never asked. */
    public function texto(int $pessoaId, string $programaId): ?string
    {
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->valor(
            'SELECT texto FROM pessoa_relacao_equipe WHERE programa_id = ? AND substituida_em IS NULL AND pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY relacao_id DESC LIMIT 1',
            [$this->programas->doCadastro($programaId), ...$registros]
        );
    }

    /**
     * The answer that counts, one row for each person: raiz, relacao_id,
     * texto, criado_em, avaliacao_id and resultado (both null: it waits),
     * with lugar = 1. A CTE to put after Pessoas::DONO.
     *
     * Its one value is the program that keeps the registration.
     */
    public static function sql(): string
    {
        return "SELECT d.raiz, r.relacao_id, r.texto, r.criado_em, a.avaliacao_id, a.resultado,
                    ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY FIELD(COALESCE(a.resultado, ''), '', 'nao_elegivel', 'restrito', 'sem_impedimento'), r.relacao_id DESC) AS lugar
                FROM pessoa_relacao_equipe r JOIN dono d USING (pessoa_id)
                    LEFT JOIN pessoa_relacao_avaliacao a ON a.avaliacao_id = (SELECT MAX(x.avaliacao_id) FROM pessoa_relacao_avaliacao x WHERE x.relacao_id = r.relacao_id)
                WHERE r.programa_id = ? AND r.substituida_em IS NULL";
    }

    /**
     * For HR's page about one person. The caller has checked who is asking.
     *
     * @return array{relacao_id: int, texto: string, quando: string, aguarda: bool, avaliacao: ?array<string, mixed>, anterior: ?array<string, mixed>}|null
     *         avaliacao: resultado, rotulo, motivo, equipes (names), atividades (atividade_catalogo_id, nome), quem, quando; null while it waits;
     *         anterior: texto and avaliacao of the last other answer HR decided about, so that a changed answer does not hide what was decided before
     */
    public function ler(int $pessoaId, string $programaId): ?array
    {
        $programaId = $this->programas->doCadastro($programaId);
        $registros = $this->pessoas->registros($pessoaId);
        $r = $this->banco->linha(Pessoas::DONO . ', relacoes AS (' . self::sql() . ') SELECT * FROM relacoes WHERE raiz = ? AND lugar = 1', [$programaId, $registros[0]]);
        if ($r === null) {
            return null;
        }
        $anterior = $this->banco->linha(
            'SELECT r.texto, MAX(a.avaliacao_id) AS avaliacao_id FROM pessoa_relacao_equipe r JOIN pessoa_relacao_avaliacao a USING (relacao_id)
             WHERE r.programa_id = ? AND r.relacao_id <> ? AND r.pessoa_id IN (' . Banco::marcas($registros) . ') GROUP BY r.relacao_id ORDER BY avaliacao_id DESC LIMIT 1',
            [$programaId, $r['relacao_id'], ...$registros]
        );
        return [
            'relacao_id' => (int) $r['relacao_id'], 'texto' => $r['texto'], 'quando' => $r['criado_em'], 'aguarda' => $r['avaliacao_id'] === null,
            'avaliacao' => $r['avaliacao_id'] === null ? null : $this->avaliacao((int) $r['avaliacao_id']),
            'anterior' => $anterior === null ? null : ['texto' => $anterior['texto'], 'avaliacao' => $this->avaliacao((int) $anterior['avaliacao_id'])],
        ];
    }

    /**
     * No impediment, for several answers at once.
     *
     * Not marked, and given back in "puladas": an answer the person changed
     * meanwhile, because nobody read the new one; and, without a reason, one
     * that already has another result, so that a mark on a whole page cannot
     * lift a restriction unseen.
     *
     * @param int[] $relacaoIds the relacao_id HR had on screen, all of this program
     * @return array{marcadas: int[], puladas: int[]}
     */
    public function semImpedimento(string $programaId, array $relacaoIds, User $autor, ?string $motivo = null): array
    {
        $programaId = $this->programas->doCadastro($programaId);
        $this->exigir($autor, $programaId);
        $motivo = trim((string) $motivo) === '' ? null : self::motivo((string) $motivo);
        $relacaoIds = array_values(array_unique(array_map('intval', $relacaoIds)));
        return $relacaoIds === [] ? ['marcadas' => [], 'puladas' => []] : $this->banco->transacao(function () use ($programaId, $relacaoIds, $autor, $motivo): array {
            // Locked first, and only then read: a person may be sending the form right now.
            $atuais = $this->banco->coluna('SELECT relacao_id FROM pessoa_relacao_equipe WHERE programa_id = ? AND substituida_em IS NULL AND relacao_id IN (' . Banco::marcas($relacaoIds) . ') ORDER BY relacao_id FOR UPDATE', [$programaId, ...$relacaoIds]);
            $resultados = $atuais === [] ? [] : array_column($this->banco->linhas(
                'SELECT relacao_id, resultado FROM pessoa_relacao_avaliacao WHERE relacao_id IN (' . Banco::marcas($atuais) . ') ORDER BY avaliacao_id FOR SHARE',
                $atuais
            ), 'resultado', 'relacao_id'); // The newest one of each is the one that stays.
            $marcadas = [];
            foreach ($atuais as $id) {
                $atual = $resultados[$id] ?? null;
                if ($atual === null || ($atual !== ResultadoRelacao::SEM_IMPEDIMENTO->value && $motivo !== null)) {
                    $this->gravar((int) $id, ResultadoRelacao::SEM_IMPEDIMENTO, $motivo, $autor);
                } elseif ($atual !== ResultadoRelacao::SEM_IMPEDIMENTO->value) {
                    continue;
                }
                $marcadas[] = (int) $id;
            }
            return ['marcadas' => $marcadas, 'puladas' => array_values(array_diff($relacaoIds, $marcadas))];
        });
    }

    /**
     * The person may work, but not with these teams or not in these
     * activities. At least one of the two.
     *
     * @param string   $motivo     for HR only
     * @param string[] $equipes    names, as HR writes them
     * @param int[]    $atividades atividade_catalogo_id, from atividades(): each one and everything under it
     */
    public function restringir(int $relacaoId, string $motivo, User $autor, array $equipes = [], array $atividades = []): void
    {
        $programaId = $this->programaDe($relacaoId, $autor);
        $motivo = self::motivo($motivo);
        $equipes = array_values(array_unique(array_filter(array_map(static fn($e) => trim((string) $e), $equipes), static fn(string $e) => $e !== '')));
        $atividades = array_values(array_unique(array_map('intval', $atividades)));
        if ($equipes === [] && $atividades === []) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Diga de quais equipes ou atividades a pessoa fica fora.');
        }
        if (array_filter($equipes, static fn(string $e) => mb_strlen($e) > 200) !== []) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O nome de uma equipe tem até 200 caracteres.');
        }
        if (array_diff($atividades, array_column($this->catalogo($programaId), 'atividade_catalogo_id')) !== []) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Uma das atividades não é deste programa.');
        }
        $this->decidir($relacaoId, ResultadoRelacao::RESTRITO, $motivo, $autor, [
            ...array_map(static fn(string $e) => ['equipe' => $e], $equipes),
            ...array_map(static fn(int $a) => ['atividade_catalogo_id' => $a], $atividades),
        ]);
    }

    /** The person cannot be selected while the relation lasts: until HR decides again, or reads another answer. */
    public function naoElegivel(int $relacaoId, string $motivo, User $autor): void
    {
        $this->programaDe($relacaoId, $autor);
        $this->decidir($relacaoId, ResultadoRelacao::NAO_ELEGIVEL, self::motivo($motivo), $autor);
    }

    /**
     * The activities restringir() takes, as a tree already in order.
     *
     * @return list<array{atividade_catalogo_id: int, nome: string, nivel: int}> nivel: 0 for one with nothing above it
     */
    public function atividades(string $programaId, User $leitor): array
    {
        $programaId = $this->programas->doCadastro($programaId);
        $this->exigir($leitor, $programaId);
        return $this->catalogo($programaId);
    }

    private function catalogo(string $programaId): array
    {
        $programas = array_values(array_unique([...$this->cadastros->programaEAcima($programaId), ...$this->cadastros->programasAbaixo($programaId)]));
        $abaixo = $linhas = [];
        foreach ($this->banco->linhas('SELECT atividade_catalogo_id, parent_id, nome FROM atividade_catalogo WHERE ativo = 1 AND programa_id IN (' . Banco::marcas($programas) . ') ORDER BY ordem, nome, atividade_catalogo_id', $programas) as $a) {
            $linhas[$a['atividade_catalogo_id']] = $a;
        }
        foreach ($linhas as $id => $a) {
            // One whose parent is not in the list (inactive) starts a tree of its own.
            $abaixo[isset($linhas[$a['parent_id'] ?? 0]) ? $a['parent_id'] : 0][] = $id;
        }
        $lista = [];
        $descer = static function (int $acima, int $nivel) use (&$descer, &$lista, $abaixo, $linhas): void {
            foreach ($abaixo[$acima] ?? [] as $id) {
                $lista[] = ['atividade_catalogo_id' => $id, 'nome' => $linhas[$id]['nome'], 'nivel' => $nivel];
                $descer($id, $nivel + 1);
            }
        };
        $descer(0, 0);
        return $lista;
    }

    private function decidir(int $relacaoId, ResultadoRelacao $resultado, string $motivo, User $autor, array $restricoes = []): void
    {
        $this->banco->transacao(function () use ($relacaoId, $resultado, $motivo, $autor, $restricoes): void {
            $r = $this->banco->linha('SELECT substituida_em FROM pessoa_relacao_equipe WHERE relacao_id = ? FOR UPDATE', [$relacaoId]);
            if ($r === null || $r['substituida_em'] !== null) {
                throw new Recusado(Recusado::ESTADO, 'A pessoa mudou a resposta enquanto você decidia. Recarregue a página e leia a nova.');
            }
            $this->gravar($relacaoId, $resultado, $motivo, $autor, $restricoes);
        });
    }

    private function gravar(int $relacaoId, ResultadoRelacao $resultado, ?string $motivo, User $autor, array $restricoes = []): void
    {
        $id = $this->banco->inserir('pessoa_relacao_avaliacao', [
            'relacao_id' => $relacaoId, 'resultado' => $resultado->value, 'motivo' => $motivo, 'autor_id' => $autor->getUserId(), 'criado_em' => $this->agora(),
        ]);
        foreach ($restricoes as $r) {
            $this->banco->inserir('pessoa_relacao_restricao', ['avaliacao_id' => $id] + $r);
        }
    }

    private function avaliacao(int $avaliacaoId): array
    {
        $a = $this->banco->linha('SELECT a.resultado, a.motivo, u.username AS quem, a.criado_em AS quando FROM pessoa_relacao_avaliacao a LEFT JOIN user u ON u.user_id = a.autor_id WHERE a.avaliacao_id = ?', [$avaliacaoId]);
        return [
            'resultado' => $a['resultado'], 'rotulo' => ResultadoRelacao::from($a['resultado'])->rotulo(), 'motivo' => $a['motivo'],
            'equipes' => $this->banco->coluna('SELECT equipe FROM pessoa_relacao_restricao WHERE avaliacao_id = ? AND equipe IS NOT NULL ORDER BY restricao_id', [$avaliacaoId]),
            'atividades' => $this->banco->linhas('SELECT atividade_catalogo_id, nome FROM pessoa_relacao_restricao JOIN atividade_catalogo USING (atividade_catalogo_id) WHERE avaliacao_id = ? ORDER BY restricao_id', [$avaliacaoId]),
            'quem' => $a['quem'], 'quando' => $a['quando'],
        ];
    }

    /** The program of an answer, once this user may decide about it. */
    private function programaDe(int $relacaoId, User $autor): string
    {
        $programaId = (string) $this->banco->valor('SELECT programa_id FROM pessoa_relacao_equipe WHERE relacao_id = ?', [$relacaoId]);
        $this->exigir($autor, $programaId);
        return $programaId;
    }

    /** The same words when it does not exist. */
    private function exigir(User $usuario, string $programaId): void
    {
        if ($programaId === '' || !Authorization::can($usuario, Permission::VOLUNTARIO_APPROVE, ScopeNode::programa($programaId))) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não pode avaliar esta resposta sobre equipes, ou ela não existe mais. Recarregue a página.');
        }
    }

    private static function motivo(string $motivo): string
    {
        $motivo = trim($motivo);
        return $motivo !== '' && mb_strlen($motivo) <= 1000 ? $motivo : throw new Recusado(Recusado::VALOR_INVALIDO, 'Escreva o motivo, com até 1000 caracteres.');
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
