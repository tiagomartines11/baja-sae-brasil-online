<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Preparo\Grupos;

/**
 * The e-mails of an event, and the texts people accept in it (BAJAAPP-134).
 * Under /api/app/manage/volunteers/setup/:
 *
 *     GET  texts?event=3    all of them, and where each text is used
 *     POST email/preview    a text still being written, as it would arrive
 *     POST email            saves it, for some sign-ups or for every event
 *     POST text             a new version of a text people accept
 */
final class SetupTextEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = [], Permission $permission = Permission::VOLUNTARIO_MANAGE): Endpoint => new Endpoint(
            $method,
            RegistrationEndpoints::PATH . '/setup' . $path,
            Access::permission($permission),
            HrArea::handler($handler),
            Place::programa(),
            $query
        );
        return [
            $endpoint('GET', '/texts', self::texts(...), SetupArea::QUERY),
            $endpoint('POST', '/email/preview', self::preview(...)),
            $endpoint('POST', '/email', self::saveEmail(...)),
            $endpoint('POST', '/text', self::saveText(...), permission: Permission::VOLUNTARIO_APPROVE),
        ];
    }

    private static function texts(HrArea $area, Request $request): array
    {
        $event = SetupArea::event($area, $request);
        $user = HrArea::user($request);
        $first = (int) $event['campanhas'][0]['campanha_id'];
        return [
            'id' => $first, 'name' => $event['nome'], 'may_decide' => Grupos::decide($event['programa_id'], $user),
            'campaigns' => array_map(static fn(array $c): array => ['id' => (int) $c['campanha_id'], 'name' => $c['nome'], 'may_change' => Grupos::podeMudar($c, $user)], $event['campanhas']),
            'emails' => self::emails($area, $request, $first),
            'texts' => array_map(static fn(array $t): array => [
                'id' => $t['texto_id'], 'version' => $t['versao'], 'title' => $t['titulo'], 'body' => $t['corpo'], 'url' => $t['endereco'], 'accepted_by' => $t['aceites'], 'next_version' => $t['proxima'],
                'places' => array_map(static fn(array $l): array => ['key' => $l['chave'], 'name' => $l['nome'], 'effect' => $l['efeito'], 'everybody' => $l['de_todos'], 'also_in' => $l['tambem']], $t['lugares']),
            ], $area->services->textosEvento->textos($first, $user)),
        ];
    }

    private static function emails(HrArea $area, Request $request, int $event): array
    {
        return array_map(static function (array $e): array {
            $written = [
                'program' => $e['programa'] === null ? null : ['subject' => $e['programa']['assunto'], 'body' => $e['programa']['corpo']],
                'own' => array_map(static fn(array $c): array => ['campaign' => $c['campanha_id'], 'subject' => $c['assunto'], 'body' => $c['corpo']], $e['campanhas']),
            ];
            return [
                'code' => $e['codigo'], 'name' => $e['nome'], 'only_program' => $e['so_do_programa'], 'mark' => SetupArea::mark($written),
                'fields' => array_map(static fn(array $f): array => ['name' => $f['nome'], 'example' => $f['exemplo'], 'is_required' => $f['obrigatorio']], $e['campos']),
            ] + $written;
        }, $area->services->textosEvento->emails($event, HrArea::user($request)));
    }

    private static function preview(HrArea $area, Request $request): array
    {
        $seen = $area->services->textosEvento->previaEmail(SetupArea::campaign($area, $request), HrArea::text($request, 'email'), HrArea::text($request, 'subject'), HrArea::text($request, 'body'), HrArea::user($request));
        return ['subject' => $seen['assunto'], 'body' => $seen['corpo']];
    }

    private static function saveEmail(HrArea $area, Request $request): array
    {
        $event = SetupArea::campaign($area, $request);
        $campaigns = $request->body['campaigns'] ?? null;
        if (!is_array($campaigns) || array_filter($campaigns, static fn(mixed $id): bool => !is_int($id)) !== []) {
            throw ApiError::invalidFields(['campaigns' => 'Escolha para quais inscrições.']);
        }
        $code = HrArea::text($request, 'email');
        $area->services->banco->transacao(static function () use ($area, $request, $event, $campaigns, $code): void {
            $area->services->banco->linhas('SELECT modelo_id FROM voluntario_email_modelo WHERE codigo = ? FOR UPDATE', [$code]); // Two people writing the same one take turns.
            RoundArea::sameAs($request, array_column(self::emails($area, $request, $event), 'mark', 'code')[$code] ?? null);
            $area->services->textosEvento->salvarEmail($event, $code, HrArea::text($request, 'subject'), HrArea::text($request, 'body'), array_values(array_unique($campaigns)), HrArea::user($request));
        });
        return self::texts($area, $request);
    }

    private static function saveText(HrArea $area, Request $request): array
    {
        $event = SetupArea::campaign($area, $request);
        $places = $request->body['places'] ?? null;
        if (!is_array($places) || array_filter($places, static fn(mixed $p): bool => !is_string($p)) !== []) {
            throw ApiError::invalidFields(['places' => 'Escolha onde a versão nova passa a valer.']);
        }
        $area->services->textosEvento->novaVersao($event, is_int($request->body['text'] ?? null) ? $request->body['text'] : 0, HrArea::requiredText($request, 'version', 20, 'Escreva o nome da versão.'), [
            'titulo' => HrArea::requiredText($request, 'title', 200, 'Escreva o título.'), 'corpo' => SetupArea::optionalText($request, 'body'), 'endereco' => SetupArea::optionalText($request, 'url'),
        ], $places, HrArea::user($request));
        return self::texts($area, $request);
    }
}
