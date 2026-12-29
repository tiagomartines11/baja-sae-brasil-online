/**
 * "Li e concordo com as regras para voluntários": asked once for each version
 * of the rules, when somebody registers or signs up.
 *
 *     const reply = new RulesReply(data.rules, load)
 *     reply.check()              false, with `error`, when the tick is missing
 *     reply.toSend               for the API
 *     await reply.isOutdated()   after a refusal: were the rules changed while this page was open?
 */
import type { components } from '#lib/api/app-api.d.ts';

export type VolunteerRules = components['schemas']['VolunteerRules'];
const MISSING = 'Leia as regras e marque que você leu e concorda.';
const CHANGED_NOW = 'As regras mudaram enquanto você respondia. Leia as novas e marque de novo.';

export class RulesReply {
	/** Null: the program has none. */
	rules = $state.raw<VolunteerRules | null>(null);
	isTicked = $state(false);
	error = $state('');
	#load: () => Promise<{ rules: VolunteerRules | null }>;

	/** @param load asks the API again for what the page has */
	constructor(rules: VolunteerRules | null, load: () => Promise<{ rules: VolunteerRules | null }>) {
		this.rules = rules;
		this.#load = load;
	}
	get isAsked(): boolean {
		return this.rules !== null && !this.rules.is_accepted;
	}
	/** The version they ticked. Null: there was nothing to tick. */
	get toSend(): number | null {
		return this.isAsked && this.isTicked ? (this.rules?.id ?? null) : null;
	}
	check(): boolean {
		this.error = this.isAsked && !this.isTicked ? MISSING : '';
		return this.error === '';
	}
	tick(isTicked: boolean): void {
		this.isTicked = isTicked;
		if (isTicked) this.error = '';
	}
	/** True: there is a new version, which is now on the page and not ticked. */
	async isOutdated(): Promise<boolean> {
		const now = await this.#load().catch(() => null);
		if (now === null || now.rules?.id === this.rules?.id) return false;
		this.rules = now.rules;
		this.isTicked = false;
		this.error = this.isAsked ? CHANGED_NOW : '';
		return true;
	}
}
