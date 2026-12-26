/** The list of who signed up for an event. See PagedList. */
import { session } from '#lib/session/session.svelte.ts';
import { PagedList } from './pagedList.svelte.ts';
import { API, type SignupItem } from './words.ts';

type Filters = { text: string; round: string; day: string; rank: string; registration: string; round_state: string; state: string; out_of_audience: string };

/** Those who withdrew are found with the filter, and are not in the way. */
const AT_FIRST: Filters = { text: '', round: '', day: '', rank: '', registration: '', round_state: '', state: 'enviada', out_of_audience: '' };

export class SignupList extends PagedList<SignupItem, Filters> {
	readonly program: string;

	constructor(program: string, event: number) {
		super(`${API}/event/signups?prog=${program}`, AT_FIRST, { event });
		this.program = program;
	}

	/** The spreadsheet of what the filters let through, every page of it. */
	export(withContacts: boolean): Promise<{ file_name: string; content: string }> {
		return session.send('POST', this.address.replace('/signups?', '/signups/export?'), { ...this.about, filters: this.asked, with_contacts: withContacts });
	}
}

const lists: Record<string, SignupList> = {};
/** The same list each time the page is opened, until the browser tab is reloaded. */
export function signupsOf(program: string, event: number): SignupList {
	return (lists[`${program} ${event}`] ??= new SignupList(program, event));
}
