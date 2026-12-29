/**
 * The people of a selection: a PagedList in which HR marks some and decides.
 *
 * WHOEVER WAS DECIDED ABOUT STAYS WHERE THEY ARE, also in a tab they do not
 * belong to any more. The row says what the result is now and what it was. So
 * the next person HR wanted to press is still under the finger. They leave
 * when HR asks for the list again.
 */
import { session } from '#lib/session/session.svelte.ts';
import { PagedList } from './pagedList.svelte.ts';
import { outcomeOf, type Candidate, type DecisionKind, type Result, type SelectionChanged, type SelectionRun } from './selection.ts';
import { API } from './words.ts';

type Filters = {
	result: string;
	text: string;
	priority: string;
	day: string;
	activity: string;
	decided: string;
};
type Asked = Pick<Candidate, 'id' | 'mark'>;

export class SelectionList extends PagedList<Candidate, Filters> {
	readonly program: string;
	/** Another number each time the server sends a list. A decision changes rows of the same one. */
	arrivals = $state(0);
	/** The numbers of the marked people. Always of the page shown. */
	marked = $state.raw<readonly number[]>([]);
	/** The result each person had when the list came, of those that a decision changed since. */
	before = $state.raw<Record<number, Result>>({});
	/** Whose result the last decision changed, without being about them. */
	others = $state.raw<SelectionChanged['changed']>([]);
	/** Told of the run as it is after a decision. */
	onchanged: (run: SelectionRun) => void = () => {};

	constructor(program: string, round: number, run: SelectionRun) {
		const first: Result = run.counts.decidir > 0 ? 'decidir' : 'selecionado';
		super(
			`${API}/round/selection/people?prog=${program}`,
			{
				result: first,
				text: '',
				priority: '',
				day: '',
				activity: '',
				decided: ''
			},
			{ round, selection: run.id }
		);
		this.program = program;
	}

	protected override arrived(): void {
		this.arrivals++;
		this.marked = [];
		this.before = {};
		this.others = [];
	}

	override filter(change: Partial<Filters>): Promise<void> {
		this.others = [];
		return super.filter(change);
	}

	/** The newest run, after somebody ran it again. */
	follow(run: SelectionRun): void {
		this.about.selection = run.id;
	}

	get markedPeople(): Candidate[] {
		return this.current?.items.filter(({ id }) => this.marked.includes(id)) ?? [];
	}

	mark(id: number, isMarked: boolean): void {
		const others = this.marked.filter((other) => other !== id);
		this.marked = isMarked ? [...others, id] : others;
	}

	markAll(isMarked: boolean): void {
		this.marked = isMarked ? (this.current?.items.map(({ id }) => id) ?? []) : [];
	}

	decide(people: Asked[], decision: DecisionKind, reason: string, rule: number | null): Promise<void> {
		return this.#change('decide', people, { decision, reason, rule });
	}

	undo(person: Asked): Promise<void> {
		return this.#change('undo', [person], {});
	}

	/** Each person goes with the mark they had on the screen: the server refuses all of it when one is another by now. */
	async #change(what: 'decide' | 'undo', people: Asked[], more: Record<string, unknown>): Promise<void> {
		const answer = await session.send<SelectionChanged>('POST', this.address.replace('/people?', `/${what}?`), {
			...this.about,
			people: people.map(({ id, mark }) => ({ id, mark })),
			...more
		});
		this.onchanged(answer.selection);
		const { text, others } = outcomeOf(people, answer.changed);
		this.outcome = text;
		this.error = '';
		this.others = others;
		this.marked = [];
		this.#write(answer.people);
	}

	#write(people: SelectionChanged['people']): void {
		if (this.current === null) return;
		const before = { ...this.before };
		const items = this.current.items.map((item) => {
			const change = people.find(({ id }) => id === item.id);
			if (change === undefined) return item;
			before[item.id] ??= item.result;
			return { ...item, ...change };
		});
		this.before = before;
		this.current = { ...this.current, items };
	}
}

const lists: Record<string, SelectionList> = {};
/** The same list each time the page is opened, until the browser tab is reloaded: HR comes back to it from somebody's record. */
export function selectionOf(program: string, round: number, run: SelectionRun): SelectionList {
	const list = (lists[`${program} ${round}`] ??= new SelectionList(program, round, run));
	list.follow(run);
	return list;
}
