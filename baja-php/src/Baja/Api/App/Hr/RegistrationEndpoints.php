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
 * All but the first take ?prog=BAJA.
 */
final class RegistrationEndpoints
{
    public const PATH = '/api/app/manage/volunteers';

    /** @return Endpoint[] */
    public static function all(): array
    {
        $see = static fn(string $method, string $path, \Closure $handler, array $query = []): Endpoint => new Endpoint($method, self::PATH . $path, Access::permission(Permission::VOLUNTARIO_MANAGE), HrArea::handler($handler), Place::programa(), $query);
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
            'keeps_registrations' => $p['guarda_cadastros'], 'may_approve' => $p['pode_decidir'], 'may_read_cpf' => $p['pode_ler_cpf'], 'may_read_sensitive' => $p['pode_ler_sigilosas'],
        ], $user === null ? [] : $area->services->analiseCadastros->programas($user))];
    }

    // ---- Seeing ------------------------------------------------------------

    /** The page's names for the filters of AnaliseCadastros::listar(). */
    private const FILTERS = ['state' => 'estado', 'text' => 'texto', 'rank' => 'cargo', 'identity' => 'identidade', 'cpf' => 'cpf', 'relation' => 'relacao'];

    /** "Precisa de atenção", one choice on the page: which filter of the service it is, and with what. */
    private const ATTENTION = ['phone' => ['contato', 'telefone_errado'], 'email' => ['contato', 'email_errado'], 'name' => ['nome', 'mudou'], 'history' => ['historico', 'apontado']];

    private static function list(HrArea $area, Request $request): array
    {
        $filters = HrArea::filters($request, self::FILTERS + ['attention' => 'attention']);
        if (isset($filters['attention'])) {
            [$filter, $value] = (is_string($filters['attention']) ? self::ATTENTION[$filters['attention']] ?? null : null) ?? throw ApiError::invalidFields(['filters' => 'Filtro desconhecido.']);
            unset($filters['attention']);
            $filters[$filter] = $value;
        }
        $program = HrArea::program($request);
        $page = $area->services->analiseCadastros->listar($program, $filters, HrArea::user($request), max(1, (int) ($request->body['page'] ?? 1)));
        $suggested = self::suggestedRanks($area, $program);
        return [
            'items' => array_map(static fn(array $item): array => RegistrationView::item($item, $item['formado'] === null ? null : $suggested[(int) $item['formado']]), $page->itens),
            'total' => $page->total, 'page' => $page->pagina, 'pages' => $page->paginas(),
        ];
    }

    /** The first rank of a student (0) and of a graduate (1); without it there is nothing to suggest. @return array<int, ?array{id: int, code: string, name: string}> */
    private static function suggestedRanks(HrArea $area, string $program): array
    {
        $ranks = [];
        foreach ([0, 1] as $graduated) {
            $id = $area->services->ficha->cargoSugerido($area->services->programas->doCadastro($program), (bool) $graduated);
            $row = $id === null ? null : $area->services->banco->linha('SELECT codigo, nome FROM cargo WHERE cargo_id = ?', [$id]);
            $ranks[$graduated] = $row === null ? null : ['id' => $id, 'code' => $row['codigo'], 'name' => $row['nome']];
        }
        return $ranks;
    }

    private static function read(HrArea $area, Request $request): array
    {
        $registration = $area->registration($request);
        $record = $area->services->analiseCadastros->ler($registration['id'], HrArea::user($request));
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
                $area->decide($registration['id'], $registration['person'], $seen, static function () use ($area, $registration, $user): void {
                    $now = $area->services->analiseCadastros->ler($registration['id'], $user);
                    if (RegistrationView::toCheck($now) !== []) {
                        throw new Recusado(Recusado::ESTADO, 'Este cadastro tem algo para conferir. Abra-o para decidir.');
                    }
                    // Whoever already has a rank keeps it.
                    $area->services->analiseCadastros->aprovar($registration['id'], $now['cargo'] === null ? (int) $now['cargo_sugerido']['cargo_id'] : null, $user);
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
