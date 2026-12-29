/** Which activities a round has, being ticked. What nobody touched stays as it is. */
import type { SvelteMap as Changes } from 'svelte/reactivity';
import { SvelteMap } from 'svelte/reactivity';
import type { SetupActivity } from './setup.ts';

type Choice = Pick<SetupActivity, 'is_in_round' | 'is_shown' | 'judges_teams'>;

export class RoundActivities {
	readonly source: SetupActivity[];
	readonly #changed: Changes<number, Choice> = new SvelteMap();

	constructor(source: SetupActivity[]) {
		this.source = source;
	}

	of = (activity: SetupActivity): Choice => this.#changed.get(activity.id) ?? activity;
	change(activity: SetupActivity, change: Partial<Choice>) {
		const { is_in_round, is_shown, judges_teams } = this.of(activity);
		const now = { is_in_round, is_shown, judges_teams, ...change };
		const isSame = now.is_in_round === activity.is_in_round && (!now.is_in_round || (now.is_shown === activity.is_shown && now.judges_teams === activity.judges_teams));
		if (isSame) this.#changed.delete(activity.id);
		else this.#changed.set(activity.id, now);
	}

	readonly changes = $derived.by(() => this.#changed.size);
	readonly chosen = $derived.by(() => this.source.filter((one) => this.of(one).is_in_round).map((one) => ({ id: one.id, is_shown: this.of(one).is_shown, judges_teams: this.of(one).judges_teams })));
}
