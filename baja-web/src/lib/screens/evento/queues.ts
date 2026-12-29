/** Which queues the page of an event shows, and in what words. */
import type { ListedQueue } from '#lib/api/types.ts';
import { cars } from '#lib/screens/fila/texts.ts';

/** One that matters to somebody now: it is open, will open by itself, or cars are still in it. */
function isOfInterest(queue: ListedQueue): boolean {
	return queue.open || queue.opens_at_ms !== null || (queue.waiting_count ?? 0) + (queue.at_door_count ?? 0) > 0;
}

/**
 * The queues to show. None of an event that is over: numbers nobody closed
 * would keep an old queue there forever.
 *
 * @param shown the ids already on the screen. They stay, with their new state,
 * so that nothing disappears under the finger of who is about to press it.
 */
export function queuesToShow(queues: ListedQueue[], shown: number[] = []): ListedQueue[] {
	return queues.filter((queue) => !queue.event.finished && (isOfInterest(queue) || shown.includes(queue.id)));
}

/** "3 carros na fila, 1 na porta", or null when there is nobody. */
export function lineText({ waiting_count: waiting = 0, at_door_count: atDoor = 0 }: ListedQueue): string | null {
	const parts = [];
	if (waiting > 0) parts.push(`${cars(waiting)} na fila`);
	if (atDoor > 0) parts.push(waiting > 0 ? `${atDoor} na porta` : `${cars(atDoor)} na porta`);
	return parts.length === 0 ? null : parts.join(', ');
}
