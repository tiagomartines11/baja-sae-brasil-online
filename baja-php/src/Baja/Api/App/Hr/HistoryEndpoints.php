<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Profile\HistoryEndpoints as OwnHistory;
use Baja\Api\App\Request;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * HR corrects what WE recorded in somebody's history (BAJAAPP-135). Under
 * /api/app/manage/volunteers/, all with ?prog=:
 *
 *     GET  history-options                 what there is to choose from
 *     POST registration/correct-history    a line gives place to another
 *     POST registration/annul-history      it did not happen
 *
 * HR of a regional does this only with the lines of its own events: each line
 * of a record says it in "may_correct".
 *
 * What the person wrote is theirs, and the service refuses to change it. A
 * corrected line has another number, so whoever still has the old one on the
 * screen is told, and changes nothing.
 */
final class HistoryEndpoints
{
    /** The page's names for the fields of HistoricoRh::corrigir(). */
    private const FIELDS = ['event' => 'evento', 'event_text' => 'evento_texto', 'year' => 'ano', 'activity' => 'atividade', 'details' => 'quais', 'day' => 'dia', 'certainty' => 'certeza', 'result' => 'resultado'];

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler): Endpoint => new Endpoint(
            $method, RegistrationEndpoints::PATH . $path, Access::permission(Permission::VOLUNTARIO_MANAGE), HrArea::handler($handler), Place::programa()
        );
        return [
            $endpoint('GET', '/history-options', self::options(...)),
            $endpoint('POST', '/registration/correct-history', self::correct(...)),
            $endpoint('POST', '/registration/annul-history', self::annul(...)),
        ];
    }

    private static function options(HrArea $area, Request $request): array
    {
        $options = $area->services->historicoRh->opcoes(HrArea::program($request), HrArea::user($request));
        $labels = static fn(array $words): array => array_map(static fn(string $code, string $label): array => ['code' => $code, 'label' => $label], array_keys($words), array_values($words));
        return [
            'events' => array_map(static fn(array $e): array => ['code' => $e['codigo'], 'name' => $e['nome'], 'year' => $e['ano']], $options['eventos']),
            // Not for HR of a regional, which corrects only the lines of its own events.
            'other_event' => $options['outro_evento'],
            'activities' => array_map(static fn(array $a): array => ['id' => (int) $a['atividade_catalogo_id'], 'name' => $a['nome'], 'level' => (int) $a['nivel'], 'asks_which' => $a['pede_qual']], $options['atividades']),
            'certainties' => $labels($options['certezas']), 'results' => $labels($options['resultados']),
        ];
    }

    /** Only what is in "change" changes. */
    private static function correct(HrArea $area, Request $request): array
    {
        $change = $request->body['change'] ?? null;
        if (!is_array($change) || array_diff_key($change, self::FIELDS) !== []) {
            throw ApiError::invalidFields(['change' => 'Diga o que mudar.']);
        }
        $data = [];
        foreach ($change as $field => $value) {
            $data[self::FIELDS[$field]] = $value;
        }
        return self::changed($area, $request, static fn(int $fact, string $reason) => $area->services->historicoRh->corrigir($fact, $data, $reason, HrArea::user($request)));
    }

    private static function annul(HrArea $area, Request $request): array
    {
        return self::changed($area, $request, static fn(int $fact, string $reason) => $area->services->historicoRh->anular($fact, $reason, HrArea::user($request)));
    }

    /**
     * The line has to be in this person's history now. Any other, also one
     * that a colleague has just corrected, gets one answer.
     *
     * @param \Closure(int, string): mixed $change
     */
    private static function changed(HrArea $area, Request $request, \Closure $change): array
    {
        $registration = $area->registration($request);
        $reason = HrArea::requiredText($request, 'reason', 500, 'Escreva o motivo, só para o RH.');
        $fact = $request->body['fact'] ?? null;
        $theirs = array_column($area->services->analiseCadastros->ler($registration['id'], HrArea::user($request))['historico'], 'historico_id');
        if (!in_array($fact, $theirs, true)) {
            throw new ApiError(409, ApiError::OUT_OF_DATE, 'Alguém já corrigiu isto, ou o histórico mudou. Nada foi feito.');
        }
        try {
            $change($fact, $reason);
        } catch (RespostasInvalidas $invalid) {
            $names = array_flip(self::FIELDS) + ['motivo' => 'reason'];
            throw ApiError::invalidFields(array_combine(array_map(static fn(string $f): string => $names[$f] ?? OwnHistory::detail($f), array_keys($invalid->erros)), $invalid->erros));
        }
        return ['changed' => true];
    }
}
