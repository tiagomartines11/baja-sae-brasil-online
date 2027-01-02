<?php
declare(strict_types=1);

namespace Robos;

use Baja\Arquivo\Armazens;
use Baja\Pessoa\Banco;
use RuntimeException;

/**
 * Deletes everything the robots made in the system's database, and the files
 * of their photos, and nothing else. The forum accounts go last, by another
 * script (forum/contas.php).
 *
 * It never reads a file about the run: it finds the robots in the database.
 * So it also cleans after a run that stopped half way, or one whose files
 * were lost, and running it twice does no harm.
 *
 * What stays, on purpose: the lines in role_audit that say HR robots were
 * given their role. That table refuses every deletion.
 */
final class Limpeza
{
    /** The record of every change (PR #201). Until it is merged, there is no such table, and nothing to clean in it. */
    private const REGISTRO = 'voluntario_registro';

    /** Preparo turned the e-mail about our event off for the real HR. That is theirs and ours, on purpose, and goes with the event. */
    private const DESLIGADO = 'voluntario_aviso_desligado.pessoa_id';

    private FotosEmDisco $fotos;

    public function __construct(private Banco $banco, Armazens $armazens)
    {
        $this->fotos = new FotosEmDisco($banco, $armazens);
    }

    /**
     * What there is, without touching anything.
     *
     * @return array{tabelas: array<string, array{total: int, robos: int}>, arquivos: array{total: int, robos: int, sem_dono: int}, misturas: list<string>}
     */
    public function olhar(): array
    {
        return $this->banco->transacao(function (): array { // One picture of every table, even while people use the site.
            $arquivos = $this->fotos->listar(self::condicao($this->pessoas()));
            return $this->medir() + ['arquivos' => self::contarArquivos($arquivos)];
        });
    }

    /**
     * The files go last, when it is certain that the rows can go, and before
     * the rows are gone for good. If the computer stops in between, the rows
     * are still there and say whose the files are: cleaning again finishes it.
     * The other way round there would be files that nobody knows are ours.
     *
     * @return array{tabelas: array<string, array{total: int, robos: int, depois: int}>, arquivos: array{total: int, robos: int, sem_dono: int, depois: int}}
     * @throws RuntimeException when nothing was deleted from the database, and why
     */
    public function apagar(): array
    {
        [$tabelas, $arquivos] = $this->banco->transacao(function (): array {
            $arquivos = $this->fotos->listar(self::condicao($this->pessoas()));
            $tabelas = $this->apagarLinhas();
            $ficaram = $this->fotos->apagar($arquivos['robos']);
            if ($ficaram > 0) {
                throw new RuntimeException("$ficaram arquivo(s) de fotos dos robôs não saíram do disco. No banco nada foi apagado: limpe de novo.");
            }
            return [$tabelas, $arquivos];
        });
        // Somebody real may have changed their photo at this very moment. What must not be is a photo without its file.
        $sumiram = $this->fotos->sumiram($arquivos['outros']);
        $perdidas = count(array_filter($sumiram, $this->fotos->deAlguem(...)));
        if ($perdidas > 0) {
            throw new RuntimeException("CUIDADO: os robôs foram apagados, mas $perdidas arquivo(s) de fotos que não são de robô sumiram durante a limpeza. Avise quem cuida do servidor.");
        }
        return ['tabelas' => $tabelas, 'arquivos' => self::contarArquivos($arquivos) + ['depois' => count($arquivos['outros']) - count($sumiram)]];
    }

    /** @param array{robos: list<mixed>, outros: list<mixed>, sem_dono: int} $arquivos @return array{total: int, robos: int, sem_dono: int} */
    private static function contarArquivos(array $arquivos): array
    {
        return ['total' => count($arquivos['robos']) + count($arquivos['outros']), 'robos' => count($arquivos['robos']), 'sem_dono' => $arquivos['sem_dono']];
    }

    /** @return array<string, array{total: int, robos: int, depois: int}> of every table */
    private function apagarLinhas(): array
    {
        ['tabelas' => $antes, 'misturas' => $misturas] = $this->medir();
        if ($misturas !== []) {
            throw new RuntimeException("Nada foi apagado, porque há coisas de robôs misturadas com as de outras pessoas:\n- " . implode("\n- ", $misturas));
        }
        $nossas = $this->mapa();
        $apagarDe = fn(string $tabela): int => $this->banco->executar("DELETE FROM `$tabela` WHERE " . $nossas->nossas($tabela));
        // The conditions of the event's parts look at the event, so it goes last of its own.
        $apagarDe('pessoa');
        in_array(self::REGISTRO, $nossas->tabelas(), true) && $apagarDe(self::REGISTRO);
        // Of the selection, who approved it goes before it, and it before its rules.
        foreach (['voluntario_selecao_aprovacao', 'voluntario_selecao', 'voluntario_regra_versao', 'voluntario_demanda', 'voluntario_item'] as $tabela) {
            $apagarDe($tabela);
        }
        $this->apagarAtividades((string) $nossas->nossas('voluntario_atividade'));
        $apagarDe('voluntario_rodada');
        $apagarDe('voluntario_campanha');
        $apagarDe('evento');
        $apagarDe('user_role');
        $apagarDe('user');
        return $this->conferir($antes);
    }

    /**
     * Every table of the database, not only the volunteers': if one lost a
     * row that was not a robot's, all of it is undone.
     *
     * @param array<string, array{total: int, robos: int}> $antes
     * @return array<string, array{total: int, robos: int, depois: int}>
     */
    private function conferir(array $antes): array
    {
        $erradas = [];
        foreach ($antes as $tabela => $n) {
            $antes[$tabela]['depois'] = $depois = $this->contar($tabela);
            if ($depois !== $n['total'] - $n['robos']) {
                $erradas[] = sprintf('%s: tinha %d, %d de robôs, e ficaria com %d', $tabela, $n['total'], $n['robos'], $depois);
            }
        }
        if ($erradas !== []) {
            throw new RuntimeException("Nada foi apagado, porque a conta não fechou:\n- " . implode("\n- ", $erradas));
        }
        return $antes;
    }

    /** An activity cannot go while others are under it, so the lowest go first. */
    private function apagarAtividades(string $nossas): void
    {
        do {
            $folhas = $this->banco->coluna("SELECT atividade_id FROM voluntario_atividade WHERE $nossas AND atividade_id NOT IN (SELECT parent_id FROM voluntario_atividade WHERE parent_id IS NOT NULL)");
            if ($folhas !== []) {
                $this->banco->executar('DELETE FROM voluntario_atividade WHERE atividade_id IN (' . Banco::marcas($folhas) . ')', $folhas);
            }
        } while ($folhas !== []);
    }

    /** @return array{tabelas: array<string, array{total: int, robos: int}>, misturas: list<string>} */
    private function medir(): array
    {
        $mapa = $this->mapa();
        $tabelas = [];
        foreach ($mapa->tabelas() as $tabela) {
            $nossas = $mapa->nossas($tabela);
            $tabelas[$tabela] = ['total' => $this->contar($tabela), 'robos' => $nossas === null ? 0 : $this->contar($tabela, $nossas)];
        }
        return ['tabelas' => $tabelas, 'misturas' => $this->misturas($mapa)];
    }

    private function contar(string $tabela, string $condicao = 'TRUE'): int
    {
        return (int) $this->banco->valor("SELECT COUNT(*) FROM `$tabela` WHERE $condicao");
    }

    private function mapa(): MapaDoBanco
    {
        $usuarios = self::lista($this->banco->coluna('SELECT user_id FROM user WHERE username REGEXP ?', [Robo::NOME_SQL]));
        return new MapaDoBanco($this->banco, [
            // Both, in case somebody makes a real one with this code some day.
            'evento' => "(evento_id = '" . Robo::COMPETICAO . "' AND titulo = '" . Robo::TITULO . "')",
            'pessoa' => self::condicao($this->pessoas()),
            'user' => "user_id IN $usuarios",
            'user_role' => "user_id IN $usuarios", // It has no foreign key to user.
            // What says that something of a person changed goes with the person. This is the rest: about our events ("teste-robos/presencial"), or by our HR.
            self::REGISTRO => "(autor_id IN $usuarios OR SUBSTRING_INDEX(alvo, '/', 1) IN ('" . implode("', '", Robo::EVENTOS) . "'))",
            'voluntario_campanha' => 'campanha_id IN ' . self::lista($this->banco->coluna('SELECT campanha_id FROM voluntario_campanha WHERE codigo IN (' . Banco::marcas(Robo::EVENTOS) . ')', Robo::EVENTOS)),
        ]);
    }

    /**
     * Whoever has a robot's address or a robot's account, and every record
     * joined to theirs: joining two records moves the address to one of them.
     *
     * @return list<int>
     */
    private function pessoas(): array
    {
        $ids = $this->banco->coluna(
            'SELECT pessoa_id FROM pessoa_email WHERE email LIKE ?
             UNION SELECT p.pessoa_id FROM pessoa p JOIN phpbb_baja.phpbb_users u ON u.user_id = p.forum_user_id WHERE u.username REGEXP ? AND u.user_email LIKE ?',
            ['%' . Robo::DOMINIO, Robo::NOME_SQL, '%' . Robo::DOMINIO]
        );
        do {
            $antes = count($ids);
            $lista = self::lista($ids);
            $ids = $this->banco->coluna("SELECT pessoa_id FROM pessoa WHERE pessoa_id IN $lista OR unida_a_id IN $lista OR pessoa_id IN (SELECT unida_a_id FROM pessoa WHERE pessoa_id IN $lista)");
        } while (count($ids) > $antes);
        return array_map('intval', $ids);
    }

    /**
     * Signs that something of ours is also somebody else's. One is enough to
     * delete nothing. The texts say where and how many, never who.
     *
     * @return list<string>
     */
    private function misturas(MapaDoBanco $mapa): array
    {
        $pessoas = self::lista($this->pessoas());
        $nome = [Robo::NOME_SQL, '%' . Robo::DOMINIO];
        $contas = 'SELECT user_id FROM phpbb_baja.phpbb_users WHERE username REGEXP ? AND user_email LIKE ?';
        $misturas = [];
        foreach ([
            'conta(s) do fórum com nome de robô e e-mail de outra pessoa, ou o contrário' => ['SELECT COUNT(*) FROM phpbb_baja.phpbb_users WHERE (username REGEXP ?) <> (user_email LIKE ?)', $nome],
            'e-mail(s) que não são de robô no cadastro de um robô' => ["SELECT COUNT(*) FROM pessoa_email WHERE pessoa_id IN $pessoas AND email NOT LIKE ?", [$nome[1]]],
            'cadastro(s) de robô ligado(s) à conta de outra pessoa' => ["SELECT COUNT(*) FROM pessoa WHERE pessoa_id IN $pessoas AND forum_user_id IS NOT NULL AND forum_user_id NOT IN ($contas)", $nome],
        ] as $oQue => [$sql, $valores]) {
            $quantas = (int) $this->banco->valor($sql, $valores);
            if ($quantas > 0) {
                $misturas[] = "$quantas $oQue";
            }
        }
        foreach ($mapa->deForaApontandoParaNos() as $onde => $quantas) {
            $misturas[] = "$quantas linha(s) que não são de robô apontam para algo dos robôs, em $onde";
        }
        foreach (array_diff_key($mapa->nossasComOutraPessoa(), [self::DESLIGADO => 0]) as $onde => $quantas) {
            $misturas[] = "$quantas linha(s) dos robôs são também de outra pessoa, em $onde";
        }
        return $misturas;
    }

    /** @param list<int> $pessoas */
    private static function condicao(array $pessoas): string
    {
        return 'pessoa_id IN ' . self::lista($pessoas);
    }

    /** @param list<int|string> $ids "(1, 2, 3)"; "(NULL)", which matches nothing, when there are none */
    private static function lista(array $ids): string
    {
        return '(' . ($ids === [] ? 'NULL' : implode(', ', array_map('intval', $ids))) . ')';
    }
}
