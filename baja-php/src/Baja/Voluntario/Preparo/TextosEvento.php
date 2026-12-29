<?php
declare(strict_types=1);

namespace Baja\Voluntario\Preparo;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Campanhas;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Formulario\Formularios;
use Baja\Voluntario\Programas;
use Baja\Voluntario\Textos;

/**
 * The e-mails of an event, and the texts people accept in it (BAJAAPP-134).
 *
 * AN E-MAIL is the event's own or, without one, the program's, which every
 * event uses. Writing the event's own never touches the program's.
 *
 * A TEXT NEVER CHANGES, because people accepted those very words. Correcting
 * one makes a NEW VERSION, and HR says where it starts to apply: the privacy
 * notice of a sign-up, a question that asks to accept it, a document to sign,
 * or the notice and the rules of the program. Whoever accepted the old one
 * stays with it.
 *
 * WHO. The e-mails of an event follow the rule of Grupos. A text, and an
 * e-mail of the program, need voluntario.approve.
 */
final class TextosEvento
{
    public function __construct(private Banco $banco, private Grupos $grupos, private Campanhas $campanhas, private Modelos $modelos, private Textos $textos, private Formularios $formularios, private Programas $programas, private ItensRodada $itens, private Situacao $situacao, private Clock $relogio)
    {
    }

    /**
     * @return list<array{codigo: string, nome: string, campos: list<array{nome: string, exemplo: string, obrigatorio: bool}>, programa: array{assunto: string, corpo: string}|null, campanhas: list<array{campanha_id: int, nome: string, assunto: string, corpo: string}>, so_do_programa: bool}>
     *         programa: the text every event uses; null: there is none. campanhas: the sign-ups of this event with a text of their own. so_do_programa: an event cannot have its own
     */
    public function emails(int $campanhaId, User $leitor): array
    {
        $grupo = $this->grupos->de($campanhaId, $leitor);
        $proprios = [];
        foreach ($this->banco->linhas('SELECT campanha_id, codigo, assunto, corpo FROM voluntario_email_modelo WHERE campanha_id IN (' . Banco::marcas($grupo['campanhas']) . ')', array_column($grupo['campanhas'], 'campanha_id')) as $m) {
            $proprios[$m['codigo']][$m['campanha_id']] = $m;
        }
        $lista = [];
        foreach ([...Modelos::DA_CAMPANHA, ...array_diff(Modelos::codigos(), Modelos::DA_CAMPANHA)] as $codigo) {
            $seus = array_filter(array_map(static fn(array $c) => isset($proprios[$codigo][$c['campanha_id']])
                ? ['campanha_id' => (int) $c['campanha_id'], 'nome' => $c['nome'], 'assunto' => $proprios[$codigo][$c['campanha_id']]['assunto'], 'corpo' => $proprios[$codigo][$c['campanha_id']]['corpo']] : null, $grupo['campanhas']));
            $lista[] = ['codigo' => $codigo, 'nome' => Modelos::NOMES[$codigo], 'campos' => Modelos::campos($codigo), 'programa' => $this->doPrograma($grupo['programa_id'], $codigo), 'campanhas' => array_values($seus), 'so_do_programa' => !in_array($codigo, Modelos::DA_CAMPANHA, true)];
        }
        return $lista;
    }

    /** The e-mail as it would arrive, with invented people and this event's name. @return array{assunto: string, corpo: string} @throws Recusado VALOR_INVALIDO, with what to correct */
    public function previaEmail(int $campanhaId, string $codigo, string $assunto, string $corpo, User $leitor): array
    {
        $grupo = $this->grupos->de($campanhaId, $leitor);
        $c = current(array_filter($grupo['campanhas'], static fn(array $c) => (int) $c['campanha_id'] === $campanhaId));
        return Modelos::previaDe($codigo, $assunto, $corpo, ['campanha' => $c['nome']] + ($c['fecha_em'] === null ? [] : ['fecha_em' => date('d/m/Y', (int) strtotime($c['fecha_em']))]) + ($c['rodadas'] === [] ? [] : ['rodada' => $c['rodadas'][0]['nome']]));
    }

    /**
     * Writes an e-mail for these sign-ups of the event or, with none, for the
     * whole program.
     *
     * @param int[] $campanhas of this event
     * @throws Recusado SEM_PERMISSAO; VALOR_INVALIDO, with what to correct
     */
    public function salvarEmail(int $campanhaId, string $codigo, string $assunto, string $corpo, array $campanhas, User $autor): void
    {
        $grupo = $this->grupos->de($campanhaId, $autor);
        if (array_diff($campanhas, array_map('intval', array_column($grupo['campanhas'], 'campanha_id'))) !== []) {
            throw Grupos::recusar();
        }
        if ($campanhas === [] && !Grupos::decide($grupo['programa_id'], $autor)) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Este e-mail vale para todos os eventos: só o RH de voluntários pode mudar.');
        }
        sort($campanhas);
        $this->banco->transacao(function () use ($grupo, $codigo, $assunto, $corpo, $campanhas, $autor): void {
            foreach ($campanhas as $id) {
                $this->grupos->travar($id, $autor);
            }
            foreach ($campanhas === [] ? [null] : $campanhas as $id) {
                $this->modelos->salvar($grupo['programa_id'], $codigo, $assunto, $corpo, $autor->getUserId(), $id);
            }
        });
    }

    /**
     * The texts of this event, each with the places where it is used.
     *
     * @return list<array{texto_id: int, versao: string, titulo: string, corpo: ?string, endereco: ?string, aceites: int, proxima: string, lugares: list<array{chave: string, nome: string, efeito: string, de_todos: bool, tambem: string[]}>}>
     *         aceites: how many people accepted or were shown this version. proxima: a name for the next one. chave: for novaVersao(). de_todos: it counts for every event. tambem: other events that use the same form
     */
    public function textos(int $campanhaId, User $leitor): array
    {
        $grupo = $this->grupos->de($campanhaId, $leitor);
        $lista = [];
        foreach ($this->lugares($grupo) as $textoId => $lugares) {
            $t = $this->textos->ler($textoId);
            $lista[] = ['texto_id' => $textoId, 'versao' => $t['versao'], 'titulo' => $t['titulo'], 'corpo' => $t['corpo'], 'endereco' => $t['endereco'], 'aceites' => $this->aceites($textoId), 'proxima' => $this->proxima($textoId), 'lugares' => array_values($lugares)];
        }
        return $lista;
    }

    /**
     * Another version of a text, which applies in these places from now on.
     *
     * @param array{titulo: string, corpo: ?string, endereco: ?string} $dados
     * @param string[] $lugares "chave" of textos(), at least one
     * @return int texto_id
     * @throws Recusado SEM_PERMISSAO without voluntario.approve; VALOR_INVALIDO; EM_USO: this name is taken, or somebody signed the document already
     */
    public function novaVersao(int $campanhaId, int $textoId, string $versao, array $dados, array $lugares, User $autor): int
    {
        $grupo = $this->grupos->de($campanhaId, $autor);
        $ids = array_map('intval', array_column($grupo['campanhas'], 'campanha_id'));
        sort($ids);
        return $this->banco->transacao(function () use ($grupo, $ids, $textoId, $versao, $dados, $lugares, $autor): int {
            $this->banco->linhas('SELECT campanha_id FROM voluntario_campanha WHERE campanha_id IN (' . Banco::marcas($ids) . ') ORDER BY campanha_id FOR UPDATE', $ids);
            $t = $this->banco->linha('SELECT programa_id, codigo FROM voluntario_texto WHERE texto_id = ?', [$textoId]) ?? throw Grupos::recusar();
            foreach (array_unique([$grupo['programa_id'], (string) $t['programa_id']]) as $programa) { // It may be of a program above this one.
                if (!Grupos::decide($programa, $autor)) {
                    throw new Recusado(Recusado::SEM_PERMISSAO, 'Só o RH de voluntários pode mudar um texto que as pessoas aceitam.');
                }
            }
            $daqui = $this->lugares($grupo)[$textoId] ?? [];
            if ($lugares === [] || array_diff($lugares, array_keys($daqui)) !== []) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha onde a versão nova passa a valer.');
            }
            $versao = trim($versao);
            if (str_contains($versao, '@') || $this->banco->valor('SELECT 1 FROM voluntario_texto WHERE programa_id = ? AND codigo = ? AND versao = ?', [$t['programa_id'], $t['codigo'], $versao]) !== null) {
                throw new Recusado(Recusado::EM_USO, "Já existe a versão \"$versao\" deste texto. Escolha outro nome.");
            }
            $novo = $this->textos->salvar((string) $t['programa_id'], $t['codigo'], $versao, $dados, $autor->getUserId());
            foreach ($lugares as $chave) {
                $this->trocar($grupo, $chave, $textoId, "{$t['codigo']}@$versao", $autor);
            }
            array_map($this->situacao->exigirInteira(...), $ids);
            return $novo;
        });
    }

    private function trocar(array $grupo, string $chave, int $velho, string $texto, User $autor): void
    {
        [$tipo, $id] = explode(':', $chave, 2);
        $quem = $autor->getUserId();
        if ($tipo === 'campanha') {
            $c = $this->campanhas->ler((int) $id);
            $this->campanhas->configurar((int) $id, $c['formulario_id'] === null ? null : $this->banco->valor('SELECT codigo FROM voluntario_formulario WHERE formulario_id = ?', [$c['formulario_id']]), $texto, $quem);
        } elseif ($tipo === 'formulario') {
            $this->formularios->trocarTexto((int) $id, $velho, $texto, $quem);
        } elseif ($tipo === 'item') {
            $this->itens->trocar($this->banco->linha('SELECT * FROM voluntario_item WHERE item_id = ?', [$id]), ['texto' => $texto], $quem);
        } else {
            $p = $this->banco->linha('SELECT * FROM voluntario_programa WHERE programa_id = ?', [$grupo['programa_id']]);
            $nome = fn(?int $textoId): ?string => $textoId === null ? null : (string) $this->banco->valor("SELECT CONCAT(codigo, '@', versao) FROM voluntario_texto WHERE texto_id = ?", [$textoId]);
            $this->programas->configurar($grupo['programa_id'], $id === 'privacidade' ? $texto : (string) $nome($p['privacidade_texto_id']), $p['contas_confirmadas_desde'], $quem, $id === 'regras' ? $texto : $nome($p['regras_texto_id']), $p['foto']);
        }
    }

    /** @return array<int, array<string, array{chave: string, nome: string, efeito: string, de_todos: bool, tambem: string[]}>> by text, and by chave */
    private function lugares(array $grupo): array
    {
        $lugares = [];
        $em = static function (int|string|null $textoId, string $chave, string $nome, string $efeito, bool $deTodos = false, array $tambem = []) use (&$lugares): void {
            if ($textoId !== null) {
                $lugares[(int) $textoId][$chave] = ['chave' => $chave, 'nome' => $nome, 'efeito' => $efeito, 'de_todos' => $deTodos, 'tambem' => $tambem];
            }
        };
        $daqui = array_map('intval', array_column($grupo['campanhas'], 'campanha_id'));
        $formulario = function (int $id, string $nome) use ($em, $daqui): void {
            $usos = $this->banco->linhas('SELECT campanha_id, COALESCE(evento_nome, nome) AS nome FROM voluntario_campanha WHERE formulario_id = ? UNION SELECT c.campanha_id, COALESCE(c.evento_nome, c.nome) FROM voluntario_item i JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE i.formulario_id = ?', [$id, $id]);
            $tambem = array_values(array_unique(array_column(array_filter($usos, static fn(array $u) => !in_array((int) $u['campanha_id'], $daqui, true)), 'nome')));
            foreach ($this->banco->coluna(
                'SELECT DISTINCT p.texto_id FROM voluntario_pergunta p WHERE p.texto_id IS NOT NULL AND p.versao_id = (SELECT versao_id FROM voluntario_formulario_versao WHERE formulario_id = ? AND publicada_em IS NOT NULL ORDER BY numero DESC LIMIT 1)',
                [$id]
            ) as $textoId) {
                $em($textoId, "formulario:$id", $nome, 'Quem responder a partir de agora aceita a versão nova. Quem já respondeu fica com a de antes.', false, $tambem);
            }
        };
        foreach ($grupo['campanhas'] as $c) {
            $em($c['privacidade_texto_id'], "campanha:{$c['campanha_id']}", "Aviso de privacidade: {$c['nome']}", 'Quem se inscrever a partir de agora lê a versão nova. Quem já se inscreveu fica com a de antes.');
            if ($c['formulario_id'] !== null) {
                $formulario((int) $c['formulario_id'], "Perguntas da inscrição: {$c['nome']}");
            }
            foreach ($c['rodadas'] as $r) {
                foreach ($this->banco->linhas('SELECT * FROM voluntario_item WHERE rodada_id = ? AND ativo = 1 ORDER BY ordem, item_id', [$r['rodada_id']]) as $i) {
                    $nome = "{$i['nome']}: {$c['nome']}, {$r['nome']}";
                    $em($i['texto_id'], "item:{$i['item_id']}", $nome, 'O documento novo é o que as pessoas assinam. Não muda depois que alguém assinou.');
                    if ($i['formulario_id'] !== null) {
                        $formulario((int) $i['formulario_id'], $nome);
                    }
                }
            }
        }
        $p = $this->banco->linha('SELECT privacidade_texto_id, regras_texto_id FROM voluntario_programa WHERE programa_id = ?', [$grupo['programa_id']]);
        $em($p['privacidade_texto_id'] ?? null, 'programa:privacidade', 'Aviso de privacidade do perfil', 'Todos passam a ler a versão nova no perfil, em todos os eventos.', true);
        $em($p['regras_texto_id'] ?? null, 'programa:regras', 'Regras do voluntariado', 'Todos aceitam de novo na próxima inscrição, em todos os eventos.', true);
        return $lugares;
    }

    private function aceites(int $textoId): int
    {
        return (int) $this->banco->valor('SELECT COUNT(DISTINCT pessoa_id) FROM voluntario_aceite WHERE texto_id = ? AND retirado_em IS NULL', [$textoId]);
    }

    /** "2027-1" is followed by "2027-2", and "3" by "4". Any other name gets "-2". */
    private function proxima(int $textoId): string
    {
        $t = $this->banco->linha('SELECT programa_id, codigo, versao FROM voluntario_texto WHERE texto_id = ?', [$textoId]);
        $versoes = $this->banco->coluna('SELECT versao FROM voluntario_texto WHERE programa_id = ? AND codigo = ?', [$t['programa_id'], $t['codigo']]);
        // Named by its date, like the privacy notice: the next one has today's.
        if (preg_match('/^\d{4}-\d{2}-\d{2}(-\d+)?$/', $t['versao']) === 1) {
            $hoje = $this->relogio->now()->format('Y-m-d');
            for ($nome = $hoje, $n = 2; in_array($nome, $versoes, true); $n++) {
                $nome = "$hoje-$n";
            }
            return $nome;
        }
        [$base, $n] = preg_match('/^(|.*-)(\d{1,3})$/', $t['versao'], $p) === 1 ? [$p[1], (int) $p[2] + 1] : [mb_substr($t['versao'], 0, 16) . '-', 2];
        while (in_array("$base$n", $versoes, true)) {
            $n++;
        }
        return "$base$n";
    }

    /** @return array{assunto: string, corpo: string}|null */
    private function doPrograma(string $programaId, string $codigo): ?array
    {
        try {
            return $this->banco->linha('SELECT assunto, corpo FROM voluntario_email_modelo WHERE modelo_id = ?', [$this->modelos->id($programaId, $codigo)]);
        } catch (Recusado) {
            return null;
        }
    }
}
