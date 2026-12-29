<?php
declare(strict_types=1);

/**
 * The made-up people of the kitchen's browser tests
 * (baja-web/tests/browser/gestao-cozinha.spec.ts). Only seed-volunteers.php
 * runs this, and it lends what it uses to make people.
 *
 * An event for each device, because the tests of both run at the same time and
 * give names to the same texts. The result is out. All work on the first day,
 * but Quico, who has a place and no work yet:
 *
 *     Nara    vegan, and wrote "amendoim"
 *     Otto    wrote " Amendoim", the same to a computer
 *     Pilar   wrote "não gosto de amendoim", which is not the same to a cook
 *     Quico   said nothing
 *
 * The caterer, vol-bufe, has the kitchen's role on the event 26BR, and no other.
 */

const DINERS = [
    'cozinha1' => ['Nara Nozes', ['vegana'], 'amendoim'],
    'cozinha2' => ['Otto Omelete', [], 'Amendoim'],
    'cozinha3' => ['Pilar Pimenta', [], 'não gosto de amendoim'],
    'cozinha4' => ['Quico Quieto', [], null],
];

return [
    /** What the loader needs to know about the event, made from the model of the others. @param array<string, mixed> $round @param array<string, mixed> $like @return array<string, mixed> */
    'campaign' => static fn(string $device, array $round, array $like): array => ['codigo' => "teste-cozinha-$device", 'nome' => "Cozinha de $device", 'rodadas' => [['nome' => 'Etapa presencial'] + $round]] + $like,

    /** The people, once the event exists. @param array<string, mixed> $helpers what seed-volunteers.php makes people with */
    'people' => static function (string $device, array $helpers) use ($s, $db, $day, $firstDay): void {
        ['hr' => $hr, 'register' => $register, 'newcomer' => $newcomer, 'signUpFor' => $signUpFor, 'registration' => $registration, 'canConfirm' => $canConfirm, 'publish' => $publish, 'staff' => $staff] = $helpers;
        $campaign = $s->campanhas->id("teste-cozinha-$device");
        $round = $s->rodadas->idDaRodada("teste-cozinha-$device", 'presencial');
        $candidacies = [];
        foreach (DINERS as $account => [$name]) {
            $register($person = $newcomer("vol-$account-$device", "$name $device"));
            $candidacies[$account] = (int) $signUpFor($campaign, $person, ['rodadas' => ['presencial'], 'quando' => ['periodos' => [['inicio' => "$firstDay 08:00", 'fim' => "$firstDay 20:00"]]]])['presencial'];
            $s->analiseCadastros->aprovar($registration($person), $s->cadastros->idDoCodigo('cargo', PROGRAM, 'assessor'), $hr, semCpf: true);
        }
        $db->executar('UPDATE voluntario_campanha SET fecha_em = ? WHERE campanha_id = ?', [date('Y-m-d H:i:s', time() - 3600), $campaign]);

        $s->rodadas->gravarEvento($round, '26BR');
        $s->ajustes->mudarHoras($round, '08:00', '18:00', $hr);
        $s->ajustes->mudarLimite($round, 10, $hr);
        $s->regras->publicar($s->regras->salvar($round, ['elegibilidade' => []], $hr), $hr);
        $canConfirm($round);
        $item = $s->itens->salvar($round, 'alimentacao', ['nome' => 'Restrições alimentares', 'tipo' => 'perguntas', 'formulario' => 'alimentacao', 'ordem' => 2, 'prazo' => $day('+20 days') . ' 23:59:59'], $hr->getUserId());
        $activity = (int) $db->valor("SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = 'projeto'", [$round]);
        $s->demandas->salvar($round, null, ['atividades' => [$activity], 'dia' => $firstDay, 'quantidade' => count(DINERS)], $hr);
        $publish($round);
        $db->executar('DELETE FROM voluntario_alocacao WHERE candidatura_id = ?', [$candidacies['cozinha4']]);

        foreach (DINERS as $account => [, $ticked, $text]) {
            if ($text !== null) {
                $s->itens->responder($item, $candidacies[$account], $s->itens->formulario($item, $candidacies[$account])['versao_id'], [
                    'restricao' => ['valor' => [...$ticked, 'outra'], 'consentimento' => true], 'restricao-outra' => ['valor' => $text, 'consentimento' => true],
                ]);
            }
        }

        $staff("vol-bufe-$device", PROGRAM);
        $db->executar("INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at) SELECT u.user_id, r.role_id, 'evento', '26BR', NOW() FROM user u JOIN role r ON r.code = 'volunteer_kitchen_reader' WHERE u.username = ?", ["vol-bufe-$device"]);
    },
];
