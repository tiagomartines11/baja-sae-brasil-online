<?php
declare(strict_types=1);

namespace Baja\Juiz;

use Baja\Evento\EventLocked;
use Baja\Model\JSON\Field;
use Baja\Notas\Conflict;
use Baja\Notas\SaveOutcome;
use Baja\Site\Html;
use DateTimeImmutable;

/**
 * What the judge reads when a save was refused (Baja\Notas\ScoreSaver): why,
 * and what to do. The form below it still holds everything they typed.
 *
 * When somebody else saved the car meanwhile, every field that differs is
 * listed with both values, who saved the other one and when. There is no
 * "save anyway" button: the judge sees the values, corrects what is needed,
 * and saves again, now over the new version.
 */
final class RefusedSave
{
    /**
     * The rows at the top of the form's table; '' when nothing was refused.
     *
     * @param Field[] $fields the prova's fields, for their names
     */
    public static function banner(?SaveOutcome $outcome, array $fields): string
    {
        if ($outcome === null || !$outcome->wasRefused()) {
            return '';
        }
        $nothing = $outcome->clearing ? 'Nada foi apagado.' : 'Nada foi salvo.';
        $text = match ($outcome->status) {
            SaveOutcome::INVALID => 'Nada foi salvo. Corrija e salve de novo:' . self::list($outcome->errors),
            SaveOutcome::CONFLICT => Html::e($nothing . ' ' . self::whatHappened($outcome->conflict)) . self::differences($outcome, $fields),
            SaveOutcome::EVENT_ENDED => Html::e($nothing . ' ' . EventLocked::MESSAGE . ($outcome->clearing ? '' : ' O que você digitou está abaixo.')),
            SaveOutcome::BUSY => Html::e($nothing . ' A contagem de voltas está ocupada com outra operação. O que você digitou está abaixo: tente de novo.'),
            default => 'Erro no servidor: a nota pode não ter sido salva. O que você digitou está abaixo: tente de novo.',
        };
        return '<tr><td colspan="2" role="alert" style="color: red; font-weight: bold;">' . $text . '</td></tr>';
    }

    /** What is stored now in a field that differs, to stand under it; '' for the others. */
    public static function noteFor(?SaveOutcome $outcome, Field $field): string
    {
        $difference = $outcome?->conflict?->fields[(string) $field->getCode()] ?? null;
        if ($difference === null) {
            return '';
        }
        return '<tr><td colspan="2" style="color: red;">↑ Gravado agora: <b>' . Html::e(self::shown($field, $difference['stored'])) . '</b></td></tr>';
    }

    private static function whatHappened(Conflict $conflict): string
    {
        $what = $conflict->deleted ? 'apagou esta nota' : 'salvou este carro';
        return ($conflict->by !== null ? '"' . $conflict->by . '"' : 'Outra pessoa') . ' ' . $what . ($conflict->at !== null ? ' ' . self::when($conflict->at) : '')
            . ', depois que você abriu esta tela.';
    }

    /** @param Field[] $fields */
    private static function differences(SaveOutcome $outcome, array $fields): string
    {
        $lines = [];
        foreach ($fields as $field) {
            $difference = $outcome->conflict->fields[(string) $field->getCode()] ?? null;
            if ($difference !== null) {
                $lines[] = $field->getName() . ': você tem ' . self::shown($field, $difference['typed']) . ', está gravado ' . self::shown($field, $difference['stored']);
            }
        }
        $todo = $outcome->clearing ? 'Se ainda quiser apagar, aperte o botão de novo.'
            : 'Abaixo está o que você digitou. Confira, corrija o que for preciso e salve de novo.';
        return ($lines === [] ? ' ' : self::list($lines)) . Html::e($todo);
    }

    /** @param array<string> $lines */
    private static function list(array $lines): string
    {
        return '<ul style="margin: 4px 0; padding: 0; list-style-position: inside;">' . implode('', array_map(fn(string $line) => '<li>' . Html::e($line) . '</li>', $lines)) . '</ul>';
    }

    /** A value as the judge sees it in the form: the text of an option, not its code. */
    private static function shown(Field $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '(vazio)';
        }
        if ($field->getType() === 'enum-assoc') {
            foreach ((array) $field->getOptions() as $option) {
                if (is_array($option) && (string) ($option[1] ?? '') === (string) $value) {
                    return (string) $option[0];
                }
            }
        }
        return is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    /** "às 14:32", or with the day when it was not today. */
    private static function when(string $at): string
    {
        $time = new DateTimeImmutable($at);
        return ($time->format('Y-m-d') === date('Y-m-d') ? '' : 'em ' . $time->format('d/m') . ' ') . 'às ' . $time->format('H:i');
    }
}
