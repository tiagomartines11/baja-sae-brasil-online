<!--
	A tournament: links to each round, the placings, the tree of the last rounds
	and a board for each round before them, the latest first.

	What to show is decided in bracket.ts. Results arrive while people read:
	every part has its final size from the start, so nothing moves. Pressing a
	car marks its whole way through every part; pressing it again removes the mark.
-->
<script lang="ts">
	import { tick } from 'svelte';
	import type { Bracket } from '#lib/screens/resultados/bracket.ts';
	import BracketBoard from './BracketBoard.svelte';
	import BracketCarName from './BracketCarName.svelte';
	import BracketTree from './BracketTree.svelte';
	import MarkedCar from './MarkedCar.svelte';

	let {
		bracket,
		availableWidth,
		highlightedCarNumber,
		teamAddressFor
	}: {
		bracket: Bracket;
		availableWidth: number;
		/** The car the address asks to mark (&destaque=7), if any. */
		highlightedCarNumber: number | null;
		teamAddressFor: (carNumber: number) => string;
	} = $props();

	// Starts as the address says; from then on, as the visitor presses.
	let markedNumber = $derived(highlightedCarNumber);
	const markedCar = $derived(markedNumber === null ? null : (bracket.carsByNumber.get(markedNumber) ?? null));

	const anchorFor = (round: number) => `fase-${round}`;

	let barLink = $state<HTMLElement>();
	/** The car the keyboard was on when it was marked, to go back to. */
	let pressedByKeyboard: HTMLElement | null = null;

	async function press(carNumber: number, event: MouseEvent) {
		if (markedNumber === carNumber) return unmark();
		markedNumber = carNumber;
		// The browser counts the presses of a mouse or finger here; Enter,
		// Space and screen readers give 0.
		pressedByKeyboard = event.detail === 0 ? (event.currentTarget as HTMLElement) : null;
		if (!pressedByKeyboard) return;
		await tick();
		barLink?.focus();
	}

	function unmark() {
		markedNumber = null;
		// Without scrolling, if the car is still in the window.
		pressedByKeyboard?.focus();
		pressedByKeyboard = null;
	}
</script>

<svelte:window
	onkeydown={(event) => {
		// Not while a menu is open: there, Esc closes the menu.
		if (event.key === 'Escape' && markedCar && !document.querySelector('dialog[open]')) unmark();
	}}
/>

<div class="tournament">
	<nav aria-label="Fases">
		{#each bracket.links as link (link.round)}
			<a href="#{anchorFor(link.round)}" class:current={link.isCurrent}>
				{link.name}
				<span class="count">
					<span aria-hidden="true">{link.decided}/{link.total}</span>
					<span class="visually-hidden">{link.decided} de {link.total} decididas{link.isCurrent ? ', em disputa' : ''}</span>
				</span>
			</a>
		{/each}
	</nav>

	<ol class="placings" aria-label="Classificação" style="--places: {bracket.placings.length}">
		{#each bracket.placings as placing, index (index)}
			<li>
				{#snippet place()}
					<span
						class="place"
						class:gold={placing.podiumPlace === 1}
						class:silver={placing.podiumPlace === 2}
						class:bronze={placing.podiumPlace === 3}>{placing.label}</span
					>
				{/snippet}
				{#if placing.car}
					{@const car = placing.car}
					<button
						type="button"
						class="placing"
						class:marked={car.carNumber === markedCar?.carNumber}
						aria-pressed={car.carNumber === markedCar?.carNumber}
						onclick={(event) => press(car.carNumber, event)}
					>
						{@render place()}
						<BracketCarName {car} />
					</button>
				{:else}
					<span class="placing">
						{@render place()}
						<span class="not-yet"><span aria-hidden="true">–</span><span class="visually-hidden">a definir</span></span>
					</span>
				{/if}
			</li>
		{/each}
	</ol>

	{#if bracket.tree.length > 0}
		<BracketTree
			rounds={bracket.tree}
			thirdPlace={bracket.thirdPlace}
			{availableWidth}
			markedCar={markedCar?.carNumber ?? null}
			onPress={press}
			{anchorFor}
		/>
	{/if}
	{#each bracket.boards as round (round.round)}
		<BracketBoard {round} markedCar={markedCar?.carNumber ?? null} onPress={press} anchor={anchorFor(round.round)} />
	{/each}
</div>

<!-- Outside the area above: in some browsers a "container" would keep it from
     sticking to the window. -->
{#if markedCar}
	<MarkedCar car={markedCar} teamAddress={teamAddressFor(markedCar.carNumber)} bind:link={barLink} onClose={unmark} />
{/if}

<style>
	.tournament {
		/* The pieces inside follow this area's width: see "@container bracket". */
		container: bracket / inline-size;
		/* Room for the bar at the foot of the window, always there: the last
		   match can be read with a car marked. */
		padding-bottom: 72px;
	}
	nav {
		display: grid;
		grid-template-columns: repeat(3, minmax(0, 1fr));
		gap: 4px;
	}
	nav a {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 4px;
		position: relative;
		height: 40px;
		padding: 0 var(--space-2);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 600 14px/18px var(--font-data);
		text-decoration: none;
		white-space: nowrap;
	}
	nav a:hover {
		border-color: var(--ink-muted);
	}
	nav a.current {
		border-color: var(--action);
		box-shadow: inset 0 0 0 1px var(--action);
	}
	.count {
		color: var(--ink-muted);
		font-variant-numeric: tabular-nums;
	}

	.placings {
		display: grid;
		grid-template-columns: repeat(var(--places), minmax(0, 1fr));
		gap: 4px;
		margin: var(--space-2) 0 var(--space-3);
		padding: 0;
		list-style: none;
	}
	.placing {
		position: relative;
		display: flex;
		align-items: center;
		gap: 6px;
		width: 100%;
		height: 48px;
		padding: 0 6px;
		border: 0;
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		text-align: left;
	}
	button.placing {
		cursor: pointer;
	}
	button.placing:hover {
		background: var(--row-hover);
	}
	.placing.marked {
		background: linear-gradient(var(--action-soft), var(--action-soft)) var(--surface);
		box-shadow: inset 0 0 0 2px var(--action);
	}
	.place {
		flex: none;
		color: var(--ink-muted);
		font: 700 18px/20px var(--font-display);
		white-space: nowrap;
	}
	.gold {
		color: var(--podium-gold);
	}
	.silver {
		color: var(--podium-silver);
	}
	.bronze {
		color: var(--podium-bronze);
	}
	.not-yet {
		color: var(--ink-muted);
	}

	/* On a phone, four places share one line: the plate beside the place, and
	   the team's name under them. The school is in the matches below. */
	@container bracket (max-width: 559.9px) {
		button.placing {
			display: block;
		}
		button.placing .place {
			position: absolute;
			top: 5px;
			left: 6px;
		}
		button.placing :global(.car) {
			display: grid;
			gap: 1px;
		}
		button.placing :global(.plate) {
			justify-self: end;
			height: 20px;
		}
		button.placing :global(.names) {
			display: block;
		}
		button.placing :global(.team) {
			display: block;
			font-size: 14px;
		}
		button.placing :global(.school) {
			display: none;
		}
	}
	@container bracket (min-width: 560px) {
		nav {
			grid-template-columns: repeat(auto-fit, minmax(90px, 1fr));
		}
		.placing {
			height: 40px;
		}
	}
</style>
