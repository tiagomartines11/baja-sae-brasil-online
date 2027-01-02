<?php
declare(strict_types=1);

/**
 * The made-up volunteers of the browser tests (baja-web/tests/browser/
 * voluntarios*.spec.ts). stack.sh runs it inside the baja-app container:
 *
 *     php seed-volunteers.php           starts again from nothing, and fills in
 *     php seed-volunteers.php --clear   only empties: what `stack.sh php` needs
 *
 * IT DELETES EVERY VOLUNTEER IN THE DATABASE. So it refuses to run anywhere
 * but in the test stack, which docker-compose.override.yml marks with
 * BAJA_APP_STACK=1.
 *
 * It prints, as JSON, what the tests cannot know by themselves: the secrets of
 * the links "sent by e-mail", the days of the event and the made-up CPFs.
 *
 * Each person exists twice, for the phone and for the computer, because the
 * tests of both run at the same time. Nobody here is real.
 */

use Baja\Model\UserQuery;
use Baja\Pessoa\Banco;
use Baja\Tests\Support\WritableTestDatabase;
use Baja\Voluntario\Alocacao\{Lugar, Mudanca};
use Baja\Voluntario\CadastroBase;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Formulario\Formularios;
use Baja\Voluntario\Servicos;

// stack.sh keeps what is printed here in a file, as JSON. An error has to go
// the other way, to the screen, or nobody reads why it stopped.
ini_set('display_errors', 'stderr');
if (PHP_SAPI !== 'cli' || getenv('BAJA_APP_STACK') !== '1') {
    fwrite(STDERR, "Only for the test stack (stack.sh).\n");
    exit(2);
}
require '/var/www/html/vendor/autoload.php';
date_default_timezone_set('America/Sao_Paulo');
if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
    fwrite(STDERR, $why . "\n");
    exit(2);
}

const PROGRAM = 'BAJA';
const EVENT = 'teste-aberto';
const CLOSED = 'teste-encerrado';
/** The same event as EVENT, for people without a finished degree. EVENT is for people with one. */
const COMISSARIOS = 'teste-comissarios';
/** An event whose volunteers were told what they do, and on which days. */
const WORKING = 'teste-atividades';
/** Forum accounts from this number on are ours. */
const FIRST_ACCOUNT = 900000;

$db = new Banco(WritableTestDatabase::propel());

// ---- Empty -----------------------------------------------------------------

$db->executar('SET FOREIGN_KEY_CHECKS = 0');
foreach ($db->coluna(
    "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'baja_resultados'
     AND (TABLE_NAME LIKE 'voluntario\\_%' OR TABLE_NAME LIKE 'pessoa%' OR TABLE_NAME IN ('atividade_catalogo', 'cargo', 'comite', 'comite_funcao', 'tipo_credencial', 'tipo_vinculo', 'area_atuacao'))"
) as $table) {
    $db->executar("TRUNCATE TABLE `$table`");
}
$db->executar('SET FOREIGN_KEY_CHECKS = 1');
foreach (['phpbb_users', 'phpbb_user_group', 'phpbb_sessions'] as $table) {
    $db->executar("DELETE FROM phpbb_baja.$table WHERE " . ($table === 'phpbb_sessions' ? 'session_user_id' : 'user_id') . ' >= ?', [FIRST_ACCOUNT]);
}
// HR's people of a run before, with their roles.
$db->executar("DELETE FROM user_role WHERE user_id IN (SELECT user_id FROM user WHERE username LIKE 'vol-%')");
$db->executar("DELETE FROM user WHERE username LIKE 'vol-%'");
// The made-up event of the site, of seed-judges.php.
$db->executar("DELETE FROM prova WHERE evento_id = '99ZT'");
$db->executar("DELETE FROM evento WHERE evento_id = '99ZT'");
// The counts of "too many requests" last an hour, and every test comes from the
// same address: a third run within the hour would be refused.
$redis = new Redis();
$redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'));
foreach ($redis->keys('rate_limit:*') as $key) {
    $redis->del($key);
}
if (in_array('--clear', $argv, true)) {
    exit(0);
}

// ---- The event, open since yesterday ---------------------------------------

$s = new Servicos($db, new Baja\Rbac\SystemClock());
$day = static fn(string $when): string => (new DateTimeImmutable($when))->format('Y-m-d');
$firstDay = $day('+60 days');
$lastDay = $day('+62 days');

$example = static fn(string $file): array => json_decode(
    strtr((string) file_get_contents("/var/www/html/scripts/voluntarios-exemplos/$file"), ['"EXEMPLO"' => '"' . PROGRAM . '"', 'exemplo-2027' => EVENT, 'Nacional 2027' => 'Nacional de Teste']),
    true, 32, JSON_THROW_ON_ERROR
);
$dates = ['abre_em' => $day('-1 day') . ' 09:00:00', 'fecha_em' => $day('+30 days') . ' 23:59:59'];
$event = ['inicio' => $firstDay, 'fim' => $lastDay];

$base = $example('cadastro-base.json');
$base['campanhas'][1] = $dates + $base['campanhas'][1];
$base['campanhas'][1]['rodadas'][0] = $event + $base['campanhas'][1]['rodadas'][0];
$base['campanhas'][1]['rodadas'][] = ['codigo' => 'relatorios', 'nome' => 'Relatórios', 'conclusao' => 'entrega', 'inicio' => $day('+35 days'), 'fim' => $day('+45 days'), 'atividades' => ['relatorio']];

// Another event, whose sign-up is closed once somebody has signed up. Before
// the open one in the file, because HR's pages open on the newest.
array_splice($base['campanhas'], 1, 0, [
    ['codigo' => CLOSED, 'nome' => 'Regional de Teste'] + $base['campanhas'][1],
    ['codigo' => COMISSARIOS, 'nome' => 'Nacional para Comissários'] + $base['campanhas'][1],
]);

$signup = $example('inscricao.json');
$signup['campanhas'][0] = $dates + $signup['campanhas'][0];
$signup['campanhas'][0]['rodadas'] = [
    ['itens' => []] + $event + $signup['campanhas'][0]['rodadas'][0],
    ['codigo' => 'relatorios', 'nome' => 'Relatórios', 'conclusao' => 'entrega', 'inicio' => $day('+35 days'), 'fim' => $day('+45 days'), 'estado' => 'aberta'],
];
$signup['campanhas'][] = ['codigo' => CLOSED, 'nome' => 'Regional de Teste'] + $signup['campanhas'][0];
$signup['campanhas'][] = ['codigo' => COMISSARIOS, 'nome' => 'Nacional para Comissários', 'publico' => 'nao_formados'] + $signup['campanhas'][0];
// Nobody sees these but HR: one for each device, whose audience the tests change.
foreach (['celular', 'computador'] as $device) {
    $prepared = ['codigo' => "teste-publico-$device", 'nome' => "Evento em Preparação de $device"];
    array_splice($base['campanhas'], 1, 0, [$prepared + $base['campanhas'][1]]);
    $signup['campanhas'][] = $prepared + ['estado' => 'rascunho', 'publico' => 'nao_formados'] + $signup['campanhas'][0];
}
// An event for each device, whose selection HR prepares. A round for each test
// that changes something, because they all run at the same time.
// The form asks when people are free only for "presencial", so only there somebody can be selected.
const ROUNDS = ['presencial' => 'Oficinas', 'competicao' => 'Competição', 'montagem' => 'Montagem', 'desmontagem' => 'Desmontagem', 'abertura' => 'Abertura', 'provas' => 'Provas', 'encerramento' => 'Encerramento', 'graduados' => 'Graduados', 'comissarios' => 'Comissários', 'ordenacao' => 'Ordenação'];
/** One more in that event. Its selection is approved and not published. Reports have no day, so somebody can be selected without saying when they are free. */
const UNPUBLISHED = ['codigo' => 'leitura', 'nome' => 'Leitura'];
// Read before anything is copied: each copy goes in front of the one it was made from.
$models = [$base['campanhas'][1]['rodadas'], $signup['campanhas'][0]['rodadas']];
foreach (['celular', 'computador'] as $device) {
    $selection = ['codigo' => "teste-selecao-$device", 'nome' => "Nacional da Seleção de $device"];
    $named = static fn(array $round): array => array_map(static fn(string $code): array => ['codigo' => $code, 'nome' => ROUNDS[$code]] + $round, array_keys(ROUNDS));
    [$place, $reports] = $models[0];
    array_splice($base['campanhas'], 1, 0, [$selection + ['rodadas' => [...$named($place), $reports, UNPUBLISHED + $reports]] + $base['campanhas'][1]]);
    [$place, $reports] = $models[1];
    $signup['campanhas'][] = $selection + ['rodadas' => [...$named($place), $reports, UNPUBLISHED + $reports]] + $signup['campanhas'][0];
}
// And one whose selection HR runs, approves and publishes. Reports have no day, so there can be several rounds of them.
// In the third one the result is out, and HR calls people from the waitlist.
const CHOICE = ['relatorios' => 'Relatórios', 'custos' => 'Relatório de custos', 'projeto' => 'Relatório de projeto'];
foreach (['celular', 'computador', 'celular', 'computador'] as $n => $device) {
    $choice = $n < 2 ? ['codigo' => "teste-escolha-$device", 'nome' => "Nacional da Escolha de $device"] : ['codigo' => "teste-espera-$device", 'nome' => "Nacional da Espera de $device"];
    foreach ([&$base['campanhas'], &$signup['campanhas']] as $i => &$campaigns) {
        [$place, $reports] = $models[$i];
        $rounds = [['nome' => 'Etapa presencial'] + $place];
        foreach (CHOICE as $code => $name) {
            $rounds[] = ['codigo' => $code, 'nome' => $name] + $reports;
        }
        array_splice($campaigns, $i === 0 ? 1 : count($campaigns), 0, [$choice + ['rodadas' => $rounds] + $campaigns[1 - $i]]);
    }
    unset($campaigns);
}
// And one where everybody has a place and was told what they do, for "Minhas atividades".
foreach ([&$base['campanhas'], &$signup['campanhas']] as $i => &$campaigns) {
    array_splice($campaigns, $i === 0 ? 1 : count($campaigns), 0, [['codigo' => WORKING, 'nome' => 'Nacional das Atividades', 'rodadas' => $models[$i]] + $campaigns[1 - $i]]);
}
unset($campaigns);
// And the ones whose people HR moves from place to place: see seed-allocation.php.
$allocation = require __DIR__ . '/seed-allocation.php';
foreach (['celular', 'computador'] as $device) {
    array_splice($base['campanhas'], 1, 0, $allocation['campaigns']($device, $models[0][0], $base['campanhas'][1]));
    array_push($signup['campanhas'], ...$allocation['campaigns']($device, $models[1][0], $signup['campanhas'][0]));
}
// And the one the caterer cooks for: see seed-kitchen.php.
$kitchen = require __DIR__ . '/seed-kitchen.php';
foreach (['celular', 'computador'] as $device) {
    array_splice($base['campanhas'], 1, 0, [$kitchen['campaign']($device, $models[0][0], $base['campanhas'][1])]);
    $signup['campanhas'][] = $kitchen['campaign']($device, $models[1][0], $signup['campanhas'][0]);
}
// And the ones of the judge area's roles and of the history: see seed-judges.php.
$judges = require __DIR__ . '/seed-judges.php';
foreach (['celular', 'computador'] as $device) {
    array_splice($base['campanhas'], 1, 0, $judges['campaigns']($device, $models[0][0], $base['campanhas'][1]));
    array_push($signup['campanhas'], ...$judges['campaigns']($device, $models[1][0], $signup['campanhas'][0]));
}
// And the ones where somebody marks who came: see seed-attendance.php.
$attendance = require __DIR__ . '/seed-attendance.php';
foreach (['celular', 'computador'] as $device) {
    array_splice($base['campanhas'], 1, 0, $attendance['campaigns']($device, $models[0][0], $base['campanhas'][1]));
    array_push($signup['campanhas'], ...$attendance['campaigns']($device, $models[1][0], $signup['campanhas'][0]));
}
// And the ones HR sets up on screen: see seed-setup.php.
$setup = require __DIR__ . '/seed-setup.php';
foreach (['celular', 'computador'] as $device) {
    array_splice($base['campanhas'], 1, 0, $setup['campaigns']($device, $models[0], $base['campanhas'][1]));
    array_push($signup['campanhas'], ...$setup['campaigns']($device, $models[1], $signup['campanhas'][0]));
}
// To HR each is an event of its own, although many are linked to the same one of the site. Only these are two sign-ups of one.
foreach ($signup['campanhas'] as &$one) {
    $one['evento_nome'] ??= in_array($one['codigo'], [EVENT, COMISSARIOS], true) ? 'Nacional de Teste' : $one['nome'];
}
unset($one);
// Not active, and of an old year: no page opens on it by itself.
$db->executar("INSERT INTO evento (evento_id, titulo, nome, ano, ativo, programa_id, data_fim) VALUES ('99ZT', 'Evento Inventado', 'Evento Inventado', 1999, 0, ?, ?)", [PROGRAM, $lastDay]);
$db->executar("INSERT INTO prova (evento_id, prova_id, nome, params) VALUES ('99ZT', 'SUS', 'Suspensão e tração', '{}')");
$signup['campanhas'][0]['publico'] = 'formados';
$forms = array_column($signup['formularios'], null, 'codigo');
$diet = $forms['alimentacao']['secoes'][0]['perguntas'];
// Between them, the two forms have every type of question there is.
$forms['inscricao']['secoes'][] = ['titulo' => 'Para receber você bem', 'perguntas' => [
    ['codigo' => 'camiseta', 'tipo' => 'escolha', 'enunciado' => 'Tamanho da camiseta', 'opcoes' => [['codigo' => 'P', 'rotulo' => 'P'], ['codigo' => 'M', 'rotulo' => 'M'], ['codigo' => 'G', 'rotulo' => 'G']]],
    ['codigo' => 'noites', 'tipo' => 'dias', 'enunciado' => 'Em que noites precisa de hotel?', 'rodada' => 'presencial'],
    ['codigo' => 'chegada', 'tipo' => 'data', 'enunciado' => 'Que dia você chega?'],
    ['codigo' => 'pessoas', 'tipo' => 'numero', 'enunciado' => 'Quantas pessoas cabem no seu carro?', 'limites' => ['min' => 0, 'max' => 50]],
    ...$diet,
]];
$forms['inscricao']['secoes'][] = ['titulo' => 'Compromisso', 'perguntas' => [array_pop($forms['inscricao']['secoes'][0]['perguntas'])]];
$signup['formularios'] = array_values($forms);
$signup['retencao'] = ['sigilosas_guardadas' => 730];

$loader = new CadastroBase($s);
$loader->carregar($base, null);
$loader->carregar($signup, null);
$campaign = $s->campanhas->id(EVENT);
// Nobody can be selected for a round without an event of the system.
$s->rodadas->gravarEvento($s->rodadas->idDaRodada(EVENT, 'presencial'), '26BR');
$closedEvent = $s->campanhas->id(CLOSED);
$closedRounds = [];
foreach (['presencial', 'relatorios'] as $code) {
    $s->rodadas->gravarEvento($closedRounds[$code] = $s->rodadas->idDaRodada(CLOSED, $code), '26BR');
}
$hr = UserQuery::create()->findOneByUsername('superadmin');
// Who gets a place in its reports has to confirm it.
$s->itens->salvar($closedRounds['relatorios'], 'confirmar', ['nome' => 'Confirmar presença', 'tipo' => 'confirmacao', 'ordem' => 1, 'prazo' => $day('+20 days') . ' 23:59:59'], $hr->getUserId());

$working = $s->campanhas->id(WORKING);
$workRound = $s->rodadas->idDaRodada(WORKING, 'presencial');
$s->rodadas->gravarEvento($workRound, '26BR');
$s->ajustes->mudarHoras($workRound, '08:00', '18:00', $hr);
$s->ajustes->mudarLimite($workRound, 50, $hr);
$s->itens->salvar($workRound, 'confirmar', ['nome' => 'Confirmar presença', 'tipo' => 'confirmacao', 'ordem' => 1, 'prazo' => $day('+20 days') . ' 23:59:59'], $hr->getUserId());
/** @var array<string, int> $workers who works there: the username => the candidacy */
$workers = [];

// ---- The people ------------------------------------------------------------

/** A forum account, copied from juiz1: the same password, 123456. */
$nextAccount = FIRST_ACCOUNT;
$columns = array_flip($db->coluna("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'phpbb_baja' AND TABLE_NAME = 'phpbb_users'"));
$account = static function (string $username) use ($db, &$nextAccount, $columns): int {
    $id = $nextAccount++;
    $row = $db->linhas("SELECT * FROM phpbb_baja.phpbb_users WHERE username = 'juiz1'")[0];
    $row = array_intersect_key(['user_id' => $id, 'username' => $username, 'username_clean' => $username, 'user_email' => "$username@exemplo.invalid"] + $row, $columns);
    $names = implode(', ', array_map(static fn(string $c): string => "`$c`", array_keys($row)));
    $db->executar("INSERT INTO phpbb_baja.phpbb_users ($names) VALUES (" . Banco::marcas($row) . ')', array_values($row));
    $db->executar("INSERT INTO phpbb_baja.phpbb_user_group (group_id, user_id, user_pending) SELECT group_id, ?, 0 FROM phpbb_baja.phpbb_user_group WHERE user_id = ?", [$id, $db->valor("SELECT user_id FROM phpbb_baja.phpbb_users WHERE username = 'juiz1'")]);
    return $id;
};
/** Somebody with an account who already said "É minha primeira vez". */
$newcomer = static fn(string $username, string $name): int => $s->contas->criar($s->forum->buscar($account($username)), $name, PROGRAM);
/**
 * They asked to be a volunteer. teams: a text is a "Sim" with it, and without it a plain "Não".
 *
 * @param array{teams?: string|array<string, mixed>, cpf?: string, studying?: bool, graduated?: int} $change
 */
$register = static function (int $person, array $change = []) use ($s): void {
    $screen = $s->voluntariado->situacao($person, PROGRAM);
    $versions = array_column($screen['cartoes'], 'versao', 'codigo');
    $cards = [];
    foreach ([
        'contato' => ['telefone' => '11 90000-0000'], 'identificacao' => isset($change['cpf']) ? ['cpf' => $change['cpf']] : ['sem_cpf' => true],
        'formacao' => ['formacoes' => [['nivel' => 'graduacao', 'curso' => null, 'escola' => 'Universidade de Teste', 'concluida' => !($change['studying'] ?? false), 'ano' => ($change['studying'] ?? false) ? (int) date('Y') + 2 : $change['graduated'] ?? 2020]]],
        'equipes' => is_string($change['teams'] ?? null) ? ['tem_vinculo' => true, 'texto' => $change['teams']] : $change['teams'] ?? ['tem_vinculo' => false],
    ] as $card => $data) {
        $cards[$card] = ['versao' => $versions[$card], 'dados' => $data];
    }
    $s->voluntariado->pedir($person, PROGRAM, (int) $screen['privacidade']['texto_id'], $cards, null, $screen['regras']['texto_id'] ?? null);
};
/** "Nunca participei", unless something is there. Without either, nobody can sign up. */
$never = static fn(int $person) => $s->historicoProprio->ler($person, PROGRAM)['eventos'] > 0 ? null : $s->historicoProprio->nuncaParticipei($person, PROGRAM, true);
/** @return array<string, int> the candidacy of each round */
$signUpFor = static function (int $campaign, int $person, array $change = []) use ($s, $firstDay, $never): array {
    $never($person);
    $screen = $s->inscricoes->formulario($campaign, $person);
    $s->inscricoes->inscrever($campaign, $person, $screen['formulario']['versao_id'], (int) $screen['privacidade']['texto_id'], $change + [
        'rodadas' => ['presencial', 'relatorios'], 'quando' => ['periodos' => [['inicio' => "$firstDay 12:00", 'fim' => (new DateTimeImmutable($firstDay))->modify('+1 day')->format('Y-m-d 00:00')]]], 'compromisso' => true,
    ], null, $screen['regras']['texto_id'] ?? null);
    return array_column($s->inscricoes->ler($campaign, $person)['candidaturas'], 'candidatura_id', 'codigo');
};
$signUp = static fn(int $person, array $change = []): int => (int) $signUpFor($campaign, $person, $change)['presencial'];
/** HR read what they answered about teams, and it is no impediment. */
$clear = static fn(int $person) => $s->relacoes->semImpedimento(PROGRAM, [$s->relacoes->ler($person, PROGRAM)['relacao_id']], $hr);
$registration = static fn(int $person): int => (int) $db->valor('SELECT cadastro_id FROM voluntario_cadastro WHERE programa_id = ? AND pessoa_id = ?', [PROGRAM, $person]);
/** Without this item nobody can confirm, and the result cannot be published. */
$canConfirm = static fn(int $round) => $s->itens->salvar($round, 'confirmar', ['nome' => 'Confirmar presença', 'tipo' => 'confirmacao', 'ordem' => 1, 'prazo' => $day('+20 days') . ' 23:59:59'], $hr->getUserId());
/** Runs the selection of a round and approves it. Nobody is told. */
$select = static function (int $round) use ($s, $hr): void {
    $selection = $s->selecoes->rodar($round, $hr);
    $s->selecoes->aprovar($selection, $hr, $s->selecoes->ler($selection, $hr)['impressao']);
};
$publish = static function (int $round) use ($s, $hr, $select): void {
    $select($round);
    $s->publicacao->publicar($round, $hr);
};
/** Somebody from an old spreadsheet: approved, and never opened the site. */
$onFile = static function (string $name, string $email) use ($s, $db): int {
    $person = $s->pessoas->criar(['nome' => $name, 'telefone' => '11 90000-0000'], 'manual');
    $s->pessoas->adicionarEmail($person, $email);
    $db->inserir('voluntario_cadastro', ['pessoa_id' => $person, 'programa_id' => PROGRAM, 'estado' => 'aprovado', 'origem' => 'importacao', 'criado_em' => date('Y-m-d H:i:s')]);
    return $person;
};
$link = static fn(int $person, string $kind): string => $s->links->criar($person, (int) $s->pessoas->emailPrincipal($person)['email_id'], $kind, $campaign)['segredo'];

/** Somebody of HR: a forum account, a row in `user` and roles on a program. */
$staff = static function (string $username, string $program, string ...$roles) use ($account, $db): void {
    $user = $db->inserir('user', ['username' => $username, 'permissions' => '', 'forum_user_id' => $account($username)]);
    foreach ($roles as $role) {
        $db->executar("INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at) SELECT ?, role_id, 'programa', ?, NOW() FROM role WHERE code = ?", [$user, $program, $role]);
    }
};
/** A CPF that passes the check digits and belongs to nobody: 900.000.0NN. */
$nextCpf = 0;
$fakeCpf = static function () use (&$nextCpf): string {
    $digits = array_map('intval', str_split(sprintf('9000000%02d', ++$nextCpf)));
    foreach ([10, 11] as $weight) {
        $sum = 0;
        foreach ($digits as $i => $digit) {
            $sum += $digit * ($weight - $i);
        }
        $digits[] = $sum % 11 < 2 ? 0 : 11 - $sum % 11;
    }
    return implode('', $digits);
};

$told = ['firstDay' => $firstDay, 'lastDay' => $lastDay];
foreach (['celular', 'computador'] as $device) {
    $u = static fn(string $who): string => "vol-$who-$device";
    foreach (['novo', 'teclado', 'pedelink', 'errada', 'conectada', 'perfilnovo', 'cedo'] as $who) {
        $account($u($who));
    }
    // The same address in the forum and on file: connected by itself.
    $account($u('antiga'));
    $onFile('Antônia de Teste', $u('antiga') . '@exemplo.invalid');
    // On file with another address: only the link of the invitation connects them.
    $account($u('convidada'));
    $told[$device]['invitation'] = $link($onFile('Clara de Teste', "clara-$device@exemplo.invalid"), 'convite');
    $told[$device]['forwarded'] = $link($onFile('Davi de Teste', "davi-$device@exemplo.invalid"), 'convite');
    $told[$device]['stop'] = $link($onFile('Paulo de Teste', "paulo-$device@exemplo.invalid"), 'convite');

    foreach (['sessao' => 'Sônia de Teste', 'aparelhos' => 'Dora de Teste', 'erra' => 'Eli de Teste', 'visita' => 'Vito de Teste', 'lembrada' => 'Lena de Teste', 'duasabas' => 'Duda de Teste', 'telefone' => 'Tito de Teste'] as $who => $name) {
        $newcomer($u($who), $name);
    }
    $register($newcomer($u('inscreve'), 'Igor de Teste'));
    $register($newcomer($u('resumo'), 'Raul de Teste'));
    // One for each of the two sign-ups of the event. HR let the third into both.
    $register($newcomer($u('estudante'), 'Estela de Teste'), ['studying' => true]);
    $register($newcomer($u('formada'), 'Frida de Teste'));
    $register($both = $newcomer($u('doiseventos'), 'Dino de Teste'));
    $signUp($both);
    $s->campanhas->abrirExcecao($s->campanhas->id(COMISSARIOS), $both, 'Combinado com o RH.', $hr);

    // The same two, and has not signed up for either.
    $register($free = $newcomer($u('doisabertos'), 'Dalva de Teste'));
    $s->campanhas->abrirExcecao($s->campanhas->id(COMISSARIOS), $free, 'Combinado com o RH.', $hr);

    // For "Meu perfil".
    foreach (['perfildois' => 'Duna de Teste', 'perfilteclas' => 'Teca de Teste'] as $who => $name) {
        $register($newcomer($u($who), $name));
    }
    $register($own = $newcomer($u('perfil'), 'Petra de Teste'));
    $s->historico->registrar($own, ['atividade_catalogo_id' => $s->cadastros->idDoCodigo('atividade_catalogo', PROGRAM, 'projeto'), 'certeza' => 'alocado', 'evento_texto' => 'Nacional de Antes', 'ano' => 2020], null);
    // As an old spreadsheet left it: a phone that was never right, and a course nobody confirmed.
    $register($wrong = $newcomer($u('fonerrado'), 'Fofa de Teste'));
    $db->executar("UPDATE pessoa SET telefone = '9111-11' WHERE pessoa_id = ?", [$wrong]);
    $db->executar('UPDATE pessoa_formacao SET confirmada_em = NULL WHERE pessoa_id = ?', [$wrong]);

    // Two who added another address, and have not opened its link yet.
    foreach (['emaillink' => 'Elza de Teste', 'emailoutra' => 'Enzo de Teste'] as $who => $name) {
        $s->emailsPessoa->pedir($asker = $newcomer($u($who), $name), PROGRAM, "$who-$device@exemplo.invalid");
        $waitingId = (int) $db->valor('SELECT pendente_id FROM pessoa_email_pendente WHERE pessoa_id = ?', [$asker]);
        $told[$device][$who] = Baja\Pessoa\EmailsPessoa::criarLink($db, new DateTimeImmutable(), $waitingId)['segredo'];
    }
    $newcomer($u('emailnovo'), 'Ester de Teste');

    // The same, for somebody who goes straight to the sign-up.
    $register($old = $newcomer($u('foneantigo'), 'Olga de Teste'));
    $db->executar("UPDATE pessoa SET telefone = '9111-11' WHERE pessoa_id = ?", [$old]);
    $db->executar('UPDATE pessoa_formacao SET confirmada_em = NULL WHERE pessoa_id = ?', [$old]);

    $register($missing = $newcomer($u('falta'), 'Flora de Teste'));
    $s->analiseCadastros->pedirInformacao($registration($missing), 'Em que ano você se formou? O ano parece errado.', $hr);
    $register($refused = $newcomer($u('recusada'), 'Rui de Teste'));
    $s->analiseCadastros->recusar($registration($refused), 'Motivo interno que ninguém pode ler', 'Não foi possível aprovar.', $hr);

    // Selected inside. HR has not published the result: she must not find out.
    $register($chosen = $newcomer($u('selecionada'), 'Sara de Teste'));
    $candidacy = $signUp($chosen);
    foreach ([EstadoCandidatura::ELEGIVEL, EstadoCandidatura::SELECIONADO] as $state) {
        $s->candidaturas->mudar($candidacy, $state, 'selecao', 'Motivo interno que ninguém pode ler');
    }

    // All selected inside for both parts of the event whose sign-up closed. One of them is published, at the end.
    foreach (['encerrada' => 'Célia de Teste', 'confirma' => 'Vanda de Teste', 'confirma2' => 'Vitor de Teste'] as $who => $name) {
        $register($late = $newcomer($u($who), $name));
        foreach ($signUpFor($closedEvent, $late) as $candidacy) {
            foreach ([EstadoCandidatura::ELEGIVEL, EstadoCandidatura::SELECIONADO] as $state) {
                $s->candidaturas->mudar((int) $candidacy, $state, 'selecao', 'Motivo interno que ninguém pode ler');
            }
        }
    }

    // They have a place in the event whose activities are ready. What they do is written at the end, once its result is out.
    foreach (['atividades1' => 'Wanda de Teste', 'atividades2' => 'Wilson de Teste', 'atividades3' => 'Wesley de Teste', 'atividades4' => 'Walter de Teste', 'atividades5' => 'Wilma de Teste', 'atividades6' => 'Wanessa de Teste'] as $who => $name) {
        $register($worker = $newcomer($u($who), $name));
        $s->analiseCadastros->aprovar($registration($worker), $s->cadastros->idDoCodigo('cargo', PROGRAM, 'assessor'), $hr, semCpf: true);
        $workers[$u($who)] = (int) $signUpFor($working, $worker, ['rodadas' => ['presencial'], 'quando' => ['periodos' => array_map(static fn(string $date): array => ['inicio' => "$date 08:00", 'fim' => "$date 20:00"], [$firstDay, $lastDay])]])['presencial'];
        foreach ([EstadoCandidatura::ELEGIVEL, EstadoCandidatura::SELECIONADO] as $state) {
            $s->candidaturas->mudar($workers[$u($who)], $state, 'selecao', 'Motivo interno que ninguém pode ler');
        }
    }

    $register($diner = $newcomer($u('dados'), 'Nina de Teste'));
    $questions = Formularios::perguntas($s->formularios->montar($s->formularios->versaoAtual($s->formularios->id(PROGRAM, 'alimentacao'))));
    $s->guardadas->trocar($diner, PROGRAM, $questions, ['restricao' => [['codigo' => 'vegana', 'rotulo' => 'Vegana']]], true);

    // ---- For HR's pages. The device is in the names, so that each test finds its own people.
    $staff($u('rh'), PROGRAM, 'volunteer_hr', 'volunteer_cpf_reader', 'volunteer_sensitive_reader');
    $staff($u('rh2'), PROGRAM, 'volunteer_hr');
    $staff($u('gerente'), PROGRAM, 'volunteer_manager');
    $staff($u('aero'), 'AERO', 'volunteer_hr');
    // SAE's staff: they see HR's pages and change nothing.
    $staff($u('consulta'), PROGRAM, 'volunteer_reader');
    // At the event's desk, where somebody who never signed up may get a place.
    $staff($u('balcao'), PROGRAM, 'volunteer_hr', 'volunteer_late_includer');
    $onFile("Ugo Avulso $device", "avulso-$device@exemplo.invalid");
    // His address is old, and he has no forum account here.
    $onFile("Otto Antigo de $device", "antigo-$device@exemplo.invalid");
    $waiting = static function (string $who, string $name, array $change = []) use ($register, $newcomer, $u, $device, $fakeCpf, &$told): int {
        $cpf = $fakeCpf();
        $register($person = $newcomer($u($who), "$name de $device"), $change + ['cpf' => $cpf]);
        $told[$device]['cpf'][$who] = $cpf;
        return $person;
    };
    foreach (['decidir' => 'Dalva Decidida', 'teclas' => 'Telma Teclada', 'disputa' => 'Duda Disputada', 'pergunta' => 'Pedro Perguntado', 'lote1' => 'Lia Lotada', 'lote2' => 'Leo Lotado'] as $who => $name) {
        $person = $waiting($who, $name);
        str_starts_with($who, 'lote') && $clear($person);
    }
    // Answers about teams that HR has to read. Vânia's is from before there was a "Não" to choose: only a word.
    foreach (['vinculo1' => ['Vera Vinculada', "Meu irmão é da Equipe Inventada.\nEle entrou em 2024."], 'vinculo2' => ['Vilma Vinculada', 'Oriento a Equipe Inventada.'], 'vinculo3' => ['Vânia Vinculada', ['texto' => 'Não']]] as $who => [$name, $text]) {
        $waiting($who, $name, ['teams' => $text]);
    }
    $register($newcomer($u('lote3'), "Luz Lotada de $device"));
    $known = $waiting('ficha', 'Fabi Fichada', ['teams' => 'Fui da Equipe Inventada até 2019.']);
    $told[$device]['record'] = $registration($known);
    $s->pessoas->definir($known, ['outras_areas' => '<b>Solda</b>, robótica']);
    $s->historico->registrar($known, ['atividade_catalogo_id' => $s->cadastros->idDoCodigo('atividade_catalogo', PROGRAM, 'projeto'), 'certeza' => 'confirmado', 'evento_texto' => 'Nacional de Antes', 'ano' => 2020], null);
    $s->ficha->mudarSituacao($known, PROGRAM, 'observacao', $day('-30 days'), 'Motivo que poucos podem ler', null);
    // Two people with one CPF. HR checks it with Cora, and Caio is asked for his: the one kept in "novo".
    $waiting('cpf1', 'Cora Conferida');
    $register($newcomer($u('cpf2'), "Caio Confundido de $device"), ['cpf' => $told[$device]['cpf']['cpf1']]);
    $told[$device]['cpf']['novo'] = $fakeCpf();
    // HR checked her identity, and then she changed her name. She also says that something we recorded is wrong, and her phone never was right.
    $renamed = $waiting('mudou', 'Nara Nomeada');
    $s->cpf->conferirIdentidade($renamed, 'gov.br', $hr->getUserId());
    $card = $s->perfil->cartao($renamed, PROGRAM, 'identificacao');
    $s->perfil->salvar($renamed, PROGRAM, 'identificacao', $card['versao'], (int) $s->perfil->ler($renamed, PROGRAM)['privacidade']['texto_id'], ['nome' => "Nara Renomeada de $device"]);
    $fact = $s->historico->registrar($renamed, ['atividade_catalogo_id' => $s->cadastros->idDoCodigo('atividade_catalogo', PROGRAM, 'projeto'), 'certeza' => 'alocado', 'evento_texto' => 'Nacional de Antes', 'ano' => 2020], null);
    $s->historicoProprio->apontarErro($renamed, $fact, 'Fui em outra atividade.');
    $db->executar("UPDATE pessoa SET telefone = '9111-11' WHERE pessoa_id = ?", [$renamed]);
    // HR of a regional, and who worked at it in 2025: Selma, who worked at the national event too; Sofia, with no education on file;
    // and Sara, for whom an old spreadsheet suggests a rank.
    $staff($u('sul'), 'BAJA_SU', 'volunteer_hr');
    foreach (['sul1' => 'Selma Sulista', 'sul2' => 'Sofia Sulista', 'sul3' => 'Sara Sulista'] as $who => $name) {
        $southern = $waiting($who, $name);
        foreach ($who === 'sul1' ? ['25SU', '25BR'] : ['25SU'] as $where) {
            $s->historico->registrar($southern, ['atividade_catalogo_id' => $s->cadastros->idDoCodigo('atividade_catalogo', PROGRAM, 'projeto'), 'certeza' => 'alocado', 'evento_id' => $where, 'ano' => 2025], null);
        }
        match ($who) {
            'sul1' => null,
            'sul2' => $db->executar('DELETE FROM pessoa_formacao WHERE pessoa_id = ?', [$southern]),
            'sul3' => $db->executar('UPDATE voluntario_cadastro SET cargo_sugerido_id = ? WHERE pessoa_id = ?', [$s->cadastros->idDoCodigo('cargo', PROGRAM, 'juiz'), $southern]),
        };
    }
    // Two lines of ours for HR to correct, one that he wrote himself, and a seat in the committee.
    $wrongly = $waiting('historico', 'Heitor Historiado');
    foreach (['projeto', 'final'] as $activity) {
        $s->historico->registrar($wrongly, ['atividade_catalogo_id' => $s->cadastros->idDoCodigo('atividade_catalogo', PROGRAM, $activity), 'certeza' => 'alocado', 'evento_texto' => 'Nacional de Antes', 'ano' => 2020], null);
    }
    $s->historicoProprio->adicionar($wrongly, PROGRAM, ['evento_texto' => 'Regional de Antes', 'ano' => 2019, 'atividades' => [$s->cadastros->idDoCodigo('atividade_catalogo', PROGRAM, 'projeto')]]);
    $s->ficha->darAssento($wrongly, $s->cadastros->idDoCodigo('comite', PROGRAM, 'nacional'), $s->cadastros->idDoCodigo('comite_funcao', PROGRAM, 'coordenador'), $day('-1 year'), null, null);
    $signUp($wrongly);
    $waiting('excecao', 'Edu Excetuado');
    // Rita is in an old spreadsheet, and arrives again with a forum account. She opens the invitation sent to her old address.
    $told[$device]['joins'] = $link($onFile("Rita Repetida de $device", "rita-antiga-$device@exemplo.invalid"), 'convite');
    // Two pairs who may be one person. And somebody who can only work on the last day.
    foreach (['repetida1' => 'Rita Repetida', 'xara1' => 'Xênia Xará', 'xara2' => 'Xênia Xará'] as $who => $name) {
        $register($newcomer($u($who), "$name de $device"));
    }
    // Three who signed up for the event whose selection HR prepares. Then it closes.
    $preparing = $s->campanhas->id("teste-selecao-$device");
    $asking = [];
    foreach (['pedido1' => 'Saulo Solicitado', 'pedido2' => 'Selma Solicitada'] as $who => $name) {
        $register($asked = $newcomer($u($who), "$name $device"));
        $asking[$who] = [$asked, $signUpFor($preparing, $asked, ['rodadas' => [...array_keys(ROUNDS), 'relatorios', 'leitura']])];
    }
    $register($recent = $newcomer($u('regra'), "Raul Recente $device"), ['graduated' => (int) date('Y') - 1]);
    $asking['regra'] = [$recent, $signUpFor($preparing, $recent, ['rodadas' => ['presencial']])];
    $db->executar('UPDATE voluntario_campanha SET fecha_em = ? WHERE campanha_id = ?', [date('Y-m-d H:i:s', time() - 3600), $preparing]);
    // The rounds where the demand is written have the hours of a normal day. Two have a limit, and one of them is small.
    $round = static fn(string $code): int => $s->rodadas->idDaRodada("teste-selecao-$device", $code);
    foreach (['abertura', 'provas', 'encerramento', 'presencial', 'graduados', 'comissarios', 'ordenacao'] as $code) {
        $s->ajustes->mudarHoras($round($code), '08:00', '18:00', $hr);
    }
    $s->ajustes->mudarLimite($round('abertura'), 10, $hr);
    $s->ajustes->mudarLimite($round('ordenacao'), 30, $hr);
    // Two rounds of one event, which no other round here belongs to: the page of the whole event adds up exactly these two.
    foreach (['graduados', 'comissarios'] as $code) {
        $s->rodadas->gravarEvento($round($code), $device === 'celular' ? '24BR' : '25BR');
    }
    // Two approved people HR may appoint as leaders. The second never opened the site.
    $register($leader = $newcomer($u('lidera'), "Lara Liderança de $device"));
    $s->analiseCadastros->aprovar($registration($leader), $s->cadastros->idDoCodigo('cargo', PROGRAM, 'juiz'), $hr, semCpf: true);
    $onFile("Nilo Liderança de $device", "nilo-$device@exemplo.invalid");
    // "Oficinas" has its result out. Both got a place in Projeto, and only Saulo confirmed. Livia leads it.
    // Raul graduated too recently for its rule, and reads that.
    $out = $round('presencial');
    $assistant = $s->cadastros->idDoCodigo('cargo', PROGRAM, 'assessor');
    foreach ($asking as [$asked]) {
        $s->analiseCadastros->aprovar($registration($asked), $assistant, $hr, semCpf: true);
    }
    $s->rodadas->gravarEvento($out, '26BR');
    $canConfirm($out);
    $s->ajustes->mudarLimite($out, 10, $hr);
    $s->regras->publicar($s->regras->salvar($out, ['elegibilidade' => [['tipo' => 'formado_ha', 'anos' => 3, 'texto_publico' => 'Quem se formou há menos de 3 anos não participa desta parte.']]], $hr), $hr);
    $project = (int) $db->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$out, 'projeto']);
    $s->demandas->salvar($out, null, ['atividades' => [$project], 'dia' => $firstDay, 'quantidade' => 2, 'inicio' => '13:00', 'fim' => '18:00'], $hr);
    $publish($out);
    $s->candidatos->decidir((int) $asking['pedido1'][1]['presencial'], EstadoCandidatura::CONFIRMADO, 'Confirmou por telefone', $hr);
    $register($leads = $newcomer($u('lider'), "Livia Líder de $device"));
    $s->analiseCadastros->aprovar($registration($leads), $assistant, $hr, semCpf: true);
    $s->lideres->nomear($project, $leads, $hr);
    // "Leitura": one of the two is selected, the other waits, and neither knows. SAE's staff see it.
    $quiet = $round('leitura');
    $s->rodadas->gravarEvento($quiet, '26BR');
    $canConfirm($quiet);
    $s->ajustes->mudarLimite($quiet, 1, $hr);
    $s->regras->publicar($s->regras->salvar($quiet, ['elegibilidade' => []], $hr), $hr);
    $s->demandas->salvar($quiet, null, ['atividades' => [(int) $db->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$quiet, 'relatorio'])], 'quantidade' => 1], $hr);
    $select($quiet);
    // The five of the event whose selection HR runs. Two places: Ana and Beto have them by the priorities, and Cris waits. Nobody read what
    // Dani answered about teams, so HR has to decide. Enzo graduated too recently.
    $choosing = $s->campanhas->id("teste-escolha-$device");
    foreach (['escolha1' => ['Ana Antiga', 2009], 'escolha2' => ['Beto Bastante', 2013], 'escolha3' => ['Cris Corrente', 2018], 'escolha4' => ['Dani Dividida', 2019], 'escolha5' => ['Enzo Estreante', (int) date('Y') - 1]] as $who => [$name, $year]) {
        $register($person = $newcomer($u($who), "$name $device"), ['graduated' => $year] + ($who === 'escolha4' ? ['teams' => 'Ajudei a Equipe Inventada.'] : []));
        $signUpFor($choosing, $person, ['rodadas' => ['presencial', ...array_keys(CHOICE)]]);
        $s->analiseCadastros->aprovar($registration($person), $assistant, $hr, semCpf: true);
    }
    $db->executar('UPDATE voluntario_campanha SET fecha_em = ? WHERE campanha_id = ?', [date('Y-m-d H:i:s', time() - 3600), $choosing]);
    foreach (['presencial', ...array_keys(CHOICE)] as $code) {
        $canConfirm($s->rodadas->idDaRodada("teste-escolha-$device", $code));
        $s->rodadas->gravarEvento($chosenRound = $s->rodadas->idDaRodada("teste-escolha-$device", $code), '26BR');
        $code === 'presencial' && $s->ajustes->mudarHoras($chosenRound, '08:00', '18:00', $hr);
        $s->ajustes->mudarLimite($chosenRound, 2, $hr);
        $s->regras->publicar($s->regras->salvar($chosenRound, [
            'elegibilidade' => [['tipo' => 'formado_ha', 'anos' => 3, 'texto_publico' => 'Quem se formou há menos de 3 anos não participa desta parte.']],
            'prioridades' => [['nome' => 'Formados há muito tempo', 'formula' => '$ano_formatura <= 2010'], ['nome' => 'Formados há algum tempo', 'formula' => '$ano_formatura <= 2015']],
        ], $hr), $hr);
        $s->demandas->salvar($chosenRound, null, [
            'atividades' => [(int) $db->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$chosenRound, $code === 'presencial' ? 'projeto' : 'relatorio'])],
            // One more place than the limit lets in, in one of them: Cris waits, and fits it.
            'quantidade' => $code === 'projeto' ? 3 : 2,
        ] + ($code === 'presencial' ? ['dia' => $firstDay, 'inicio' => '13:00', 'fim' => '18:00'] : []), $hr);
    }
    // The three of the event whose result is out. Alba has the only place. Bento waits, and so does Clara, who says now that she graduated
    // last year. Then the rounds got room for more: two places on the first day and one on the last, or one more report to read.
    $calling = $s->campanhas->id("teste-espera-$device");
    $three = [];
    foreach (['espera1' => ['Alba Aceita', 2009], 'espera2' => ['Bento Benquisto', 2013], 'espera3' => ['Clara Corrigida', 2018]] as $who => [$name, $year]) {
        $register($three[$who] = $newcomer($u($who), "$name $device"), ['graduated' => $year]);
        $signUpFor($calling, $three[$who], ['rodadas' => ['presencial', ...array_keys(CHOICE)], 'quando' => ['periodos' => array_map(static fn(string $date): array => ['inicio' => "$date 08:00", 'fim' => "$date 20:00"], [$firstDay, $lastDay])]]
            // Alba said what she eats already, and has to confirm it once she has a place.
            + ($who === 'espera1' ? ['restricao' => ['valor' => ['vegana'], 'consentimento' => true]] : []));
        $s->analiseCadastros->aprovar($registration($three[$who]), $assistant, $hr, semCpf: true);
    }
    $db->executar('UPDATE voluntario_campanha SET fecha_em = ? WHERE campanha_id = ?', [date('Y-m-d H:i:s', time() - 3600), $calling]);
    foreach (['presencial', ...array_keys(CHOICE)] as $code) {
        $s->rodadas->gravarEvento($calledRound = $s->rodadas->idDaRodada("teste-espera-$device", $code), '26BR');
        $code === 'presencial' && $s->ajustes->mudarHoras($calledRound, '08:00', '18:00', $hr);
        $s->ajustes->mudarLimite($calledRound, 1, $hr);
        $s->regras->publicar($s->regras->salvar($calledRound, [
            'elegibilidade' => [['tipo' => 'formado_ha', 'anos' => 3, 'texto_publico' => 'Quem se formou há menos de 3 anos não participa desta parte.']],
            'prioridades' => [['nome' => 'Formados há muito tempo', 'formula' => '$ano_formatura <= 2010'], ['nome' => 'Formados há algum tempo', 'formula' => '$ano_formatura <= 2015']],
        ], $hr), $hr);
        $activity = (int) $db->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$calledRound, $code === 'presencial' ? 'projeto' : 'relatorio']);
        $need = static fn(int $people, ?string $date = null): int => $s->demandas->salvar($calledRound, null, ['atividades' => [$activity], 'quantidade' => $people] + ($date === null ? [] : ['dia' => $date, 'inicio' => '13:00', 'fim' => '18:00']), $hr);
        $code === 'presencial' ? $need(1, $firstDay) : $need(1);
        $canConfirm($calledRound);
        // In one of them there is more to do than confirming. The deadline of the shirt was yesterday.
        if ($code === 'projeto') {
            $s->itens->salvar($calledRound, 'alimentacao', ['nome' => 'Restrições alimentares', 'tipo' => 'perguntas', 'formulario' => 'alimentacao', 'ordem' => 2, 'prazo' => $day('+20 days') . ' 23:59:59'], $hr->getUserId());
            $s->itens->salvar($calledRound, 'camiseta', ['nome' => 'Camiseta e hotel', 'tipo' => 'perguntas', 'formulario' => 'camiseta', 'ordem' => 3, 'prazo' => $day('-1 day') . ' 23:59:59'], $hr->getUserId());
            $s->itens->salvar($calledRound, 'termo', ['nome' => 'Termo de voluntariado', 'tipo' => 'documento', 'texto' => 'termo', 'ordem' => 4, 'prazo' => $day('+30 days') . ' 23:59:59'], $hr->getUserId());
            $s->itens->salvar($calledRound, 'camiseta-entregue', ['nome' => 'Camiseta entregue', 'tipo' => 'equipe', 'ordem' => 5], $hr->getUserId());
        }
        $publish($calledRound);
        $s->ajustes->mudarLimite($calledRound, 3, $hr);
        if ($code === 'presencial') {
            $need(2, $firstDay);
            $need(1, $lastDay);
        } else {
            $need(1);
        }
    }
    $db->executar('UPDATE pessoa_formacao SET ano_conclusao = ? WHERE pessoa_id = ?', [(int) date('Y') - 1, $three['espera3']]);
    $allocation['people']($device, compact('hr', 'register', 'newcomer', 'signUpFor', 'registration', 'canConfirm', 'publish'));
    $kitchen['people']($device, compact('hr', 'register', 'newcomer', 'signUpFor', 'registration', 'canConfirm', 'publish', 'staff'));
    $setup['people']($device, compact('hr', 'register', 'newcomer', 'signUpFor', 'registration', 'canConfirm', 'publish', 'staff'));
    $judges['people']($device, compact('hr', 'register', 'newcomer', 'signUpFor', 'registration', 'canConfirm', 'publish', 'staff'));
    $attendance['people']($device, compact('hr', 'register', 'newcomer', 'signUpFor', 'registration', 'canConfirm', 'publish'));

    $waiting('foto', 'Flávia Fotografada');
    $waiting('fotoperfil', 'Fausto Fotografado');
    $waiting('fototroca', 'Trícia Trocada');
    $waiting('ultimodia', 'Eva Escalada');
    $signUp($s->pessoas->porConta($nextAccount - 1), ['rodadas' => ['presencial'], 'quando' => ['periodos' => [['inicio' => "$lastDay 08:00", 'fim' => "$lastDay 12:00", 'nota' => 'Chego de ônibus']]]]);
    $signUp($known, $eats = ['restricao' => ['valor' => ['vegana'], 'consentimento' => true]]);
    // What she eats may only be read where she has a place, and the result is out: in the closed event.
    // Its competition is on the same days as this one, so there she only does reports.
    $reports = (int) $signUpFor($closedEvent, $known, ['rodadas' => ['relatorios']] + $eats)['relatorios'];
    foreach ([EstadoCandidatura::ELEGIVEL, EstadoCandidatura::SELECIONADO] as $state) {
        $s->candidaturas->mudar($reports, $state, 'selecao');
    }
}
// One part of the closed event has its result out, and the other not yet. Then it closes.
$s->publicacao->publicar($closedRounds['relatorios'], $hr);
$db->executar('UPDATE voluntario_campanha SET fecha_em = ? WHERE campanha_id = ?', [date('Y-m-d H:i:s', time() - 3600), $closedEvent]);
// Everybody works on the first and on the last day, and HR told them. Then HR moved Wilson on the last day, and told him again.
// Wanessa works on two activities that the sign-up form does not offer: one under Segurança, and one with nothing above it.
$s->publicacao->publicar($workRound, $hr);
$db->executar('UPDATE voluntario_campanha SET fecha_em = ? WHERE campanha_id = ?', [date('Y-m-d H:i:s', time() - 3600), $working]);
$activity = static fn(string $code): int => (int) $db->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$workRound, $code]);
$place = static fn(string $code, string $date): int => $s->demandas->salvar($workRound, null, ['atividades' => [$activity($code)], 'dia' => $date, 'quantidade' => count($workers)], $hr);
[$first, $last, $other] = [$place('projeto', $firstDay), $place('final', $lastDay), $place('projeto', $lastDay)];
$notOffered = [$place('seguranca-1', $firstDay), $place('transmissao', $lastDay)];
$s->orientacoes->salvar($activity('projeto'), 'https://chat.whatsapp.com/GrupoInventadoDosTestes', 'Encontro na porta 3, às 07:45.', $hr);
$tell = static function (array $who, string $message) use ($s, $hr, $workRound): void {
    $now = array_column($s->enviosAlocacao->previa($workRound, null, $hr)->itens, 'impressao', 'candidatura_id');
    $s->enviosAlocacao->enviar($workRound, array_intersect_key($now, array_flip($who)), $hr, $message);
};
foreach ($workers as $who => $candidacy) {
    foreach (str_contains($who, 'atividades6') ? $notOffered : [$first, $last] as $line) {
        $s->alocacoes->colocar($candidacy, Lugar::linha($line), new Mudanca($hr));
    }
}
$tell(array_values($workers), 'Leve sapato fechado e garrafa de água.');
$moved = [$workers['vol-atividades2-celular'], $workers['vol-atividades2-computador']];
foreach ($moved as $candidacy) {
    $s->alocacoes->mover($candidacy, $last, Lugar::linha($other), new Mudanca($hr, 'Motivo interno que ninguém pode ler'));
}
$tell($moved, 'Precisamos de você no Projeto também no último dia.');
// From now on whoever registers has to send a photo, as in the real program.
// Only now, because the people above registered without one.
$loader->carregar(['programa' => PROGRAM, 'cadastro' => ['foto' => 'obrigatoria'] + $signup['cadastro']], null);
// The queue has messages about all of the above. Only what the tests cause is sent.
$db->executar('DELETE FROM voluntario_email');
echo json_encode($told, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";
