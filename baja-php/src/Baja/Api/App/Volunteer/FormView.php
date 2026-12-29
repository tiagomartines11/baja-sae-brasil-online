<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Voluntario\Formulario\ValoresConhecidos;

/**
 * A form as the page gets it: Formularios::montar() without what is only
 * ours (the facts, the numbers of questions and rounds).
 *
 * The types of question, the conditions ("show_if") and the format of the
 * answers keep the words of docs/voluntarios.md, because whoever writes a
 * form writes those same words in its JSON file.
 */
final class FormView
{
    /**
     * @param array<string, mixed> $form Formularios::montar()
     * @return array<string, mixed>
     */
    public static function form(array $form): array
    {
        return ['version_id' => $form['versao_id'], 'sections' => array_map(static fn(array $s): array => [
            'title' => $s['titulo'], 'help' => $s['ajuda'], 'show_if' => $s['so_se'], 'questions' => array_map(self::question(...), $s['perguntas']),
        ], $form['secoes'])];
    }

    /** @param array<string, mixed> $q */
    private static function question(array $q): array
    {
        $limits = $q['limites'] ?? [];
        return [
            'code' => $q['codigo'], 'type' => $q['tipo'], 'text' => $q['enunciado'], 'help' => $q['ajuda'],
            'required' => $q['obrigatoria'], 'show_if' => $q['so_se'],
            'min' => $limits['min'] ?? null, 'max' => $limits['max'] ?? null, 'whole_numbers' => $limits['inteiro'] ?? true,
            'options' => $q['opcoes'] === null ? null : array_map(static fn(array $o): array => ['code' => $o['codigo'], 'label' => $o['rotulo']], $q['opcoes']),
            'first_day' => $q['primeiro_dia'], 'last_day' => $q['ultimo_dia'],
            'sensitive' => $q['sensivel'], 'agreement' => $q['texto'] === null ? null : self::text($q['texto']),
            // Shown masked, and may stay blank when we have it.
            'is_cpf' => $q['fato'] === 'pessoa.cpf',
            // With only one part, the page does not ask.
            'is_parts' => $q['fato'] === 'rodadas',
        ];
    }

    /**
     * A text to read or accept, such as the privacy notice.
     *
     * @param array<string, mixed> $text Textos::ler()
     */
    public static function text(array $text): array
    {
        return ['id' => (int) $text['texto_id'], 'title' => $text['titulo'], 'version' => $text['versao'], 'url' => $text['endereco'], 'body' => $text['corpo']];
    }

    /**
     * The rules for volunteers of a program, which people have to agree with
     * once for each version. Null: the program has none.
     *
     * @param array<string, mixed>|null $rules AceiteRegras::ler()
     */
    public static function rules(?array $rules): ?array
    {
        return $rules === null ? null : self::text($rules) + ['is_accepted' => $rules['aceita'], 'have_changed' => $rules['mudaram']];
    }

    /**
     * A form somebody sent, to read: the questions as they were asked that
     * day. Sensitive answers and CPFs only say that there is one.
     *
     * @param list<array<string, mixed>> $answers Envios::ler()
     * @return list<array{type: string, text: string, value: mixed}>
     */
    public static function answers(array $answers): array
    {
        return array_map(static fn(array $a): array => [
            'type' => $a['tipo'], 'text' => $a['enunciado'],
            'value' => match (true) {
                $a['tipo'] === 'escolha' && is_array($a['valor']) => $a['valor']['rotulo'],
                in_array($a['tipo'], ['varias', 'ordem'], true) && is_array($a['valor']) => array_column($a['valor'], 'rotulo'),
                // Stored as periods; the page gets them as it sent them.
                in_array($a['tipo'], ['dias', 'disponibilidade'], true) && is_array($a['valor']) => ValoresConhecidos::paraEntrada($a, $a['valor']),
                default => $a['valor'],
            },
        ], $answers);
    }
}
