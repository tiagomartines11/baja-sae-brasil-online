<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\Access;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;
use Baja\Voluntario\EstadoCadastro;
use Baja\Voluntario\Formulario\Dono;

/**
 * "Meu cadastro": who the person is. Filled in once, and HR approves it.
 *
 *     GET  registration         the form, with what we already know
 *     PUT  registration/draft   as they go
 *     POST registration         "Enviar"
 */
final class RegistrationEndpoints
{
    private const PATH = '/api/app/volunteer/registration';

    /** @return Endpoint[] */
    public static function all(): array
    {
        return [
            new Endpoint('GET', self::PATH, Access::forumAccount(), VolunteerArea::handler(self::open(...))),
            new Endpoint('PUT', self::PATH . '/draft', Access::forumAccount(), VolunteerArea::handler(self::saveDraft(...))),
            new Endpoint('POST', self::PATH, Access::forumAccount(), VolunteerArea::handler(self::send(...))),
        ];
    }

    /**
     * Where the registration stands. Null: there is none.
     *
     * @return array{state: string, label: string, sent_at: ?string, message: ?string}|null
     */
    public static function status(VolunteerArea $area, int $personId): ?array
    {
        $r = $area->services->cadastroVoluntario->ler($area->program, $personId);
        return $r === null ? null : ['state' => $r['estado'], 'label' => $r['rotulo'], 'sent_at' => VolunteerArea::moment($r['enviado_em']), 'message' => $r['mensagem']];
    }

    private static function open(VolunteerArea $area, Request $request): array
    {
        $personId = $area->person($request);
        $status = self::status($area, $personId);
        if (($status['state'] ?? null) === EstadoCadastro::RECUSADO->value) {
            // Only HR can open it again: there is nothing to fill in.
            return ['status' => $status, 'contact' => $area->contact(), 'form' => null, 'privacy' => null, 'answers' => (object) [], 'cpf' => null, 'draft_saved_at' => null];
        }
        $screen = $area->services->cadastroVoluntario->formulario($area->program, $personId);
        $id = $area->services->cadastroVoluntario->ler($area->program, $personId)['cadastro_id'] ?? null;
        return [
            'status' => $status,
            'contact' => $area->contact(),
            'form' => FormView::form($screen['formulario']),
            'privacy' => FormView::text($screen['privacidade']),
            'answers' => (object) $screen['valores'],
            'cpf' => $screen['cpf'],
            'draft_saved_at' => $id === null ? null : Drafts::savedAt($area, Dono::cadastro($id)),
        ];
    }

    private static function saveDraft(VolunteerArea $area, Request $request): array
    {
        $personId = $area->person($request);
        return Drafts::save($area, $request, static fn(array $answers) => $area->services->cadastroVoluntario->salvarRascunho($area->program, $personId, $answers));
    }

    private static function send(VolunteerArea $area, Request $request): array
    {
        // entrar(): the address in the forum may have changed since the last visit.
        $who = $area->services->contas->entrar($area->account($request->caller()), $area->program);
        $sent = $area->services->cadastroVoluntario->enviar(
            $area->program, $who['pessoa_id'] ?? $area->person($request), Drafts::number($request, 'version_id'), Drafts::number($request, 'privacy_id'), Drafts::answers($request)
        );
        return ['state' => $sent['estado'], 'label' => EstadoCadastro::from($sent['estado'])->rotulo(), 'warnings' => $sent['avisos']];
    }
}
