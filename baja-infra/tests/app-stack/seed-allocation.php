<?php
declare(strict_types=1);

/**
 * The made-up people of the allocation's browser tests
 * (baja-web/tests/browser/gestao-alocacao*.spec.ts). Only seed-volunteers.php
 * runs this, and it lends what it uses to make people.
 *
 * AN EVENT FOR EACH TEST, AND FOR EACH DEVICE. A change is refused when anything
 * in the same event changed since HR looked. The tests run at the same time, so
 * two of them in one event would disturb each other.
 *
 * In all of them the result is out, a normal day is from 08:00 to 18:00, whoever
 * has nothing else on the first day goes to Segurança, and NOBODY WAS TOLD
 * ANYTHING YET. On the first day the demand asks for two people in Projeto and
 * one in Final:
 *
 *     Projeto  0 of 2, or 1 of 2 with the first person of the list
 *     Final    1 of 1, the second person of the list
 *
 * Everybody else is free. In "Quadro" two of them asked for an activity (ASKED).
 * In "Proposta" the selection ran twice and NOTHING WAS PUBLISHED: nobody has a
 * place there yet, and the demand is another one, written below.
 *
 * The third event is happening now: it began yesterday,
 * and its normal day lasts the whole day, so that at any hour a test runs the
 * work of today has begun and is not over.
 */

use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;

/** code => [name, is it happening now, account => name] */
const ALLOCATIONS = [
    'troca' => ['Alocação', false, ['troca1' => 'Alda Alocada', 'troca2' => 'Bruno Bancada', 'troca3' => 'Cora Curinga', 'troca4' => 'Davi Distante']],
    'corrida' => ['Alocação a Dois', false, ['corrida1' => 'Elba Escalada', 'corrida2' => 'Fábio Final']],
    'agora' => ['Evento de Hoje', true, ['agora1' => 'Gina Agora', 'agora2' => 'Hugo Agora', 'agora3' => 'Iris Agora']],
    'aviso' => ['Avisos', false, ['aviso1' => 'Jonas Avisado', 'aviso2' => 'Kátia Avisada', 'aviso3' => 'Leila Avisada']],
    'lugar' => ['Lugares Vazios', false, ['lugar1' => 'Olga Ocupada', 'lugar2' => 'Pedro Ocupado', 'lugar3' => 'Quim Livre', 'lugar4' => 'Rosa Livre']],
    'impede' => ['Alocação com Impedimento', false, ['impede1' => 'Vilma Impedida', 'impede2' => 'Xavier Avisado']],
    'sinal' => ['Balcão sem Sinal', false, ['sinal1' => 'Yara Escalada', 'sinal2' => 'Zeca Escalado']],
    'balcao' => ['Balcão', false, ['balcao1' => 'Sara Escalada', 'balcao2' => 'Tomé Escalado']],
    'mapa' => ['Mapa', false, ['mapa1' => 'Nina Mapeada', 'mapa2' => 'Otto Mapeado', 'mapa3' => 'Peri Mapeado', 'mapa4' => 'Quel Mapeada']],
    'toque' => ['Dia sem Arrastar', false, ['toque1' => 'Rui Tocado', 'toque2' => 'Sol Tocada', 'toque3' => 'Tina Tocada']],
    'quadro' => ['Quadro', false, ['quadro1' => 'Ada Quadro', 'quadro2' => 'Bento Quadro', 'quadro3' => 'Caio Quadro', 'quadro4' => 'Duda Distante']],
    'proposta' => ['Proposta', false, ['proposta1' => 'Edu Proposto', 'proposta2' => 'Flor Proposta', 'proposta3' => 'Gil Proposto', 'proposta4' => 'Heli Distante']],
    'tecla' => ['Alocação sem Mouse', false, ['tecla1' => 'Mara Teclado', 'tecla2' => 'Noel Teclado']],
];
/** Who asked for which activity. Ada works in Projeto and asked for Final: outside of what she wanted. */
const ASKED = ['quadro1' => ['final'], 'quadro2' => ['final'], 'proposta1' => ['projeto', 'final'], 'proposta2' => ['final']];

return [
    /** What the loader needs to know about these events, made from the models of the others. @param array<string, mixed> $round @param array<string, mixed> $like @return list<array<string, mixed>> */
    'campaigns' => static function (string $device, array $round, array $like) use ($day): array {
        $campaigns = [];
        foreach (ALLOCATIONS as $code => [$name, $isNow]) {
            $dates = $isNow ? ['inicio' => $day('-1 day'), 'fim' => $day('+1 day')] : [];
            $campaigns[] = ['codigo' => "teste-aloca-$code-$device", 'nome' => "$name de $device", 'rodadas' => [['nome' => 'Etapa presencial'] + $dates + $round]] + $like;
        }
        return $campaigns;
    },

    /** The people, once the events exist. @param array<string, mixed> $helpers what seed-volunteers.php makes people with */
    'people' => static function (string $device, array $helpers) use ($s, $db, $day, $firstDay): void {
        ['hr' => $hr, 'register' => $register, 'newcomer' => $newcomer, 'signUpFor' => $signUpFor, 'registration' => $registration, 'canConfirm' => $canConfirm, 'publish' => $publish] = $helpers;
        $rank = $s->cadastros->idDoCodigo('cargo', PROGRAM, 'assessor');
        foreach (ALLOCATIONS as $code => [, $isNow, $who]) {
            $campaign = $s->campanhas->id("teste-aloca-$code-$device");
            $round = $s->rodadas->idDaRodada("teste-aloca-$code-$device", 'presencial');
            $days = $isNow ? [$day('-1 day'), $day('today'), $day('+1 day')] : [$firstDay, $day('+61 days'), $day('+62 days')];
            $first = $isNow ? $day('today') : $firstDay;
            [$from, $to] = $isNow ? ['00:00', '23:59'] : ['08:00', '18:00'];

            $people = [];
            foreach ($who as $account => $name) {
                $register($person = $newcomer("vol-$account-$device", "$name $device"));
                // Any hour of these days, except for "Distante", who is only there on the last one.
                $free = str_contains($name, 'Distante') ? [end($days)] : $days;
                $periods = array_map(static fn(string $d): array => ['inicio' => "$d 00:00", 'fim' => (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d 00:00')], $free);
                $people[$account] = [$person, (int) $signUpFor($campaign, $person, ['rodadas' => ['presencial'], 'quando' => ['periodos' => $periods]] + (isset(ASKED[$account]) ? ['preferencia' => ASKED[$account]] : []))['presencial']];
                $s->analiseCadastros->aprovar($registration($person), $rank, $hr, semCpf: true);
            }
            $db->executar('UPDATE voluntario_campanha SET fecha_em = ? WHERE campanha_id = ?', [date('Y-m-d H:i:s', time() - 3600), $campaign]);

            $s->rodadas->gravarEvento($round, '26BR');
            $s->ajustes->mudarHoras($round, $from, $to, $hr);
            $s->ajustes->mudarLimite($round, 10, $hr);
            $s->regras->publicar($s->regras->salvar($round, ['elegibilidade' => []], $hr), $hr);
            $canConfirm($round);
            $activity = static fn(string $c): int => (int) $db->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$round, $c]);
            $ask = static fn(string $c, string $date, int $n): int => $s->demandas->salvar($round, null, ['atividades' => [$activity($c)], 'dia' => $date, 'quantidade' => $n], $hr);
            if ($code === 'proposta') {
                // At first one place, so one person gets in. Then more places than people who can come: two more get in, and one place stays empty. Heli comes only on the last day, when nobody is needed.
                $ask('projeto', $first, 1);
                $s->selecoes->rodar($round, $hr);
                array_map($ask, ['projeto', 'final', 'seguranca'], [$first, $first, $first], [1, 1, 1]);
                $s->selecoes->rodar($round, $hr);
                continue;
            }
            // The selection only takes people for some work. This is work for everybody, and is gone right after.
            foreach ($days as $date) {
                $ask('seguranca', $date, count($who));
            }
            $publish($round);
            $db->executar('DELETE a FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ?', [$round]);
            $db->executar('DELETE FROM voluntario_demanda WHERE rodada_id = ?', [$round]);

            [$project, $final] = [$ask('projeto', $first, 2), $ask('final', $first, 1)];
            $s->lugaresPadrao->definir($round, $first, $activity('seguranca'), null, $hr);
            $candidacies = array_column(array_values($people), 1);
            foreach ([$project, $final] as $i => $line) {
                $s->alocacoes->colocar($candidacies[$i], Lugar::linha($line), new Mudanca($hr, mesmoAssim: true, motivo: 'Preparado para o teste'));
            }
            if ($code === 'impede') {
                // She works in Segurança on the second day, and then HR decided that she may not. Nobody can tell her anything until that is solved.
                $s->alocacoes->colocar($candidacies[0], Lugar::linha($ask('seguranca', $days[1], 1)), new Mudanca($hr, mesmoAssim: true, motivo: 'Preparado para o teste'));
                $s->relacoes->restringir($s->relacoes->ler($people['impede1'][0], PROGRAM)['relacao_id'], 'Preparado para o teste', $hr, [], [$s->cadastros->idDoCodigo('atividade_catalogo', PROGRAM, 'seguranca')]);
            }
        }
    },
];
