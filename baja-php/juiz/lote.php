<?php

namespace Baja\Juiz;

use Baja\Certificado\Documento;
use Baja\Certificado\Funcao;
use Baja\Certificado\Insercao\Acesso;
use Baja\Certificado\Insercao\Csrf;
use Baja\Certificado\Insercao\Gravador;
use Baja\Certificado\Insercao\Lotes;
use Baja\Certificado\Insercao\Template;
use Baja\Certificado\Insercao\Texto;
use Baja\Certificado\Token;
use Baja\Model\EventoQuery;

/**
 * One batch: what it created, and the way to undo it.
 *
 * "Certificate rows are never deleted" protects certificates that have been
 * issued to people. A batch pasted in error two minutes ago is not that, and
 * leaving it in place makes the mistake permanent — the operator's only
 * alternative would be deleting rows by hand from a list they have to
 * reconstruct.
 *
 * So deletion exists, and is deliberately not comfortable. There is no
 * automatic rollback and no delete button next to the success message. It
 * lives on this page, behind a confirmation that names the event and the
 * count, so that the thing being destroyed is described before it is
 * destroyed.
 */

$usuario = Acesso::exigir();

const FORMULARIO = 'certificado-lote-apagar';

$id          = Texto::escalar($_GET['id'] ?? $_POST['id'] ?? '');
$apagado     = 0;
$erroCsrf    = false;
$semConfirmar = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Texto::escalar($_POST['acao'] ?? '') === 'apagar') {
    if (!Csrf::postValido(FORMULARIO)) {
        $erroCsrf = true;
    } elseif (Texto::escalar($_POST['confirmo'] ?? '') === '') {
        // The checkbox is `required`, which is a hint to a browser and nothing
        // to a request. The deliberate act has to be checked where it matters.
        $semConfirmar = true;
    } else {
        $apagado = Gravador::apagarLote($id);
    }
}

$linhas = Gravador::linhasDoLote($id);

// The CPFs typed in by hand on the review screen, over what was pasted
// (BAJAAPP-104). Read after a deletion, which takes them with the batch.
$correcoesCpf = Gravador::correcoesDoLote($id);
$autoresDasCorrecoes = Lotes::nomesDeUsuario(array_map(
    static fn ($correcao): int => (int) $correcao->getCriadoPor(),
    $correcoesCpf
));

$eventos = [];
foreach (EventoQuery::create()->find() as $evento) {
    $eventos[(string) $evento->getEventoId()] = html_entity_decode(
        (string) $evento->getNome(),
        ENT_QUOTES | ENT_HTML5,
        'UTF-8'
    );
}

$doLote = [];
foreach ($linhas as $linha) {
    $doLote[(string) $linha->getEventoId()] = true;
}

// Who created the batch: the rows' criado_por, named the way lotes.php names
// them for its author filter. More than one when several commits wrote rows
// into it, in first-commit order.
$autoresDoLote = $linhas === [] ? [] : Lotes::autoresDoLote($id);
$nomesDosAutores = Lotes::nomesDeUsuario(array_filter($autoresDoLote));

Template::printHeader('Lote de certificados', $usuario);

$e = fn(string $v): string => Template::e($v);
?>

<?php if ($erroCsrf): ?>
    <div class="alerta erro">
        A sessão do formulário expirou e nada foi apagado.
    </div>
<?php endif; ?>

<?php if ($semConfirmar): ?>
    <div class="alerta erro">
        Nada foi apagado: a confirmação não foi marcada.
    </div>
<?php endif; ?>

<?php if ($apagado > 0): ?>
    <div class="alerta ok">
        <strong><?= $apagado ?> certificado<?= $apagado === 1 ? '' : 's' ?>
        apagado<?= $apagado === 1 ? '' : 's' ?>.</strong>
        Os tokens desses certificados deixam de existir: quem tiver o endereço de
        verificação de algum deles vai receber a mesma página de "não encontrado"
        de um token inventado.
    </div>
<?php endif; ?>

<div class="card">
    <p class="muted" style="margin: 0 0 8px;"><a href="lotes.php">&larr; Todos os lotes</a></p>
    <h1>Lote de certificados</h1>

    <?php if (!Token::isWellFormed($id)): ?>
        <p>Identificador de lote inválido.</p>
        <p>
            <a class="btn" href="lotes.php">Ver todos os lotes</a>
            <a class="btn btn-secondary" href="certificados_lote.php">Inserção em lote</a>
        </p>
    <?php elseif ($linhas === []): ?>
        <p>
            Não há nenhum certificado no lote <code><?= $e($id) ?></code>.
            <?= $apagado > 0 ? 'Ele acabou de ser apagado.' : 'Ou ele nunca existiu, ou já foi apagado.' ?>
        </p>
        <p>
            <a class="btn" href="lotes.php">Ver todos os lotes</a>
            <a class="btn btn-secondary" href="certificados_lote.php">Inserção em lote</a>
        </p>
    <?php else: ?>
        <dl>
            <dt>Lote</dt>
            <dd><code><?= $e($id) ?></code></dd>

            <dt>Certificados</dt>
            <dd><?= count($linhas) ?></dd>

            <dt>Evento<?= count($doLote) === 1 ? '' : 's' ?></dt>
            <dd>
                <?php foreach (array_keys($doLote) as $codigo): ?>
                    <div><?= $e($codigo) ?> — <?= $e($eventos[$codigo] ?? '') ?></div>
                <?php endforeach; ?>
            </dd>

            <?php
            $criadoEm = $linhas[0]->getCriadoEm();
            if ($criadoEm !== null):
            ?>
                <dt>Criado em</dt>
                <dd>
                    <?= $e($criadoEm->format('d/m/Y H:i')) ?><?php if ($autoresDoLote !== []): ?>
                        por <?= $e(implode(', ', array_map(
                            static fn (?int $autor): string => Lotes::rotuloDeAutor($autor, $nomesDosAutores),
                            $autoresDoLote
                        ))) ?>
                    <?php endif; ?>
                </dd>
            <?php endif; ?>
        </dl>

        <?php /* One card per certificate below 760px, as on the search — see
                 .cartoes in Template. The two pages list the same shape of
                 data and should not behave differently on a phone. */ ?>
        <table class="cartoes" style="margin-top: 20px;">
            <thead>
                <tr><th>Nome</th><th>Função</th><th>Documento</th><th>Evento</th><th>Certificado</th></tr>
            </thead>
            <tbody>
                <?php foreach ($linhas as $linha):
                    $doc = (string) ($linha->getCpf() ?: $linha->getDocumentoEstrangeiro());
                ?>
                    <tr<?= $linha->getAnuladoEm() !== null ? ' style="background: #fbf3f3;"' : '' ?>>
                        <td class="cartao-titulo">
                            <?= $e((string) $linha->getNome()) ?>
                            <?php if ($linha->getAnuladoEm() !== null): ?>
                                <div style="font-size: 12px; color: var(--erro);">
                                    anulado em <?= $e($linha->getAnuladoEm()->format('d/m/Y')) ?><?php
                                        if ($linha->getAnuladoMotivo() !== null): ?> —
                                        <?= $e((string) $linha->getAnuladoMotivo()) ?><?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td data-rotulo="Função"><?= $e(Funcao::label((string) $linha->getFuncao())) ?></td>
                        <td data-rotulo="Documento">
                            <span class="doc-longo"><?= $e($doc) ?></span>
                            <span class="doc-curto"><?= $e(Documento::mascarar($doc)) ?></span>
                        </td>
                        <td data-rotulo="Evento"><?= $e((string) $linha->getEventoId()) ?></td>
                        <td data-rotulo="Certificado"><code><?= $e((string) $linha->getToken()) ?></code></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ($correcoesCpf !== []): ?>
            <h2 style="margin-top: 28px;">CPFs corrigidos na conferência</h2>
            <p class="muted">
                Documentos que chegaram na planilha com o CPF digitado errado e foram
                trocados pelo CPF certo antes de criar o lote. Os certificados guardam só
                o CPF corrigido; o valor colado fica registrado aqui.
            </p>
            <table class="cartoes">
                <thead>
                    <tr><th>Linhas da planilha</th><th>Colado como</th><th>CPF gravado</th><th>Corrigido por</th><th>Em</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($correcoesCpf as $correcao):
                        $autor = (int) $correcao->getCriadoPor();
                    ?>
                        <tr>
                            <td class="cartao-titulo"><?= $e(str_replace(',', ', ', (string) $correcao->getLinhas())) ?></td>
                            <td data-rotulo="Colado como">
                                <span class="doc-longo"><?= $e((string) $correcao->getDocumentoOriginal()) ?></span>
                                <span class="doc-curto"><?= $e(Documento::mascarar((string) $correcao->getDocumentoOriginal())) ?></span>
                            </td>
                            <td data-rotulo="CPF gravado">
                                <span class="doc-longo"><?= $e((string) $correcao->getCpfCorrigido()) ?></span>
                                <span class="doc-curto"><?= $e(Documento::mascarar((string) $correcao->getCpfCorrigido())) ?></span>
                            </td>
                            <td data-rotulo="Corrigido por"><?=
                                $e(Lotes::rotuloDeAutor($autor === 0 ? null : $autor, $autoresDasCorrecoes)) ?></td>
                            <td data-rotulo="Em"><?= $e($correcao->getCriadoEm() !== null ? $correcao->getCriadoEm()->format('d/m/Y H:i') : '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php if ($linhas !== []): ?>
<div class="card">
    <h2>Apagar este lote</h2>
    <p>
        Isto apaga <strong><?= count($linhas) ?>
        certificado<?= count($linhas) === 1 ? '' : 's' ?></strong>
        de <strong><?= $e(implode(', ', array_keys($doLote))) ?></strong>.
    </p>
    <p class="muted">
        Use isto para desfazer uma colagem que saiu errada, e só para isso. Se
        algum destes certificados já foi entregue a alguém, apagá-lo quebra o
        endereço de verificação impresso nele, e não há como recriá-lo com o
        mesmo token.
    </p>
    <?php
    // json_encode, not interpolation. The event codes come out of the
    // database, and $e() escapes an apostrophe to &#039; — which the HTML
    // parser turns back into ' before JavaScript ever sees the attribute, so
    // one event code with an apostrophe in it ends the string literal and
    // takes the confirmation with it. json_encode emits a JS string literal
    // with the quotes already escaped, and $e() then makes it an attribute.
    $confirmacao = json_encode(
        sprintf(
            'Apagar %d certificado(s) de %s?',
            count($linhas),
            implode(', ', array_keys($doLote))
        ),
        JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT
    );
    ?>
    <form method="post" action="lote.php"
          onsubmit="return confirm(<?= $e((string) $confirmacao) ?>);">
        <?= Csrf::campo(FORMULARIO) ?>
        <input type="hidden" name="id" value="<?= $e($id) ?>" />
        <input type="hidden" name="acao" value="apagar" />
        <label style="font-weight: normal; margin-bottom: 12px;">
            <input type="checkbox" name="confirmo" required />
            Entendi que <?= count($linhas) ?>
            certificado<?= count($linhas) === 1 ? '' : 's' ?>
            <?= count($linhas) === 1 ? 'será apagado' : 'serão apagados' ?>
            e que isso não pode ser desfeito.
        </label>
        <button type="submit" class="perigo">Apagar o lote</button>
    </form>
</div>
<?php endif; ?>

<?php Template::printFooter();
