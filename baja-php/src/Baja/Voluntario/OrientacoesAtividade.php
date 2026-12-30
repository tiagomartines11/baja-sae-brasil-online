<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;

/**
 * What the people of an activity need to find each other (BAJAAPP-119): the
 * link of its WhatsApp group, and a short note, for example "Organizar com o
 * chefe de prova".
 *
 *     Projeto          group A,  "Chegue às 7h"
 *       Suspensão      no group, "Traga trena"
 *         Molas        nothing of its own
 *
 * An activity without its own uses the one above it, the link and the note
 * each by itself. Somebody on Molas gets group A and "Traga trena".
 *
 * WHO READS IT. Only who was told that they work there, or below, on their own
 * page (MinhaAlocacao): with the link, anybody can enter the group. HR writes
 * it, and so does who leads the activity, there and below.
 *
 * It is read as it is now, not as it was when the allocation was sent. So a
 * corrected link reaches everybody at once, and nobody has to confirm again.
 */
final class OrientacoesAtividade
{
    private const NOTA_ATE = 300;
    /** What WhatsApp makes when somebody taps "Convidar via link". The rest of the address, if any, only says how it was shared. */
    private const LINK = '~^(https://chat\.whatsapp\.com/(?:invite/)?[A-Za-z0-9_-]{10,60})/?(?:\?[^\s#]*)?$~D';

    public function __construct(private Banco $banco, private Demandas $demandas, private Registro $registro)
    {
    }

    /**
     * The activities this user may write in, in the order of the round's tree.
     *
     * @return list<array{atividade_id: int, nome: string, parent_id: ?int, nivel: int, whatsapp: ?string, nota: ?string, vale: array{whatsapp: ?string, nota: ?string}, vem_de: array{whatsapp: ?string, nota: ?string}}>
     *         whatsapp, nota: its own. vale: what its people read, which may come from an activity above. vem_de: the name of that activity; null when it is its own, or there is none
     * @throws Recusado SEM_PERMISSAO, also when there is no such round
     */
    public function listar(int $rodadaId, User $leitor): array
    {
        $atividades = $this->demandas->opcoes($rodadaId, $leitor)['atividades'];
        // Whoever only reads the demand may use none of them, and a link to a group lets somebody in.
        if ($atividades !== [] && !in_array(true, array_column($atividades, 'pode_usar'), true)) {
            throw AcessoRodada::recusar();
        }
        $proprias = $this->proprias($rodadaId);
        $deQuem = self::deQuem($proprias);
        $vale = $this->queValem($rodadaId);
        $nomes = array_column($atividades, 'nome', 'atividade_id');
        $lista = [];
        foreach (array_filter($atividades, static fn(array $a) => $a['pode_usar']) as $a) {
            $id = $a['atividade_id'];
            $lista[] = array_diff_key($a, ['pode_usar' => 0]) + ['whatsapp' => $proprias[$id]['whatsapp'], 'nota' => $proprias[$id]['nota'], 'vale' => $vale[$id]]
                + ['vem_de' => array_map(static fn(?int $de): ?string => $de === null || $de === $id ? null : $nomes[$de], $deQuem[$id])];
        }
        return $lista;
    }

    /**
     * Writes both, as the page has them. Empty or null: none of its own, so the one above is used.
     *
     * @param ?string $whatsapp https://chat.whatsapp.com/..., and nothing else
     * @throws Recusado VALOR_INVALIDO, with what to correct. SEM_PERMISSAO, also when there is no such activity
     */
    public function salvar(int $atividadeId, ?string $whatsapp, ?string $nota, User $autor): void
    {
        $r = AcessoRodada::ler($this->banco, (int) $this->banco->valor('SELECT rodada_id FROM voluntario_atividade WHERE atividade_id = ?', [$atividadeId]));
        if ($r === null || !(AcessoRodada::pode($r, $autor, Permission::VOLUNTARIO_DEMAND) || Authorization::can($autor, Permission::VOLUNTARIO_DEMAND, ScopeNode::atividade($atividadeId)))) {
            throw AcessoRodada::recusar();
        }
        [$whatsapp, $nota] = [trim((string) $whatsapp), trim((string) $nota)];
        if ($whatsapp !== '' && preg_match(self::LINK, $whatsapp, $partes) !== 1) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Cole o link de convite do grupo, como o WhatsApp o copia. Ele começa com https://chat.whatsapp.com/');
        }
        if (mb_strlen($nota) > self::NOTA_ATE) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O recado tem até ' . self::NOTA_ATE . ' caracteres.');
        }
        $this->registro->mudanca(Assunto::ATIVIDADE, $atividadeId, Quem::usuario($autor->getUserId()), fn() => $this->banco->executar(
            'UPDATE voluntario_atividade SET grupo_whatsapp = ?, orientacao = ? WHERE atividade_id = ?',
            [$whatsapp === '' ? null : $partes[1], $nota === '' ? null : $nota, $atividadeId]
        ));
    }

    /**
     * What the people of each activity read. It does not ask who wants it: only for MinhaAlocacao, and for who may write it.
     *
     * @return array<int, array{whatsapp: ?string, nota: ?string}> by atividade_id, every activity of the round
     */
    public function queValem(int $rodadaId): array
    {
        $proprias = $this->proprias($rodadaId);
        return array_map(static fn(array $de): array => [
            'whatsapp' => $proprias[$de['whatsapp'] ?? 0]['whatsapp'] ?? null, 'nota' => $proprias[$de['nota'] ?? 0]['nota'] ?? null,
        ], self::deQuem($proprias));
    }

    /**
     * Whose link and whose note count in each activity: its own, or the nearest one above it that has it.
     *
     * @return array<int, array{whatsapp: ?int, nota: ?int}> atividade_id => atividade_id
     */
    private static function deQuem(array $proprias): array
    {
        $arvore = new ArvoreAtividades(array_column($proprias, 'parent_id', 'atividade_id'));
        $deQuem = [];
        foreach (array_keys($proprias) as $id) {
            $deQuem[$id] = ['whatsapp' => null, 'nota' => null];
            foreach ([$id, ...$arvore->acimaDe($id)] as $de) {
                foreach (['whatsapp', 'nota'] as $campo) {
                    $deQuem[$id][$campo] ??= $proprias[$de][$campo] === null ? null : $de;
                }
            }
        }
        return $deQuem;
    }

    /** @return array<int, array{atividade_id: int, parent_id: ?int, whatsapp: ?string, nota: ?string}> */
    private function proprias(int $rodadaId): array
    {
        return array_column($this->banco->linhas('SELECT atividade_id, parent_id, grupo_whatsapp AS whatsapp, orientacao AS nota FROM voluntario_atividade WHERE rodada_id = ?', [$rodadaId]), null, 'atividade_id');
    }
}
