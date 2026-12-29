<!--
	A queue, for a team: its number, how many cars come before, and the three
	things it can do.

	Two questions feed it. Every few seconds it asks for the queue that
	everybody sees, which costs the server almost nothing. Only when that one
	shows something else for this car does it ask for the team's own numbers.
-->
<script lang="ts">
	import { onMount, untrack } from 'svelte';
	import type { TeamNumber, TeamOutcome, TeamQueue } from '#lib/api/appClient.ts';
	import { ApiError, fetchQueue } from '#lib/api/client.ts';
	import type { QueueAnswer } from '#lib/api/types.ts';
	import Notice from '#lib/components/Notice.svelte';
	import Plate from '#lib/screens/resultados/components/Plate.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { Feed } from '../feed.svelte.ts';
	import { publicAddress, QUEUES_PATH, type QueuePlace } from '../place.ts';
	import { Settling } from '../settling.svelte.ts';
	import { endedText, isTeamUpToDate, numberView } from '../teamView.ts';
	import { cars } from '../texts.ts';
	import ActionButton from './ActionButton.svelte';
	import NoSignal from './NoSignal.svelte';
	import QueueDialog from './QueueDialog.svelte';
	import QueueHeading from './QueueHeading.svelte';

	let { place, car }: { place: QueuePlace; car: number } = $props();

	const query = $derived(`evt=${place.evt}&id=${place.id}&car=${car}`);
	const queueFeed = new Feed<QueueAnswer>({
		ask: (signal) => fetchQueue(place.evt, place.id, signal),
		everyMs: 4000
	});
	const teamFeed: Feed<TeamQueue> = new Feed<TeamQueue>({
		ask: async (signal) => ({ answer: await session.get<TeamQueue>(`/queue/team?${query}`, signal), ageMs: 0 }),
		everyMs: 3000,
		mayAsk: () => session.problem === null && (teamFeed.answer === null || teamFeed.problem !== null || isBehind)
	});
	onMount(() => {
		const stops = [queueFeed.start(), teamFeed.start()];
		return () => stops.forEach((stop) => stop());
	});

	const queueNow = $derived(queueFeed.answer);
	const team = $derived(teamFeed.answer);
	/** Something happened to the team's numbers since they were read. */
	const isBehind = $derived(queueNow !== null && team !== null && !isTeamUpToDate(team, queueNow));
	$effect(() => {
		if (isBehind) untrack(() => teamFeed.askNow());
	});
	// Otherwise the team's numbers are as good as the queue everybody sees.
	$effect(() => {
		if (queueFeed.confirmedAtServer !== null && queueFeed.isCurrent && !isBehind) untrack(() => teamFeed.confirm(Date.now()));
	});
	// Logged in again.
	$effect(() => {
		if (session.problem === null) untrack(() => teamFeed.problem !== null && teamFeed.askNow());
	});

	const isCurrent = $derived(queueFeed.isCurrent && teamFeed.isCurrent && session.problem === null);
	const now = $derived(queueFeed.serverNow ?? 0);
	const queue = $derived(queueNow?.queue ?? team?.queue ?? null);

	// ---- What the team does --------------------------------------------------

	let isSending = $state(false);
	const settling = new Settling();
	let said = $state.raw<{ kind: 'info' | 'danger'; text: string } | null>(null);
	/** The question on the screen: which number, as it was when it was asked. */
	let question = $state.raw<{ kind: 'swap' | 'give-up'; number: TeamNumber } | null>(null);
	const isOff = $derived(isSending || settling.isOn || !isCurrent);

	async function send(path: string, body: Record<string, unknown>, done: (view: TeamQueue) => string) {
		if (isOff) return;
		isSending = true;
		said = null;
		try {
			const answer = await session.send<TeamOutcome>('POST', `/queue/team/${path}?${query}`, body, AbortSignal.timeout(10_000));
			teamFeed.accept(answer.view);
			said = answer.outcome === 'done' ? { kind: 'info', text: done(answer.view) } : { kind: 'danger', text: answer.message ?? 'Não foi possível.' };
		} catch (cause) {
			// Without an answer nobody knows whether it was done. Asking
			// again tells; sending it again by ourselves might do it twice.
			const isUnknown = !(cause instanceof ApiError) || cause.httpStatus === 0 || cause.httpStatus >= 500;
			said = { kind: 'danger', text: isUnknown ? 'O servidor não respondeu. Confira a sua senha antes de tentar de novo.' : (cause as ApiError).message };
			teamFeed.askNow();
		} finally {
			isSending = false;
			settling.start();
			queueFeed.askNow();
		}
	}

	const newest = (view: TeamQueue) => view.numbers.at(-1)?.number;

	function take() {
		const open = (team?.numbers ?? []).map(({ number, seen }) => ({ number, seen }));
		void send('take', { open }, (view) => `Pronto: a sua senha é a ${newest(view)}.`);
	}

	function answerYes() {
		if (question === null) return;
		const { kind, number } = question;
		question = null;
		const body = { number: number.number, seen: number.seen };
		if (kind === 'swap') void send('swap', body, (view) => `Pronto: a senha ${number.number} foi trocada pela ${newest(view)}.`);
		else void send('give-up', body, () => `Vocês saíram da fila. A senha ${number.number} não vale mais.`);
	}
</script>

{#if teamFeed.refusal !== null}
	{@const refusal = teamFeed.refusal}
	<h1>Senha da equipe</h1>
	{#if refusal.httpStatus === 403}
		<Notice kind="warn" title="Você não tem acesso a esta senha">
			Peça a quem cuida da fila para liberar o seu usuário, <strong>{session.user?.username}</strong>, para o carro {car}.
			<a href={QUEUES_PATH}>Ver as minhas filas</a>
		</Notice>
	{:else}
		<Notice kind="warn" title="Esta fila não existe">Confira o endereço. <a href={QUEUES_PATH}>Ver as minhas filas</a></Notice>
	{/if}
{:else}
	<QueueHeading {queue} isCurrent={isCurrent || queue === null} confirmedAt={queueFeed.confirmedAtServer} serverNow={queueFeed.serverNow} />
	{#if team === null || queueNow === null}
		{@const problem = teamFeed.problem ?? queueFeed.problem}
		{#if problem === null}
			<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 320px"></span></div>
		{:else}
			<Notice kind="danger" title="Não foi possível abrir a fila">{problem.message}</Notice>
		{/if}
	{:else}
		<p class="car"><Plate carNumber={car} /> <span>{team.team ?? ''}</span></p>
		{#if !isCurrent}
			<NoSignal hasLogin />
		{:else}
			<!-- Always there and always two lines high: an answer that arrives moves nothing. -->
			<p class="said {said?.kind ?? ''}" role="status">{said?.text ?? ''}</p>

			{#if team.numbers.length === 0 || queueNow.queue.allows_multiple}
				<div class="card">
					{#if team.numbers.length === 0}
						<div class="about">
							<p class="title">Sem senha</p>
							<p>{endedText(team.last_ended)}</p>
							{#key queueNow.waiting.length}
								<p class="muted">{queueNow.waiting.length === 0 ? 'A fila está vazia.' : `Na fila agora: ${cars(queueNow.waiting.length)}.`}</p>
							{/key}
						</div>
					{/if}
					<div class="actions">
						<ActionButton kind="primary" isOff={isOff || !queueNow.queue.open} onpress={take}>
							{!queueNow.queue.open ? 'A fila está fechada' : team.numbers.length === 0 ? 'Pegar senha' : 'Pegar outra senha'}
						</ActionButton>
					</div>
				</div>
			{/if}

			{#each team.numbers as own (own.number)}
				{@const view = numberView(own, queueNow, team.version, now)}
				<div class="card {view.kind}">
					<div class="about">
						<p class="muted">Sua senha</p>
						<p class="number">{own.number}</p>
						<!-- Drawn anew: a centred text that changes its length moves. -->
						{#key view.title}<p class="title">{view.title}</p>{/key}
						{#key view.detail}<p>{view.detail}</p>{/key}
					</div>
					<div class="actions">
						{#if queueNow.queue.allows_swap}
							<ActionButton isOff={isOff || view.isLast || !queueNow.queue.open} onpress={() => (question = { kind: 'swap', number: own })}>Ir para o fim</ActionButton>
						{/if}
						<ActionButton isOff={isOff || queueNow.queue.event.finished} onpress={() => (question = { kind: 'give-up', number: own })}>Desistir</ActionButton>
					</div>
				</div>
			{/each}

			<p class="called">Senha chamada: <strong>{queueNow.called?.number ?? 'nenhuma ainda'}</strong></p>
			<a class="button" href={publicAddress(place)}>Ver a fila inteira</a>
		{/if}
	{/if}
{/if}

{#if question !== null}
	{@const { kind, number } = question}
	<QueueDialog title={kind === 'swap' ? 'Ir para o fim da fila?' : 'Desistir da senha?'} onclose={() => (question = null)}>
		<p>
			{#if kind === 'swap'}
				Vocês entregam a senha {number.number} e recebem a última da fila.
			{:else}
				Vocês saem da fila e perdem a senha {number.number}. Para voltar, só com uma senha nova, no fim.
			{/if}
		</p>
		<div class="answers">
			<button type="button" class="button" onclick={() => (question = null)}>Ficar como está</button>
			<button type="button" class="button primary" onclick={answerYes}>{kind === 'swap' ? 'Ir para o fim' : 'Desistir'}</button>
		</div>
	</QueueDialog>
{/if}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	.car {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		font: 600 18px/28px var(--font-data);
	}
	.said {
		display: flex;
		align-items: center;
		height: 48px;
		margin: var(--space-2) 0;
		font: 600 16px/22px var(--font-data);
	}
	.said.danger {
		color: var(--danger);
	}
	.said.info {
		color: var(--ok);
	}
	.card {
		margin-bottom: var(--space-4);
		padding: var(--space-4);
		border: 2px solid transparent;
		border-radius: var(--radius-panel);
		background: var(--surface);
		text-align: center;
	}
	/* The same height with a number and without: the buttons stay in place. */
	.about {
		height: 212px;
		align-content: center;
	}
	.number {
		color: var(--action);
		font: 700 88px/88px var(--font-display);
		font-variant-numeric: tabular-nums;
	}
	.title {
		font: 600 24px/32px var(--font-data);
	}
	.muted {
		color: var(--ink-muted);
	}
	.door {
		border-color: var(--action);
		background: var(--action-soft);
	}
	.late {
		border-color: var(--danger);
		background: var(--danger-soft);
	}
	.actions {
		display: grid;
		grid-auto-columns: 1fr;
		grid-auto-flow: column;
		gap: var(--space-3);
	}
	.called {
		margin-bottom: var(--space-4);
		font: 500 18px/28px var(--font-data);
	}
	.answers {
		display: grid;
		gap: var(--space-3);
		margin-top: var(--space-6);
	}
</style>
