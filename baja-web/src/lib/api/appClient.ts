/**
 * Talks to the app's own API (/api/app/, docs/app-api.md).
 *
 * Screens do not use this file directly: they call `session.get()` and
 * `session.send()` (src/lib/session/session.svelte.ts), which also know what
 * to do when the person's session has ended.
 */
import { API_BASE } from '../config';
import type { components, paths } from './app-api';
import { ApiError } from './client';

export type SessionAnswer = components['schemas']['Session'];
export type LoginFormInfo = components['schemas']['LoginForm'];
export type HomeAnswer = paths['/api/app/home']['get']['responses']['200']['content']['application/json'];
export type QueuesAnswer = paths['/api/app/queues']['get']['responses']['200']['content']['application/json'];
export type ManagedQueue = components['schemas']['QueueManaged'];
export type ManagerOutcome = components['schemas']['QueueManagerOutcome'];
export type QueueChange = components['schemas']['QueueChange'];
export type QueueStatus = components['schemas']['QueueStatus'];
export type TeamQueue = components['schemas']['QueueTeam'];
export type TeamOutcome = components['schemas']['QueueTeamOutcome'];
export type TeamNumber = components['schemas']['QueueTeamNumber'];
export type QueueValues = components['schemas']['QueueValues'];
export type QueueSettings = components['schemas']['QueueSettings'];
export type QueueSettingsAnswer = paths['/api/app/queue/settings']['get']['responses']['200']['content']['application/json'];
export type QueueSettingsOutcome = components['schemas']['QueueSettingsOutcome'];

export type NotificationsAnswer = components['schemas']['Notifications'];
export type NotificationTeam = components['schemas']['NotificationTeam'];
export type NotificationDevice = components['schemas']['Device'];
export type NotificationDeviceAnswer = components['schemas']['DeviceAnswer'];
export type NotificationCompose = components['schemas']['NotificationCompose'];
export type NotificationPreview = components['schemas']['NotificationPreview'];
export type NotificationsSent = components['schemas']['NotificationsSent'];
export type NotificationSent = NotificationsSent['messages'][number];

export type TeamRegistry = components['schemas']['TeamRegistry'];
export type TeamPageAnswer = components['schemas']['TeamPage'];
export type TeamSummary = components['schemas']['TeamSummary'];
export type TeamCar = components['schemas']['TeamCar'];
export type TeamHistoryLine = components['schemas']['TeamHistoryLine'];
export type Team = components['schemas']['Team'];
export type TeamValues = components['schemas']['TeamValues'];
export type School = components['schemas']['School'];
export type SchoolValues = components['schemas']['SchoolValues'];
export type Campus = components['schemas']['Campus'];
export type CampusValues = components['schemas']['CampusValues'];
export type EventCars = components['schemas']['EventCars'];
export type EventCar = components['schemas']['EventCar'];
export type EventCarPage = components['schemas']['EventCarPage'];
export type CarHistoryLine = components['schemas']['CarHistoryLine'];
export type CarTeam = components['schemas']['CarTeam'];
export type FilledCar = components['schemas']['FilledCar'];
export type NewCar = components['schemas']['NewCar'];
export type CarSave = components['schemas']['CarSave'];
export type TeamRegistryOutcome = components['schemas']['TeamRegistryOutcome'];

export type SavingMethod = 'POST' | 'PUT' | 'PATCH' | 'DELETE';

export interface AppRequest {
	method?: 'GET' | SavingMethod;
	/** What to save. Sent as JSON. */
	body?: Record<string, unknown>;
	/** csrf_token of the session: which login the page was opened with. */
	token?: string;
	signal?: AbortSignal;
}

/** Makes one call. Returns the answer, or throws an ApiError with a sentence that can be shown. */
export async function callApp<Answer>(path: string, { method = 'GET', body, token, signal }: AppRequest = {}): Promise<Answer> {
	const headers: Record<string, string> = {};
	if (body !== undefined) headers['Content-Type'] = 'application/json';
	if (token !== undefined) headers['X-CSRF-Token'] = token;

	let response: Response;
	try {
		response = await fetch(`${API_BASE}/app${path}`, {
			method,
			headers,
			body: body === undefined ? undefined : JSON.stringify(body),
			signal
		});
	} catch (cause) {
		if (cause instanceof DOMException && cause.name === 'AbortError') throw cause;
		throw new ApiError('Sem conexão com o servidor. Verifique sua internet e tente de novo.', 0, null);
	}

	const answer = await response.json().catch(() => null);
	if (response.ok && answer !== null) return answer as Answer;
	throw new ApiError(
		// The API's sentences are in Portuguese and written to be shown.
		typeof answer?.error === 'string' ? answer.error : 'O servidor não respondeu como esperado. Tente de novo em instantes.',
		response.status,
		answer?.code ?? null,
		answer?.fields ?? {}
	);
}
