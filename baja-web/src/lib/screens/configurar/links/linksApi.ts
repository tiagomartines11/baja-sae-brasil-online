/** The screen of an event's links, and what the API answers it (docs/app-api.yaml). */
import type { components } from '#lib/api/app-api.d.ts';

type Schemas = components['schemas'];
export type EventLinksPage = Schemas['EventLinksPage'];
export type EventLinksAnswer = Schemas['EventLinksAnswer'];
export type EventLinksLine = Schemas['EventLinksLine'];
export type StoredLink = Schemas['EventLink'];
export type LinksHistoryLine = EventLinksPage['history'][number];

const query = (values: Record<string, string>) => new URLSearchParams(values).toString();
export const linksAddress = (event: string) => `/configurar?${query({ evt: event, tipo: 'links' })}`;
export const linksPath = (event: string) => `/event/links?${query({ evt: event })}`;
export const linksLinePath = (event: string, line: number) => `/event/links/history?${query({ evt: event, line: String(line) })}`;
