<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Rbac\Clock;
use Baja\Rbac\Grant\GrantRepository;
use Baja\Voluntario\Fotos;

/**
 * Erasing one person (BAJAAPP-119), and leaving what a restored backup needs
 * to erase them again (docs/backup-restore.md, "Erasure log").
 *
 * One DELETE of the pessoa row takes everything with it, because every table
 * about a person hangs from it (ON DELETE CASCADE). The erasure log on the
 * server repeats that same DELETE after a restore, by pessoa.codigo: random,
 * never reused, and saying nothing about the person.
 *
 * ONE CODE PER RECORD. When duplicates were merged, the log needs the code of
 * every record: a backup from before the merge has them apart, and erasing
 * only the surviving one would leave the other.
 *
 * PHP cannot write the erasure log (only its own container can), so excluir()
 * leaves a row in exclusao_pessoa for each code, and the operator marks it
 * once the log has it. pendentes() lists what was not marked.
 *
 * THE PHOTO is a file, so no DELETE takes it: it goes right after. After a
 * restore it is the daily clean-up that deletes it (Fotos::limpar()).
 *
 * NOT ERASED HERE, on purpose: certificates (another purpose, with its own
 * erasure), the judge-area login, the forum account.
 */
final class ExclusaoPessoa
{
    public function __construct(private Banco $banco, private Clock $relogio, private Fotos $fotos)
    {
    }

    /**
     * What erasing would do, without doing it.
     *
     * @return array{codigos: string[], papeis: int, tem_login: bool, login_de_mesmo_nome: bool, importacoes: int[]}
     */
    public function plano(string $codigo): array
    {
        $pessoas = new Pessoas($this->banco, $this->relogio);
        $id = $pessoas->porCodigo($codigo) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Nenhuma pessoa tem este código.');
        $registros = $pessoas->registros($id);
        $em = Banco::marcas($registros);
        // The login their record points to, and the login of the forum account they connected, which may be newer than the connection.
        $logins = $this->banco->coluna(
            "SELECT user_id FROM pessoa WHERE user_id IS NOT NULL AND pessoa_id IN ($em)
             UNION SELECT u.user_id FROM pessoa p JOIN user u ON u.forum_user_id = p.forum_user_id WHERE p.pessoa_id IN ($em)",
            [...$registros, ...$registros]
        );
        $papeis = 0;
        foreach ($logins as $userId) {
            $papeis += count((new GrantRepository($this->banco->con))->activeForUser((int) $userId, $this->relogio->now()));
        }
        return [
            'codigos' => $this->banco->coluna("SELECT codigo FROM pessoa WHERE pessoa_id IN ($em) ORDER BY pessoa_id", $registros),
            'papeis' => $papeis,
            'tem_login' => $logins !== [],
            // Only a suspicion: this is the name the person wrote in a form or a spreadsheet, and nobody checked it.
            'login_de_mesmo_nome' => $this->banco->valor("SELECT 1 FROM pessoa p JOIN user u ON u.username = p.usuario_forum COLLATE utf8mb4_unicode_ci WHERE p.pessoa_id IN ($em) LIMIT 1", $registros) !== null,
            'importacoes' => array_map('intval', $this->banco->coluna(
                "SELECT importacao_id FROM pessoa WHERE importacao_id IS NOT NULL AND pessoa_id IN ($em)
                 UNION SELECT importacao_id FROM voluntario_historico WHERE importacao_id IS NOT NULL AND pessoa_id IN ($em) ORDER BY 1",
                [...$registros, ...$registros]
            )),
        ];
    }

    /**
     * @param string $pedido      the request's reference, the same one the erasure log gets
     * @param bool   $manterPapeis erase even though the person still holds roles in the judge area
     * @return string[] the codes erased: each must go into the erasure log
     */
    public function excluir(string $codigo, string $pedido, ?int $autorId, bool $manterPapeis = false): array
    {
        [$codigos, $fotos] = $this->banco->transacao(fn() => $this->excluirSemOsArquivos($codigo, $pedido, $autorId, $manterPapeis));
        $this->fotos->apagarArquivos($fotos);
        return $codigos;
    }

    /**
     * For whoever has a transaction of their own (Retencao). A file does not
     * come back when a transaction is undone, so they delete these after it.
     *
     * @return array{0: string[], 1: list<array{armazem: string, codigo: string}>} the codes erased, and the files for Fotos::apagarArquivos()
     */
    public function excluirSemOsArquivos(string $codigo, string $pedido, ?int $autorId, bool $manterPapeis = false): array
    {
        self::exigirPedido($pedido);
        return $this->banco->transacao(function () use ($codigo, $pedido, $autorId, $manterPapeis): array {
            $plano = $this->plano($codigo);
            if ($plano['papeis'] > 0 && !$manterPapeis) {
                throw new Recusado(Recusado::TEM_PAPEIS, 'Esta pessoa ainda tem papéis na área de juízes: retire-os antes, ou confirme que ficam.');
            }
            $pessoas = new Pessoas($this->banco, $this->relogio);
            $fotos = $this->fotos->arquivosDe($pessoas->registros((int) $pessoas->porCodigo($codigo)));
            foreach ($plano['codigos'] as $c) {
                $this->banco->inserir('exclusao_pessoa', ['pedido' => $pedido, 'pessoa_codigo' => $c, 'autor_id' => $autorId, 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s')]);
                $this->banco->executar('DELETE FROM pessoa WHERE codigo = ?', [$c]);
            }
            return [$plano['codigos'], $fotos];
        });
    }

    /** The reference of a request, as it goes into logs: also used by ExportacaoPessoa. */
    public static function exigirPedido(string $pedido): void
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,40}$/', $pedido) !== 1) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'A referência do pedido deve ter até 40 letras, números, ".", "_" ou "-", sem dados da pessoa.');
        }
    }

    /** The operator confirms that the erasure log has this code. */
    public function marcarRegistrada(string $codigo): void
    {
        if ($this->banco->executar('UPDATE exclusao_pessoa SET registrada_no_log_em = ? WHERE pessoa_codigo = ? AND registrada_no_log_em IS NULL', [$this->relogio->now()->format('Y-m-d H:i:s'), $codigo]) === 0) {
            throw new Recusado(Recusado::NAO_EXISTE, 'Nenhuma exclusão com este código está esperando registro.');
        }
    }

    /** @return array{quantas: int, ultima: string|null} requests carried out so far, and the day of the last one (AAAA-MM-DD) */
    public function resumo(): array
    {
        $linha = $this->banco->linha('SELECT COUNT(DISTINCT pedido) AS quantas, DATE(MAX(criado_em)) AS ultima FROM exclusao_pessoa');
        return ['quantas' => (int) $linha['quantas'], 'ultima' => $linha['ultima']];
    }

    /** @return list<array{pedido: string, pessoa_codigo: string}> erased here, not yet known to be in the erasure log */
    public function pendentes(): array
    {
        return $this->banco->linhas('SELECT pedido, pessoa_codigo FROM exclusao_pessoa WHERE registrada_no_log_em IS NULL ORDER BY exclusao_id');
    }
}
