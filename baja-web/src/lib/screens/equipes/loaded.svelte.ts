/** An answer of the API that a screen shows, and what may go wrong with it. */
import { untrack } from 'svelte';
import { ApiError } from '#lib/api/client.ts';
import { OTHER_PERSON, session } from '#lib/session/session.svelte.ts';

export class Loaded<Answer> {
	answer = $state.raw<Answer | null>(null);
	error = $state.raw<ApiError | null>(null);
	/** An answer is on its way; what is in `answer` may be from before a change. */
	isLoading = $state(true);
	#attempt = $state(0);

	/**
	 * Call while the component is being made.
	 *
	 * @param path what to ask; asked again when what it reads changes
	 */
	constructor(path: () => string) {
		$effect(() => {
			void this.#attempt;
			const cancel = new AbortController();
			this.error = null;
			this.isLoading = true;
			session
				.get<Answer>(path(), cancel.signal)
				.then((answer) => (this.answer = answer))
				.catch((cause) => {
					if (!cancel.signal.aborted) this.error = cause instanceof ApiError ? cause : new ApiError('Não foi possível abrir a página.', 0, null);
				})
				.finally(() => {
					// Given up for a newer question, which is still on its way.
					if (!cancel.signal.aborted) this.isLoading = false;
				});
			return () => cancel.abort();
		});
		// Refused because somebody else was logged in, and now the owner is back.
		const ownerIsBack = $derived(this.error?.code === OTHER_PERSON && session.problem === null);
		$effect(() => {
			if (ownerIsBack) untrack(() => this.again());
		});
	}

	/** Asks again. What is on the screen stays there until the answer comes. */
	again() {
		this.isLoading = true;
		this.#attempt++;
	}
}
