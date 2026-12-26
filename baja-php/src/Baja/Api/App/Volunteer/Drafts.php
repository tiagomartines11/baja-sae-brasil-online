<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\ApiError;
use Baja\Api\App\Request;
use Baja\Voluntario\Formulario\Dono;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/** What the two forms (registration and sign-up) receive the same way. */
final class Drafts
{
    /**
     * Saves what the person has so far. One bad answer, such as a number cut
     * in half, must not cost them the others: it is left out and named.
     *
     * @param \Closure(array<string, mixed>): void $save the service's salvarRascunho()
     * @return array{saved_at: string, not_saved: object}
     */
    public static function save(VolunteerArea $area, Request $request, \Closure $save): array
    {
        $answers = self::answers($request);
        $bad = [];
        try {
            $save($answers);
        } catch (RespostasInvalidas $invalid) {
            $bad = $invalid->erros;
            $save(array_diff_key($answers, $bad));
        }
        return ['saved_at' => $area->services->relogio->now()->format(\DATE_ATOM), 'not_saved' => (object) $bad];
    }

    /** When the draft under way was saved; null when what we have was sent. */
    public static function savedAt(VolunteerArea $area, Dono $owner): ?string
    {
        $newest = $area->services->envios->ultimo($owner, serveRascunho: true);
        return ($newest['estado'] ?? null) === 'rascunho' ? VolunteerArea::moment($newest['atualizado_em']) : null;
    }

    /** @return array<string, mixed> by question code, in the format of Baja\Voluntario\Formulario\Respostas, which checks each one */
    public static function answers(Request $request): array
    {
        $answers = $request->body['answers'] ?? null;
        return is_array($answers) ? $answers : throw ApiError::invalidFields(['answers' => 'Faltam as respostas.']);
    }

    public static function number(Request $request, string $field): int
    {
        $number = $request->body[$field] ?? null;
        return is_int($number) ? $number : throw ApiError::invalidFields([$field => 'Falta um número.']);
    }
}
