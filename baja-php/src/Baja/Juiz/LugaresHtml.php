<?php
declare(strict_types=1);

namespace Baja\Juiz;

use Baja\Site\Html;

/**
 * The HTML of one row of the role page's place picker (BAJAAPP-116): the
 * program, the event and the provas/queues of one place set, as
 * Baja\Rbac\Picker\PlacePicker::rowView() describes them.
 *
 * Every level is always in the page, hidden when the role does not reach
 * it, and holds its place while it loads: the page's script
 * (js/papel-lugares.js) only fills these elements and never adds new ones
 * above the button, so nothing on the screen jumps by itself. The same
 * markup with the number "__N__" is the model the script copies for
 * "+ outro lugar".
 *
 * Without JavaScript every level is a plain select with a "continuar"
 * button that sends the form back to the page (no "act", so nothing is
 * given) to show the next level. The script removes those buttons.
 */
final class LugaresHtml
{
    /**
     * @param string $n the row's number in the form's field names, or "__N__" for the model
     * @param array $view from PlacePicker::rowView()
     * @param string $voltar the page's address without act=grant: where "continuar" sends the form
     */
    public static function linha(string $n, array $view, string $voltar, bool $removivel): string
    {
        $e = fn($s) => Html::e((string) $s);
        $campo = fn(string $nome) => 'linhas[' . $n . '][' . $nome . ']';
        $continuar = '<button type="submit" class="continuar" formaction="' . $e($voltar) . '" formnovalidate>continuar</button>';

        $html = '<div class="linha" data-linha="' . $e($n) . '">';
        $html .= '<input type="hidden" name="' . $e($campo('visto')) . '" value="' . $e($view['visto']) . '" data-campo="visto" />';
        $html .= '<input type="hidden" name="' . $e($campo('anteriores')) . '" value="' . ($view['evento']['mostrandoAnteriores'] ? '1' : '') . '" data-campo="anteriores" />';
        $html .= '<div class="linha-aviso" data-campo="aviso"' . ($view['aviso'] === null ? ' hidden' : '') . '>' . $e($view['aviso']) . '</div>';

        // The program.
        $html .= '<div class="nivel" data-nivel="programa"' . ($view['programa']['mostrar'] ? '' : ' hidden') . '>';
        $html .= self::escolha($campo('programa'), 'Programa', $view['programa']['opcoes'], $view['programa']['escolhido']);
        $html .= (count($view['programa']['opcoes']) > 1 ? $continuar : '') . '</div>';

        // The event, with a line under it for "mostrar eventos anteriores"
        // or a word on the list ("Escolha o programa."): one line of fixed
        // height, kept even when empty, so nothing moves.
        $evento = $view['evento'];
        $html .= '<div class="nivel" data-nivel="evento"' . ($evento['mostrar'] ? '' : ' hidden') . '>';
        $html .= self::escolha($campo('evento'), 'Evento', $evento['opcoes'], $evento['escolhido']);
        $html .= count($evento['opcoes']) > 1 ? $continuar : '';
        $html .= '<div class="evento-pe">';
        $html .= '<button type="submit" class="link" name="' . $e($campo('anteriores')) . '" value="1" formaction="' . $e($voltar) . '" formnovalidate data-campo="anteriores-botao"'
            . ($evento['anteriores'] && !$evento['mostrandoAnteriores'] ? '' : ' hidden') . '>mostrar eventos anteriores</button>';
        $html .= '<span class="aviso" data-campo="evento-aviso">' . $e($evento['aviso']) . '</span>';
        $html .= '</div></div>';

        // The provas and queues, in a box of fixed height.
        $itens = $view['itens'];
        $html .= '<div class="nivel" data-nivel="itens"' . ($itens['mostrar'] ? '' : ' hidden') . '>';
        $html .= '<div class="itens-caixa" data-campo="itens">' . self::itens($itens) . '</div>';
        // Without JavaScript: shows the summary and the end for what is ticked.
        $html .= $continuar . '</div>';

        $html .= '<button type="submit" class="link remover" name="remover_linha" value="' . $e($n) . '" formaction="' . $e($voltar) . '" formnovalidate'
            . ($removivel ? '' : ' hidden') . '>remover este lugar</button>';
        return $html . '</div>';
    }

    /**
     * The inside of the provas box: "o evento inteiro", the provas with
     * "marcar todas", the queues. Also written by the page's script, from
     * the same view (keep the two alike).
     */
    public static function itens(array $itens): string
    {
        $e = fn($s) => Html::e((string) $s);
        $caixa = fn(array $item, string $extra = '') => '<label><input type="checkbox" name="nodes[]" value="' . $e($item['valor']) . '"'
            . ($item['marcado'] ? ' checked' : '') . $extra . ' /> ' . $e($item['rotulo']) . '</label>';

        $html = '';
        if ($itens['inteiro'] !== null) {
            $html .= '<div class="inteiro">' . $caixa($itens['inteiro'], ' data-inteiro') . '</div>';
        }
        foreach (['provas' => 'Provas', 'filas' => 'Filas'] as $grupo => $titulo) {
            if ($itens[$grupo] === []) {
                continue;
            }
            $html .= '<div class="grupo" data-grupo="' . $grupo . '"><div class="grupo-titulo">' . $titulo
                . ' <button type="button" class="link" data-marcar-todas hidden>marcar todas</button></div>';
            foreach ($itens[$grupo] as $item) {
                $html .= $caixa($item);
            }
            $html .= '</div>';
        }
        $aviso = $itens['aviso'] ?? null;
        if ($html === '' && $aviso === null) {
            $aviso = 'Escolha o evento.';
        }
        if ($aviso !== null) {
            $html .= '<span class="aviso">' . $e($aviso) . '</span>';
        }
        return $html;
    }

    /** A program's name without the spaces that indent it under the one above. */
    public static function semRecuo(string $rotulo): string
    {
        return (string) preg_replace('/^[\s\x{00A0}]+/u', '', $rotulo);
    }

    /**
     * A select, or its only option as text (the select stays in the form,
     * hidden, so the choice is still sent).
     *
     * @param array<int, array{valor: string, rotulo: string}> $opcoes
     */
    private static function escolha(string $nome, string $rotulo, array $opcoes, ?string $escolhido): string
    {
        $e = fn($s) => Html::e((string) $s);
        $unico = count($opcoes) === 1;
        $html = '<select name="' . $e($nome) . '" aria-label="' . $e($rotulo) . '"' . ($unico ? ' hidden' : '') . '>';
        if (!$unico) {
            $html .= '<option value="">— escolher ' . mb_strtolower($rotulo) . ' —</option>';
        }
        foreach ($opcoes as $opcao) {
            $html .= '<option value="' . $e($opcao['valor']) . '"' . ($opcao['valor'] === $escolhido ? ' selected' : '') . '>' . $e($opcao['rotulo']) . '</option>';
        }
        $html .= '</select>';
        $html .= '<span class="unico"' . ($unico ? '' : ' hidden') . '>' . ($unico ? $e(self::semRecuo($opcoes[0]['rotulo'])) : '') . '</span>';
        return $html;
    }
}
