<!--
	The official clock: Brasília's time by the server's clock, on a phone or on
	a TV. docs/relogio.md says how it is set and how wrong it may be.
-->
<script lang="ts">
	import { site } from '#site';
	import { onMount } from 'svelte';
	import { API_BASE } from '#lib/config.ts';
	import { ClockKeeper } from './clockKeeper.ts';
	import { shownAt, type Shown } from './texts.ts';

	/** A question without an answer by then will not have one. */
	const ANSWER_WITHIN_MS = 10_000;
	/** How often it looks, besides the turn of each second. */
	const LOOK_EVERY_MS = 200;

	let shown = $state.raw<Shown>({ time: '--:--:--', note: 'Acertando o relógio…', isDoubtful: true });

	async function askServer(): Promise<number> {
		const response = await fetch(`${API_BASE}/hora`, { cache: 'no-store', signal: AbortSignal.timeout(ANSWER_WITHIN_MS) });
		const seconds: unknown = response.ok ? (await response.json()).server_time_s : null;
		if (typeof seconds !== 'number') throw new Error('no time in the answer');
		return seconds * 1000;
	}

	// Not an $effect: it would start over, with a new clock and new questions,
	// each time the text it has just written changes.
	onMount(() => {
		const keeper = new ClockKeeper({
			monotonic: () => performance.now(),
			phoneClock: () => Date.now(),
			ask: askServer,
			random: () => Math.random()
		});
		let timer: ReturnType<typeof setTimeout>;
		function look() {
			clearTimeout(timer);
			keeper.tick(!document.hidden);
			const now = performance.now();
			const next = shownAt(keeper, now);
			if (next.time !== shown.time || next.note !== shown.note || next.isDoubtful !== shown.isDoubtful) shown = next;
			// Woken up at the very turn of the second, not some time after it.
			const time = keeper.time.at(now);
			timer = setTimeout(look, Math.min(LOOK_EVERY_MS, time === null ? LOOK_EVERY_MS : 1000 - (time % 1000)));
		}
		look();
		document.addEventListener('visibilitychange', look);
		return () => {
			clearTimeout(timer);
			document.removeEventListener('visibilitychange', look);
		};
	});
</script>

<svelte:head><title>Horário oficial - {site.name}</title></svelte:head>

<div class="clock">
	<h1>Horário oficial de Brasília</h1>
	<p class="time" class:doubtful={shown.isDoubtful} role="timer">
		<span class="visually-hidden">{shown.time}</span>
		<!-- One box for each figure, all as wide: a 1 takes the room of an 8. A new
		     figure is drawn, and not the old one changed: in the middle of its box
		     a 1 begins further right than an 8, and that would be a movement. -->
		<span class="figures" aria-hidden="true">
			{#each shown.time as figure, place (place)}<span class:colon={figure === ':'}>{#key figure}<i>{figure}</i>{/key}</span>{/each}
		</span>
	</p>
	<p class="note" role="status">{#key shown.note}<span>{shown.note}</span>{/key}</p>
</div>

<style>
	.clock {
		display: grid;
		align-content: center;
		justify-items: center;
		/* The window under the bar and the page's own margins. */
		min-height: calc(100svh - 160px);
		text-align: center;
	}
	h1 {
		color: var(--ink-muted);
		font: 600 clamp(18px, 3vw, 44px) / 1.3 var(--font-data);
	}
	.time {
		/* As large as the window lets it be: it is read from far away. */
		font: 700 min(23vw, 46svh) / 1.15 var(--font-display);
		white-space: nowrap;
	}
	.figures > span {
		display: inline-block;
		width: 0.5em;
	}
	.figures i {
		font-style: normal;
	}
	.figures .colon {
		width: 0.24em;
	}
	.doubtful {
		color: var(--ink-muted);
		opacity: 0.6;
	}
	.note {
		/* The whole width and two lines, always, whatever it says. */
		width: 100%;
		min-height: 2.8em;
		color: var(--ink-muted);
		font: 600 clamp(16px, 2.2vw, 32px) / 1.4 var(--font-data);
	}
</style>
