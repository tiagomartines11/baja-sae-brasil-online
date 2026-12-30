<?php
/**
 * Who may open the certificate staff pages, and the actions BAJAAPP-104
 * added to them (BAJAAPP-115).
 *
 * The situation: BAJAAPP-104 was written on develop, before the RBAC
 * switch-over reached it. It added actions to the staff pages: filling a
 * name from a participant's report (certificados_nome.php?requerimento=),
 * correcting a mistyped CPF on the batch review, "Baixar linhas com erro",
 * and more on lote.php, certificados_requerimentos.php and
 * certificados_busca.php. After merging develop into the RBAC branch, every
 * one of those must be behind the same door as the rest of the pages:
 * certificado.manage on EVERY top-level program (Acesso::exigir).
 *
 * What could go wrong: an action that runs before the door, or a door that
 * accepts a narrower grant (one event, one program). So each request below
 * is sent by three users who must be refused, and the pages are opened by
 * one who must get in.
 */

use Baja\Tests\Support\LegacyGrants;
use Propel\Runtime\Propel;

T::group('acesso_paginas');

if (!test_db_available()) {
    T::skip('certificate page access', 'BAJA_TEST_DB is not 1');
    return;
}

$conexao = Propel::getWriteConnection('resultados');

/**
 * A test user with exactly the grants given here: [role code, scope type,
 * scope id] each, written straight to user_role as a migration would (no
 * end, no granter). Any grant they had before is removed first.
 */
$usuarioCom = static function (string $username, array $grants) use ($conexao): int {
    $user = \Baja\Model\UserQuery::create()->findOneByUsername($username) ?? new \Baja\Model\User();
    $user->setUsername($username);
    $user->setPermissions(['index']);
    $user->save();
    $user->setForumUserId(800000 + (int) $user->getUserId())->save(); // a made-up forum account
    LegacyGrants::removeForUsers($conexao, $username);
    $insert = $conexao->prepare(
        "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_by, granted_at, valid_until)
         SELECT ?, role_id, ?, ?, NULL, NOW(), NULL FROM role WHERE code = ?"
    );
    foreach ($grants as [$role, $tipo, $id]) {
        $insert->execute([(int) $user->getUserId(), $tipo, $id, $role]);
    }
    return (int) $user->getUserId();
};

// Somebody logged in with no grant at all.
$semNada = $usuarioCom('ZZFixturePaginaSemNada', []);
// The manager of one whole event: a lot of power, but over one event only,
// and certificates are issued across events.
$gestorDeEvento = $usuarioCom('ZZFixturePaginaEvento', [['event_manager', 'evento', '26BR']]);
// The certificate role, but on one program (Baja) and not the others. The
// pages take any event of any program, so this is not enough either.
$certificadosSoNoBaja = $usuarioCom('ZZFixturePaginaUmPrograma', [['certificate_manager', 'programa', 'BAJA']]);

// Each request the three must be refused. The POSTs carry no form token on
// purpose: the door is checked before the token, so a refused user never
// reaches the code that reads the form.
$pedidos = [
    'the name form filled from a report'   => ['juiz/certificados_nome.php', ['requerimento' => str_repeat('a', 32)], []],
    'the batch review with a CPF correction' => ['juiz/certificados_lote.php', [], ['etapa' => 'revisar', 'colado' => "a\tb", 'corrigir_cpf' => [1 => '00000000000']]],
    '"Baixar linhas com erro"'             => ['juiz/certificados_lote.php', [], ['etapa' => 'baixar_pendencias', 'colado' => "a\tb"]],
    'one batch'                            => ['juiz/lote.php', ['id' => str_repeat('b', 32)], []],
    'the list of batches'                  => ['juiz/lotes.php', [], []],
    'the reports'                          => ['juiz/certificados_requerimentos.php', [], []],
    'one report'                           => ['juiz/certificados_requerimentos.php', ['id' => str_repeat('c', 32)], []],
    'the search'                           => ['juiz/certificados_busca.php', [], []],
    'the single certificate form'          => ['juiz/certificados.php', [], []],
];

foreach ([
    'with no grant' => $semNada,
    'as the manager of one event' => $gestorDeEvento,
    'as certificate manager of one program only' => $certificadosSoNoBaja,
] as $quem => $usuario) {
    foreach ($pedidos as $oQue => [$pagina, $get, $post]) {
        $resposta = render_juiz_page($pagina, $usuario, $get, $post);
        T::same(403, $resposta['status'], "{$oQue} is refused {$quem}");
    }
}

// The refusal page tells the one-program manager what is missing (they see
// the "Certificados" link on the start page, Acesso::mostrarLink, so a bare
// "no access" would puzzle them). The others get the plain refusal.
$paraUmPrograma = render_juiz_page('juiz/certificados.php', $certificadosSoNoBaja)['html'];
T::ok('the one-program manager is told which programs are missing', str_contains($paraUmPrograma, 'id="programas-que-faltam"'));
T::ok('and Baja, which they have, is not among them', !preg_match('#id="programas-que-faltam">[^<]*Baja SAE BRASIL#', $paraUmPrograma));
T::ok('the event manager is not told about programs', !str_contains(render_juiz_page('juiz/certificados.php', $gestorDeEvento)['html'], 'programas-que-faltam'));

// And the person the pages are for, certificate manager on every program
// (what the legacy `certificados` code became), gets in.
$gestorDeCertificados = test_certificados_user_id();
foreach (['juiz/certificados.php', 'juiz/certificados_lote.php', 'juiz/lotes.php', 'juiz/certificados_requerimentos.php', 'juiz/certificados_busca.php'] as $pagina) {
    T::same(200, render_juiz_page($pagina, $gestorDeCertificados)['status'], "{$pagina} opens for the certificate manager of every program");
}

LegacyGrants::removeForUsers($conexao, 'ZZFixturePagina%');
\Baja\Model\UserQuery::create()->filterByUsername(['ZZFixturePaginaSemNada', 'ZZFixturePaginaEvento', 'ZZFixturePaginaUmPrograma'])->delete();
