<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Model\User;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Candidaturas;
use Baja\Voluntario\EstadoCandidatura;

/**
 * Two records that may be the same person: a person decides (BAJAAPP-119).
 *
 *     pendentes()  the pairs waiting for a decision
 *     comparar()   what each record says, to tell them apart
 *     decidir()    the same person, or two people
 *     separar()    undoes a join
 *
 * A pair is decided once: decidir() refuses one that already was. Undoing a
 * join is separar(), and a pair comes back to the list by itself only when
 * both turn out to use the same CPF (Pessoas::apontarDuplicata).
 *
 * SEEING needs voluntario.manage, and deciding needs voluntario.approve:
 * joining somebody to an approved record approves them.
 *
 * JOINING MOVES NOTHING. The record that goes is marked as part of the one
 * that stays (pessoa.unida_a_id), and everybody who reads a person reads all
 * their records (Pessoas::registros). So a mistake can be undone.
 *
 * WHAT A PERSON CAN HAVE ONLY ONE OF is settled when joining:
 *   - CPF: two are always different, which says "two people". Refused, unless
 *     whoever decides says that one is wrong, and it is deleted.
 *   - forum account: the one of the record that stays.
 *   - candidacy to a round that has not ended: the one with a place, or else
 *     the last one sent. The other is withdrawn, with the reason written down.
 *     Two places in the same round are refused: HR must withdraw one before.
 */
final class Duplicatas
{
    public const MESMA = 'mesma';
    /** The same person, and the CPF of the record that goes is wrong. */
    public const MESMA_CPF_ERRADO = 'mesma-cpf-errado';
    public const DIFERENTE = 'diferente';
    public const DECISOES = [self::MESMA, self::MESMA_CPF_ERRADO, self::DIFERENTE];

    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Pessoas $pessoas,
        private CofreCpf $cpf,
        private AcessoPessoa $acesso,
        private Contas $contas,
        private Candidaturas $candidaturas,
        private Registro $registro,
    ) {
    }

    /**
     * One pair for every two people. Only those this user may see, both of
     * them: of the others, how many there are.
     *
     * @param int|null      $soDe      only the pairs of this person
     * @param string[]|null $programas for a regional: only the people it reaches through these programs, as in AcessoPessoa::pode().
     *                                 Then de_outros counts the pairs with one of them and somebody it does not reach
     * @return array{pares: list<array{par: int, sinais: string[], pessoas: array{0: int, 1: int}}>, de_outros: int}
     */
    public function pendentes(?User $leitor, ?int $soDe = null, ?array $programas = null): array
    {
        $pares = [];
        $veTudo = $programas === null && $leitor !== null && Authorization::canEverywhere($leitor, Permission::VOLUNTARIO_MANAGE);
        $acima = array_column($this->banco->linhas('SELECT pessoa_id, unida_a_id FROM pessoa WHERE unida_a_id IS NOT NULL'), 'unida_a_id', 'pessoa_id');
        $sobrevivente = static function (int $id) use ($acima): int {
            while (isset($acima[$id])) {
                $id = (int) $acima[$id];
            }
            return $id;
        };
        foreach ($this->banco->linhas('SELECT duplicata_id, pessoa_a_id, pessoa_b_id, sinais FROM pessoa_duplicata WHERE decisao IS NULL ORDER BY duplicata_id') as $l) {
            $pessoas = [$sobrevivente((int) $l['pessoa_a_id']), $sobrevivente((int) $l['pessoa_b_id'])];
            sort($pessoas);
            if ($pessoas[0] !== $pessoas[1] && ($soDe === null || in_array($sobrevivente($soDe), $pessoas, true))) {
                $pares["$pessoas[0]-$pessoas[1]"] ??= ['par' => (int) $l['duplicata_id'], 'sinais' => [], 'pessoas' => $pessoas];
                array_push($pares["$pessoas[0]-$pessoas[1]"]['sinais'], ...explode(',', $l['sinais']));
            }
        }
        $alcanca = [];
        $quantas = function (array $p) use (&$alcanca, $leitor, $programas): int {
            return count(array_filter($p['pessoas'], function (int $id) use (&$alcanca, $leitor, $programas): bool {
                return $alcanca[$id] ??= $this->acesso->pode($leitor, Permission::VOLUNTARIO_MANAGE, $id, $programas);
            }));
        };
        $pares = $veTudo ? $pares : array_filter($pares, static fn(array $p): bool => $programas === null || $quantas($p) > 0);
        $visiveis = $veTudo ? $pares : array_filter($pares, static fn(array $p): bool => $quantas($p) === 2);
        return [
            'pares' => array_values(array_map(static fn(array $p) => ['sinais' => array_values(array_unique($p['sinais']))] + $p, $visiveis)),
            'de_outros' => count($pares) - count($visiveis),
        ];
    }

    /**
     * What helps to tell two people apart, in words. PERSONAL DATA: for a
     * file, never for the screen. The CPF is masked.
     *
     * @return array<string, string>
     */
    public function comparar(int $pessoaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $em = Banco::marcas($registros);
        $lista = fn(string $sql): string => implode(' | ', $this->banco->coluna($sql, $registros));
        $dados = $this->pessoas->dados($pessoaId);
        try {
            $cpf = $this->cpf->mascarado($pessoaId) ?? '';
        } catch (Recusado) {
            $cpf = '(indisponível: falta a chave)';
        }
        return array_map(strval(...), [
            'codigo' => $this->codigo($registros[0]),
            'nome' => implode(' | ', array_unique($this->pessoas->nomes($pessoaId))),
            'apelido' => $dados['apelido'],
            'cpf' => $cpf,
            'e-mails' => $lista("SELECT DISTINCT email FROM pessoa_email WHERE pessoa_id IN ($em) ORDER BY email"),
            'telefone' => $dados['telefone'],
            'usuario do forum' => $dados['usuario_forum'],
            'conta ligada' => $this->pessoas->contaForum($pessoaId) === null ? 'não' : 'sim',
            'empresa' => implode(', ', array_filter([$dados['empresa'], $dados['empresa_cidade']])),
            'formacao' => $lista("SELECT CONCAT_WS(', ', nivel, curso, escola, ano_conclusao) FROM pessoa_formacao WHERE pessoa_id IN ($em) ORDER BY formacao_id"),
            'equipes' => $lista("SELECT DISTINCT CONCAT_WS(', ', equipe, escola) FROM pessoa_vinculo WHERE pessoa_id IN ($em)"),
            'historico' => $lista("SELECT DISTINCT CONCAT_WS(' ', ano, COALESCE(evento_id, evento_texto)) AS evento FROM voluntario_historico WHERE pessoa_id IN ($em) ORDER BY evento"),
            'inscricoes' => $lista("SELECT CONCAT(c.codigo, ' (', i.estado, ')') FROM voluntario_inscricao i JOIN voluntario_campanha c USING (campanha_id) WHERE i.pessoa_id IN ($em) ORDER BY c.campanha_id, i.inscricao_id"),
            'cadastro de voluntario' => $lista("SELECT CONCAT(programa_id, ' (', estado, ')') FROM voluntario_cadastro WHERE pessoa_id IN ($em) ORDER BY programa_id, cadastro_id"),
            'criado' => $lista("SELECT CONCAT(DATE_FORMAT(criado_em, '%d/%m/%Y'), ', ', origem) FROM pessoa WHERE pessoa_id IN ($em) ORDER BY criado_em"),
        ]);
    }

    /**
     * Carries out decisions, one by one: a refused one does not stop the
     * others. Without $gravar everything is done and then undone, so the
     * simulation says exactly what would happen, also to a third record that
     * depends on the first two.
     *
     * @param list<array{par: int, decisao: string, fica: string}> $decisoes fica: pessoa.codigo of the record that stays (not used by DIFERENTE)
     * @return list<array{par: int, feito: bool, texto: string}> what happened, in words, with codes and no personal data
     */
    public function decidir(array $decisoes, User $autor, bool $gravar): array
    {
        $resultado = [];
        $con = $this->banco->con;
        $con->beginTransaction();
        try {
            foreach ($decisoes as $d) {
                $con->exec('SAVEPOINT par');
                try {
                    $texto = $this->umaDecisao($d['par'], $d['decisao'], $d['fica'], $autor);
                    $con->exec('RELEASE SAVEPOINT par');
                    $resultado[] = ['par' => $d['par'], 'feito' => true, 'texto' => $texto];
                } catch (Recusado $e) {
                    $con->exec('ROLLBACK TO SAVEPOINT par');
                    $resultado[] = ['par' => $d['par'], 'feito' => false, 'texto' => $e->getMessage()];
                }
            }
            $gravar ? $con->commit() : $con->rollBack();
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }
        return $resultado;
    }

    /**
     * It was a mistake: this record, with those joined to it before, is
     * another person again, and the pair is not asked about any more.
     *
     * What was done in the meantime stays where it was written: new facts on
     * the record that stayed, a withdrawn candidacy withdrawn, a forum
     * account that was let go without a person.
     */
    public function separar(string $codigo, User $autor): void
    {
        $this->banco->transacao(function () use ($codigo, $autor): void {
            $saiu = $this->banco->linha('SELECT pessoa_id, unida_a_id FROM pessoa WHERE codigo = ?', [$codigo]);
            $this->exigir($autor, $saiu === null ? null : [(int) $saiu['pessoa_id']]);
            if ($saiu['unida_a_id'] === null) {
                throw new Recusado(Recusado::ESTADO, 'Este cadastro não foi unido a outro. Se ele é o que ficou, use o código do que foi unido a ele.');
            }
            $todos = $this->pessoas->travar((int) $saiu['pessoa_id']);
            $this->registro->feito('pessoa.separar', Quem::usuario($autor->getUserId()), function () use ($saiu, $todos, $autor): void {
                $this->banco->executar('UPDATE pessoa SET unida_a_id = NULL WHERE pessoa_id = ?', [$saiu['pessoa_id']]);
                $dele = $this->pessoas->registros((int) $saiu['pessoa_id']);
                // A link sent to one of them could now connect an account to the other.
                (new Links($this->banco, $this->relogio))->cancelarTodos($todos);
                $this->marcar($dele, array_values(array_diff($todos, $dele)), self::DIFERENTE, $autor);
            }, fn(): array => [['pessoa' => (int) $saiu['pessoa_id'], 'alvo' => $this->codigo($todos[0])]]);
        });
    }

    private function umaDecisao(int $par, string $decisao, string $fica, User $autor): string
    {
        $linha = $this->banco->linha('SELECT pessoa_a_id, pessoa_b_id FROM pessoa_duplicata WHERE duplicata_id = ?', [$par])
            ?? throw new Recusado(Recusado::NAO_EXISTE, 'Este par não existe.');
        $a = $this->pessoas->travar((int) $linha['pessoa_a_id']);
        $b = $this->pessoas->travar((int) $linha['pessoa_b_id']);
        $this->exigir($autor, [$a[0], $b[0]]);
        // Read only now, and locked: somebody else may have decided a moment ago.
        $antes = $this->banco->valor('SELECT decisao FROM pessoa_duplicata WHERE duplicata_id = ? FOR UPDATE', [$par]);
        if ($antes !== null) {
            throw new Recusado(Recusado::ESTADO, $antes === self::DIFERENTE ? 'Este par já foi decidido: são duas pessoas.' : 'Este par já foi decidido: é a mesma pessoa. Para desfazer, separe os cadastros.');
        }
        if ($a[0] === $b[0]) {
            return $decisao === self::DIFERENTE
                ? throw new Recusado(Recusado::ESTADO, 'Estes cadastros já foram unidos. Para desfazer, separe os cadastros.')
                : 'já eram a mesma pessoa';
        }
        if ($decisao === self::DIFERENTE) {
            $this->registro->feito('pessoa.diferente', Quem::usuario($autor->getUserId()), fn() => $this->marcar($a, $b, self::DIFERENTE, $autor), fn(): array => [['pessoa' => $b[0], 'alvo' => $this->codigo($a[0])]]);
            return 'são pessoas diferentes';
        }
        if (!in_array($decisao, self::DECISOES, true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Decisão desconhecida.');
        }
        [$ficam, $saem] = match ($this->pessoas->porCodigo($fica)) {
            $a[0] => [$a, $b],
            $b[0] => [$b, $a],
            default => throw new Recusado(Recusado::VALOR_INVALIDO, 'O cadastro que fica não é deste par.'),
        };
        return $this->unir($ficam, $saem, $decisao === self::MESMA_CPF_ERRADO, $autor);
    }

    /**
     * @param int[] $ficam every record of the person who stays
     * @param int[] $saem  every record of the one joined to them
     */
    private function unir(array $ficam, array $saem, bool $cpfErrado, User $autor): string
    {
        $texto = "{$this->codigo($saem[0])} agora faz parte de {$this->codigo($ficam[0])}";
        if ($cpfErrado) {
            if (!$this->cpf->tem($saem[0])) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'O cadastro que sai não tem CPF para apagar: use "mesma".');
            }
            $this->registro->pessoa($saem[0], Quem::usuario($autor->getUserId()), fn() => $this->cpf->apagar($saem[0]));
            $texto .= '; o CPF do que saiu foi apagado';
        } elseif ($this->cpf->tem($ficam[0]) && $this->cpf->tem($saem[0])) {
            throw new Recusado(Recusado::EM_USO, 'Os dois cadastros têm CPF, e os números são diferentes: devem ser duas pessoas. Se um dos números está errado, veja "mesma-cpf-errado" na documentação.');
        }
        $retiradas = $this->resolverCandidaturas($ficam, $saem, $autor);
        if ($retiradas > 0) {
            $texto .= "; $retiradas candidatura(s) repetida(s) retirada(s)";
        }
        if ($this->pessoas->contaForum($ficam[0]) !== null && $this->pessoas->contaForum($saem[0]) !== null) {
            $this->contas->dispensar($saem[0], $autor->getUserId());
            $texto .= '; os dois tinham conta do fórum: vale só a do que ficou, avise a pessoa';
        }
        $this->registro->feito('pessoa.unir', Quem::usuario($autor->getUserId()), function () use ($ficam, $saem, $autor): void {
            $this->banco->executar('UPDATE pessoa SET unida_a_id = ?, atualizado_em = ? WHERE pessoa_id = ?', [$ficam[0], $this->agora(), $saem[0]]);
            $this->marcar($ficam, $saem, self::MESMA, $autor);
        }, fn(): array => [['pessoa' => $saem[0], 'alvo' => $this->codigo($ficam[0])]]);
        return $texto;
    }

    /** One candidacy for each round that has not ended. @return int how many were withdrawn */
    private function resolverCandidaturas(array $ficam, array $saem, User $autor): int
    {
        $porRodada = [];
        $todos = [...$ficam, ...$saem];
        // The first of each round is the one that counts.
        foreach ($this->banco->linhas(
            'SELECT c.candidatura_id, c.rodada_id, c.estado FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN voluntario_rodada r USING (rodada_id)
             WHERE r.fim >= ? AND c.estado <> ? AND i.pessoa_id IN (' . Banco::marcas($todos) . ') ORDER BY i.enviada_em DESC, i.pessoa_id IN (' . Banco::marcas($ficam) . ') DESC, c.candidatura_id',
            [$this->relogio->now()->format('Y-m-d'), EstadoCandidatura::DESISTIU->value, ...$todos, ...$ficam]
        ) as $c) {
            $c['estado'] = EstadoCandidatura::from($c['estado']);
            // A refusal goes before a place: signing up with a second record is not a way around it.
            $c['peso'] = match (true) {
                $c['estado']->conclusao() !== null => 3,
                $c['estado'] === EstadoCandidatura::RECUSADO => 2,
                in_array($c['estado'], EstadoCandidatura::COM_LUGAR, true) => 1,
                default => 0,
            };
            $porRodada[$c['rodada_id']][] = $c;
        }
        $retiradas = 0;
        foreach ($porRodada as $candidaturas) {
            usort($candidaturas, static fn(array $x, array $y) => $y['peso'] <=> $x['peso']); // Keeps the order among equals.
            foreach (array_slice($candidaturas, 1) as $c) {
                if (in_array($c['estado'], EstadoCandidatura::COM_LUGAR, true)) {
                    throw new Recusado(Recusado::ESTADO, $candidaturas[0]['estado'] === EstadoCandidatura::RECUSADO
                        ? 'Um dos cadastros foi recusado em uma rodada, e o outro tem lugar nela. Decida qual vale antes de unir.'
                        : 'Os dois cadastros têm lugar na mesma rodada. Retire um deles da rodada antes de unir.');
                }
                if ($c['estado']->conclusao() === null) { // A result is a fact: it stays.
                    $this->candidaturas->mudar((int) $c['candidatura_id'], EstadoCandidatura::DESISTIU, 'rh', 'Cadastros repetidos: vale a candidatura do outro cadastro.', $autor->getUserId());
                    $retiradas++;
                }
            }
        }
        return $retiradas;
    }

    /** Between two people there is one answer, whichever of their records each pair is about. */
    private function marcar(array $umas, array $outras, string $decisao, User $autor): void
    {
        $pares = $this->pessoas->paresEntre($umas, $outras);
        if ($pares !== []) {
            $this->banco->executar(
                'UPDATE pessoa_duplicata SET decisao = ?, decidido_por = ?, decidido_em = ? WHERE duplicata_id IN (' . Banco::marcas($pares) . ')',
                [$decisao, $autor->getUserId(), $this->agora(), ...$pares]
            );
        }
    }

    private function pode(?User $usuario, Permission $permissao, array $pessoaIds): bool
    {
        return array_filter($pessoaIds, fn(int $id) => !$this->acesso->pode($usuario, $permissao, $id)) === [];
    }

    /** @param int[]|null $pessoaIds null: no such record, which is answered in the same words */
    private function exigir(User $autor, ?array $pessoaIds): void
    {
        if ($pessoaIds === null || !$this->pode($autor, Permission::VOLUNTARIO_APPROVE, $pessoaIds)) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não tem acesso a estes cadastros, ou eles não existem.');
        }
    }

    private function codigo(int $pessoaId): string
    {
        return (string) $this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$pessoaId]);
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
