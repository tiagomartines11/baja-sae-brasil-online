<?php
declare(strict_types=1);

/**
 * The events that the browser tests of "Preparar" set up
 * (baja-web/tests/browser/gestao-preparar.spec.ts). Only seed-volunteers.php
 * runs this, and it lends what it uses to make people.
 *
 * For each device, "Preparo de celular 2026": two sign-ups, one for graduates
 * and one for students, each with reports and a competition. Paula and Pedro
 * signed up for the first one, and it closed. Its competition has a demand of
 * 3 lines, two activities people can choose, and items to be asked.
 */

return [
    /** What the loader needs to know, made from the model of the others. @param list<array<string, mixed>> $rounds the competition and the reports @param array<string, mixed> $like @return list<array<string, mixed>> */
    'campaigns' => static fn(string $device, array $rounds, array $like): array => array_map(
        static fn(string $code, string $name, string $audience): array => ['codigo' => "teste-preparo-$device$code", 'nome' => "Preparo de $device 2026, $name", 'evento_nome' => "Preparo de $device 2026", 'publico' => $audience, 'rodadas' => $rounds] + $like,
        ['', '-comissarios'], ['graduados', 'comissários'], ['formados', 'nao_formados']
    ),

    /** @param array<string, mixed> $helpers what seed-volunteers.php makes people with */
    'people' => static function (string $device, array $helpers) use ($s, $db, $day, $firstDay, $lastDay): void {
        ['hr' => $hr, 'register' => $register, 'newcomer' => $newcomer, 'signUpFor' => $signUpFor, 'canConfirm' => $canConfirm] = $helpers;
        foreach (['', '-comissarios'] as $code) {
            $campaign = $s->campanhas->id("teste-preparo-$device$code");
            $round = $s->rodadas->idDaRodada("teste-preparo-$device$code", 'presencial');
            $s->ajustes->mudarHoras($round, '08:00', '18:00', $hr);
            $canConfirm($round);
            $s->itens->salvar($round, 'alimentacao', ['nome' => 'Restrições alimentares', 'tipo' => 'perguntas', 'formulario' => 'alimentacao', 'ordem' => 2, 'prazo' => $day('+25 days') . ' 23:59:59'], $hr->getUserId());
            $activity = (int) $db->valor("SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = 'projeto'", [$round]);
            foreach ($code === '' ? [[$firstDay, 3], [$firstDay, 1], [$lastDay, 2]] : [] as [$when, $people]) {
                $s->demandas->salvar($round, null, ['atividades' => [$activity], 'dia' => $when, 'quantidade' => $people], $hr);
            }
            foreach ($code === '' ? ['preparo1' => 'Paula Preparo', 'preparo2' => 'Pedro Preparo'] : [] as $account => $name) {
                $register($person = $newcomer("vol-$account-$device", "$name $device"));
                $signUpFor($campaign, $person);
            }
            $db->executar('UPDATE voluntario_campanha SET fecha_em = ? WHERE campanha_id = ?', [date('Y-m-d H:i:s', time() - 3600), $campaign]);
        }
    },
];
