<?php
declare(strict_types=1);

namespace Baja\Voluntario\Selecao;

use Baja\Formula\Syntax\FormulaSyntaxError;
use Baja\Voluntario\Datas;
use Baja\Voluntario\Historico;

/**
 * What the rules of a round may say (BAJAAPP-119), and checking them when
 * they are saved. docs/voluntarios.md explains each block with an example.
 *
 *     elegibilidade    who may take part. All of them must hold
 *     reserva_novatos  % of the limit of people kept for newcomers
 *     prioridades      in order. A person goes with the first that fits them
 *     desempates       in order, among people of the same priority. After them, a draw
 *     ajustes          what the facts and the selection need to know
 */
final class DefinicaoRegras
{
    private const TEXTO_PUBLICO = 500;
    private const FORMULA = 500;
    private const NOME = 80;

    /** @var array<string, string> */
    private array $erros = [];

    /**
     * @param array<string, array{0: string, 1: string, 2: string}> $fatos see Fatos::todos()
     * @param string[] $dias of the round
     */
    private function __construct(private array $fatos, private array $dias, private Condicoes $condicoes)
    {
    }

    /**
     * @return array the same definition with every key there, in a fixed order
     * @throws RegrasInvalidas
     */
    public static function conferir(array $d, array $fatos, array $dias): array
    {
        $eu = new self($fatos, $dias, new Condicoes(0));
        $limpa = [
            'elegibilidade' => $eu->blocos($d, 'elegibilidade', $eu->elegibilidade(...)),
            'reserva_novatos' => $eu->inteiro($d['reserva_novatos'] ?? 0, 0, 100, 'reserva_novatos', 'A reserva para novatos é uma porcentagem, de 0 a 100.'),
            'prioridades' => $eu->blocos($d, 'prioridades', $eu->prioridade(...)),
            'desempates' => $eu->blocos($d, 'desempates', $eu->desempate(...)),
            'ajustes' => $eu->ajustes($d['ajustes'] ?? []),
        ];
        $eu->sobra($d, array_keys($limpa), 'regras');
        foreach (['encaixe', 'pedido_do_chefe', 'ficou_de_fora'] as $tipo) {
            if (count(array_keys(array_column($limpa['desempates'], 'tipo'), $tipo, true)) > 1) {
                $eu->erros['desempates'] = "O desempate \"$tipo\" só pode aparecer uma vez.";
            }
        }
        if ($eu->erros !== []) {
            throw new RegrasInvalidas($eu->erros);
        }
        return $limpa;
    }

    /** How a rule of "elegibilidade" is called in a reason. */
    public static function nome(array $regra): string
    {
        return $regra['tipo'] === 'formado_ha' ? "formado há pelo menos {$regra['anos']} ano(s)" : $regra['nome'];
    }

    /** @return list<array> */
    private function blocos(array $d, string $qual, callable $conferir): array
    {
        $blocos = $d[$qual] ?? [];
        if (!is_array($blocos) || !array_is_list($blocos) || count($blocos) > 20) {
            $this->erros[$qual] = "\"$qual\" é uma lista com até 20 blocos.";
            return [];
        }
        $limpos = [];
        foreach ($blocos as $i => $b) {
            $onde = $qual . '.' . ($i + 1);
            if (is_array($b)) {
                $limpos[] = $conferir($b, $onde);
            } else {
                $this->erros[$onde] = "$onde: esperava um bloco.";
            }
        }
        return $limpos;
    }

    private function elegibilidade(array $b, string $onde): array
    {
        $publico = $b['texto_publico'] ?? null;
        $publico = is_string($publico) && trim($publico) !== '' ? trim($publico) : null;
        if (isset($b['texto_publico']) && (!is_string($b['texto_publico']) || mb_strlen((string) $publico) > self::TEXTO_PUBLICO)) {
            $this->erros[$onde] = "$onde: o texto público tem até " . self::TEXTO_PUBLICO . ' caracteres.';
        }
        if (($b['tipo'] ?? null) === 'formado_ha') {
            $this->sobra($b, ['tipo', 'anos', 'texto_publico'], $onde);
            return ['tipo' => 'formado_ha', 'anos' => $this->inteiro($b['anos'] ?? null, 1, 50, $onde, "$onde: diga há quantos anos, de 1 a 50."), 'texto_publico' => $publico];
        }
        if (($b['tipo'] ?? null) !== 'formula') {
            $this->erros[$onde] = "$onde: o tipo é \"formado_ha\" ou \"formula\".";
            return ['tipo' => ''];
        }
        $this->sobra($b, ['tipo', 'nome', 'formula', 'texto_publico'], $onde);
        return ['tipo' => 'formula', 'nome' => $this->nomeDe($b, $onde), 'formula' => $this->formula($b, $onde), 'texto_publico' => $publico];
    }

    private function prioridade(array $b, string $onde): array
    {
        $this->sobra($b, ['nome', 'formula'], $onde);
        return ['nome' => $this->nomeDe($b, $onde), 'formula' => $this->formula($b, $onde)];
    }

    private function desempate(array $b, string $onde): array
    {
        $tipo = $b['tipo'] ?? null;
        switch ($tipo) {
            case 'encaixe':
            case 'ficou_de_fora':
                $this->sobra($b, ['tipo'], $onde);
                return ['tipo' => $tipo];
            case 'pedido_do_chefe':
                $this->sobra($b, ['tipo', 'limite'], $onde);
                return ['tipo' => $tipo, 'limite' => $this->inteiro($b['limite'] ?? null, 1, 500, $onde, "$onde: diga quantos pedidos de chefes podem valer nesta rodada.")];
            case 'formula':
                $this->sobra($b, ['tipo', 'nome', 'formula'], $onde);
                return ['tipo' => $tipo, 'nome' => $this->nomeDe($b, $onde), 'formula' => $this->formula($b, $onde, numero: true)];
        }
        $this->erros[$onde] = "$onde: o tipo é \"encaixe\", \"pedido_do_chefe\", \"ficou_de_fora\" ou \"formula\". O sorteio vem sempre no fim, sem bloco.";
        return ['tipo' => ''];
    }

    private function ajustes(mixed $a): array
    {
        if (!is_array($a)) {
            $this->erros['ajustes'] = '"ajustes" precisa ser um objeto.';
            return [];
        }
        $this->sobra($a, ['rodada_anterior', 'rodadas_de_relatorio', 'dias_escassos', 'dias_minimos', 'certeza'], 'ajustes');
        $rodada = static fn(mixed $r) => is_string($r) && preg_match('~^[^/\s]+/[^/\s]+$~', $r) === 1;
        if (isset($a['rodada_anterior']) && !$rodada($a['rodada_anterior'])) {
            $this->erros['ajustes.rodada_anterior'] = 'A rodada anterior é escrita "campanha/rodada".';
        }
        if (isset($a['rodadas_de_relatorio']) && (!is_array($a['rodadas_de_relatorio']) || array_filter($a['rodadas_de_relatorio'], static fn(mixed $r) => !$rodada($r)) !== [])) {
            $this->erros['ajustes.rodadas_de_relatorio'] = 'As rodadas de relatórios são uma lista de "campanha/rodada".';
        }
        $escassos = $a['dias_escassos'] ?? [];
        if (!is_array($escassos) || array_filter($escassos, fn(mixed $d) => !is_string($d) || !Datas::valida($d) || !in_array($d, $this->dias, true)) !== []) {
            $this->erros['ajustes.dias_escassos'] = 'Os dias escassos são dias desta rodada, AAAA-MM-DD.';
        }
        $certeza = $a['certeza'] ?? [Historico::ALOCADO, Historico::CONFIRMADO];
        if (!is_array($certeza) || $certeza === [] || array_diff($certeza, Historico::CERTEZAS) !== []) {
            $this->erros['ajustes.certeza'] = 'Diga quais níveis de certeza do histórico valem: ' . implode(', ', Historico::CERTEZAS) . '.';
        }
        return [
            'rodada_anterior' => $a['rodada_anterior'] ?? null, 'rodadas_de_relatorio' => $a['rodadas_de_relatorio'] ?? null, 'dias_escassos' => is_array($escassos) ? array_values($escassos) : [],
            'dias_minimos' => $this->inteiro($a['dias_minimos'] ?? 1, 1, max(1, count($this->dias)), 'ajustes.dias_minimos', 'O mínimo de dias vai de 1 até os dias da rodada.'),
            'certeza' => is_array($certeza) ? array_values(array_unique($certeza, SORT_REGULAR)) : [],
        ];
    }

    private function nomeDe(array $b, string $onde): string
    {
        $nome = is_string($b['nome'] ?? null) ? trim($b['nome']) : '';
        if ($nome === '' || mb_strlen($nome) > self::NOME) {
            $this->erros[$onde] ??= "$onde: dê um nome, com até " . self::NOME . ' caracteres.';
        }
        return $nome;
    }

    private function formula(array $b, string $onde, bool $numero = false): string
    {
        $formula = is_string($b['formula'] ?? null) ? trim($b['formula']) : '';
        $erro = match (true) {
            $formula === '' || mb_strlen($formula) > self::FORMULA => 'escreva a fórmula, com até ' . self::FORMULA . ' caracteres.',
            default => $this->problema($formula, $numero),
        };
        if ($erro !== null) {
            $this->erros[$onde] ??= "$onde: $erro";
        }
        return $formula;
    }

    /** Reads the formula and tries it on somebody made up: a mistake shows now, and not in the middle of a selection. */
    private function problema(string $formula, bool $numero): ?string
    {
        try {
            $usa = Condicoes::usa($formula);
        } catch (FormulaSyntaxError) {
            return 'não entendi a fórmula. Use só fatos, números, textos entre aspas, comparações e funções como max() e min().';
        }
        $estranhos = array_diff($usa, array_keys($this->fatos));
        if ($estranhos !== []) {
            return 'não conheço o fato $' . implode(', $', $estranhos) . '.';
        }
        if ($usa === []) {
            return 'a fórmula não usa nenhum fato, então daria o mesmo para todos.';
        }
        $alguem = array_map(static fn(array $f) => $f[1] === 'texto' ? 'exemplo' : 1, $this->fatos);
        $valor = $numero ? $this->condicoes->numero($formula, $alguem) : $this->condicoes->sim($formula, $alguem);
        return $valor === null ? 'a fórmula não deu um valor ao ser testada com dados de exemplo.' : null;
    }

    private function inteiro(mixed $valor, int $menor, int $maior, string $onde, string $erro): int
    {
        if (!is_int($valor) || $valor < $menor || $valor > $maior) {
            $this->erros[$onde] ??= $erro;
            return $menor;
        }
        return $valor;
    }

    /** @param string[] $conhecidas */
    private function sobra(array $b, array $conhecidas, string $onde): void
    {
        $estranhas = array_diff(array_keys($b), $conhecidas);
        if ($estranhas !== []) {
            $this->erros[$onde] ??= "$onde: não conheço " . implode(', ', $estranhas) . '.';
        }
    }
}
