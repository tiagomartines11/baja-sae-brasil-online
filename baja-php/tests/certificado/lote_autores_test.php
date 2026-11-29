<?php
/**
 * juiz/lote.php says who created a batch: "Criado em 28/11/2026 14:03 por
 * fulano" (BAJAAPP-104, addendum 1).
 *
 * Before this the page said when, but not who. Who is already stored on
 * every certificate row (participantes.criado_por, a user id); these tests
 * check the page turns those ids into names the way the batch list
 * (lotes.php) does, in the three situations the brief names:
 *
 * - one author: the normal case;
 * - two authors: the rows of one batch can carry two ids, because a later
 *   commit that updates a row restamps it. Both are listed, the one who
 *   committed first, first;
 * - a deleted user: the page must still say something ("usuário #id", or
 *   "usuário removido" when the database already blanked the id), never an
 *   empty cell or an error.
 */

use Baja\Certificado\Insercao\Lotes;
use Baja\Certificado\Token;
use Baja\Model\EventoQuery;
use Baja\Model\Map\ParticipanteTableMap;
use Baja\Model\Participante;
use Baja\Model\ParticipanteQuery;
use Baja\Model\User;
use Baja\Model\UserQuery;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;

T::group('lote_autores');

// Without a database there is still the naming rule itself to check.
T::same('fulano', Lotes::rotuloDeAutor(7, [7 => 'fulano']), 'a user is shown by username');
T::same('usuário #7', Lotes::rotuloDeAutor(7, []), 'an id with no user row is shown as "usuário #id"');
T::same('usuário removido', Lotes::rotuloDeAutor(null, []), 'a blanked id still says somebody made it');

if (!test_db_available()) {
    T::skip('batch author tests', 'BAJA_TEST_DB is not 1');
    return;
}

$evento = EventoQuery::create()->findOne();
if (!$evento) {
    T::skip('batch author tests', 'no events');
    return;
}

$prefix  = 'ZZFixtureAutores';
$cleanup = static function () use ($prefix): void {
    ParticipanteQuery::create()->filterByNome($prefix . '%', Criteria::LIKE)->delete();
    UserQuery::create()->filterByUsername($prefix . '%', Criteria::LIKE)->delete();
};
$cleanup();

/** A fixture user of its own, so a test can delete it. */
$usuario = static function (string $nome) use ($prefix): int {
    $user = new User();
    $user->setUsername($prefix . $nome);
    $user->setPermissions(['index']);
    $user->save();

    return (int) $user->getUserId();
};

/** One certificate row in batch $lote, written by $autor at $quando. */
$linha = static function (string $lote, int $autor, string $quando, string $nome) use ($prefix, $evento): void {
    $p = new Participante();
    $p->setNome($prefix . ' ' . $nome);
    $p->setFuncao('juiz');
    $p->setEventoId($evento->getEventoId());
    $p->setCpf(null);
    $p->setDocumentoEstrangeiro('AB' . random_int(100000, 999999));
    $p->setLoteId($lote);
    $p->setCriadoPor($autor);
    $p->setCriadoEm(new DateTimeImmutable($quando));
    $p->save();
};

/** What lote.php shows on the "Criado em" line, as plain text. */
$criadoEm = static function (string $lote): string {
    $html = render_juiz_page('juiz/lote.php', test_certificados_user_id(), ['id' => $lote])['html'];
    if (preg_match('#<dt>Criado em</dt>\s*<dd>(.*?)</dd>#s', $html, $m) !== 1) {
        return '';
    }

    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1]))));
};

// --- one author ---------------------------------------------------------------

$ana = $usuario('Ana');
$loteUm = Token::generate();
$linha($loteUm, $ana, '2026-11-20 10:00:00', 'Primeiro Testeson');
$linha($loteUm, $ana, '2026-11-20 10:00:00', 'Segundo Testeson');

T::same([$ana], Lotes::autoresDoLote($loteUm), 'a batch made by one person has one author');
T::same('20/11/2026 10:00 por ' . $prefix . 'Ana', $criadoEm($loteUm), 'and the page says "por" and their name');

// --- two authors, in the order they first committed --------------------------
//
// Bruno's row is the earlier one, so he comes first even though Ana's
// account was created first (and so has the lower id).

$bruno = $usuario('Bruno');
$loteDois = Token::generate();
$linha($loteDois, $ana,   '2026-11-21 15:30:00', 'Terceiro Testeson');
$linha($loteDois, $bruno, '2026-11-21 09:00:00', 'Quarto Testeson');
$linha($loteDois, $ana,   '2026-11-21 16:00:00', 'Quinto Testeson');

T::same([$bruno, $ana], Lotes::autoresDoLote($loteDois), 'two authors, the first to commit first');
T::ok('the page lists both', str_contains($criadoEm($loteDois), 'por ' . $prefix . 'Bruno, ' . $prefix . 'Ana'));

// --- a deleted user -------------------------------------------------------------
//
// Two ways this shows up. Normally deleting a user blanks criado_por on
// their rows (the foreign key is ON DELETE SET NULL), and the page says
// "usuário removido". On a database where that rule was bypassed (a restore
// with foreign key checks off) the row can keep an id with no user behind
// it, and the page says "usuário #id". Neither is an empty cell or an error.

$carla = $usuario('Carla');
$loteTres = Token::generate();
$linha($loteTres, $carla, '2026-11-22 08:00:00', 'Sexto Testeson');
UserQuery::create()->filterByUserId($carla)->delete();

T::same([null], Lotes::autoresDoLote($loteTres), 'a deleted account leaves no id behind');
T::same('22/11/2026 08:00 por usuário removido', $criadoEm($loteTres), 'and the page still says somebody made the batch');

$loteQuatro = Token::generate();
$linha($loteQuatro, $ana, '2026-11-23 08:00:00', 'Setimo Testeson');
$idInexistente = 2147480000;
$con = Propel::getWriteConnection(ParticipanteTableMap::DATABASE_NAME);
$con->exec('SET FOREIGN_KEY_CHECKS = 0');
$con->prepare('UPDATE participantes SET criado_por = ? WHERE lote_id = ?')->execute([$idInexistente, $loteQuatro]);
$con->exec('SET FOREIGN_KEY_CHECKS = 1');

T::same([$idInexistente], Lotes::autoresDoLote($loteQuatro), 'an id with no user row is returned as it is');
T::same('23/11/2026 08:00 por usuário #' . $idInexistente, $criadoEm($loteQuatro), 'and shown as "usuário #id"');

$cleanup();
