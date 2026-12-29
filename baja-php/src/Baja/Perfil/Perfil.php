<?php
declare(strict_types=1);

namespace Baja\Perfil;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Formulario\RespostasInvalidas;
use Baja\Voluntario\Programas;
use Baja\Voluntario\Textos;

/**
 * "Meu perfil": what we know about the person who is signed in, in cards that
 * are saved one by one (BAJAAPP-135).
 *
 * Every function takes the person who is signed in, and works only on what is
 * theirs. A page must never take that number from outside.
 *
 * WHO SEES WHAT. Contact and name are for everybody. Every other field is
 * there because a part of the platform the person belongs to asked for it
 * (ParteDaPlataforma), and the field says why.
 *
 * TWO DEVICES. "versao" is a fingerprint of what the card had. When the card
 * on file is not the one the page read, nothing is saved. Two cards never get
 * in each other's way.
 */
final class Perfil
{
    /** @var array<string, array{obrigatorio: bool, porque: string}> what everybody has */
    private const DE_TODOS = [
        'contato.telefone' => ['obrigatorio' => false, 'porque' => 'Para falarmos com você.'],
        'contato.emails' => ['obrigatorio' => false, 'porque' => 'Os avisos vão para o principal, que é o da sua conta do fórum.'],
        'identificacao.nome' => ['obrigatorio' => true, 'porque' => 'Sai assim nos certificados.'],
        'identificacao.apelido' => ['obrigatorio' => false, 'porque' => 'Como você prefere que chamem você.'],
    ];
    private const ORDEM = ['contato', 'identificacao', 'foto', 'formacao', 'trabalho', 'historico', 'equipes', 'preferencias'];

    /** @var array<string, Cartao> */
    private array $cartoes = [];

    /**
     * @param Cartao[]            $gerais the cards any part may ask for
     * @param ParteDaPlataforma[] $partes
     */
    public function __construct(private Banco $banco, private Pessoas $pessoas, private Textos $textos, private Programas $programas, private Registro $registro, array $gerais, private array $partes)
    {
        foreach ([...$gerais, ...array_merge(...array_map(static fn(ParteDaPlataforma $p) => $p->cartoes(), $partes))] as $cartao) {
            $this->cartoes[$cartao->codigo()] = $cartao;
        }
        uksort($this->cartoes, static fn(string $a, string $b) => array_search($a, self::ORDEM, true) <=> array_search($b, self::ORDEM, true));
    }

    /**
     * The whole page.
     *
     * @return array{
     *     topo: array{nome: string, chamar: string, iniciais: string, papeis: string[]},
     *     privacidade: array{texto_id: int, titulo: string, endereco: ?string, corpo: ?string, vista: bool},
     *     cartoes: list<array{codigo: string, versao: string, vazio: bool, dados: array<string, mixed>, campos: array<string, array{obrigatorio: bool, porque: string}>, corrigir: array<string, string>}>
     * } chamar: the nickname, or the first name; vista: they were already shown this version of the notice; cartoes: only the ones this person should see, in order; corrigir: field => message
     * @throws Recusado NAO_EXISTE; ESTADO when the program has no privacy notice yet
     */
    public function ler(int $pessoaId, string $programaId): array
    {
        $dados = $this->pessoas->dados($pessoaId);
        $partes = $this->partesDe($pessoaId, $programaId);
        $nomes = preg_split('/\s+/u', (string) $dados['nome']);
        return [
            'topo' => [
                'nome' => $dados['nome'], 'chamar' => $dados['apelido'] ?? $nomes[0],
                'iniciais' => mb_strtoupper(mb_substr($nomes[0], 0, 1) . (count($nomes) > 1 ? mb_substr($nomes[array_key_last($nomes)], 0, 1) : '')),
                'papeis' => array_values(array_unique(array_merge(...array_map(static fn(ParteDaPlataforma $p) => $p->papeis($pessoaId, $programaId), $partes)))),
            ],
            'privacidade' => $this->privacidade($pessoaId, $programaId),
            'cartoes' => $this->todos($pessoaId, $programaId, $partes),
        ];
    }

    /**
     * One card, as in ler().
     *
     * @return array{codigo: string, versao: string, vazio: bool, dados: array<string, mixed>, campos: array<string, array{obrigatorio: bool, porque: string}>, corrigir: array<string, string>}
     * @throws Recusado NAO_EXISTE when this person does not have that card
     */
    public function cartao(int $pessoaId, string $programaId, string $cartao): array
    {
        return $this->montar($pessoaId, $programaId, $cartao, $this->partesDe($pessoaId, $programaId));
    }

    /**
     * Saves one card, and nothing else. A field that is not in $dados stays
     * as it is. An old value that is wrong and was not touched only stops it
     * when the field is required.
     *
     * @param string $versao        "versao" of the card the page read
     * @param int    $privacidadeId the notice the page showed: "texto_id" of ler()
     * @param array<string, mixed> $dados
     * @return array{codigo: string, versao: string, vazio: bool, dados: array<string, mixed>, campos: array<string, array{obrigatorio: bool, porque: string}>, corrigir: array<string, string>, sugestoes: array<string, string>}
     *         the card as it is now; sugestoes: field => a version that looks more right, only to offer
     * @throws RespostasInvalidas the key is the field, or "formacoes.1.ano" inside a list
     * @throws Recusado DESATUALIZADO when the card changed after the page read it; ESTADO when the notice changed; NAO_EXISTE
     */
    public function salvar(int $pessoaId, string $programaId, string $cartao, string $versao, int $privacidadeId, #[\SensitiveParameter] array $dados): array
    {
        return $this->banco->transacao(function () use ($pessoaId, $programaId, $cartao, $versao, $privacidadeId, $dados): array {
            [$pessoaId] = $this->pessoas->travar($pessoaId);
            $this->registrarCiencia($pessoaId, $programaId, $privacidadeId);
            return $this->guardar($pessoaId, $programaId, $cartao, $versao, $dados, $this->partesDe($pessoaId, $programaId));
        }, concorrida: true);
    }

    /**
     * The person was shown the notice. Another version is refused: they would
     * be agreeing with words they did not see.
     *
     * @throws Recusado ESTADO
     */
    public function registrarCiencia(int $pessoaId, string $programaId, int $privacidadeId): void
    {
        if ((int) $this->programas->cadastro($programaId)['privacidade_texto_id'] !== $privacidadeId) {
            throw new Recusado(Recusado::ESTADO, 'O aviso de privacidade mudou enquanto você respondia. Recarregue a página.');
        }
        $this->textos->registrar($pessoaId, $privacidadeId, 'ciencia', null);
    }

    /** @return array{texto_id: int, titulo: string, endereco: ?string, corpo: ?string, vista: bool} */
    public function privacidade(int $pessoaId, string $programaId): array
    {
        $texto = $this->textos->ler((int) $this->programas->cadastro($programaId)['privacidade_texto_id']);
        $registros = $this->pessoas->registros($pessoaId);
        return ['texto_id' => (int) $texto['texto_id'], 'titulo' => $texto['titulo'], 'endereco' => $texto['endereco'], 'corpo' => $texto['corpo'], 'vista' => $this->banco->valor(
            'SELECT 1 FROM voluntario_aceite WHERE texto_id = ? AND retirado_em IS NULL AND pessoa_id IN (' . Banco::marcas($registros) . ') LIMIT 1',
            [$texto['texto_id'], ...$registros]
        ) !== null];
    }

    /**
     * Every card these parts ask for, whether or not the person belongs to
     * them yet: somebody becoming a volunteer has to see what is asked.
     *
     * @param ParteDaPlataforma[] $partes
     * @return list<array<string, mixed>> as in ler()
     */
    public function todos(int $pessoaId, string $programaId, array $partes): array
    {
        $codigos = array_unique(array_map(static fn(string $c) => explode('.', $c)[0], array_keys(self::campos($partes, $programaId))));
        return array_map(fn(string $c) => $this->montar($pessoaId, $programaId, $c, $partes), array_values(array_intersect(array_keys($this->cartoes), $codigos)));
    }

    /**
     * What is still missing, wrong or to be confirmed, in the fields these
     * parts require.
     *
     * @param ParteDaPlataforma[] $partes
     * @param array<string, string> $tambem fields that this once are required too, as "card.field" => why
     * @return list<array{cartao: string, campo: string, motivo: string, mensagem: string, porque: string}>
     */
    public function faltas(int $pessoaId, string $programaId, array $partes, array $tambem = []): array
    {
        $campos = array_filter(self::campos($partes, $programaId), static fn(array $c) => $c['obrigatorio']);
        foreach ($tambem as $campo => $porque) {
            $campos[$campo] = ['obrigatorio' => true, 'porque' => $porque];
        }
        $faltas = [];
        foreach ($this->cartoes as $codigo => $cartao) {
            if (preg_grep('/^' . $codigo . '\./', array_keys($campos)) === []) {
                continue;
            }
            foreach ($cartao->problemas($pessoaId, $programaId, $cartao->ler($pessoaId, $programaId)) as $campo => $p) {
                $porque = $campos[$codigo . '.' . explode('.', $campo)[0]]['porque'] ?? null;
                if ($porque !== null && $p['motivo'] !== Cartao::AVISO) {
                    $faltas[] = ['cartao' => $codigo, 'campo' => $campo, 'motivo' => $p['motivo'], 'mensagem' => $p['mensagem'], 'porque' => $porque];
                }
            }
        }
        return $faltas;
    }

    /**
     * salvar(), inside the transaction of whoever calls, with the person locked.
     *
     * @param ParteDaPlataforma[] $partes
     * @return array<string, mixed>
     */
    public function guardar(int $pessoaId, string $programaId, string $cartao, string $versao, #[\SensitiveParameter] array $dados, array $partes): array
    {
        $atual = $this->montar($pessoaId, $programaId, $cartao, $partes);
        if (!hash_equals($atual['versao'], $versao)) {
            throw new Recusado(Recusado::DESATUALIZADO, 'Estes dados mudaram em outro aparelho ou em outra aba. Confira como estão agora e salve de novo.');
        }
        foreach (array_keys(array_diff_key($dados, $atual['dados'])) as $estranho) {
            throw Entrada::erro((string) $estranho, 'Este campo não existe no seu perfil.');
        }
        $sugestoes = $this->registro->pessoa($pessoaId, Quem::pessoa(), function () use ($pessoaId, $programaId, $cartao, $dados): array {
            $sugestoes = $this->cartoes[$cartao]->salvar($pessoaId, $programaId, $dados);
            $this->pessoas->marcarAtualizada($pessoaId);
            return $sugestoes;
        });
        $novo = $this->montar($pessoaId, $programaId, $cartao, $partes);
        $faltando = [];
        foreach ($this->cartoes[$cartao]->problemas($pessoaId, $programaId, $this->cartoes[$cartao]->ler($pessoaId, $programaId)) as $campo => $p) {
            if (in_array($p['motivo'], [Cartao::FALTA, Cartao::CORRIGIR], true) && ($novo['campos'][explode('.', $campo)[0]]['obrigatorio'] ?? false)) {
                $faltando[$campo] = $p['mensagem'];
            }
        }
        return $faltando === [] ? $novo + ['sugestoes' => $sugestoes] : throw new RespostasInvalidas($faltando);
    }

    /** @param ParteDaPlataforma[] $partes */
    private function montar(int $pessoaId, string $programaId, string $codigo, array $partes): array
    {
        $campos = [];
        foreach (self::campos($partes, $programaId) as $nome => $campo) {
            [$doCartao, $so] = explode('.', $nome);
            $campos += $doCartao === $codigo ? [$so => $campo] : [];
        }
        $cartao = $this->cartoes[$codigo] ?? null;
        if ($cartao === null || $campos === []) {
            throw new Recusado(Recusado::NAO_EXISTE, 'Esta parte do perfil não existe.');
        }
        $tudo = $cartao->ler($pessoaId, $programaId);
        // Only the fields somebody asked for. Whoever is not a volunteer does not even see that there is a CPF.
        $dados = array_intersect_key($tudo, array_flip(array_merge(...array_values(array_intersect_key($cartao->campos(), $campos)))));
        $corrigir = [];
        foreach ($cartao->problemas($pessoaId, $programaId, $tudo) as $campo => $p) {
            $pedido = $campos[explode('.', $campo)[0]] ?? null;
            if ($pedido !== null && ($pedido['obrigatorio'] || $p['motivo'] !== Cartao::FALTA)) {
                $corrigir[$campo] = $p['mensagem'];
            }
        }
        return [
            'codigo' => $codigo, 'versao' => $this->versao($pessoaId, $codigo, $dados), 'vazio' => $cartao->vazio($tudo),
            'dados' => $dados + $cartao->opcoes($programaId), 'campos' => $campos, 'corrigir' => $corrigir,
        ];
    }

    /** Changes when the content does, and says nothing about it: without the person's own code it cannot be worked out. */
    private function versao(int $pessoaId, string $codigo, #[\SensitiveParameter] array $dados): string
    {
        $chave = (string) $this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$this->pessoas->sobrevivente($pessoaId)]);
        return substr(hash_hmac('sha256', json_encode([$codigo, $dados], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $chave), 0, 32);
    }

    /** @return ParteDaPlataforma[] the ones this person belongs to */
    private function partesDe(int $pessoaId, string $programaId): array
    {
        return array_values(array_filter($this->partes, static fn(ParteDaPlataforma $p) => $p->participa($pessoaId, $programaId)));
    }

    /** @return array<string, array{obrigatorio: bool, porque: string}> "card.field" => required if anybody needs it, with the reason of whoever does */
    private static function campos(array $partes, string $programaId): array
    {
        $campos = self::DE_TODOS;
        foreach ($partes as $parte) {
            foreach ($parte->campos($programaId) as $nome => $campo) {
                $campos[$nome] = isset($campos[$nome]) && $campos[$nome]['obrigatorio'] && !$campo['obrigatorio'] ? $campos[$nome] : $campo;
            }
        }
        return $campos;
    }
}
