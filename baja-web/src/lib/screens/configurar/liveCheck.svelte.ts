/**
 * Asks the server about the config while somebody types: what is wrong, what
 * the judge would see, and how one car's points are worked out.
 *
 * One question at a time, half a second after the last letter. When something
 * changed while an answer was on its way, it asks again with what is there
 * then. Nothing is stored by it, and when it cannot ask (no connection) the
 * editor goes on without it.
 */
import type { ConfigAnswer, Problem } from './configApi.ts';
import type { Preview, PreviewAsked } from './provaModel.ts';

const TYPING_STOPPED_MS = 500;
const TRY_AGAIN_MS = 15_000;

export interface Question {
	text: string;
	asked: PreviewAsked;
}
export type Ask = (question: Question) => Promise<ConfigAnswer>;

const isSame = (a: Question, b: Question) => a.text === b.text && JSON.stringify(a.asked) === JSON.stringify(b.asked);

export class LiveCheck {
	/** What the last answer was about; null before the first. */
	about = $state.raw<Question | null>(null);
	/** The last one there was: while the text cannot be read, the screen keeps it. */
	preview = $state.raw<Preview | null>(null);
	/** Whether `preview` is of the text in `about`. */
	isPreviewOfText = $state(false);
	hasFailed = $state(false);

	#ask: Ask;
	#onanswer: (problems: Problem[], question: Question) => void;
	#wanted: Question | null = null;
	#timer: ReturnType<typeof setTimeout> | undefined;
	#running: Promise<void> | null = null;

	constructor(ask: Ask, onanswer: (problems: Problem[], question: Question) => void, preview: Preview | null, about: Question | null) {
		this.#ask = ask;
		this.#onanswer = onanswer;
		this.preview = preview;
		this.isPreviewOfText = preview !== null;
		this.about = about;
	}

	/**
	 * Asks soon. A newer question takes the place of one still waiting.
	 *
	 * @param isShown what the screen says is about this text: then, asked once is enough
	 */
	want(question: Question, isShown: boolean, wait = TYPING_STOPPED_MS): void {
		clearTimeout(this.#timer);
		this.#wanted = null;
		if (isShown && !this.hasFailed && this.#running === null && this.about !== null && isSame(this.about, question)) return;
		this.#wanted = question;
		this.#timer = setTimeout(() => void this.#go(), wait);
	}

	/** Asks at once, and waits. @returns whether there is an answer about this text */
	async now(question: Question): Promise<boolean> {
		if (this.about?.text !== question.text || this.hasFailed) {
			clearTimeout(this.#timer);
			this.#wanted = question;
			await this.#go();
		}
		return this.about?.text === question.text && !this.hasFailed;
	}

	stop(): void {
		clearTimeout(this.#timer);
		this.#wanted = null;
		this.#ask = () => Promise.reject(new Error('closed'));
	}

	async #go(): Promise<void> {
		while (this.#running !== null) await this.#running;
		const question = this.#wanted;
		if (question === null) return;
		this.#wanted = null;
		this.#running = this.#send(question);
		await this.#running;
	}

	async #send(question: Question): Promise<void> {
		try {
			const answer = await this.#ask(question);
			this.preview = answer.preview ?? this.preview;
			this.isPreviewOfText = answer.preview !== null;
			this.about = question;
			this.hasFailed = false;
			this.#onanswer(answer.problems, question);
		} catch {
			this.hasFailed = true;
			if (this.#wanted === null) this.want(question, false, TRY_AGAIN_MS);
		} finally {
			this.#running = null;
		}
	}
}
