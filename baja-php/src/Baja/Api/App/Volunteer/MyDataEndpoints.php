<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;

/**
 * "Meus dados": what we have about the person who is logged in.
 *
 * Its address is not under /volunteer on purpose: a person's record is not
 * only about volunteering, and team members will use this page later.
 *
 *     GET    my-data               to read; the registration form changes it
 *     PUT    my-data/invitations   {"receive": false} stops them, true resumes
 *     DELETE my-data/kept-answers  the diet kept for the next event
 */
final class MyDataEndpoints
{
    private const PATH = '/api/app/my-data';

    /** @return Endpoint[] */
    public static function all(): array
    {
        return [
            new Endpoint('GET', self::PATH, Access::forumAccount(), VolunteerArea::handler(self::read(...))),
            new Endpoint('PUT', self::PATH . '/invitations', Access::forumAccount(), VolunteerArea::handler(self::invitations(...))),
            new Endpoint('DELETE', self::PATH . '/kept-answers', Access::forumAccount(), VolunteerArea::handler(self::deleteKept(...))),
        ];
    }

    private static function read(VolunteerArea $area, Request $request): array
    {
        $d = $area->services->meusDados->ler($area->person($request), $area->program);
        return [
            'name' => $d['contato']['nome'], 'nickname' => $d['contato']['apelido'], 'phone' => $d['contato']['telefone'],
            'emails' => array_map(static fn(array $e): array => ['email' => $e['email'], 'is_main' => $e['principal']], $d['emails']),
            'cpf' => $d['cpf'], 'identity_checked' => $d['identidade_conferida'],
            'education' => array_map(static fn(array $f): array => [
                'level' => $f['nivel'], 'course' => $f['curso'], 'school' => $f['escola'], 'year' => $f['ano_conclusao'] === null ? null : (int) $f['ano_conclusao'],
                'finished' => $f['concluida'] === null ? null : (bool) $f['concluida'],
            ], $d['formacoes']),
            'teams' => array_map(static fn(array $v): array => ['kind' => $v['tipo'], 'team' => $v['equipe'], 'school' => $v['escola']], $d['vinculos']),
            // In their own words. What HR decided about it is never here.
            'team_relation' => $d['relacao_equipes'],
            'areas' => $d['areas'],
            'receives_invitations' => $d['recebe_convites'],
            'kept_answers' => array_map(static fn(array $k): array => [
                'question' => $k['pergunta'], 'answer' => $k['resposta'], 'kept_until' => VolunteerArea::moment($k['apaga_em']),
            ], $d['guardadas']),
        ];
    }

    private static function invitations(VolunteerArea $area, Request $request): array
    {
        $receive = $request->body['receive'] ?? null;
        if (!is_bool($receive)) {
            throw ApiError::invalidFields(['receive' => 'Responda sim ou não.']);
        }
        $personId = $area->person($request);
        $receive ? $area->services->convites->voltarAConvidar($personId) : $area->services->convites->pararDe($personId);
        return ['receives_invitations' => $receive];
    }

    private static function deleteKept(VolunteerArea $area, Request $request): array
    {
        $area->services->guardadas->apagar($area->person($request));
        return ['kept_answers' => []];
    }
}
