<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Loading;

use Baja\Evento\EventCode;

/**
 * The record of v6.1: a folder with what the results site showed for every
 * event, made by its runbook. Only read, and it never enters the repository.
 *
 *   lista.tsv                           event, resultado (or NULL), for every one there was
 *   eventos.tsv                         every event, with "finalizado"
 *   api/<event>.<resultado>.json        resultado.php's answer, with display=1
 *   api/<event>.<resultado>.torneio.json   torneio.php's
 *   api/<event>.corrida.<prova>.json    corrida.php's, only of provas with a lap count
 *   paginas/<event>/premiacao.<id>.json    the winners of an awards list
 *
 * Its texts are v6.1's, which had a little less than format 1 (Texts fills it in).
 */
final class Record
{
    /** @var array<string, bool> event => finished */
    private array $finished = [];

    /** @var array<string, list<string>> event => resultados */
    private array $resultados = [];

    /** @throws BrokenRecord */
    public function __construct(private readonly string $folder)
    {
        $events = self::lines($folder . '/eventos.tsv');
        $header = array_shift($events) ?? [];
        [$id, $finished] = [array_search('evento_id', $header, true), array_search('finalizado', $header, true)];
        if ($id === false || $finished === false) {
            throw new BrokenRecord('eventos.tsv has no columns evento_id and finalizado');
        }
        foreach ($events as $line) {
            $this->finished[self::event($line[$id] ?? '', 'eventos.tsv')] = ($line[$finished] ?? '') === '1';
        }
        foreach (self::lines($folder . '/lista.tsv') as $line) {
            $event = self::event($line[0], 'lista.tsv');
            if (!isset($this->finished[$event])) {
                throw new BrokenRecord('lista.tsv has ' . $event . ', and eventos.tsv does not');
            }
            $resultado = $line[1] ?? '';
            if ($resultado !== '' && $resultado !== 'NULL') {
                $this->resultados[$event][] = self::id($resultado, 'lista.tsv');
            }
        }
    }

    /** @return list<string> every event in it */
    public function events(): array
    {
        return array_map('strval', array_keys($this->finished));
    }

    public function isFinished(string $eventId): bool
    {
        return $this->finished[$eventId] ?? false;
    }

    /** Whether the event has a table, a bracket or an awards list. */
    public function hasResults(string $eventId): bool
    {
        return ($this->resultados[$eventId] ?? []) !== [] || $this->awardFiles($eventId) !== [];
    }

    /**
     * Every table and bracket of the event, checked.
     *
     * @return array{tables: array<string, array<string, mixed>>, brackets: array<string, array<string, mixed>>, awards: array<string, array{name: string, categories: list<array<string, mixed>>}>, races: array<string, array<string, mixed>>} by id
     * @throws BrokenRecord naming the first text that does not open
     */
    public function texts(string $eventId): array
    {
        $texts = ['tables' => [], 'brackets' => [], 'awards' => [], 'races' => []];
        foreach ($this->resultados[$eventId] ?? [] as $id) {
            $table = "api/$eventId.$id.json";
            $bracket = "api/$eventId.$id.torneio.json";
            if (is_file($this->folder . '/' . $table)) {
                $body = $this->json($table);
                // Newer than v6.1: this field says how the prova is now, and Texts asks the app.
                $texts['tables'][$id] = self::checked($table, $body, FormatOne::wrongInTable(is_array($body) ? $body + ['prova_state' => null] : $body), $eventId, $id);
            } elseif (is_file($this->folder . '/' . $bracket)) {
                $body = $this->json($bracket);
                $texts['brackets'][$id] = self::checked($bracket, $body, FormatOne::wrongInBracket($body), $eventId, $id);
            } else {
                throw new BrokenRecord($table . ' is missing, and lista.tsv has it');
            }
        }
        foreach ($this->awardFiles($eventId) as $file) {
            $body = $this->json($file);
            $id = self::id(explode('.', basename($file))[1], $file);
            $wrong = !is_array($body) || ($body['evento'] ?? null) !== $eventId || ($body['premiacao'] ?? null) !== $id
                ? 'it is not of ' . $eventId . ', ' . $id
                : FormatOne::wrongInCategories($body['categorias'] ?? null);
            if ($wrong !== null) {
                throw new BrokenRecord($file . ' does not open in format 1: ' . $wrong);
            }
            $texts['awards'][$id] = ['name' => (string) ($body['nome'] ?? ''), 'categories' => $body['categorias']];
        }
        foreach ($this->files("api/$eventId.corrida.*.json") as $file) {
            $body = $this->json($file);
            $id = self::id(explode('.', basename($file))[2], $file);
            if (!is_array($body) || ($body['event_id'] ?? null) !== $eventId || ($body['prova_id'] ?? null) !== $id || !is_array($body['cars'] ?? null) || !is_array($body['clock'] ?? null)) {
                throw new BrokenRecord($file . ' is not an answer of corrida.php for ' . $eventId . ', ' . $id);
            }
            $texts['races'][$id] = $body;
        }
        return $texts;
    }

    private static function checked(string $file, mixed $body, ?string $wrong, string $eventId, string $id): array
    {
        if ($wrong === null && ($body['event_id'] !== $eventId || $body['resultado_id'] !== $id)) {
            $wrong = 'it is not of ' . $eventId . ', ' . $id;
        }
        if ($wrong !== null) {
            throw new BrokenRecord($file . ' does not open in format 1: ' . $wrong);
        }
        return $body;
    }

    /** @return list<string> */
    private function awardFiles(string $eventId): array
    {
        return $this->files("paginas/$eventId/premiacao.*.json");
    }

    /** @return list<string> inside the folder */
    private function files(string $pattern): array
    {
        return array_map(fn(string $path): string => substr($path, strlen($this->folder) + 1), glob($this->folder . '/' . $pattern) ?: []);
    }

    private function json(string $file): mixed
    {
        $body = json_decode((string) file_get_contents($this->folder . '/' . $file), true);
        if ($body === null) {
            throw new BrokenRecord($file . ' does not open in format 1: it is not JSON');
        }
        return $body;
    }

    /** @return list<list<string>> */
    private static function lines(string $path): array
    {
        $text = is_file($path) ? (string) file_get_contents($path) : throw new BrokenRecord(basename($path) . ' is missing: is this the folder of the record?');
        return array_map(static fn(string $line): array => explode("\t", $line), array_values(array_filter(explode("\n", str_replace("\r", '', $text)), 'strlen')));
    }

    private static function event(string $id, string $file): string
    {
        return EventCode::isValid($id) ? $id : throw new BrokenRecord($file . ' has something that is not an event: ' . $id);
    }

    private static function id(string $id, string $file): string
    {
        return preg_match('/^[\w-]{1,8}$/D', $id) === 1 ? $id : throw new BrokenRecord($file . ' has something that is not an id: ' . $id);
    }
}
