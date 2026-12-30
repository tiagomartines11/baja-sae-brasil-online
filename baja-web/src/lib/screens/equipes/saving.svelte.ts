/**
 * Saving one record of the registry: a school, a campus, a team or a car's
 * link. Holds what the server said, for the form to show it.
 */
import type { SavingMethod, TeamRegistryOutcome } from '#lib/api/appClient.ts';
import { ApiError } from '#lib/api/client.ts';
import { session } from '#lib/session/session.svelte.ts';

export class Saving {
	isSending = $state(false);
	/** What is wrong with each field. */
	wrong = $state.raw<Record<string, string>>({});
	said = $state.raw<{ kind: 'info' | 'danger'; text: string } | null>(null);
	/** Somebody else saved first. `differences` is what is stored where it is not what was typed. */
	conflict = $state(false);
	differences = $state.raw<NonNullable<TeamRegistryOutcome['conflict']>['differences']>([]);
	/**
	 * The mark of the record as this screen knows it. After a conflict it is the
	 * other person's, so the next save goes over it, on purpose. It must never
	 * be taken from data loaded again behind the form: that could be somebody
	 * else's work, which the person has not seen.
	 */
	version = $state<string | null>(null);

	constructor(version: string | null = null) {
		this.version = version;
	}

	/** @returns what was done, or null when it was not: the form then stays as it is */
	async send(method: SavingMethod, path: string, values: Record<string, unknown>): Promise<{ id: number | null } | null> {
		if (this.isSending) return null;
		this.isSending = true;
		this.wrong = {};
		this.said = null;
		this.conflict = false;
		this.differences = [];
		try {
			const outcome = await session.send<TeamRegistryOutcome>(method, path, method === 'PUT' ? { ...values, version: this.version } : values);
			if (outcome.outcome === 'done') {
				this.version = outcome.version ?? this.version;
				return { id: outcome.id };
			}
			this.said = { kind: 'danger', text: outcome.message ?? 'Nada foi salvo.' };
			if (outcome.conflict !== null) {
				this.conflict = true;
				this.version = outcome.conflict.version;
				this.differences = outcome.conflict.differences;
			}
		} catch (cause) {
			this.wrong = cause instanceof ApiError ? cause.fields : {};
			this.said = { kind: 'danger', text: cause instanceof ApiError ? cause.message : 'Nada foi salvo.' };
		} finally {
			this.isSending = false;
		}
		return null;
	}
}
