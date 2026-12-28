<?php
declare(strict_types=1);

/**
 * The made-up people of the browser tests of the judge area's roles, and of
 * writing the allocation into the history
 * (baja-web/tests/browser/gestao-papeis.spec.ts). Only seed-volunteers.php
 * runs this, and it lends what it uses to make people.
 *
 * TWO EVENTS FOR EACH DEVICE, both with the result out:
 *
 *     Papéis          on a made-up event of the site, 99ZT, which is not over.
 *                     Yara and Zeca work in "Suspensão", judged there in the
 *                     prova SUS. Which role it needs, nobody said yet
 *     Evento Passado  it ended yesterday. Vera worked in it, on one day
 *
 * vol-chefe has HR's role, and manages 99ZT too: only so somebody may say what
 * an activity needs and also give judges their roles.
 */

use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;

/** code => [name, the event of the site, activity, account => name] */
const JUDGED = [
    'papeis' => ['Papéis', '99ZT', 'projeto-suspensao', ['papeis1' => 'Yara Ypê', 'papeis2' => 'Zeca Zebra']],
    'passado' => ['Evento Passado', '26BR', 'projeto', ['passado1' => 'Vera Veterana']],
];

return [
    /** What the loader needs to know about these events. @param array<string, mixed> $round @param array<string, mixed> $like @return list<array<string, mixed>> */
    'campaigns' => static fn(string $device, array $round, array $like): array => array_map(
        static fn(string $code): array => ['codigo' => "teste-$code-$device", 'nome' => JUDGED[$code][0] . " de $device", 'rodadas' => [['nome' => 'Etapa presencial'] + $round]] + $like, array_keys(JUDGED)
    ),

    /** The people, once the events exist. @param array<string, mixed> $helpers what seed-volunteers.php makes people with */
    'people' => static function (string $device, array $helpers) use ($s, $db, $day, $firstDay): void {
        ['hr' => $hr, 'register' => $register, 'newcomer' => $newcomer, 'signUpFor' => $signUpFor, 'registration' => $registration, 'canConfirm' => $canConfirm, 'publish' => $publish, 'staff' => $staff] = $helpers;
        foreach (JUDGED as $code => [, $event, $activityCode, $who]) {
            $campaign = $s->campanhas->id("teste-$code-$device");
            $round = $s->rodadas->idDaRodada("teste-$code-$device", 'presencial');
            $candidacies = [];
            foreach ($who as $account => $name) {
                $register($person = $newcomer("vol-$account-$device", "$name $device"));
                $candidacies[] = (int) $signUpFor($campaign, $person, ['rodadas' => ['presencial'], 'quando' => ['periodos' => [['inicio' => "$firstDay 08:00", 'fim' => "$firstDay 20:00"]]]])['presencial'];
                $s->analiseCadastros->aprovar($registration($person), $s->cadastros->idDoCodigo('cargo', PROGRAM, 'assessor'), $hr, semCpf: true);
            }
            $db->executar('UPDATE voluntario_campanha SET fecha_em = ? WHERE campanha_id = ?', [date('Y-m-d H:i:s', time() - 3600), $campaign]);
            $s->rodadas->gravarEvento($round, $event);
            $s->ajustes->mudarHoras($round, '08:00', '18:00', $hr);
            $s->ajustes->mudarLimite($round, 10, $hr);
            $s->regras->publicar($s->regras->salvar($round, ['elegibilidade' => []], $hr), $hr);
            $canConfirm($round);
            $activity = (int) $db->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$round, $activityCode]);
            $line = $s->demandas->salvar($round, null, ['atividades' => [$activity], 'dia' => $firstDay, 'quantidade' => count($who)], $hr);
            $publish($round);
            // Wherever the selection put them, now they are there.
            $db->executar('DELETE a FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ?', [$round]);
            foreach ($candidacies as $candidacy) {
                $s->alocacoes->colocar($candidacy, Lugar::linha($line), new Mudanca($hr, mesmoAssim: true, motivo: 'Preparado para o teste'));
            }
            if ($code === 'papeis') {
                $db->executar("UPDATE voluntario_atividade SET prova_id = 'SUS' WHERE atividade_id = ?", [$activity]);
            } else {
                // The day it was to happen is over.
                $db->executar('UPDATE voluntario_rodada SET inicio = ?, fim = ? WHERE rodada_id = ?', [$day('-1 day'), $day('-1 day'), $round]);
                $db->executar('UPDATE voluntario_demanda SET dia = ? WHERE rodada_id = ?', [$day('-1 day'), $round]);
            }
        }
        $staff("vol-chefe-$device", PROGRAM, 'volunteer_hr');
        $db->executar("INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at) SELECT u.user_id, r.role_id, 'evento', '99ZT', NOW() FROM user u JOIN role r ON r.code = 'event_manager' WHERE u.username = ?", ["vol-chefe-$device"]);
    },
];
