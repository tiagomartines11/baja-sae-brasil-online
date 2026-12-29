/**
 * Portuguese labels and flag colours for the words the API uses.
 *
 * The API may add new words later (see "Stability" in its docs), so every
 * lookup has a neutral fallback that shows the word as sent.
 */
export type FlagKind = 'ok' | 'warn' | 'danger' | 'info' | 'done' | 'neutral';

export interface FlagLabel {
	kind: FlagKind;
	text: string;
}

const CAR_STATUS: Record<string, FlagLabel> = {
	running: { kind: 'ok', text: 'Na pista' },
	late: { kind: 'warn', text: 'Atrasado' },
	stopped: { kind: 'danger', text: 'Parado' },
	in_pit: { kind: 'warn', text: 'Nos boxes' },
	fueling: { kind: 'info', text: 'Abastecendo' },
	finished: { kind: 'done', text: 'Finalizou' },
	// The API says "out" of every car before the start, and only then.
	out: { kind: 'neutral', text: 'Aguardando' }
};

const RACE_STATE: Record<string, FlagLabel> = {
	waiting: { kind: 'info', text: 'Aguardando largada' },
	running: { kind: 'ok', text: 'Bandeira verde' },
	red_flag: { kind: 'danger', text: 'Bandeira vermelha' },
	finished: { kind: 'done', text: 'Prova encerrada' }
};

export function carStatusLabel(status: string): FlagLabel {
	return CAR_STATUS[status] ?? { kind: 'neutral', text: status };
}

export function raceStateLabel(state: string): FlagLabel {
	return RACE_STATE[state] ?? { kind: 'neutral', text: state };
}
