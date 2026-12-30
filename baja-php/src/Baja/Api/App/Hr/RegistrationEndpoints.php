<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\EstadoCadastro;

/**
 * HR and the registrations of volunteers: the list, one of them, and the
 * decisions. Under /api/app/manage/volunteers/:
 *
 *     GET  programs                 which programs, and what this user may do in each
 *     POST registrations            the list. A search, not a change: see HrArea
 *     POST registrations/approve    several at once, only those with nothing to look at
 *     GET  registration?id=12       everything about one
 *     POST registration/ask         asks the person for something
 *     POST registration/approve     with a rank
 *     POST registration/refuse
 *     POST registration/reopen
 *
 * All but the first take ?prog=. With a regional, like ?prog=BAJA_SU, they are
 * about the people it reaches, and a decision counts for all of BAJA:
 * AnaliseCadastros says what HR of a regional may not decide.
 */
final class RegistrationEndpoints
{
    public const PATH = '/api/app/manage/volunteers';

    /** @return Endpoint[] */
    public static function all(): array
    {
        $see = static fn(string $method, string $path, \Closure $handler, array $query = []): Endpoint => new Endpoint($method, self::PATH . $path, Access::permission(Permission::VOLUNTARIO_READ), HrArea::handler($handler), Place::programa(), $query);
        $decide = static fn(string $path, \Closure $handler): Endpoint => new Endpoint('POST', self::PATH . $path, Access::permission(Permission::VOLUNTARIO_APPROVE), HrArea::handler($handler), Place::programa());
        return [
            new Endpoint('GET', self::PATH . '/programs', Access::forumAccount(), HrArea::handler(self::programs(...))),
            $see('POST', '/registrations', self::list(...)),
            $decide('/registrations/approve', self::approveMany(...)),
            $see('GET', '/registration', self::read(...), ['id' => ['/^\d{1,9}$/', true]]),
            $decide('/registration/ask', self::ask(...)),
            $decide('/registration/approve', self::approve(...)),
            $decide('/registration/refuse', self::refuse(...)),
            $decide('/registration/reopen', self::reopen(...)),
        ];
    }

    private static function programs(HrArea $area, Request $request): array
    {
        $user = $request->caller()->user;
        return ['programs' => array_map(static fn(array $p): array => [
            'id' => $p['programa_id'], 'name' => $p['nome'], 'ranks' => array_map(static fn(array $r): array => ['id' => (int) $r['cargo_id'], 'code' => $r['codigo'], 'name' => $r['nome']], $p['cargos']),
            'keeps_registrations' => $p['guarda_cadastros'], 'registrations_of' => $p['cadastros_de'] === null ? null : ['id' => $p['cadastros_de']['programa_id'], 'name' => $p['cadastros_de']['nome']], 'may_prepare' => $p['pode_preparar'], 'may_approve' => $p['pode_decidir'], 'may_read_cpf' => $p['pode_ler_cpf'], 'may_read_sensitive' => $p['pode_ler_sigilosas'],
        ], $user === null ? [] : $area->services->analiseCadastros->programas($user))];
    }

    // ---- Seeing ------------------------------------------------------------

    /** The page's names for the filters of AnaliseCadastros::listar(). */
    private const FILTERS = ['state' => 'estado', 'text' => 'texto', 'rank' => 'cargo', 'identity' => 'identidade', 'cpf' => 'cpf', 'relation' => 'relacao'];

    /** "Precisa de atenção", one choice on the page: which filter of the service it is, and with what. */
    private const ATTENTION = ['phone' => ['contato', 'telefone_errado'], 'email' => ['contato', 'email_errado'], 'name' => ['nome', 'mudou'], 'history' => ['historico', 'apontado'], 'rank' => ['cargo_falta', 'regional']];

    /** The columns of the table, which are also what it can be sorted by: AnaliseCadastros::ORDENS. */
    private const SORT = ['name' => 'nome', 'sent' => 'enviado', 'state' => 'estado', 'rank' => 'cargo', 'check' => 'a_conferir'];

    private static function list(HrArea $area, Request $request): array
    {
        $program = HrArea::program($request);
        $shown = Shown::to($request);
        $isRegional = $area->reach($request) !== null;
        // A filter or an order by the CPF would tell what the list leaves out.
        $filters = HrArea::filters($request, array_diff_key(self::FILTERS, $shown->cpf ? [] : ['cpf' => 0]) + ['attention' => 'attention']);
        if (isset($filters['attention'])) {
            [$filter, $value] = (is_string($filters['attention']) ? self::ATTENTION[$filters['attention']] ?? null : null) ?? throw ApiError::invalidFields(['filters' => 'Filtro desconhecido.']);
            unset($filters['attention']);
            $filters[$filter] = $value;
        }
        $page = $area->services->analiseCadastros->listar($program, $filters, HrArea::user($request), max(1, (int) ($request->body['page'] ?? 1)), HrArea::sort($request, $shown->toHr ? self::SORT : ['check' => 'a_conferir_sem_cpf'] + self::SORT));
        $photos = $area->photosOf(array_column($page->itens, 'pessoa_id'));
        return [
            'items' => array_map(static fn(array $i): array => RegistrationView::item($i, $shown, $isRegional) + ['photo' => $photos[$i['pessoa_id']] ?? null], $page->itens),
            'total' => $page->total, 'page' => $page->pagina, 'pages' => $page->paginas(),
        ];
    }

    private static function read(HrArea $area, Request $request): array
    {
        $registration = $area->registration($request, Permission::VOLUNTARIO_READ);
        $record = $area->services->analiseCadastros->ler($registration['id'], HrArea::user($request), $area->reach($request));
        return RegistrationView::record($area, $record, $request);
    }

    // ---- Deciding ----------------------------------------------------------

    private static function ask(HrArea $area, Request $request): array
    {
        $message = HrArea::requiredText($request, 'message', 1000, 'Escreva o que a pessoa precisa informar.');
        return self::decided($area, $request, static fn(int $id) => $area->services->analiseCadastros->pedirInformacao($id, $message, HrArea::user($request), HrArea::text($request, 'note')));
    }

    private static function approve(HrArea $area, Request $request): array
    {
        $rank = $request->body['rank_id'] ?? null;
        $withoutCpf = $request->body['without_cpf'] ?? false;
        if (($rank !== null && !is_int($rank)) || !is_bool($withoutCpf)) {
            throw ApiError::invalidFields(['rank_id' => 'Escolha o cargo.']);
        }
        return self::decided($area, $request, static fn(int $id) => $area->services->analiseCadastros->aprovar($id, $rank, HrArea::user($request), $withoutCpf, HrArea::text($request, 'note')));
    }

    private static function refuse(HrArea $area, Request $request): array
    {
        $message = HrArea::requiredText($request, 'message', 1000, 'Escreva o que a pessoa vai ler.');
        $note = HrArea::requiredText($request, 'note', 500, 'Escreva o motivo, só para o RH.');
        return self::decided($area, $request, static fn(int $id) => $area->services->analiseCadastros->recusar($id, $note, $message, HrArea::user($request)));
    }

    private static function reopen(HrArea $area, Request $request): array
    {
        $note = HrArea::requiredText($request, 'note', 500, 'Escreva o motivo, só para o RH.');
        return self::decided($area, $request, static fn(int $id) => $area->services->analiseCadastros->reabrir($id, $note, HrArea::user($request)));
    }

    /** @param \Closure(int): void $decision given the registration */
    private static function decided(HrArea $area, Request $request, \Closure $decision): array
    {
        $registration = $area->registration($request, Permission::VOLUNTARIO_APPROVE);
        $area->decide($registration['id'], $registration['person'], $request->body['seen'] ?? null, static fn() => $decision($registration['id']));
        return ['state' => $area->registration($request)['state']];
    }

    /** As many as one page of the list. */
    private const AT_ONCE = 50;

    /**
     * Approves each one by itself: a refused one does not stop the others.
     * What there is to look at is worked out again here, whatever the page
     * said: something may have come up since it was opened.
     */
    private static function approveMany(HrArea $area, Request $request): array
    {
        $items = $request->body['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > self::AT_ONCE) {
            throw ApiError::invalidFields(['items' => 'Escolha de 1 a ' . self::AT_ONCE . ' cadastros.']);
        }
        $user = HrArea::user($request);
        $isRegional = $area->reach($request) !== null;
        $choosesRank = $area->services->analiseCadastros->decideTudo(HrArea::program($request), $user);
        // All of them first: one of another program refuses the whole request,
        // before anything is approved.
        $registrations = array_map(static fn(mixed $item): array => $area->registration(
            new Request($request->caller, $request->place, $request->query, is_array($item) ? $item : []),
            Permission::VOLUNTARIO_APPROVE
        ), $items);
        $results = [];
        foreach ($registrations as $index => $registration) {
            $problem = null;
            try {
                $seen = ['state' => EstadoCadastro::EM_ANALISE->value, 'sent_at' => $items[$index]['sent_at'] ?? null];
                $area->decide($registration['id'], $registration['person'], $seen, static function () use ($area, $registration, $user, $isRegional, $choosesRank): void {
                    $now = $area->services->analiseCadastros->item($registration['id'], $user);
                    if (RegistrationView::toCheck($now, $isRegional) !== []) {
                        throw new Recusado(Recusado::ESTADO, 'Este cadastro tem algo para conferir. Abra-o para decidir.');
                    }
                    // Whoever already has a rank keeps it. HR of a regional names none: the service gives the same one.
                    $area->services->analiseCadastros->aprovar($registration['id'], $now['cargo'] === null && $choosesRank ? (int) $now['cargo_sugerido']['cargo_id'] : null, $user);
                });
            } catch (ApiError $refused) {
                $problem = $refused->getMessage();
            } catch (Recusado $refused) {
                in_array($refused->motivo, [Recusado::ESTADO, Recusado::EM_USO, Recusado::VALOR_INVALIDO], true) || throw $refused;
                $problem = $refused->getMessage();
            }
            $results[] = ['id' => $registration['id'], 'approved' => $problem === null, 'problem' => $problem];
        }
        return ['results' => $results];
    }
}
