<?php
declare(strict_types=1);

/**
 * The robots' accounts in the forum. robos.sh runs it inside the phpBB
 * container, as www-data:
 *
 *     php contas.php criar  < {"senha": "...", "contas": [{"nome": "robo-001", "email": "robo-001@robos.invalid"}]}
 *     php contas.php olhar     how many there are; changes nothing
 *     php contas.php apagar    deletes them
 *
 * It uses phpBB's own user_add() and user_delete(), so nothing is written in
 * the forum's tables behind its back. The page where people sign up is not
 * used for 300 accounts: on staging it asks for a picture to be read and
 * looks for the mail server of the address, and we do not switch that off.
 * The robots do go through the real page on the test stack.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
define('IN_PHPBB', true);
$phpbb_root_path = '/var/www/html/';
$phpEx = 'php';
require $phpbb_root_path . 'common.php';
require $phpbb_root_path . 'includes/functions_user.php';

const NOME = '/^robo-\d{3}$/D';
const DOMINIO = '@robos.invalid';

$recusar = static function (string $motivo): never {
    fwrite(STDERR, "Fórum: $motivo\n");
    exit(1);
};
$linhas = static function (string $sql) use ($db): array {
    $resultado = $db->sql_query($sql);
    $todas = $db->sql_fetchrowset($resultado);
    $db->sql_freeresult($resultado);
    return $todas;
};

// Asked here again, of this container: robos.sh asks the application's.
$dominio = ltrim((string) $config['cookie_domain'], '.');
if (!in_array($dominio, ['baja.local', 'bajasaebrasil.com.br'], true) || getenv('BAJA_AUTH_ALLOWED_DOMAIN_SUFFIX') !== ".$dominio") {
    $recusar('este não é o fórum do staging nem o da pilha de teste.');
}

/** @return array<int, string> id => name of every robot's account */
$robos = static function () use ($linhas, $recusar): array {
    $contas = $linhas('SELECT user_id, username, user_email, user_posts FROM ' . USERS_TABLE . " WHERE username_clean LIKE 'robo-%' OR user_email LIKE '%" . DOMINIO . "'");
    $nossas = [];
    foreach ($contas as $c) {
        [$nome, $email] = [preg_match(NOME, $c['username']) === 1, str_ends_with($c['user_email'], DOMINIO)];
        if ($nome !== $email) {
            $recusar('há uma conta com nome de robô e e-mail de outra pessoa, ou o contrário. Nada foi mudado.');
        }
        if ($nome) {
            // If one has a post, we are wrong about whose account it is.
            (int) $c['user_posts'] === 0 || $recusar('um robô tem mensagens no fórum, e robôs não escrevem lá. Nada foi mudado.');
            $nossas[(int) $c['user_id']] = $c['username'];
        }
    }
    return $nossas;
};

/**
 * Every table of the forum that says whose a row is.
 *
 * @param int[] $ids
 * @return array<string, array{total: int, robos: int}>
 */
$contar = static function (array $ids) use ($linhas): array {
    $em = $ids === [] ? '(0)' : '(' . implode(',', $ids) . ')';
    $tabelas = [];
    foreach ($linhas("SELECT TABLE_NAME AS tabela, COLUMN_NAME AS coluna FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ('user_id', 'session_user_id') ORDER BY TABLE_NAME") as $t) {
        [$n] = $linhas("SELECT COUNT(*) AS total, COALESCE(SUM({$t['coluna']} IN $em), 0) AS robos FROM {$t['tabela']}");
        $tabelas[$t['tabela']] = ['total' => (int) $n['total'], 'robos' => (int) $n['robos']];
    }
    return $tabelas;
};

$comando = $argv[1] ?? '';
if ($comando === 'criar') {
    $pedido = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    $robos() === [] || $recusar('já há contas de robôs, de uma execução anterior. Limpe antes.');
    strlen((string) $pedido['senha']) >= 20 || $recusar('a senha é curta demais.');
    foreach ($pedido['contas'] as $c) {
        preg_match(NOME, $c['nome']) === 1 && $c['email'] === $c['nome'] . DOMINIO || $recusar('uma das contas pedidas não é de robô.');
    }
    // The same password for all, made for this run and kept nowhere: worked out once, because it is slow on purpose.
    $senha = $phpbb_container->get('passwords.manager')->hash($pedido['senha']);
    [$grupo] = $linhas('SELECT group_id FROM ' . GROUPS_TABLE . " WHERE group_name = 'REGISTERED' AND group_type = " . GROUP_SPECIAL);
    foreach ($pedido['contas'] as $c) {
        $id = user_add(['username' => $c['nome'], 'user_password' => $senha, 'user_email' => $c['email'], 'group_id' => (int) $grupo['group_id'], 'user_type' => USER_NORMAL, 'user_allow_massemail' => 0]);
        $id === false && $recusar('o phpBB não aceitou uma das contas. Limpe e comece de novo.');
    }
    echo json_encode(['contas' => count($robos())]), "\n";
} elseif ($comando === 'olhar') {
    $ids = array_keys($robos());
    echo json_encode(['contas' => count($ids), 'tabelas' => $contar($ids)]), "\n";
} elseif ($comando === 'apagar') {
    $ids = array_keys($robos());
    $antes = $contar($ids);
    $ids === [] || user_delete('retain', $ids);
    $depois = $contar($ids);
    foreach ($depois as $tabela => $n) {
        $n['robos'] === 0 || $recusar("sobraram {$n['robos']} linhas de robôs em $tabela.");
        $antes[$tabela]['depois'] = $n['total'];
    }
    // People come and go in the forum all the time, so sessions change by themselves. Accounts and groups do not.
    foreach ([USERS_TABLE, USER_GROUP_TABLE] as $tabela) {
        $antes[$tabela]['depois'] === $antes[$tabela]['total'] - $antes[$tabela]['robos'] || $recusar("a conta não fechou em $tabela: confira se alguém criou uma conta agora mesmo.");
    }
    echo json_encode(['contas' => count($ids), 'tabelas' => $antes]), "\n";
} else {
    $recusar('use criar, olhar ou apagar.');
}
