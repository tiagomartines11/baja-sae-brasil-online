<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\ApiError;
use Baja\Api\App\Request;

/** What the two forms (registration and sign-up) receive the same way. */
final class Drafts
{
    /**
     * Saves what the person has so far. One bad answer, such as a number cut
     * in half, does not cost them the others: it is named in "not_saved".
     *
     * @param \Closure(array<string, mixed>, ?int): array $save the service's salvarRascunho(), given the answers and the save they started from
     * @return array{saved_at: string, revision: int, not_saved: object}
     */
    public static function save(Request $request, \Closure $save): array
    {
        $startedFrom = ($request->body['revision'] ?? null) === null ? null : self::number($request, 'revision');
        $saved = $save(self::answers($request), $startedFrom);
        return ['saved_at' => VolunteerArea::moment($saved['em']), 'revision' => $saved['envio_id'], 'not_saved' => (object) $saved['erros']];
    }

    /**
     * The part of a form's screen that is about earlier saves: which was the
     * last ("saved"; its revision goes with the next save, so that an old
     * screen does not undo a newer one) and which questions have an answer
     * that is never sent back, a CPF or a sensitive one ("kept").
     *
     * @param array{salvo: ?array, guardadas: string[]}|null $screen what formulario() gave
     */
    public static function earlier(?array $screen): array
    {
        $saved = $screen['salvo'] ?? null;
        return [
            'saved' => $saved === null ? null : ['revision' => $saved['envio_id'], 'is_draft' => $saved['estado'] === 'rascunho', 'at' => VolunteerArea::moment($saved['em'])],
            'kept' => $screen['guardadas'] ?? [],
        ];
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

    /** The version of the rules for volunteers they ticked. Null: nothing was ticked, and the service says when that is wrong. */
    public static function rulesId(Request $request): ?int
    {
        return ($request->body['rules_id'] ?? null) === null ? null : self::number($request, 'rules_id');
    }
}
