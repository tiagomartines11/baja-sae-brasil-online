/**
 * One change made by somebody who leads the activity (BAJAAPP-174). The steps
 * are the ones of HR's: allocationChange.svelte.ts. What is different:
 *
 *   - no reason is asked, and no message is written
 *   - nobody chooses whether the person is told. Who reads something new is told
 *   - the answer says how many people each activity would have
 */
import { session } from '#lib/session/session.svelte.ts';
import { Change, type Post } from './allocationChange.svelte.ts';
import { demandQuery } from './demandBoard.svelte.ts';
import type { LedAllocation, LedAllocationChanged } from './ledAllocation.ts';
import { API } from './words.ts';

/** What the server takes from a leader. HR's window has more to send. */
const FIELDS = { change: ['change', 'rehearsal', 'mark', 'confirmed', 'worked_until'], 'was-saved': ['since', 'people'] } as const;

export class LedChange extends Change {
	constructor(post: Post) {
		super((path, body) => post(path, Object.fromEntries(FIELDS[path].filter((field) => field in body).map((field) => [field, body[field]]))));
	}

	override get asksReason() {
		return false;
	}
	override get mustSayWhy() {
		return false;
	}
	/** Their page after the change. The answer to a leader has theirs, and not HR's. */
	get page(): LedAllocation | null {
		return this.board as unknown as LedAllocation | null;
	}
	get counts(): LedAllocationChanged['counts'] {
		return (this.rehearsal as Partial<LedAllocationChanged> | null)?.counts ?? [];
	}
}

/** @param activity one that they lead: their permission is only there */
export const ledPost = (program: string, round: number, activity: number): Post => (path, body) => session.send('POST', `${API}/round/led/${path}${demandQuery(program, activity)}`, { round, ...body });
