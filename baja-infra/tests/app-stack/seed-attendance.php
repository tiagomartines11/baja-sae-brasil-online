<?php
declare(strict_types=1);

/**
 * The made-up people of the attendance's browser tests
 * (baja-web/tests/browser/presenca.spec.ts). Only seed-volunteers.php runs
 * this, and it lends what it uses to make people.
 *
 * AN EVENT FOR EACH TEST, AND FOR EACH DEVICE: the tests run at the same time,
 * and count marks. Each lasts three days, with the same people on all of them:
 *
 *     Projeto  the first three of the list, led by the leader of the event
 *     Final    the fourth
 *
 * "Presença Encerrada" ended yesterday. In the others today is the second day.
 */

use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;

/** code => [name, how many days ago it began] */
const ATTENDED = ['marca' => ['Presença', 1], 'semsinal' => ['Presença sem Sinal', 1], 'duas' => ['Presença a Dois', 1], 'acabou' => ['Presença Encerrada', 3]];
const ATTENDING = ['Aline Presente', 'Breno Presente', 'Célia Presente', 'Dário Presente'];

return [
    /** What the loader needs to know about these events. @param array<string, mixed> $round @param array<string, mixed> $like @return list<array<string, mixed>> */
    'campaigns' => static fn(string $device, array $round, array $like): array => array_map(
        static fn(string $code): array => ['codigo' => "teste-presenca-$code-$device", 'nome' => ATTENDED[$code][0] . " de $device", 'rodadas' => [['nome' => 'Etapa presencial'] + $round]] + $like, array_keys(ATTENDED)
    ),

    /** The people, once the events exist. @param array<string, mixed> $helpers what seed-volunteers.php makes people with */
    'people' => static function (string $device, array $helpers) use ($s, $db, $day, $firstDay): void {
        ['hr' => $hr, 'register' => $register, 'newcomer' => $newcomer, 'signUpFor' => $signUpFor, 'registration' => $registration, 'canConfirm' => $canConfirm, 'publish' => $publish] = $helpers;
        $rank = $s->cadastros->idDoCodigo('cargo', PROGRAM, 'assessor');
        $days = [$firstDay, $day('+61 days'), $day('+62 days')];
        $periods = array_map(static fn(string $d): array => ['inicio' => "$d 08:00", 'fim' => "$d 20:00"], $days);
        foreach (ATTENDED as $code => [, $ago]) {
            $campaign = $s->campanhas->id("teste-presenca-$code-$device");
            $round = $s->rodadas->idDaRodada("teste-presenca-$code-$device", 'presencial');
            $candidacies = [];
            foreach (ATTENDING as $i => $name) {
                $register($person = $newcomer("vol-$code$i-$device", "$name $device"));
                $candidacies[] = (int) $signUpFor($campaign, $person, ['rodadas' => ['presencial'], 'quando' => ['periodos' => $periods]])['presencial'];
                $s->analiseCadastros->aprovar($registration($person), $rank, $hr, semCpf: true);
            }
            $db->executar('UPDATE voluntario_campanha SET fecha_em = ? WHERE campanha_id = ?', [date('Y-m-d H:i:s', time() - 3600), $campaign]);
            $s->rodadas->gravarEvento($round, '26BR');
            $s->ajustes->mudarHoras($round, '08:00', '18:00', $hr);
            $s->ajustes->mudarLimite($round, 10, $hr);
            $s->regras->publicar($s->regras->salvar($round, ['elegibilidade' => []], $hr), $hr);
            $canConfirm($round);
            $activity = static fn(string $c): int => (int) $db->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$round, $c]);
            $lines = [];
            foreach ($days as $d) {
                foreach (['projeto' => 3, 'final' => 1] as $where => $places) {
                    $lines[] = [$s->demandas->salvar($round, null, ['atividades' => [$activity($where)], 'dia' => $d, 'quantidade' => $places], $hr), $where];
                }
            }
            $publish($round);
            // Wherever the selection put them, now they are there.
            $db->executar('DELETE a FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ?', [$round]);
            foreach ($lines as [$line, $where]) {
                foreach ($where === 'final' ? [$candidacies[3]] : array_slice($candidacies, 0, 3) as $candidacy) {
                    $s->alocacoes->colocar($candidacy, Lugar::linha($line), new Mudanca($hr, mesmoAssim: true, motivo: 'Preparado para o teste'));
                }
            }
            $register($leader = $newcomer("vol-lider$code-$device", "Lia Líder de $device"));
            $s->analiseCadastros->aprovar($registration($leader), $rank, $hr, semCpf: true);
            $s->lideres->nomear($activity('projeto'), $leader, $hr);

            // The days come closer: nobody could be put on a day that is over.
            foreach ($days as $i => $d) {
                $db->executar('UPDATE voluntario_demanda SET dia = ? WHERE rodada_id = ? AND dia = ?', [$day(sprintf('%+d days', $i - $ago)), $round, $d]);
            }
            [$first, $last] = [$day("-$ago days"), $day(sprintf('%+d days', 2 - $ago))];
            $db->executar('UPDATE voluntario_rodada SET inicio = ?, fim = ? WHERE rodada_id = ?', [$first, $last, $round]);
            $db->executar("UPDATE user_role SET valid_until = ? WHERE scope_type = 'atividade' AND scope_id = ?", ["$last 23:59:59", $activity('projeto')]);
        }
    },
];
