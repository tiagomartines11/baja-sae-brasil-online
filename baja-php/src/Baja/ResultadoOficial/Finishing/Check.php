<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Finishing;

use Baja\Api\Resultados\EventoEndpoint;
use Baja\Configuracao\ConfigKind;
use Baja\Configuracao\ConfigStore;
use Baja\Configuracao\ConfigValidator;
use Baja\Configuracao\Problem;
use Baja\Evento\PointsPending;
use Baja\Model\Evento;
use Baja\Model\EventoQuery;
use Baja\Model\Prova;
use Baja\Model\ProvaQuery;
use Baja\Model\Resultado;
use Baja\Model\ResultadoQuery;
use Baja\Notas\JudgePhones;
use Baja\Contagem\Service\Clock;
use Baja\ResultadoOficial\CannotBuild;
use Baja\ResultadoOficial\CodeVersion;
use Baja\ResultadoOficial\Item;
use Baja\ResultadoOficial\ItemKind;
use Baja\ResultadoOficial\Picture;
use Baja\ResultadoOficial\Reader;
use Baja\Results\ResultsConfig;
use PDO;
use Propel\Runtime\Propel;

/**
 * May this event end, and what should whoever ends it know first? The event
 * at one instant: build it inside FrozenView. It writes nothing.
 *
 *   problems   stop it, and are corrected somewhere else
 *   choices    stop it until the person says which one counts: the published
 *              points or those of a new calculation, the scores or the laps
 *   warnings   the person reads them, and they are kept with the result
 */
final class Check
{
    /** @var list<Notice> */
    public array $problems = [];
    /** @var list<Notice> */
    public array $warnings = [];
    /** Null when the results could not be made. */
    public ?Choices $points = null;
    /** @var list<array{id: string, name: string, cars: list<int>, lines: list<string>}> */
    public array $laps = [];
    /** Null when something could not be made. */
    public ?Picture $picture = null;
    /** Something was being saved: another look may find it done. */
    public bool $isMoving = false;
    public readonly ?string $codeVersion;

    private readonly Evento $event;
    /** @var array<string, Prova> */
    private array $provas = [];
    /** @var array<string, Resultado> */
    private array $resultados = [];

    /**
     * @param Races $races counted before the instant
     * @param list<string> $broken the provas whose points could not be worked out just now
     */
    public function __construct(public readonly string $eventId, private readonly Races $races, private readonly array $broken = [])
    {
        $this->event = EventoQuery::create()->findPk($eventId);
        foreach (ProvaQuery::create()->filterByEventoId($eventId)->orderByNome()->find() as $prova) {
            $this->provas[(string) $prova->getProvaId()] = $prova;
        }
        foreach (ResultadoQuery::create()->filterByEventoId($eventId)->orderByNome()->find() as $resultado) {
            $this->resultados[(string) $resultado->getResultadoId()] = $resultado;
        }
        $this->codeVersion = CodeVersion::current();

        $this->pending();
        $this->configs();
        $this->results();
        $this->laps = $this->races->differences();
        // After the scores were read: a pass that came in between would look like a difference.
        $this->isMoving = $this->isMoving || !$this->races->areSettled();

        $this->hidden();
        $this->judgesPhones();
        $this->countingPhones();
        $this->notFinal();
        $this->aboutTheItems();
        $this->unlisted();
        $this->aboutTheVersion();
    }

    /** Whether the event may end as it is, or once the person has chosen. */
    public function hasProblems(): bool
    {
        return $this->problems !== [];
    }

    public function needsAChoice(): bool
    {
        return $this->laps !== [] || ($this->points?->isNeeded() ?? false);
    }

    /** An event with nothing to save ends all the same. */
    public function hasResults(): bool
    {
        return $this->picture !== null && $this->picture->items !== [];
    }

    /** @return array{tables: int, brackets: int, awards: int, races: int} */
    public function contents(): array
    {
        return self::contentsOf($this->picture?->items ?? []);
    }

    /** @param array<string, Item> $items @return array{tables: int, brackets: int, awards: int, races: int} */
    public static function contentsOf(array $items): array
    {
        $of = static fn(ItemKind $kind): int => count(array_filter($items, static fn(Item $item): bool => $item->kind === $kind));
        return ['tables' => $of(ItemKind::Table), 'brackets' => $of(ItemKind::Bracket), 'awards' => $of(ItemKind::Awards), 'races' => $of(ItemKind::Race)];
    }

    /**
     * What the person read: the same while the results, the choices and the
     * warnings are the same. Times that only follow the clock are not in it.
     */
    public function fingerprint(): string
    {
        $items = array_map(static fn(Item $item): mixed => $item->kind === ItemKind::Race ? self::raceWithoutClock($item) : $item->sha256(), $this->picture?->items ?? []);
        $notices = array_map(static fn(Notice $notice): array => [$notice->code, $notice->text, $notice->mark ?? $notice->details], [...$this->problems, ...$this->warnings]);
        return hash('sha256', (string) json_encode([$items, $notices, $this->points?->groups, $this->laps], JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    // --- What stops it ----------------------------------------------------------------

    private function pending(): void
    {
        foreach (PointsPending::in($this->eventId) as $id => $name) {
            $this->isMoving = $this->isMoving || !in_array((string) $id, $this->broken, true);
            $this->problems[] = new Notice(
                'points_pending',
                'Os pontos de ' . $name . ' ainda não foram calculados. Espere um pouco e confira de novo. Se continuar assim, a fórmula da prova pode estar com erro.',
                fix: ['kind' => 'prova', 'id' => (string) $id]
            );
        }
    }

    private function configs(): void
    {
        foreach ([[ConfigKind::Prova, $this->provas, 'da prova'], [ConfigKind::Resultado, $this->resultados, 'do resultado']] as [$kind, $configs, $of]) {
            foreach (array_map('strval', array_keys($configs)) as $id) {
                $draft = ConfigStore::read($kind, $this->eventId, $id)?->config;
                foreach ($draft === null ? [] : ConfigValidator::problems($draft, null) as $problem) {
                    if ($problem->severity === Problem::ERROR && in_array($problem->code, ['json', 'formula', 'circle'], true)) {
                        $path = $problem->paths[0] ?? [];
                        $what = match (true) {
                            $problem->code === 'json' => 'A configuração',
                            $problem->code === 'circle' => 'As fórmulas em "' . $problem->where . '"',
                            $kind === ConfigKind::Prova && is_string(end($path)) => 'A fórmula ' . end($path),
                            default => 'A fórmula de ' . $problem->where,
                        };
                        $this->problems[] = new Notice(
                            'config',
                            $what . ' ' . $of . ' ' . $draft->name . ($problem->code === 'circle' ? ' não podem ser calculadas.' : ' não pode ser lida.') . ' Corrija a configuração e confira de novo.',
                            [$problem->message],
                            ['kind' => $kind->value, 'id' => $id]
                        );
                    }
                }
            }
        }
    }

    private function results(): void
    {
        try {
            $picture = Picture::of($this->eventId);
            $this->points = Choices::of($this->eventId, $picture);
        } catch (CannotBuild $error) {
            error_log('Finalizar ' . $this->eventId . ': ' . $error->getMessage());
            $what = match ($error->kind) {
                ItemKind::Table => 'a tabela',
                ItemKind::Bracket => 'a chave',
                ItemKind::Awards => 'a premiação',
                ItemKind::Race => 'a corrida',
            };
            $this->problems[] = new Notice(
                'cannot_build',
                'Não foi possível montar ' . $what . ' ' . $error->name . '. Corrija a configuração e confira de novo.',
                fix: in_array($error->kind, [ItemKind::Table, ItemKind::Bracket], true) ? ['kind' => 'resultado', 'id' => $error->id] : null
            );
            return;
        }
        $this->picture = $picture;
        foreach ($picture->lostRaces as $provaId) {
            $this->problems[] = new Notice(
                'count_lost',
                'Não foi possível refazer a contagem de voltas de ' . $this->provas[$provaId]->getNome() . '. Abra a revisão da contagem e confira de novo. Se continuar assim, avise a equipe técnica.',
                fix: ['kind' => 'count', 'id' => $provaId]
            );
        }
    }

    // --- What only warns --------------------------------------------------------------

    private function warn(string $code, string $text, array $details = [], ?array $fix = null, ?string $mark = null): void
    {
        $this->warnings[] = new Notice($code, $text, $details, $fix, $mark);
    }

    private function hidden(): void
    {
        if (!$this->event->getSpoilers()) {
            return;
        }
        $hidden = array_filter($this->resultados, static fn(Resultado $resultado): bool => ResultsConfig::fromColunas($resultado->getColunas())->hasSpoilerColumns());
        if ($hidden !== []) {
            $this->warn('hidden', 'Estes resultados estão escondidos e ficam visíveis para todos agora: ' . self::namesOf($hidden) . '.');
        }
    }

    private function judgesPhones(): void
    {
        $isUnknown = false;
        foreach ($this->provas as $id => $prova) {
            $phones = JudgePhones::of($this->eventId, (string) $id, null);
            if ($phones === null) {
                $isUnknown = true;
                continue;
            }
            $holding = array_filter($phones, static fn(array $phone): bool => $phone['waiting'] > 0);
            $waiting = array_sum(array_column($holding, 'waiting'));
            if ($waiting > 0) {
                $this->warn(
                    'judges_phones',
                    ($waiting === 1 ? '1 nota de ' . $prova->getNome() . ' ainda está em um celular de juiz. Depois do fim ela não entra.'
                        : $waiting . ' notas de ' . $prova->getNome() . ' ainda estão nos celulares dos juízes. Depois do fim elas não entram.'),
                    array_values(array_map(static fn(array $phone): string => $phone['username'] . ': ' . Notice::count($phone['waiting'], 'nota', 'notas') . "\nÚltimo sinal " . self::ago($phone['seconds_ago']) . '.', $holding)),
                    ['kind' => 'phones', 'id' => (string) $id],
                    (string) json_encode(self::sorted(array_map(static fn(array $phone): array => [$phone['username'], $phone['waiting']], $holding)))
                );
            }
        }
        if ($isUnknown) {
            $this->warn('phones_unknown', 'Não foi possível saber se há notas ainda nos celulares dos juízes.');
        }
    }

    private function countingPhones(): void
    {
        $statement = Propel::getWriteConnection('resultados')->prepare(
            'SELECT f.prova_id, d.dispositivo_id, COALESCE(NULLIF(d.usuario, \'\'), NULLIF(d.rotulo, \'\'), f.nome) AS quem, COALESCE(d.visto_em_ms, d.criado_em_ms) AS visto
               FROM contagem_dispositivo d JOIN contagem_fonte f USING (fonte_id)
              WHERE f.evento_id = ? AND d.fechado_em_ms IS NULL AND d.revogado_em_ms IS NULL ORDER BY visto'
        );
        $statement->execute([$this->eventId]);
        $byProva = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $phone) {
            $byProva[(string) $phone['prova_id']][] = $phone;
        }
        foreach ($byProva as $provaId => $phones) {
            $name = isset($this->provas[$provaId]) ? (string) $this->provas[$provaId]->getNome() : (string) $provaId;
            $this->warn(
                'counting_phones',
                count($phones) === 1 ? '1 celular da contagem de ' . $name . ' ainda está com o turno aberto. As passagens que ele não enviou não entram.'
                    : count($phones) . ' celulares da contagem de ' . $name . ' ainda estão com o turno aberto. As passagens que eles não enviaram não entram.',
                array_map(static fn(array $phone): string => $phone['quem'] . "\nÚltimo sinal " . self::ago((int) max(0, (Clock::nowMs() - (int) $phone['visto']) / 1000)) . '.', $phones),
                ['kind' => 'count', 'id' => (string) $provaId],
                (string) json_encode(self::sorted(array_column($phones, 'dispositivo_id')))
            );
        }
    }

    private function notFinal(): void
    {
        $open = array_filter($this->provas, static fn(Prova $prova): bool => EventoEndpoint::provaStatus($prova) !== 'final');
        if ($open !== []) {
            $this->warn('not_final', (count($open) === 1 ? 'Esta prova não está marcada como final: ' : 'Estas provas não estão marcadas como finais: ') . self::namesOf($open) . '.', fix: ['kind' => 'provas', 'id' => '']);
        }
    }

    private function aboutTheItems(): void
    {
        foreach ($this->picture?->items ?? [] as $item) {
            if ($item->kind === ItemKind::Table && Reader::table($item, false)['ranking'] === null) {
                $this->warn('no_ranking', 'A tabela ' . $item->name . ' não tem classificação. Ela é guardada sem posições.', fix: ['kind' => 'resultado', 'id' => $item->id]);
            }
            if ($item->kind === ItemKind::Bracket) {
                $finals = array_merge(...array_map(static fn(array $round): array => $round['round'] === 0 ? $round['matches'] : [], Reader::bracket($item)['rounds']));
                if ($finals === [] || in_array(null, array_column($finals, 'winner'), true)) {
                    $this->warn('no_winner', 'A chave ' . $item->name . ' não tem vencedor.');
                }
            }
            foreach ($item->kind === ItemKind::Awards ? Reader::awards($item) : [] as $index => $category) {
                if ($category['error'] !== null) {
                    $title = (string) ($category['config']['titulo'] ?? $index + 1);
                    $column = str_starts_with($category['error'], 'Cabeçalho não encontrado') ? (string) ($category['config']['sort_header'] ?? '') : null;
                    $this->warn('award_error', 'Na premiação ' . $item->name . ', a categoria "' . $title . '" '
                        . ($column !== null ? 'não encontra a coluna "' . $column . '".' : 'está com erro: ' . rtrim($category['error'], '.') . '.')
                        . ' Ela fica guardada sem vencedores.');
                }
            }
        }
        $emptied = count($this->points?->emptied ?? []);
        if ($emptied > 0) {
            $this->warn('emptied', 'Em ' . Notice::count($emptied, 'carro', 'carros') . ', o cálculo de agora deixa vazio o que hoje é 0.'
                . ($this->points->isNeeded() ? '' : ' Nenhuma posição muda.'), ['Carros: ' . implode(', ', $this->points->emptied) . '.']);
        }
    }

    private function unlisted(): void
    {
        $listed = array_column(EventoEndpoint::menuEntries($this->event->getMenu()), 1);
        $unlisted = array_filter($this->resultados, static fn(int|string $id): bool => !in_array((string) $id, $listed, true), ARRAY_FILTER_USE_KEY);
        if ($unlisted !== []) {
            $this->warn('unlisted', (count($unlisted) === 1 ? 'Este resultado não está no menu, mas abre' : 'Estes resultados não estão no menu, mas abrem') . ' para quem tem o endereço: ' . self::namesOf($unlisted) . '.');
        }
    }

    private function aboutTheVersion(): void
    {
        if ($this->picture !== null && $this->picture->items === [] && $this->picture->lostRaces === []) {
            $this->warn('no_results', 'Este evento não tem resultados. Ele termina sem guardar nada.');
        } elseif ($this->codeVersion === null) {
            $this->warn('no_code_version', 'O site não sabe a versão do próprio código. O resultado é guardado sem ela. Avise a equipe técnica.');
        }
    }

    // --- Words ------------------------------------------------------------------------

    /** @param array<string, Prova|Resultado> $things */
    private static function namesOf(array $things): string
    {
        return implode(', ', array_map(static fn(Prova|Resultado $thing): string => (string) $thing->getNome(), $things));
    }

    private static function ago(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => 'há menos de 1 minuto',
            $seconds < 3600 => 'há ' . Notice::count(intdiv($seconds, 60), 'minuto', 'minutos'),
            $seconds < 2 * 86400 => 'há ' . Notice::count(intdiv($seconds, 3600), 'hora', 'horas'),
            default => 'há ' . intdiv($seconds, 86400) . ' dias',
        };
    }

    private static function sorted(array $list): array
    {
        sort($list);
        return $list;
    }

    /** A race's text says when it was made, and in one without an end each car's state follows the clock. */
    private static function raceWithoutClock(Item $item): array
    {
        $race = Reader::race($item, 0);
        return [
            $item->name, $race['simulation'], $race['clock']['start_ms'], $race['clock']['finish_ms'],
            array_map(static fn(array $car): array => array_intersect_key($car, ['number' => 0, 'position' => 0, 'laps' => 0, 'last_pass_ms' => 0, 'last_lap_ms' => 0, 'best_lap_ms' => 0]), $race['cars']),
        ];
    }
}
