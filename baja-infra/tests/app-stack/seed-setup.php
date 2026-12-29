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
 *
 * And two events in draft. "Abertura de celular 2026" has all it needs to open,
 * 20 days from now. "Montagem de celular 2099" is copied from the first one,
 * years from now, and the competition of its second sign-up has no "Confirmar
 * presença".
 *
 * A test opens "Abertura". HR's other pages open on the newest event that is
 * not a draft, so it has to be older than the event of the other tests: it is
 * loaded with them, and not copied.
 */

return [
    /** What the loader needs to know, made from the model of the others. @param list<array<string, mixed>> $rounds the competition and the reports @param array<string, mixed> $like @return list<array<string, mixed>> */
    'campaigns' => static function (string $device, array $rounds, array $like) use ($day): array {
        $signUps = static fn(string $event, string $code, array $more): array => array_map(
            static fn(string $end, string $name, string $audience): array => ['codigo' => "teste-$code-$device$end", 'nome' => "$event, $name", 'evento_nome' => $event, 'publico' => $audience, 'rodadas' => $rounds] + $more + $like,
            ['', '-comissarios'], ['graduados', 'comissários'], ['formados', 'nao_formados']
        );
        return [
            ...$signUps("Preparo de $device 2026", 'preparo', []),
            ...$signUps("Abertura de $device 2026", 'abertura', ['estado' => 'rascunho', 'abre_em' => $day('+20 days') . ' 09:00:00', 'fecha_em' => $day('+30 days') . ' 23:59:59']),
        ];
    },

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
        $later = static fn(?string $when): ?string => $when === null ? null : (new DateTimeImmutable($when))->modify('+70 years')->format(strlen($when) > 10 ? 'Y-m-d H:i:s' : 'Y-m-d');
        $event = "Montagem de $device 2099";
        $s->copiaEvento->criar($event, array_map(static fn(array $c): array => [
            'campanha_id' => $c['campanha_id'], 'nome' => $event . strrchr($c['nome'], ','), 'abre_em' => $later($c['abre_em']), 'fecha_em' => $later($c['fecha_em']),
            'rodadas' => array_map(static fn(array $r): array => ['inicio' => $later($r['inicio']), 'fim' => $later($r['fim'])], array_column($c['rodadas'], null, 'rodada_id')),
            'prazos' => array_map($later, array_column(array_merge(...array_column($c['rodadas'], 'itens')), 'prazo', 'item_id')),
        ], $s->copiaEvento->previa($s->campanhas->id("teste-preparo-$device"), $hr)['campanhas']), true, $hr);
        $db->executar("DELETE i FROM voluntario_item i JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE i.tipo = 'confirmacao' AND r.conclusao = 'presenca' AND c.nome = ?", ["$event, comissários"]);
    },
];
