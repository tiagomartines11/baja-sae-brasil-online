/**
 * The rules of a round while somebody writes them.
 *
 * Each block has a "key" that stays with it when it goes up or down, so that
 * the page moves the same card, and a message about a block goes along with
 * it. The keys never leave the page: rules() is what the server gets.
 */
import type { components } from '#lib/api/app-api.d.ts';

export type Rules = components['schemas']['Rules'];
export type RulesPage = components['schemas']['RulesPage'];
export type Fact = RulesPage['facts'][number];
type Block<Name extends ListName> = Rules[Name][number] & { key: string };
export type EligibilityBlock = Block<'eligibility'>;
export type PriorityBlock = Block<'priorities'>;
export type TieBreakerBlock = Block<'tie_breakers'>;
type ListName = 'eligibility' | 'priorities' | 'tie_breakers';
const LISTS: ListName[] = ['eligibility', 'priorities', 'tie_breakers'];

export const NO_RULES: Rules = {
	eligibility: [], newcomers_percent: 0, priorities: [], tie_breakers: [],
	settings: { previous_round: null, report_rounds: null, scarce_days: [], least_days: 1, certainty: ['alocado', 'confirmado'] }
};

export class RulesEditor {
	eligibility = $state<EligibilityBlock[]>([]);
	priorities = $state<PriorityBlock[]>([]);
	tie_breakers = $state<TieBreakerBlock[]>([]);
	newcomers_percent = $state(0);
	settings = $state<Rules['settings']>(NO_RULES.settings);
	/** What to correct: by the key of a block, or by the name of anything else ("settings.least_days"). */
	errors = $state.raw<Record<string, string>>({});
	/** As the server has them. Null: nothing was saved yet. */
	#saved = $state.raw<string | null>(null);
	/** As they were when the writing began, or at the last save. */
	#given = $state.raw('');
	#nextKey = 0;

	/** @param isSaved false for a new version, begun from the one that applies */
	constructor(rules: Rules, isSaved: boolean) {
		const copy = structuredClone(rules);
		this.eligibility = copy.eligibility.map((block) => ({ ...block, key: this.#key() }));
		this.priorities = copy.priorities.map((block) => ({ ...block, key: this.#key() }));
		this.tie_breakers = copy.tie_breakers.map((block) => ({ ...block, key: this.#key() }));
		this.newcomers_percent = copy.newcomers_percent;
		this.settings = copy.settings;
		this.#given = JSON.stringify(this.rules());
		this.#saved = isSaved ? this.#given : null;
	}

	/** The server has these. What was typed while they were on the way is still to save. */
	saved(rules: Rules): void {
		this.errors = {};
		this.#saved = this.#given = JSON.stringify(rules);
	}

	rules(): Rules {
		const bare = <T extends { key: string }>(blocks: T[]) => blocks.map(({ key: _key, ...block }) => block);
		return $state.snapshot({
			eligibility: bare(this.eligibility).map((block) => ({ ...block, public_text: block.public_text?.trim() ? block.public_text.trim() : null })),
			newcomers_percent: this.newcomers_percent, priorities: bare(this.priorities), tie_breakers: bare(this.tie_breakers), settings: this.settings
		}) as Rules;
	}

	get isDirty(): boolean {
		return JSON.stringify(this.rules()) !== this.#saved;
	}

	/** Would leaving now lose something somebody wrote? */
	get isTyped(): boolean {
		return JSON.stringify(this.rules()) !== this.#given;
	}

	add(list: 'eligibility', kind: EligibilityBlock['kind']): string;
	add(list: 'priorities'): string;
	add(list: 'tie_breakers', kind: TieBreakerBlock['kind']): string;
	/** At the end. @returns its key, for the page to go there */
	add(list: ListName, kind?: string): string {
		const key = this.#key();
		if (list === 'eligibility') this.eligibility.push(kind === 'formado_ha' ? { key, kind, years: 2, public_text: null } : { key, kind: 'formula', name: '', formula: '', public_text: null });
		else if (list === 'priorities') this.priorities.push({ key, name: '', formula: '' });
		else if (kind === 'formula') this.tie_breakers.push({ key, kind, name: '', formula: '' });
		else this.tie_breakers.push({ key, kind: kind as TieBreakerBlock['kind'], ...(kind === 'pedido_do_chefe' ? { limit: 5 } : {}) });
		return key;
	}

	remove(list: ListName, key: string): void {
		const blocks: { key: string }[] = this[list];
		blocks.splice(blocks.findIndex((block) => block.key === key), 1);
	}

	/** @param by -1: "subir"; 1: "descer" */
	move(list: ListName, key: string, by: -1 | 1): void {
		const blocks: { key: string }[] = this[list];
		const from = blocks.findIndex((block) => block.key === key);
		if (from + by < 0 || from + by >= blocks.length) return;
		const [block] = blocks.splice(from, 1);
		blocks.splice(from + by, 0, block);
	}

	/** The server says "priorities.2", the second one when it was sent. @returns where the first message is */
	refuse(fields: Record<string, string>): string | null {
		const errors: Record<string, string> = {};
		for (const [where, message] of Object.entries(fields)) {
			const [list, number] = where.split('.');
			const block = LISTS.includes(list as ListName) && number !== undefined ? this[list as ListName][Number(number) - 1] : undefined;
			errors[block?.key ?? where] = message;
		}
		this.errors = errors;
		return Object.keys(errors)[0] ?? null;
	}

	#key(): string {
		return `block-${this.#nextKey++}`;
	}
}

// ---- The same rules, to read --------------------------------------------------

export const TIE_BREAKER: Record<TieBreakerBlock['kind'], { name: string; text: string }> = {
	encaixe: { name: 'Encaixe', text: 'Quem preenche mais dias ainda abertos. Depois quem já fez a atividade, e depois quem pediu por ela.' },
	pedido_do_chefe: { name: 'Pedido do chefe', text: 'Quem um chefe pediu.' },
	ficou_de_fora: { name: 'Ficou de fora', text: 'Quem se inscreveu na rodada anterior e não teve lugar.' },
	formula: { name: 'Fórmula', text: 'O maior número vai na frente.' }
};
export const CERTAINTY_CHOICE = { declarado: 'O que a própria pessoa contou', alocado: 'Quem estava na escala', confirmado: 'Quem teve a presença confirmada' };

export const graduatedLine = (years: number | undefined) => `Formado há pelo menos ${years === 1 ? '1 ano' : `${years ?? '?'} anos`}`;
/** The texts anybody may read once they are published. */
export const publicTexts = (rules: Rules) => rules.eligibility.flatMap(({ public_text }) => (public_text === null ? [] : [public_text]));
