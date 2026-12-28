<!--
	A queue, for everybody: on a phone, and on the big screen at the test,
	where it is read from a distance and nobody touches it.

	The rows of the list are places in line, not cars: when the first one is
	called, the names change and no row moves.
-->
<script lang="ts">
	import { onMount } from 'svelte';
	import { fetchQueue } from '#lib/api/client.ts';
	import type { QueueAnswer } from '#lib/api/types.ts';
	import Notice from '#lib/components/Notice.svelte';
	import Plate from '#lib/screens/resultados/components/Plate.svelte';
	import { Feed } from '../feed.svelte.ts';
	import { QUEUES_PATH, type QueuePlace } from '../place.ts';
	import { cars, timeLeft } from '../texts.ts';
	import NoSignal from './NoSignal.svelte';
	import QueueHeading from './QueueHeading.svelte';

	let { place }: { place: QueuePlace } = $props();

	/** Room kept for this many cars at the door, so that the list under them stays where it is. */
	const DOOR_ROWS = 2;

	const feed = new Feed<QueueAnswer>({
		ask: (signal) => fetchQueue(place.evt, place.id, signal),
		everyMs: 4000
	});
	onMount(() => feed.start());

	const answer = $derived(feed.answer);
	const now = $derived(feed.serverNow ?? 0);
	const atDoor = $derived(answer?.at_door ?? []);
</script>

{#if feed.refusal !== null}
	<h1>Fila</h1>
	<Notice kind="warn" title="Esta fila não existe">
		Confira o endereço. <a href={QUEUES_PATH}>Ver as filas abertas</a>
	</Notice>
{:else}
	<div class="screen">
		<QueueHeading queue={answer?.queue ?? null} isCurrent={feed.isCurrent} confirmedAt={feed.confirmedAtServer} serverNow={feed.serverNow} />
		{#if answer === null}
			{#if feed.problem === null}
				<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 260px"></span></div>
			{:else}
				<Notice kind="danger" title="Não foi possível abrir a fila">{feed.problem.message} A página tenta de novo sozinha.</Notice>
			{/if}
		{:else if !feed.isCurrent}
			<NoSignal />
		{:else}
			<div class="parts">
				<section class="called" aria-label="Senha chamada">
					<h2>Senha chamada</h2>
					<div aria-live="polite">
						<!-- Drawn anew for each one: a centred text that changes its length moves. -->
						{#key answer.called?.number}
							<p class="number">{answer.called?.number ?? '–'}</p>
							<p class="who">
								{#if answer.called !== null}
									<Plate carNumber={answer.called.car} />
									<span class="team">{answer.called.team ?? ''}</span>
								{:else}
									Nenhuma ainda
								{/if}
							</p>
						{/key}
					</div>
				</section>

				<section class="door" aria-label="Na porta">
					<h2>Na porta</h2>
					<ul>
						{#each { length: Math.max(DOOR_ROWS, atDoor.length) } as _, index (index)}
							{@const car = atDoor.at(index)}
							<li>
								{#if car !== undefined}
									{@const left = car.until_ms === null ? null : timeLeft(car.until_ms, now)}
									<span class="position">{car.number}</span>
									<Plate carNumber={car.car} />
									<span class="team">{car.team ?? ''}</span>
									{#if left !== null}<span class="left" class:over={left.isOver}>{left.isOver ? 'Tempo esgotado' : left.text}</span>{/if}
								{:else if index === 0}
									<span class="free">Ninguém em espera</span>
								{/if}
							</li>
						{/each}
					</ul>
				</section>

				<section class="line" aria-label="Fila">
					<h2>Fila <span class="count">{answer.waiting.length === 0 ? 'vazia' : cars(answer.waiting.length)}</span></h2>
					<ol>
						{#each answer.waiting as car, index (index)}
							<li>
								<span class="position">{car.number}</span>
								<Plate carNumber={car.car} />
								<span class="team">{car.team ?? ''}</span>
							</li>
						{/each}
					</ol>
				</section>
			</div>
		{/if}
	</div>
{/if}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	h2 {
		margin-bottom: var(--space-2);
		color: var(--ink-muted);
		font: 600 16px/24px var(--font-data);
	}
	.screen {
		/* Everything below is measured from this, so the big screen only has to change it. */
		--row: 48px;
		--row-text: 18px;
	}
	.parts {
		display: grid;
		gap: var(--space-6);
	}
	.called {
		padding: var(--space-4);
		border-radius: var(--radius-panel);
		background: var(--surface);
		text-align: center;
	}
	.number {
		height: 1em;
		color: var(--action);
		font: 700 112px/1 var(--font-display);
		font-variant-numeric: tabular-nums;
	}
	.who {
		display: flex;
		align-items: center;
		justify-content: center;
		gap: var(--space-2);
		height: 40px;
		margin-top: var(--space-2);
		font: 600 20px/28px var(--font-data);
	}
	ul,
	ol {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		height: var(--row);
		border-bottom: 1px solid var(--line);
		font: 500 var(--row-text) / 1.3 var(--font-data);
	}
	.free {
		color: var(--ink-muted);
	}
	.position {
		flex: none;
		width: 2.2em;
		color: var(--ink-muted);
		font-weight: 600;
		font-variant-numeric: tabular-nums;
		text-align: right;
	}
	.team {
		flex: 0 1 auto;
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.left {
		flex: none;
		margin-left: auto;
		font-weight: 600;
		font-variant-numeric: tabular-nums;
	}
	.over {
		color: var(--danger);
	}
	.count {
		font-weight: 500;
	}
	/* The big screen, and any computer: what was called on the left, the line
	   on the right, everything larger the wider the screen is. */
	@media (min-width: 1000px) {
		.screen {
			--row: clamp(48px, 3.2vw, 88px);
			--row-text: clamp(18px, 1.5vw, 40px);
		}
		.parts {
			grid-template: 'called line' auto 'door line' 1fr / 5fr 7fr;
			gap: var(--space-6) 3vw;
		}
		.called {
			grid-area: called;
		}
		.door {
			grid-area: door;
		}
		.line {
			grid-area: line;
		}
		.number {
			font-size: clamp(160px, 17vw, 440px);
		}
		.who {
			height: clamp(48px, 4vw, 100px);
			font-size: clamp(22px, 2.2vw, 56px);
			line-height: 1.3;
		}
		h2 {
			font-size: clamp(16px, 1.4vw, 36px);
			line-height: 1.5;
		}
		.called :global(.plate),
		li :global(.plate) {
			height: 1.4em;
			min-width: 2.4em;
			font-size: 1.1em;
		}
	}
</style>
