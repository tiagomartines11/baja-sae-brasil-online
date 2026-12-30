<?php
declare(strict_types=1);

namespace Baja\Contagem\Review;

use Baja\Contagem\Engine\Data\EngineResult;
use Baja\Contagem\Engine\Data\Ocorrencia;
use Baja\Contagem\Engine\Engine;
use Baja\Contagem\Engine\PublishedValues;
use Baja\Contagem\Service\Clock;
use Baja\Contagem\Service\ContagemService;
use InvalidArgumentException;

/**
 * "Mudança de pista": what race control is asked before one is recorded,
 * corrected, cancelled or restored.
 *
 * A track change never changes how many laps a car has. It can change which
 * lap is a car's BEST: a lap is only a best lap when it is plausible for the
 * pace of the moment, and the change says what that pace was. BEST is a
 * published number, so the person sees every car it would change for, from
 * what to what, before anything is stored.
 *
 * The answer "a pista não mudou" is not asked about: it changes no pace, and
 * so no BEST.
 */
final class TrackChange
{
    /** Two track changes closer than this are the same one, recorded twice. */
    private const SAME_CHANGE_MS = 60000;

    /** Form field: "I saw which best laps change, and said yes". */
    public const CAMPO_CONFIRMAR = 'confirmar_mudanca_pista';
    /** Form field: which list of changes that "yes" is about (see digest()). */
    public const CAMPO_LISTA = 'mudancas_vistas';
    /** Form field: the moment of the change, in ms. Set by the question "a pista mudou?" and by the confirmation. */
    public const CAMPO_INSTANTE = 'pista_instante_ms';

    /**
     * The moment the form is about: the exact one it carries, or the time
     * typed in it, or now (the button pressed with the time left empty).
     *
     * @param array<string, mixed> $post
     */
    public static function momentOf(array $post): int
    {
        $exact = $post[self::CAMPO_INSTANTE] ?? null;
        $momentMs = is_string($exact) && ctype_digit($exact) && strlen($exact) <= 15
            ? (int) $exact
            : RaceMaintenance::parseTime($post['horario'] ?? '') ?? Clock::nowMs();
        self::requireNotInTheFuture($momentMs);
        return $momentMs;
    }

    /** A track change ahead of now would hold every car for nothing, and then arrive. */
    public static function requireNotInTheFuture(int $momentMs): void
    {
        if ($momentMs > Clock::nowMs()) {
            throw new InvalidArgumentException('O horário da mudança de pista (' . Pagina::formatClock($momentMs) . ') está no futuro. Confira a data e a hora.');
        }
    }

    /**
     * Two people may answer the same question, each on their own page. The
     * second "yes" must not store the same change twice.
     *
     * @param Ocorrencia[] $ocorrencias the events stored so far
     */
    public static function requireNotAlreadyRecorded(array $ocorrencias, Ocorrencia $newEvent): void
    {
        foreach (RaceEvents::inForce($ocorrencias) as $ocorrencia) {
            $isTheOneBeingCorrected = $ocorrencia->id === $newEvent->substituiId;
            if ($ocorrencia->tipo !== Ocorrencia::MUDANCA_PISTA || $isTheOneBeingCorrected) {
                continue;
            }
            if (abs($ocorrencia->tsMs - $newEvent->tsMs) < self::SAME_CHANGE_MS) {
                throw new InvalidArgumentException(
                    'Já há uma mudança de pista registrada em ' . Pagina::formatClock($ocorrencia->tsMs) . '. Se o horário está errado, corrija-a na lista de ocorrências.'
                );
            }
        }
    }

    /**
     * Asks for the person's "yes", with the best laps that would change.
     * Always asks, also when none would: "nothing changes" is an answer too.
     *
     * The race is counted twice, without and with the row about to be
     * stored. The caller holds the count lock, so what is shown is what will
     * happen. When entries arrive between the question and the "yes" and the
     * list is another one by then, it asks again.
     *
     * @param Ocorrencia $newRow the row about to be stored: a track change, or a cancellation that concerns one
     * @param int $momentMs the moment of the track change it is about
     * @param array<string, mixed> $post
     * @throws ConfirmationNeeded until the person has confirmed this very list
     */
    public static function requireConfirmed(ContagemService $service, Ocorrencia $newRow, int $momentMs, string $whatHappens, array $post): void
    {
        $changes = self::bestLapChanges($service, $newRow);
        $digest = self::digest($changes);
        if (($post[self::CAMPO_CONFIRMAR] ?? '') === '1' && ($post[self::CAMPO_LISTA] ?? '') === $digest) {
            return;
        }
        $question = new ConfirmationNeeded(
            $whatHappens . ' (' . Pagina::formatClock($momentMs) . '). ' . self::describe($changes) . ' O número de voltas não muda para nenhum carro.',
            self::CAMPO_CONFIRMAR,
            'Confirmar'
        );
        $question->campos = [self::CAMPO_LISTA => $digest, self::CAMPO_INSTANTE => (string) $momentMs];
        throw $question;
    }

    /**
     * @return array<int, array{de: int, para: int}> car => its BEST now and then, in whole seconds, 0 for none
     */
    private static function bestLapChanges(ContagemService $service, Ocorrencia $newRow): array
    {
        $input = $service->loadInput();
        $before = self::bestLaps(Engine::run($input));
        $input->ocorrencias[] = $newRow;
        $after = self::bestLaps(Engine::run($input));

        $changes = [];
        foreach ($after as $carro => $best) {
            $bestBefore = $before[$carro] ?? 0;
            if ($best !== $bestBefore) {
                $changes[$carro] = ['de' => $bestBefore, 'para' => $best];
            }
        }
        ksort($changes);
        return $changes;
    }

    /** @return array<int, int> car => BEST as it is published */
    private static function bestLaps(EngineResult $result): array
    {
        return array_map(fn($car): int => PublishedValues::bestLapSeconds($car->melhorVoltaMs), $result->cars);
    }

    /**
     * "Muda a melhor volta de 2 carros: carro 7, de 2:31 para 2:45; carro 12, de 2:40 para nenhuma."
     *
     * @param array<int, array{de: int, para: int}> $changes
     */
    public static function describe(array $changes): string
    {
        if ($changes === []) {
            return 'Nenhuma melhor volta muda.';
        }
        $lap = fn(int $seconds): string => $seconds === 0 ? 'nenhuma' : PaceChart::lapText($seconds * 1000);
        $parts = [];
        foreach ($changes as $carro => $change) {
            $parts[] = 'carro ' . $carro . ', de ' . $lap($change['de']) . ' para ' . $lap($change['para']);
        }
        return 'Muda a melhor volta (BEST) de ' . count($changes) . (count($changes) === 1 ? ' carro: ' : ' carros: ') . implode('; ', $parts) . '.';
    }

    /** @param array<int, array{de: int, para: int}> $changes */
    private static function digest(array $changes): string
    {
        return substr(hash('sha256', (string) json_encode($changes)), 0, 16);
    }

    /**
     * The question "a pista mudou?" as two small forms, for the review page
     * and race control. Both post to race control, where "Mudança de pista"
     * shows the best laps that change before it is stored.
     *
     * @param string $page the page to go back to: a key of PAGES
     * @param int|null $sinceMs when the cars began to slow down: the moment proposed for the change (the review page's script fills it in later)
     */
    public static function answerForms(string $controlUrl, string $csrfField, string $page, ?int $sinceMs): string
    {
        $h = [Pagina::class, 'h'];
        $form = fn(string $tipo, string $label, string $extra): string => '<form method="POST" action="' . $h($controlUrl) . '" class="resposta-pista">'
            . $csrfField
            . '<input type="hidden" name="acao" value="registrar">'
            . '<input type="hidden" name="tipo" value="' . $h($tipo) . '">'
            . '<input type="hidden" name="' . self::CAMPO_PAGINA . '" value="' . $h($page) . '">' . $extra
            . '<button type="submit">' . $h($label) . '</button></form>';
        $moment = '<input type="hidden" name="' . self::CAMPO_INSTANTE . '" value="' . ($sinceMs ?? '') . '">';
        return $form(Ocorrencia::MUDANCA_PISTA, 'Mudança de pista', $moment) . $form(Ocorrencia::PISTA_NAO_MUDOU, 'Não mudou', '');
    }

    public const CAMPO_PAGINA = 'voltar_para';
    public const PAGINA_CONTROLE = 'controle';
    public const PAGINA_REVISAO = 'revisao';
    private const PAGES = [
        self::PAGINA_CONTROLE => 'contagem_controle.php',
        self::PAGINA_REVISAO => 'contagem_revisao.php',
    ];

    /**
     * The page a form of race control goes back to. Only the pages above:
     * an address taken from a form is never followed.
     *
     * @param array<string, mixed> $post
     */
    public static function pageToReturnTo(array $post): string
    {
        $page = $post[self::CAMPO_PAGINA] ?? '';
        return self::PAGES[is_string($page) ? $page : ''] ?? self::PAGES[self::PAGINA_CONTROLE];
    }
}
