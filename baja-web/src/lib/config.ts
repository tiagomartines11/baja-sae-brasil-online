/**
 * Settings of the whole app.
 */

/**
 * Where the API lives, without a slash at the end.
 *
 * It is a path, not a full address: the API answers on the same host as the
 * page (app.<domain>/api/...). So the same build works on every environment,
 * and the browser treats the calls as the site talking to itself.
 */
export const API_BASE = '/api';

/**
 * Event shown when the address names none AND the list of events, which says
 * the site's default one, could not be loaded.
 */
export const DEFAULT_EVENT_ID = '26BR';

/**
 * How often to ask the API again while an event is running, in milliseconds.
 * These match the API's own cache times (see docs/results-api.md, "Caching"):
 * asking more often would only return the same cached answer.
 */
export const REFRESH_INTERVAL_MS = { table: 5000, race: 2000 } as const;
