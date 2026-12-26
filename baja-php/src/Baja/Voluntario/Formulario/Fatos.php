<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use Baja\Voluntario\Disponibilidade;

/**
 * Questions whose answer fills in something the system knows about: the
 * person's days, their order of preference, and the rounds they want
 * (BAJAAPP-119).
 *
 * WHY. HR can write any question, and the system does not understand free
 * questions. Rules (stage 3) may only use facts, never an answer read
 * directly. The answer itself is also kept, as given that day.
 *
 * WHAT IS ABOUT THE PERSON, like their name or their education, is asked by
 * the profile (BAJAAPP-135), once, and a form cannot ask it again.
 */
final class Fatos
{
    /** These are about one round, so two questions may fill them in, one for each round. */
    public const DE_RODADA = ['disponibilidade', 'preferencia'];
    /** @var array<string, string[]> fact => types of question that can fill it in */
    private const TIPOS = ['disponibilidade' => ['dias', 'disponibilidade'], 'preferencia' => ['ordem'], 'rodadas' => ['varias']];
    /** What forms could ask before the profile did. */
    private const DO_PERFIL = '/^(pessoa|formacao[2-5]?|vinculo[2-5]?)\.|^relacao_equipes$/';

    /** Is this about the person, so that a form may not ask it? */
    public static function doPerfil(?string $fato): bool
    {
        return $fato !== null && preg_match(self::DO_PERFIL, $fato) === 1;
    }

    /** Can this question fill in the fact it names? */
    public static function conferir(array $p): void
    {
        if (self::doPerfil($p['fato'])) {
            throw Definicao::erro($p['codigo'], "o fato {$p['fato']} é do perfil da pessoa, que já pergunta isso. Tire esta pergunta do formulário");
        }
        $tipos = self::TIPOS[$p['fato']] ?? throw Definicao::erro($p['codigo'], 'não conheço o fato "' . $p['fato'] . '"');
        if (!in_array($p['tipo'], $tipos, true)) {
            throw Definicao::erro($p['codigo'], "o fato {$p['fato']} pede uma pergunta do tipo " . implode(' ou ', $tipos));
        }
        $opcoesDe = ['preferencia' => 'atividades', 'rodadas' => 'rodadas'][$p['fato']] ?? null;
        if ($opcoesDe !== $p['opcoes_de']) {
            throw Definicao::erro($p['codigo'], "o fato {$p['fato']} pede \"opcoes_de\": \"$opcoesDe\"");
        }
    }

    /**
     * The facts in these answers, for whoever has the candidacy to write.
     *
     * @param list<array<string, mixed>> $perguntas
     * @param array<string, mixed> $respostas from Respostas::conferir()
     * @return array{rodadas: string[]|null, disponibilidade: array<int, ?Disponibilidade>, preferencia: array<int, string[]>} rodadas: null when the form does not ask; the other two by round, only the ones it asks about
     */
    public static function em(array $perguntas, array $respostas): array
    {
        $fatos = ['rodadas' => null, 'disponibilidade' => [], 'preferencia' => []];
        foreach ($perguntas as $p) {
            $valor = $respostas[$p['codigo']] ?? null;
            switch ($p['fato']) {
                case 'rodadas':
                    $fatos['rodadas'] = array_column($valor ?? [], 'codigo');
                    break;
                case 'disponibilidade':
                    $fatos['disponibilidade'][$p['rodada_id']] = $valor;
                    break;
                case 'preferencia':
                    $fatos['preferencia'][$p['rodada_id']] = array_column($valor ?? [], 'codigo');
                    break;
            }
        }
        return $fatos;
    }
}
