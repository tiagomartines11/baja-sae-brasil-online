/**
 * The only file that talks to the results API. The app's own API, with login,
 * is in appClient.ts.
 *
 * Every function returns the parsed JSON or throws an ApiError, so the
 * components never deal with HTTP details.
 */
import { API_BASE } from '../config';
import type {
	EventAnswer,
	EventListAnswer,
	EventTeamsAnswer,
	PublicTeamAnswer,
	PublicTeamInList,
	QueueAnswer,
	QueueListAnswer,
	RaceAnswer,
	ResultTableAnswer,
	TournamentAnswer
} from './types';

/** An error the page can show to the visitor. */
export class ApiError extends Error {
	constructor(
		/** Sentence in Portuguese, safe to show as it is. */
		message: string,
		/** HTTP status, or 0 when the request never got an answer. */
		readonly httpStatus: number,
		/** The API's own error code, such as "not_found", when it sent one. */
		readonly code: string | null,
		/** With "invalid_fields": what is wrong with each field of the form. */
		readonly fields: Record<string, string> = {}
	) {
		super(message);
	}
}

/**
 * Builds the address of an endpoint.
 *
 * The API refuses unknown or malformed parameters, so the values are checked
 * here first. That also guarantees nothing typed in the address bar can change
 * which server or path we call.
 */
export function buildEndpointUrl(endpoint: string, parameters: Record<string, string>): string {
	const query = Object.entries(parameters)
		.map(([name, value]) => {
			if (!/^[A-Za-z0-9_]+$/.test(value)) {
				throw new ApiError(`Identificador inválido: "${value}".`, 400, 'invalid_parameter');
			}
			return `${name}=${value}`;
		})
		.join('&');
	return `${API_BASE}/resultados/${endpoint}.php?${query}`;
}

async function getJson<Answer>(url: string, abortSignal?: AbortSignal): Promise<Answer> {
	return (await getResponse(url, { signal: abortSignal })).json() as Promise<Answer>;
}

/** A response that is an answer. Anything else throws an ApiError. */
async function getResponse(url: string, options: RequestInit): Promise<Response> {
	let response: Response;
	try {
		response = await fetch(url, options);
	} catch (cause) {
		// A cancelled request is not a failure: let the caller recognise it.
		if (cause instanceof DOMException && cause.name === 'AbortError') throw cause;
		throw new ApiError('Sem conexão com o servidor de resultados.', 0, null);
	}

	if (response.ok) return response;

	// Error answers are JSON too, with a code we can test (see "Errors" in the API docs).
	const errorBody = await response.json().catch(() => null);
	const code: string | null = errorBody?.code ?? null;
	throw new ApiError(messageForFailure(response.status, code), response.status, code);
}

/** Says what went wrong and, where possible, what the visitor can do about it. */
export function messageForFailure(httpStatus: number, code: string | null): string {
	if (httpStatus === 404) return 'Este resultado não existe. Confira o endereço ou escolha outro na lista.';
	if (httpStatus === 429) return 'Muitas consultas em pouco tempo. A página tenta de novo em instantes.';
	if (httpStatus === 400) return `O endereço tem um parâmetro inválido (${code ?? 'erro 400'}).`;
	return 'O servidor de resultados não respondeu como esperado. Tente de novo em instantes.';
}

export function fetchEventList(abortSignal?: AbortSignal) {
	return getJson<EventListAnswer>(`${API_BASE}/resultados/eventos.php`, abortSignal);
}

export function fetchEvent(eventId: string, abortSignal?: AbortSignal) {
	return getJson<EventAnswer>(buildEndpointUrl('evento', { evt: eventId }), abortSignal);
}

export function fetchResultTable(eventId: string, resultadoId: string, abortSignal?: AbortSignal) {
	return getJson<ResultTableAnswer>(
		// display=1 adds what the official page shows, which is the only place
		// that says a score was discarded (struck through).
		buildEndpointUrl('resultado', { evt: eventId, id: resultadoId, display: '1' }),
		abortSignal
	);
}

export function fetchRace(eventId: string, provaId: string, abortSignal?: AbortSignal) {
	return getJson<RaceAnswer>(buildEndpointUrl('corrida', { evt: eventId, p: provaId }), abortSignal);
}

export function fetchTournament(eventId: string, resultadoId: string, abortSignal?: AbortSignal) {
	return getJson<TournamentAnswer>(
		buildEndpointUrl('torneio', { evt: eventId, id: resultadoId }),
		abortSignal
	);
}

export function fetchEventTeams(eventId: string, abortSignal?: AbortSignal) {
	return getJson<EventTeamsAnswer>(buildEndpointUrl('equipes', { evt: eventId }), abortSignal);
}

/** Every permanent team of the site's program. */
export function fetchPublicTeams(abortSignal?: AbortSignal) {
	return getJson<{ teams: PublicTeamInList[] }>(`${API_BASE}/resultados/equipespermanentes.php`, abortSignal);
}

export function fetchPublicTeam(id: string, abortSignal?: AbortSignal) {
	return getJson<PublicTeamAnswer>(buildEndpointUrl('equipepermanente', { id }), abortSignal);
}

/** What the teams' pages say when one of the two above failed. The other messages here speak of results. */
export function teamsProblem(cause: unknown): string {
	const status = cause instanceof ApiError ? cause.httpStatus : null;
	if (status === 0) return 'Sem conexão com o servidor.';
	if (status === 429) return 'Muitas consultas em pouco tempo. Espere um minuto e tente de novo.';
	return 'O servidor não respondeu como esperado.';
}

/** The queues that are open or will open, or every queue of one event. */
export function fetchQueueList(eventId: string | null, abortSignal?: AbortSignal) {
	const url = eventId === null ? `${API_BASE}/resultados/filas.php` : buildEndpointUrl('filas', { evt: eventId });
	return getJson<QueueListAnswer>(url, abortSignal);
}

/**
 * One queue, as everybody sees it.
 *
 * A queue changes while people look at it, so the browser's own copy is never
 * used. Cloudflare may keep the answer for a moment, and says for how long it
 * has: `ageMs`.
 */
export async function fetchQueue(eventId: string, queueId: number, abortSignal?: AbortSignal): Promise<{ answer: QueueAnswer; ageMs: number }> {
	const response = await getResponse(buildEndpointUrl('fila', { evt: eventId, id: String(queueId) }), { signal: abortSignal, cache: 'no-store' });
	const answer = (await response.json()) as QueueAnswer;
	const age = Number(response.headers.get('Age') ?? 0);
	return { answer, ageMs: Number.isFinite(age) && age > 0 ? age * 1000 : 0 };
}
