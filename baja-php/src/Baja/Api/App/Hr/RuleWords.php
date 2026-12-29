<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

/**
 * The rules of a round, from the names of the service (DefinicaoRegras) to
 * the page's, and back. Only names: what is a valid rule is the service's
 * to say. A name the page made up goes through as it is, and the service
 * refuses it.
 */
final class RuleWords
{
    private const BLOCKS = ['eligibility' => 'elegibilidade', 'newcomers_percent' => 'reserva_novatos', 'priorities' => 'prioridades', 'tie_breakers' => 'desempates', 'settings' => 'ajustes'];
    private const RULE = ['kind' => 'tipo', 'years' => 'anos', 'name' => 'nome', 'formula' => 'formula', 'public_text' => 'texto_publico', 'limit' => 'limite'];
    private const SETTINGS = ['previous_round' => 'rodada_anterior', 'report_rounds' => 'rodadas_de_relatorio', 'scarce_days' => 'dias_escassos', 'least_days' => 'dias_minimos', 'certainty' => 'certeza'];

    /** @param array<string, mixed> $definition as the service gives it, with every key there */
    public static function toPage(array $definition): array
    {
        return self::rename($definition, array_flip(self::BLOCKS), array_flip(self::RULE), array_flip(self::SETTINGS));
    }

    /** @param array<string, mixed> $rules what the page sent */
    public static function fromPage(array $rules): array
    {
        return self::rename($rules, self::BLOCKS, self::RULE, self::SETTINGS);
    }

    /**
     * "elegibilidade.2" becomes "eligibility.2", and its message loses the name
     * of the place: the page shows it there.
     *
     * @param array<string, string> $errors
     * @return array<string, string>
     */
    public static function errors(array $errors): array
    {
        $fields = [];
        foreach ($errors as $where => $message) {
            $parts = explode('.', $where, 2);
            $names = $parts[0] === 'ajustes' ? array_flip(self::SETTINGS) : [];
            $field = (array_flip(self::BLOCKS)[$parts[0]] ?? $parts[0]) . (isset($parts[1]) ? '.' . ($names[$parts[1]] ?? $parts[1]) : '');
            $message = str_starts_with($message, "$where: ") ? substr($message, strlen("$where: ")) : $message;
            $fields[$field] = mb_strtoupper(mb_substr($message, 0, 1)) . mb_substr($message, 1);
        }
        return $fields;
    }

    /**
     * @param array<string, string> $blocks
     * @param array<string, string> $rule
     * @param array<string, string> $settings
     */
    private static function rename(array $from, array $blocks, array $rule, array $settings): array
    {
        $to = [];
        foreach ($from as $name => $value) {
            $newName = $blocks[$name] ?? $name;
            $to[$newName] = match (true) {
                !is_array($value) => $value,
                in_array($newName, ['settings', 'ajustes'], true) => self::names($value, $settings),
                default => array_map(static fn(mixed $b): mixed => is_array($b) ? self::names($b, $rule) : $b, $value),
            };
        }
        return $to;
    }

    /** @param array<string, string> $names */
    private static function names(array $from, array $names): array
    {
        $to = [];
        foreach ($from as $name => $value) {
            $to[$names[$name] ?? $name] = $value;
        }
        return $to;
    }
}
