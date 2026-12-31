/**
 * The addresses of the config editor's screens, and what the API answers them
 * (docs/app-api.md, "Configs"). docs/configuracao.md explains the whole.
 */
import type { components } from '#lib/api/app-api.d.ts';

type Schemas = components['schemas'];
export type ConfigList = Schemas['ConfigList'];
export type ConfigPage = Schemas['ConfigPage'];
export type ConfigAnswer = Schemas['ConfigAnswer'];
export type ConfigChanges = Schemas['ConfigChanges'];
export type ConfigLine = Schemas['ConfigLine'];
export type Problem = Schemas['ConfigProblem'];
export type HistoryLine = ConfigPage['history'][number];
export type Kind = ConfigPage['kind'];
export type NewKind = Exclude<Kind, 'menu'>;

/** What can be typed in the editor. */
export interface Content {
	name: string;
	provas: string[];
	text: string;
}

export const KINDS: Record<Kind, string> = { prova: 'Prova', resultado: 'Resultado', menu: 'Menu' };

/** What is in the address of /configurar. */
export type Screen =
	| { name: 'list' }
	| { name: 'edit'; kind: Kind; id: string }
	/** `from`: the config to copy, as "26BR_AVF". */
	| { name: 'new'; kind: NewKind; from: string | null }
	/** The links of the event's page: links/LinksEditor.svelte. */
	| { name: 'links' }
	/** Ending the event: finalizar/FinishScreen.svelte. */
	| { name: 'finish' }
	| { name: 'unknown' };

export function screenOf(parameters: URLSearchParams): Screen {
	const kind = parameters.get('tipo');
	const id = parameters.get('id') ?? '';
	if (kind === null) return { name: 'list' };
	if (kind === 'links') return { name: 'links' };
	if (kind === 'finalizar') return { name: 'finish' };
	if (kind === 'menu') return { name: 'edit', kind, id: '' };
	if (kind !== 'prova' && kind !== 'resultado') return { name: 'unknown' };
	if (parameters.has('novo')) return { name: 'new', kind, from: parameters.get('de') };
	return /^\w{1,8}$/.test(id) ? { name: 'edit', kind, id } : { name: 'unknown' };
}

const query = (values: Record<string, string>) => new URLSearchParams(values).toString();

export const listAddress = (event: string) => `/configurar?${query({ evt: event })}`;
export const editAddress = (event: string, kind: Kind, id: string) => `/configurar?${query({ evt: event, tipo: kind, ...(kind === 'menu' ? {} : { id }) })}`;
export const newAddress = (event: string, kind: NewKind, from?: string) => `/configurar?${query({ evt: event, tipo: kind, novo: '1', ...(from ? { de: from } : {}) })}`;

export const listPath = (event: string) => `/configs?${query({ evt: event })}`;
export const newPath = (event: string, kind: NewKind) => `/config/${kind}/new?${query({ evt: event })}`;
export function configPath(event: string, kind: Kind, id: string, line?: number): string {
	const which: Record<string, string> = kind === 'prova' ? { p: id } : kind === 'resultado' ? { r: id } : {};
	return `/config/${kind}${line === undefined ? '' : '/history'}?${query({ evt: event, ...which, ...(line === undefined ? {} : { line: String(line) }) })}`;
}

/** "26BR_AVF" => the event and the id the API knows it by. A resultado's id has the event in it. */
export function sourceOf(from: string, kind: NewKind): { event: string; id: string } | null {
	const match = /^(\w{4})_(\w{1,3})$/.exec(from);
	return match ? { event: match[1], id: kind === 'prova' ? match[2] : from } : null;
}
