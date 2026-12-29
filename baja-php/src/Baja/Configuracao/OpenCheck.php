<?php
declare(strict_types=1);

namespace Baja\Configuracao;

/**
 * Whether every config of the database opens in the editor and could be saved
 * again without a difference. Only reads (scripts/config-open-check.php).
 */
final class OpenCheck
{
    /** @return list<array{ConfigKind, string, string}> every config: kind, event, id ("" for a menu) */
    public static function all(): array
    {
        $all = [];
        $rows = ConfigStore::connection()->query(
            "SELECT 'prova', evento_id, prova_id FROM prova UNION ALL SELECT 'resultado', evento_id, resultado_id FROM resultado
             UNION ALL SELECT 'menu', evento_id, '' FROM evento ORDER BY 2, 1, 3"
        );
        foreach ($rows->fetchAll(\PDO::FETCH_NUM) as [$kind, $eventId, $id]) {
            $all[] = [ConfigKind::from($kind), (string) $eventId, (string) $id];
        }
        return $all;
    }

    /** The config as the editor sends it back when nobody typed anything. */
    public static function untouched(Draft $config): Draft
    {
        return new Draft($config->kind, $config->eventId, $config->id, $config->name, $config->provas, $config->json->pretty());
    }

    /**
     * @param callable(string): void $out
     * @return int 0 when every config is fine, 1 when one is not
     */
    public static function run(callable $out): int
    {
        $checked = 0;
        $different = [];
        $wrong = [];
        foreach (self::all() as [$kind, $eventId, $id]) {
            $config = ConfigStore::read($kind, $eventId, $id)?->config;
            if ($config === null) {
                continue;  // deleted since the list was made
            }
            $checked++;
            $name = trim("$kind->value $eventId $id");
            $typed = self::untouched($config);
            if (!$typed->sameAs($config)) {
                $different[] = $name;
                continue;
            }
            foreach (ConfigValidator::problems($typed, $config) as $problem) {
                if ($problem->blocks()) {
                    $different[] = "$name: would be refused: $problem->message";
                } elseif ($problem->severity === Problem::ERROR) {
                    $wrong[] = "$name, line $problem->line: " . ($problem->where === '' ? '' : "$problem->where: ") . $problem->message;
                }
            }
        }
        $out(count($wrong) . " errors that are already in stored configs. The editor shows them and they do not stop a save:\n");
        foreach ($wrong as $line) {
            $out("    $line\n");
        }
        $out("$checked configs checked, " . count($different) . " would not be saved as they are.\n");
        foreach ($different as $line) {
            $out("    $line\n");
        }
        return $different === [] ? 0 : 1;
    }
}
