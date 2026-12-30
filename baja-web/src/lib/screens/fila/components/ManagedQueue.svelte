<!--
	A queue, for who manages it. Made for a phone, standing at the door; on a
	computer the list and the history are beside it.

	The rule of this screen is in managing.ts: what a button acts on never
	changes by itself.
-->
<script lang="ts">
	import { onMount, untrack } from 'svelte';
	import type { ManagedQueue, ManagerOutcome, QueueStatus } from '#lib/api/appClient.ts';
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import Plate from '#lib/screens/resultados/components/Plate.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { Feed } from '../feed.svelte.ts';
	import { keepPlaces, lastChangeOf, lastDeed, nextPanel, whyNotNext, type ManagedNumber } from '../managing.ts';
	import { publicAddress, QUEUES_PATH, type QueuePlace } from '../place.ts';
	import { Settling } from '../settling.svelte.ts';
	import { historySentence, timeLeft } from '../texts.ts';
	import AccessForm from './AccessForm.svelte';
	import ActionButton from './ActionButton.svelte';
	import CorrectNumber from './CorrectNumber.svelte';
	import NoSignal from './NoSignal.svelte';
	import NumberList from './NumberList.svelte';
	import QueueDialog from './QueueDialog.svelte';
	import QueueHeading from './QueueHeading.svelte';
	import QueueHistory from './QueueHistory.svelte';
	import TakeForm from './TakeForm.svelte';

	let { place }: { place: QueuePlace } = $props();

	const query = $derived(`evt=${place.evt}&id=${place.id}`);
	const feed = new Feed<ManagedQueue>({
		ask: async (signal, shown) => {
			const answer = await session.get<ManagedQueue>(`/queue?${query}${shown === null ? '' : `&state=${shown.state}`}`, signal);
			// Nothing changed since `shown`: the server does not send it all again.
			return { answer: { ...answer, content: answer.content ?? shown?.content ?? null }, ageMs: 0 };
		},
		everyMs: 3000,
		mayAsk: () => session.problem === null
	});
	onMount(() => feed.start());
	// Logged in again.
	$effect(() => {
		if (session.problem === null) untrack(() => feed.problem !== null && feed.askNow());
	});

	const me = $derived(session.user?.username ?? null);
	const queue = $derived(feed.answer?.queue ?? null);
	const content = $derived(feed.answer?.content ?? null);
	const numbers = $derived(content?.numbers ?? []);
	const now = $derived(feed.serverNow ?? 0);
	const isCurrent = $derived(feed.isCurrent && session.problem === null);

	// ---- What the buttons act on ----------------------------------------------

	/** The number on the panel; null to follow the line. */
	let held = $state<number | null>(null);
	const panel = $derived(nextPanel(held, numbers));
	const next = $derived(numbers.find(({ status }) => status === 'waiting') ?? null);

	let doorPlaces = $state.raw<(number | null)[]>([null, null]);
	const atDoor = $derived(numbers.filter(({ status }) => status === 'at_door'));

	const settling = new Settling();
	$effect(() => {
		if (content === null) return;
		const shown = panel.shown?.number ?? null;
		const places = keepPlaces(untrack(() => doorPlaces), atDoor.map(({ number }) => number));
		untrack(() => {
			if (held !== shown) {
				held = shown;
				settling.start();
			}
			if (places.join() !== doorPlaces.join()) {
				doorPlaces = places;
				settling.start();
			}
		});
	});

	const byNumber = $derived(new Map(numbers.map((number) => [number.number, number])));
	const deed = $derived(lastDeed(content?.history ?? [], me));
	/** A car at the door stops the next call in a queue that is set so. */
	const doorBlocks = $derived(queue !== null && !queue.calls_while_waiting && atDoor.length > 0);
	/** Notices that did not reach the team: nobody should wait for it because of them. */
	const noticeTrouble = $derived.by(() => {
		const numbersOf = (wanted: string) => (content?.notices ?? []).filter(({ state }) => state === wanted).map(({ number }) => `senha ${number}`).join(', ');
		const [failed, late] = [numbersOf('failed'), numbersOf('late')];
		return [failed && `Aviso no celular não enviado: ${failed}.`, late && `Aviso no celular parado, ainda não saiu: ${late}.`].filter(Boolean).join(' ');
	});

	const why = $derived.by(() => {
		if (panel.shown === null || panel.isNext || content === null) return null;
		const change = whyNotNext(panel.shown, content);
		return change === null ? 'A fila mudou.' : `${historySentence(change, me)}.`;
	});

	// ---- What the person does ---------------------------------------------------

	let isSending = $state(false);
	let said = $state.raw<{ kind: 'info' | 'danger'; text: string } | null>(null);
	const isOff = $derived(isSending || settling.isOn || !isCurrent || queue === null || queue.event.finished);

	/**
	 * Does one thing. Returns whether it was done; `said` tells the person.
	 *
	 * @param movesOn after it, the panel shows the next one. Together with the
	 *   new queue, not after it: the buttons would be replaced for an instant,
	 *   and the keyboard would lose its place.
	 */
	async function send(path: string, body: Record<string, unknown>, { done = '', movesOn = false } = {}): Promise<boolean> {
		if (isSending) return false;
		isSending = true;
		said = null;
		try {
			const outcome = await session.send<ManagerOutcome>('POST', `/queue/${path}?${query}`, body, AbortSignal.timeout(10_000));
			if (movesOn && outcome.outcome === 'done') held = null;
			feed.accept(outcome.view);
			if (outcome.outcome === 'done') {
				said = done === '' ? null : { kind: 'info', text: done };
				return true;
			}
			const change = outcome.reason === 'changed' || outcome.reason === 'not_next' ? outcome.last_change : null;
			said = { kind: 'danger', text: `Nada foi feito. ${change === null ? (outcome.message ?? '') : `${historySentence(change, me)}.`}` };
			return false;
		} catch (cause) {
			// Without an answer nobody knows whether it was done. The queue,
			// asked for again, shows it.
			const isUnknown = !(cause instanceof ApiError) || cause.httpStatus === 0 || cause.httpStatus >= 500;
			said = { kind: 'danger', text: isUnknown ? 'O servidor não respondeu. Confira na lista se a mudança foi feita.' : (cause as ApiError).message };
			feed.askNow();
			return false;
		} finally {
			isSending = false;
		}
	}

	function setStatus(number: ManagedNumber, to: QueueStatus, asNext = false) {
		return send('status', { number: number.number, seen: number.seen, to, as_next: asNext }, { movesOn: number.number === held });
	}

	/** From the window about one number, which closes. */
	function correct(number: ManagedNumber, to: QueueStatus) {
		dialog = null;
		void setStatus(number, to);
	}

	function notify(number: ManagedNumber) {
		dialog = null;
		void send('notify', { number: number.number, seen: number.seen }, { done: `Aviso pedido para a senha ${number.number}.` });
	}

	let dialog = $state.raw<{ kind: 'take' } | { kind: 'access' } | { kind: 'correct'; number: ManagedNumber } | null>(null);

	function open(kind: 'take' | 'access') {
		said = null;
		dialog = { kind };
	}
</script>

{#if feed.refusal !== null}
	<h1>Gerenciar fila</h1>
	{#if feed.refusal.httpStatus === 403}
		<Notice kind="warn" title="Você não gerencia esta fila">
			Se deveria, fale com quem organiza o evento. <a href={publicAddress(place)}>Ver a fila</a>
		</Notice>
	{:else}
		<Notice kind="warn" title="Esta fila não existe">Confira o endereço. <a href={QUEUES_PATH}>Ver as minhas filas</a></Notice>
	{/if}
{:else}
	<QueueHeading {queue} isCurrent={isCurrent || queue === null} confirmedAt={feed.confirmedAtServer} serverNow={feed.serverNow} />
	{#if content === null}
		{#if feed.problem === null}
			<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 420px"></span></div>
		{:else}
			<Notice kind="danger" title="Não foi possível abrir a fila">{feed.problem.message} A página tenta de novo sozinha.</Notice>
		{/if}
	{:else if !isCurrent}
		<NoSignal hasLogin />
	{:else}
		<div class="screen">
			<div class="door-side">
				<section class="next" class:changed={panel.shown !== null && !panel.isNext} aria-label="Próxima">
					<h2>Próxima</h2>
					<div class="who">
						{#if panel.shown !== null}
							<span class="number">{panel.shown.number}</span>
							<Plate carNumber={panel.shown.car} />
							<span class="team">{panel.shown.team ?? ''}</span>
						{:else}
							<span class="nobody">Ninguém na fila</span>
						{/if}
					</div>
					<p class="why" role="status">
						{#if why !== null}{why}{:else if doorBlocks && panel.shown !== null}Resolva quem está na porta antes de chamar outro.{/if}
					</p>
					{#if panel.shown !== null && !panel.isNext}
						<div class="actions one">
							<ActionButton kind="primary" onpress={() => (held = next?.number ?? null)}>Mostrar a próxima</ActionButton>
						</div>
					{:else}
						{@const shown = panel.shown}
						{@const isPanelOff = isOff || shown === null || doorBlocks}
						<div class="actions">
							<ActionButton kind="primary" isOff={isPanelOff} onpress={() => shown && setStatus(shown, 'attended', true)}>
								Atender{shown === null ? '' : ` #${shown.car}`}
							</ActionButton>
							<ActionButton isOff={isPanelOff} onpress={() => shown && setStatus(shown, 'at_door', true)}>
								{shown === null ? 'Pôr em espera' : `Pôr #${shown.car} em espera`}
							</ActionButton>
						</div>
					{/if}
				</section>

				<!-- What was refused or done, and the way back. Always the same height. -->
				<div class="last">
					<p class={said?.kind} role="status">{said?.text ?? (deed === null ? '' : `${historySentence(deed.change, me)}.`)}</p>
					<ActionButton isOff={isOff || deed === null || !deed.canUndo} label={deed?.canUndo ? `Desfazer: ${historySentence(deed.change, me)}` : 'Desfazer'} onpress={() => deed && send('undo', { history_id: deed.change.id }, { movesOn: true })}>Desfazer</ActionButton>
				</div>

				<section aria-label="Na porta">
					<h2>Na porta</h2>
					<ul class="places">
						{#each doorPlaces as placed, index (index)}
							{@const car = placed === null ? undefined : byNumber.get(placed)}
							{#if car?.status === 'at_door'}
								{@const left = car.until_ms === null ? null : timeLeft(car.until_ms, now)}
								<li class:over={left?.isOver}>
									<div class="who small">
										<span class="number">{car.number}</span>
										<Plate carNumber={car.car} />
										<span class="team">{car.team ?? ''}</span>
										{#if left !== null}<span class="left">{left.isOver ? `Esgotado há ${left.text}` : left.text}</span>{/if}
									</div>
									<div class="actions">
										<ActionButton {isOff} label="Chegou: senha {car.number}, carro {car.car}" onpress={() => setStatus(car, 'attended')}>Chegou</ActionButton>
										<ActionButton {isOff} label="Ausente: senha {car.number}, carro {car.car}" onpress={() => setStatus(car, 'absent')}>Ausente</ActionButton>
									</div>
								</li>
							{:else}
								{@const change = placed === null ? null : lastChangeOf(placed, content.history)}
								<li class="free">{change === null ? 'Lugar livre' : `${historySentence(change, me)}.`}</li>
							{/if}
						{/each}
					</ul>
				</section>

				<div class="tools">
					<ActionButton {isOff} onpress={() => open('take')}>Tirar senha</ActionButton>
					<ActionButton isOff={isOff || next === null} onpress={() => send('notify', { number: null }, { done: 'Aviso pedido para as 5 próximas.' })}>Avisar 5</ActionButton>
					<ActionButton {isOff} onpress={() => open('access')}>Acesso</ActionButton>
				</div>
				<p class="failed" role="status">{noticeTrouble}</p>
				<!-- On a computer it is here, because the list beside it grows with each number. -->
				<div class="on-computer"><QueueHistory history={content.history} {me} /></div>
			</div>

			<div class="list-side">
				<NumberList {numbers} notices={content.notices} {now} onpick={(number) => (dialog = { kind: 'correct', number })} />
				<div class="on-phone"><QueueHistory history={content.history} {me} /></div>
			</div>
		</div>
	{/if}
{/if}

{#if dialog !== null && content !== null}
	{#if dialog.kind === 'correct'}
		{@const { number } = dialog}
		<QueueDialog title="Senha {number.number}, carro {number.car}" onclose={() => (dialog = null)}>
			<CorrectNumber
				{number}
				current={byNumber.get(number.number) ?? number}
				why={historySentence(lastChangeOf(number.number, content.history) ?? content.history[0], me)}
				isOff={isSending || !isCurrent || queue?.event.finished === true}
				onshow={(current) => (dialog = { kind: 'correct', number: current })}
				onchoose={(to) => correct(number, to)}
				onnotify={() => notify(number)}
				onclose={() => (dialog = null)}
			/>
		</QueueDialog>
	{:else if dialog.kind === 'take'}
		<QueueDialog title="Tirar senha para um carro" onclose={() => (dialog = null)}>
			<TakeForm
				{numbers}
				teams={content.teams}
				isOpen={queue?.open === true}
				allowsMultiple={queue?.allows_multiple === true}
				isOff={isSending || !isCurrent}
				{said}
				ontake={(car, open) => send('take', { car, open }, { done: `Senha tirada para o carro ${car}.` })}
				onclose={() => (dialog = null)}
			/>
		</QueueDialog>
	{:else}
		<QueueDialog title="Acesso de uma equipe" onclose={() => (dialog = null)}>
			<AccessForm {query} teams={content.teams} onclose={() => (dialog = null)} />
		</QueueDialog>
	{/if}
{/if}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	h2 {
		color: var(--ink-muted);
		font: 600 15px/20px var(--font-data);
	}
	.screen,
	.door-side,
	.list-side {
		display: grid;
		/* Not as wide as the longest team name: as wide as the screen. */
		grid-template-columns: minmax(0, 1fr);
		gap: var(--space-4);
		min-width: 0;
		align-content: start;
	}
	.next {
		/* The next car stays in reach however far down the list one is. */
		position: sticky;
		top: 0;
		z-index: 10;
		padding: var(--space-3) var(--space-4) var(--space-4);
		border: 2px solid var(--action);
		border-radius: var(--radius-panel);
		background: var(--surface-raised);
	}
	.next.changed {
		border-color: var(--warn);
	}
	.who {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		height: 56px;
		font: 600 20px/28px var(--font-data);
	}
	.who.small {
		height: 40px;
		font-size: 17px;
	}
	.number {
		color: var(--action);
		font: 700 52px/56px var(--font-display);
		font-variant-numeric: tabular-nums;
	}
	.small .number {
		font: 700 30px/40px var(--font-display);
	}
	.team {
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.nobody {
		color: var(--ink-muted);
	}
	.why {
		height: 40px;
		overflow: hidden;
		color: var(--warn);
		font: 600 15px/20px var(--font-data);
	}
	.actions {
		display: grid;
		grid-template-columns: 1fr 1fr;
		gap: var(--space-3);
	}
	.actions.one {
		grid-template-columns: 1fr;
	}
	.next .actions :global(.button) {
		min-height: 60px;
		font-size: 18px;
	}
	.last {
		display: grid;
		grid-template-columns: 1fr auto;
		/* Not in the middle: with one more line the text would go up. */
		align-items: start;
		gap: var(--space-3);
		height: 60px;
	}
	.last p {
		max-height: 60px;
		overflow: hidden;
		color: var(--ink-muted);
		font: 600 15px/20px var(--font-data);
	}
	.last .danger {
		color: var(--danger);
	}
	.last .info {
		color: var(--ok);
	}
	.places {
		display: grid;
		gap: var(--space-2);
		margin: var(--space-2) 0 0;
		padding: 0;
		list-style: none;
	}
	.places li {
		height: 116px;
		padding: var(--space-2) var(--space-3);
		border: 2px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	.places .free {
		display: flex;
		align-items: center;
		justify-content: center;
		border-style: dashed;
		background: transparent;
		color: var(--ink-muted);
		text-align: center;
	}
	.places .over {
		border-color: var(--danger);
		background: var(--danger-soft);
	}
	.left {
		flex: none;
		margin-left: auto;
		font-variant-numeric: tabular-nums;
	}
	.over .left {
		color: var(--danger);
	}
	.tools {
		display: grid;
		grid-template-columns: repeat(3, 1fr);
		gap: var(--space-2);
	}
	.tools :global(.button) {
		padding: 0 var(--space-1);
	}
	.failed {
		min-height: 20px;
		color: var(--danger);
		font: 600 14px/20px var(--font-data);
	}
	.on-computer {
		display: none;
	}
	@media (min-width: 1000px) {
		.on-computer {
			display: block;
		}
		.on-phone {
			display: none;
		}
		.screen {
			grid-template-columns: minmax(400px, 460px) minmax(0, 1fr);
			gap: var(--space-8);
		}
	}
</style>
