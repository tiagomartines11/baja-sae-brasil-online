<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\StricterLimit;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Rbac\Permission\Permission;
use Baja\Validacao\Telefone;
use Baja\Voluntario\Pagina;
use Baja\Voluntario\Publico;

/**
 * HR and who signed up for an event, and who it is for. Under
 * /api/app/manage/volunteers/:
 *
 *     GET  events                    the events (campaigns), the newest first
 *     GET  event?event=3             its dates, how many were invited and signed up, the e-mails
 *     GET  event/totals?event=3      people per round, day and rank
 *     POST event/signups             the list, a page at a time
 *     POST event/signups/export      the same list, whole, as a spreadsheet
 *     POST event/audience            who it is for
 *     GET  event/exceptions?event=3  the people HR let in, although it is not for them
 *     POST event/exceptions/add      lets one more in
 *     POST event/exceptions/remove
 *
 * All take ?prog=BAJA. An event of another program answers like one that does
 * not exist.
 *
 * THE SPREADSHEET HAS WHAT THE LIST SHOWS, and never a CPF or a diet: a file
 * is copied and forgotten in folders. E-mail and telephone are in it only when
 * whoever downloads asks for them, and then it is written down who did.
 */
final class EventEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(Permission $permission): \Closure => static fn(string $method, string $path, \Closure $handler, array $query = [], ?StricterLimit $limit = null): Endpoint => new Endpoint(
            $method,
            RegistrationEndpoints::PATH . $path,
            Access::permission($permission),
            HrArea::handler($handler),
            Place::programa(),
            $query,
            limit: $limit
        );
        [$see, $prepare] = [$endpoint(Permission::VOLUNTARIO_READ), $endpoint(Permission::VOLUNTARIO_MANAGE)];
        $event = ['event' => ['/^\d{1,9}$/', true]];
        return [
            $see('GET', '/events', self::events(...)),
            $see('GET', '/event', self::event(...), $event),
            $see('GET', '/event/totals', self::totals(...), $event),
            $see('POST', '/event/signups', self::signups(...)),
            $prepare('POST', '/event/audience', self::setAudience(...)),
            $prepare('GET', '/event/exceptions', self::exceptions(...), $event),
            $prepare('POST', '/event/exceptions/add', self::addException(...)),
            $prepare('POST', '/event/exceptions/remove', self::removeException(...)),
            // It reads everybody at once, and a file leaves the system.
            $prepare('POST', '/event/signups/export', self::export(...), limit: new StricterLimit('hr-export', perAccount: 30, perAddress: 120)),
        ];
    }

    private static function events(HrArea $area, Request $request): array
    {
        return ['events' => array_map(self::eventItem(...), $area->services->analiseInscricoes->campanhas(HrArea::program($request), HrArea::user($request)))];
    }

    /** @param array<string, mixed> $campaign */
    private static function eventItem(array $campaign): array
    {
        return [
            'id' => $campaign['campanha_id'], 'name' => $campaign['nome'], 'program' => $campaign['programa_id'], 'state' => $campaign['estado'],
            'opens_at' => VolunteerArea::moment($campaign['abre_em']), 'closes_at' => VolunteerArea::moment($campaign['fecha_em']), 'audience' => $campaign['publico'],
        ];
    }

    /** The event the request is about: one of the program in the address, or of a program under it. @return array<string, mixed> */
    private static function chosen(HrArea $area, Request $request): array
    {
        $id = $request->body['event'] ?? $request->query['event'] ?? null;
        foreach ($area->services->analiseInscricoes->campanhas(HrArea::program($request), HrArea::user($request)) as $campaign) {
            if ((string) $campaign['campanha_id'] === (is_int($id) || is_string($id) ? (string) $id : '')) {
                return $campaign;
            }
        }
        throw ApiError::forbidden();
    }

    private static function event(HrArea $area, Request $request): array
    {
        $campaign = self::chosen($area, $request);
        $summary = $area->services->analiseInscricoes->resumo($campaign['campanha_id'], HrArea::user($request));
        $emails = [];
        foreach ($summary['emails'] as $kind => $states) {
            // "incerto": the mail server did not say whether it took it. "cancelado" was not needed any more.
            $emails[] = [
                'kind' => $kind, 'sent' => $states['enviado'] ?? 0, 'waiting' => ($states['pendente'] ?? 0) + ($states['enviando'] ?? 0),
                'not_sent' => ($states['falhou'] ?? 0) + ($states['bloqueado'] ?? 0), 'unsure' => $states['incerto'] ?? 0,
            ];
        }
        return self::eventItem($campaign) + [
            'invited' => $summary['convidadas'], 'signed_up' => $summary['inscritas'], 'withdrew' => $summary['canceladas'], 'started' => $summary['em_rascunho'], 'only_imported' => $summary['so_importadas'], 'out_of_audience' => $summary['fora_do_publico'],
            'emails' => $emails,
            'queue' => ['waiting' => $summary['fila']['pendente'], 'service' => HrArea::emailService($summary['fila']['servico'])],
        ];
    }

    // ---- Who it is for -----------------------------------------------------

    /** Whoever already signed up stays. */
    private static function setAudience(HrArea $area, Request $request): array
    {
        $campaign = self::chosen($area, $request);
        $audience = Publico::tryFrom(HrArea::text($request, 'audience')) ?? throw ApiError::invalidFields(['audience' => 'Escolha para quem é.']);
        $area->services->campanhas->definirPublico($campaign['campanha_id'], $audience, HrArea::user($request));
        return ['audience' => $audience->value];
    }

    private static function exceptions(HrArea $area, Request $request): array
    {
        $campaign = self::chosen($area, $request);
        $exceptions = $area->services->campanhas->excecoes($campaign['campanha_id'], HrArea::user($request));
        $registrations = $area->registrationsOf(array_column($exceptions, 'pessoa_id'), $request);
        return ['exceptions' => array_map(static fn(array $e): array => [
            'name' => $e['nome'], 'registration_id' => $registrations[$e['pessoa_id']] ?? null, 'reason' => $e['motivo'], 'at' => VolunteerArea::moment($e['criado_em']),
        ], $exceptions)];
    }

    private static function addException(HrArea $area, Request $request): array
    {
        $campaign = self::chosen($area, $request);
        $person = $area->registration($request)['person'];
        $area->services->campanhas->abrirExcecao($campaign['campanha_id'], $person, HrArea::requiredText($request, 'reason', 500, 'Escreva o motivo.'), HrArea::user($request));
        return self::exceptions($area, $request);
    }

    /** A sign-up they already sent stays. */
    private static function removeException(HrArea $area, Request $request): array
    {
        $campaign = self::chosen($area, $request);
        $area->services->campanhas->tirarExcecao($campaign['campanha_id'], $area->registration($request)['person'], HrArea::user($request));
        return self::exceptions($area, $request);
    }

    private static function totals(HrArea $area, Request $request): array
    {
        $campaign = self::chosen($area, $request);
        $count = static fn(array $n): array => ['people' => $n['pessoas'], 'by_role' => array_map(static fn(array $k): array => ['code' => $k['codigo'], 'name' => $k['nome'], 'people' => $k['pessoas']], $n['por_papel'])];
        return ['rounds' => array_map(static fn(array $r): array => [
            'code' => $r['codigo'], 'name' => $r['nome'], 'days' => array_map(static fn(array $d): array => ['day' => $d['dia']] + $count($d), $r['dias']),
        ] + $count($r), $area->services->analiseInscricoes->totais($campaign['campanha_id'], HrArea::user($request)))];
    }

    /** The page's names for the filters of AnaliseInscricoes::listar(). */
    private const FILTERS = ['state' => 'estado', 'text' => 'texto', 'role' => 'papel', 'registration' => 'cadastro', 'round' => 'rodada', 'round_state' => 'candidatura', 'day' => 'dia', 'out_of_audience' => 'fora_do_publico'];

    /** The columns of the table, which are also what it can be sorted by: AnaliseInscricoes::ORDENS. */
    private const SORT = ['name' => 'nome', 'role' => 'papel', 'registration' => 'cadastro', 'sent' => 'enviada'];

    private static function page(HrArea $area, Request $request, int $campaignId, int $page): Pagina
    {
        return $area->services->analiseInscricoes->listar($campaignId, HrArea::filters($request, self::FILTERS), HrArea::user($request), $page, HrArea::sort($request, self::SORT));
    }

    private static function signups(HrArea $area, Request $request): array
    {
        $campaign = self::chosen($area, $request);
        $page = self::page($area, $request, $campaign['campanha_id'], max(1, (int) ($request->body['page'] ?? 1)));
        $registrations = $area->registrationsOf(array_column($page->itens, 'pessoa_id'), $request);
        $photos = $area->photosOf(array_column($page->itens, 'pessoa_id'));
        return [
            'items' => array_map(static fn(array $i): array => [
                'id' => $i['inscricao_id'], 'name' => $i['nome'], 'nickname' => $i['apelido'], 'photo' => $photos[$i['pessoa_id']] ?? null, 'state' => $i['estado'], 'sent_at' => VolunteerArea::moment($i['enviada_em']),
                'registration_id' => $registrations[$i['pessoa_id']] ?? null, 'registration' => $i['cadastro'], 'role' => $i['papel']['nome'] ?? null, 'is_out_of_audience' => $i['fora_do_publico'],
                'rounds' => array_map(static fn(array $r): array => [
                    'code' => $r['codigo'], 'name' => $r['nome'], 'state' => $r['estado'], 'is_unpublished' => $r['falta_publicar'], 'preferences' => $r['preferencias'],
                    'available' => array_map(static fn(array $p): array => ['from' => VolunteerArea::moment($p['inicio']), 'to' => VolunteerArea::moment($p['fim']), 'note' => $p['nota']], $r['disponibilidade']),
                ], $i['rodadas']),
            ], $page->itens),
            'total' => $page->total, 'page' => $page->pagina, 'pages' => $page->paginas(),
        ];
    }

    // ---- The spreadsheet ---------------------------------------------------

    private const REGISTRATION = ['rascunho' => 'Rascunho', 'em_analise' => 'Em análise', 'falta_informacao' => 'Falta informação', 'aprovado' => 'Aprovado', 'recusado' => 'Não aprovado'];
    private const ROUND_STATE = [
        'inscrito' => 'Inscrito', 'elegivel' => 'Elegível', 'nao_elegivel' => 'Não elegível', 'selecionado' => 'Selecionado', 'lista_de_espera' => 'Lista de espera', 'nao_selecionado' => 'Não selecionado',
        'recusado' => 'Recusado', 'confirmado' => 'Confirmado', 'desistiu' => 'Desistiu', 'presente' => 'Presente', 'ausente' => 'Ausente',
        'entregue' => 'Entregue', 'entregue_atrasado' => 'Entregue com atraso', 'nao_entregue' => 'Não entregue',
    ];

    /** One line for each person and round, with the same filters as the list. */
    private static function export(HrArea $area, Request $request): array
    {
        $campaign = self::chosen($area, $request);
        $withContacts = $request->body['with_contacts'] ?? false;
        if (!is_bool($withContacts)) {
            throw ApiError::invalidFields(['with_contacts' => 'Escolha sim ou não.']);
        }
        // Who read whose, and why, is written down before anything is sent. The
        // event is in the reason by its code, which always fits.
        $contacts = $withContacts
            ? $area->services->analiseInscricoes->contatos($campaign['campanha_id'], HrArea::filters($request, self::FILTERS), HrArea::user($request), "Planilha de inscrições: {$campaign['codigo']}")
            : [];
        $lines = [['Nome', 'Apelido', 'Cargo', 'Cadastro', 'Inscrição', 'Enviada em', 'Parte do evento', 'Papel', 'Situação', 'Disponibilidade', 'Observações', 'Preferências', 'Fora do público', ...($withContacts ? ['E-mail', 'Telefone'] : [])]];
        $number = 1;
        do {
            $page = self::page($area, $request, $campaign['campanha_id'], $number);
            foreach ($page->itens as $i) {
                $person = [
                    $i['nome'], $i['apelido'], $i['cargo']['nome'] ?? '', $i['cadastro'] === null ? '' : self::REGISTRATION[$i['cadastro']],
                    $i['estado'] === 'cancelada' ? 'Cancelada' : ($i['enviada_em'] === null ? 'Importada' : 'Enviada'), $i['enviada_em'] === null ? '' : (new \DateTimeImmutable($i['enviada_em']))->format('d/m/Y H:i'),
                ];
                foreach ($i['rodadas'] === [] ? [null] : $i['rodadas'] as $r) {
                    $lines[] = [...$person, ...($r === null ? ['', '', '', '', '', ''] : [
                        $r['nome'], $r['papel']['nome'] ?? '', self::ROUND_STATE[$r['estado']],
                        implode('; ', array_map(static fn(array $p): string => self::period($p['inicio'], $p['fim']), $r['disponibilidade'])),
                        implode('; ', array_unique(array_filter(array_column($r['disponibilidade'], 'nota')))),
                        implode(', ', $r['preferencias']),
                    ]), $i['fora_do_publico'] ? 'Sim' : '', ...($withContacts ? [$contacts[$i['pessoa_id']]['email'] ?? '', Telefone::mostrar($contacts[$i['pessoa_id']]['telefone'] ?? '')] : [])];
                }
            }
        } while ($number++ < $page->paginas());
        return ['file_name' => 'inscricoes-' . $campaign['codigo'] . '-' . $area->services->relogio->now()->format('Y-m-d') . '.csv', 'content' => self::csv($lines)];
    }

    /** "20/03 08:00 às 12:00"; a period that ends at midnight ends on that day, at 24:00. */
    private static function period(string $from, string $to): string
    {
        [$start, $end] = [new \DateTimeImmutable($from), new \DateTimeImmutable($to)];
        $midnight = $end->format('H:i') === '00:00';
        $lastDay = $midnight ? $end->modify('-1 day') : $end;
        $until = $midnight ? '24:00' : $end->format('H:i');
        return $start->format('d/m H:i') . ($lastDay->format('Y-m-d') === $start->format('Y-m-d') ? " às $until" : ' até ' . $lastDay->format('d/m') . " $until");
    }

    /**
     * Written the way ArquivoPessoal writes them, for Excel in Portuguese.
     *
     * @param list<list<string|null>> $lines
     */
    private static function csv(array $lines): string
    {
        $file = fopen('php://temp', 'r+');
        fwrite($file, "\xEF\xBB\xBF");
        foreach ($lines as $line) {
            // A cell starting with = + - @ would run as a formula when the file
            // is opened, and people type these texts themselves.
            fputcsv($file, array_map(static fn(?string $c): string => preg_match('/^[=+\-@\t\r]/', (string) $c) === 1 ? "'" . $c : (string) $c, $line), ';', '"', '', "\r\n");
        }
        rewind($file);
        return (string) stream_get_contents($file);
    }
}
