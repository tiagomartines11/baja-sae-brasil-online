<?php

namespace Baja\Certificado\Insercao;

use Baja\Certificado\Documento;

/**
 * A document number on a staff page: masked until somebody asks to see it
 * (BAJAAPP-104, addendum 4).
 *
 * The same on every screen size. These pages used to print the number twice
 * and let the viewport pick, full on a desktop and masked on a phone, which
 * left a phone with no way to read the whole number at all — and staff need
 * it to fix a name on every certificate of a person. Now it is masked by
 * default everywhere (the last three characters show, enough to tell one row
 * from the next), and a tap on it ("mostrar") reveals it, with a button to
 * copy it.
 *
 * The reveal is a <details> element, so it works with JavaScript turned off.
 * The copy button needs JavaScript (the clipboard API), so it is rendered
 * hidden and the script printed at the end of the page shows it; without
 * JavaScript it never appears, rather than appearing and doing nothing.
 *
 * Not a privacy control — the pages need the `certificados` permission and
 * the number is one tap away — but a screen in a public place is read by
 * more people than the person holding it.
 */
final class DocumentoMascarado
{
    /** Whether a page used one, so the footer prints the script only then. */
    private static bool $usado = false;

    /** The markup for one document number. */
    public static function html(string $documento): string
    {
        $mascarado = Documento::mascarar($documento);

        // Too short to have anything masked: there is nothing to reveal.
        if ($mascarado === $documento) {
            return '<span class="doc">' . Template::e($documento) . '</span>';
        }

        self::$usado = true;

        return '<details class="doc">'
            . '<summary><span class="doc-mascarado">' . Template::e($mascarado) . '</span>'
            . ' <span class="doc-mostrar">mostrar</span></summary>'
            . '<span class="doc-completo">' . Template::e($documento) . '</span>'
            . ' <button type="button" class="doc-copiar" data-copiar="' . Template::e($documento) . '" hidden>copiar</button>'
            . '</details>';
    }

    /**
     * The copy buttons' behaviour: shown only where the browser can copy,
     * "copiado" for a moment after a click. Nothing is sent anywhere.
     */
    public static function imprimirScript(): void
    {
        if (!self::$usado) {
            return;
        }
        ?>
<script>
(function () {
    if (!navigator.clipboard || !navigator.clipboard.writeText) { return; }
    document.querySelectorAll('.doc-copiar').forEach(function (botao) {
        botao.hidden = false;
        botao.addEventListener('click', function () {
            navigator.clipboard.writeText(botao.getAttribute('data-copiar')).then(function () {
                botao.textContent = 'copiado';
                setTimeout(function () { botao.textContent = 'copiar'; }, 1500);
            });
        });
    });
})();
</script>
        <?php
    }
}
