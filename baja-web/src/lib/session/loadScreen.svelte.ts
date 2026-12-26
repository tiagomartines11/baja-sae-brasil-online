/**
 * Loads what a screen shows, and copes with the usual surprises: no
 * connection, nobody logged in, somebody else logged in meanwhile.
 *
 *     const screen = loadScreen<MyDataAnswer>(() => '/my-data');
 *     screen.data      null until it arrives
 *     screen.view      'loading', 'visitor', 'failed' or 'ready'
 *     screen.reload()  again, leaving on the screen what is there meanwhile
 *
 * Call it while the component is being created. LoadedPage.svelte draws the
 * first three.
 */
import { untrack } from 'svelte';
import { browser } from '$app/env';
import { ApiError } from '#lib/api/client.ts';
import { OTHER_PERSON, session } from './session.svelte.ts';

export class Screen<Answer> {
	data = $state.raw<Answer | null>(null);
	error = $state.raw<ApiError | null>(null);
	attempt = $state(0);
	readonly isPublic: boolean;

	constructor(isPublic: boolean) {
		this.isPublic = isPublic;
	}

	get view(): 'loading' | 'visitor' | 'failed' | 'ready' {
		if (!this.isPublic && session.status === 'loggedOut') return 'visitor';
		if (this.error !== null || session.status === 'unavailable') return this.data === null ? 'failed' : 'ready';
		return this.data === null || session.status === 'loading' ? 'loading' : 'ready';
	}

	reload(): void {
		if (session.status === 'unavailable') void session.ask();
		this.attempt++;
	}
}

/**
 * @param path what to ask, or null while there is nothing to ask. A new path
 *   starts again from an empty screen
 * @param isPublic a visitor may see it too
 */
export function loadScreen<Answer>(path: () => string | null, { isPublic = false } = {}): Screen<Answer> {
	const screen = new Screen<Answer>(isPublic);
	let askedPath: string | null = null;

	// True while it is not known yet who is there: both questions leave
	// together, instead of one waiting for the other.
	const mayAsk = $derived(browser && (isPublic || session.status === 'loading' || session.status === 'loggedIn'));
	$effect(() => {
		void screen.attempt;
		const wanted = path();
		if (!mayAsk || wanted === null) return;
		if (wanted !== askedPath) screen.data = null;
		askedPath = wanted;
		screen.error = null;
		const cancel = new AbortController();
		session
			.get<Answer>(wanted, cancel.signal)
			.then((answer) => (screen.data = answer))
			.catch((cause) => {
				if (!cancel.signal.aborted) screen.error = cause instanceof ApiError ? cause : new ApiError('Não foi possível abrir esta página.', 0, null);
			});
		return () => cancel.abort();
	});

	// Refused because somebody else was logged in, and now the owner is back.
	const ownerIsBack = $derived(screen.error?.code === OTHER_PERSON && session.problem === null);
	$effect(() => {
		if (ownerIsBack) untrack(() => screen.reload());
	});

	// A public screen opened by a visitor, who then logged in in another tab.
	let wasVisitor = false;
	$effect(() => {
		if (session.status === 'loggedOut') wasVisitor = true;
		else if (session.status === 'loggedIn' && wasVisitor) {
			wasVisitor = false;
			if (isPublic) untrack(() => screen.reload());
		}
	});
	return screen;
}
