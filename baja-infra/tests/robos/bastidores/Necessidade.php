<?php
declare(strict_types=1);

namespace Robos;

/**
 * What the robots' event needs: how many people, where and when, and the
 * rules of who goes first. Invented, but with one of each thing the system
 * offers, so that a season goes through all of them.
 *
 * It only makes lists. Selecao.php sends them to the system.
 */
final class Necessidade
{
    /** The normal day. The robots say "08:00 to 18:00" when they are free all day. */
    public const HORAS = ['08:00', '18:00'];
    /** How many requests of head judges may count. */
    public const PEDIDOS = 2;

    /** Fewer places than people, so that there is a waitlist. */
    public static function limite(int $inscritos): int
    {
        return max(3, intdiv($inscritos * 2, 5));
    }

    /**
     * @param array<string, mixed> $opcoes what a line may have, from Demandas::opcoes()
     * @return list<array<string, mixed>> as Demandas::salvar() takes them
     */
    public static function linhas(array $opcoes, int $limite): array
    {
        $atividades = array_column($opcoes['atividades'], 'atividade_id');
        [$primeira, $ultima] = [$atividades[0], $atividades[count($atividades) - 1]];
        [$abre, $encerra] = [$opcoes['dias'][0], $opcoes['dias'][count($opcoes['dias']) - 1]];
        $porDia = max(2, intdiv($limite * 7, 10)); // Less than the limit: not everybody can come every day.
        $linhas = [];
        foreach ($opcoes['dias'] as $dia) {
            foreach ($atividades as $i => $atividade) {
                $quantidade = intdiv($porDia, count($atividades)) + (int) ($i < $porDia % count($atividades));
                if ($quantidade > 0) {
                    // The first activity wants some experience: the second rank or higher.
                    $linhas[] = ['atividades' => [$atividade], 'dia' => $dia, 'quantidade' => $quantidade, 'cargo_id' => $i === 0 ? $opcoes['cargos'][1]['cargo_id'] ?? null : null];
                }
            }
        }
        $linhas[] = ['atividades' => array_values(array_unique([$ultima, $primeira])), 'dia' => $abre, 'quantidade' => 1, 'nota' => 'Duas atividades, uma depois da outra'];
        $linhas[] = ['atividades' => [$ultima], 'dia' => $encerra, 'quantidade' => 1, 'inicio' => '14:00', 'fim' => '17:00'];
        // Nobody can do these two, and they must stay empty: no robot is free at night, and none has a credential.
        $linhas[] = ['atividades' => [$ultima], 'dia' => $abre, 'quantidade' => 1, 'inicio' => '22:00', 'fim' => '02:00'];
        if ($opcoes['credenciais'] !== []) {
            $linhas[] = ['atividades' => [$ultima], 'dia' => $abre, 'quantidade' => 1, 'tipo_credencial_id' => $opcoes['credenciais'][0]['tipo_credencial_id']];
        }
        return $linhas;
    }

    /**
     * One of each kind of block. Only the first rule may keep somebody out by
     * itself, because it has a text for them to read.
     *
     * @param list<string> $dias of the event
     * @return array<string, mixed> as Regras::salvar() takes it
     */
    public static function regras(array $dias): array
    {
        return [
            'elegibilidade' => [
                ['tipo' => 'formula', 'nome' => 'Um dia inteiro', 'formula' => '$dias_inteiros >= 1', 'texto_publico' => 'Teste: esta parte do evento precisa de pelo menos um dia inteiro.'],
                ['tipo' => 'formula', 'nome' => 'Situação', 'formula' => "\$situacao != 'suspenso'", 'texto_publico' => null],
            ],
            'reserva_novatos' => 10,
            'prioridades' => [
                ['nome' => 'Comitê nacional', 'formula' => '$comite_nacional'],
                ['nome' => 'Quem já veio', 'formula' => '$eventos >= 1 || $participacoes_declaradas >= 1'],
                ['nome' => 'Primeiro dia', 'formula' => '$dias_escassos >= 1'],
            ],
            'desempates' => [['tipo' => 'encaixe'], ['tipo' => 'pedido_do_chefe', 'limite' => self::PEDIDOS], ['tipo' => 'ficou_de_fora'], ['tipo' => 'formula', 'nome' => 'Mais eventos', 'formula' => '$eventos']],
            'ajustes' => ['dias_escassos' => [$dias[0]], 'dias_minimos' => 1],
        ];
    }
}
