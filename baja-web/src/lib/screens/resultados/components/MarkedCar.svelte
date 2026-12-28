<!--
	The bar over the foot of the window while a car is marked in a tournament:
	its whole names, and the way to its team's page.

	It lies over the page and pushes nothing. Somebody using the keyboard is
	taken to it when they mark a car, and back to that car when they close it
	(Tournament.svelte does that): the bar comes after a hundred other cars.
-->
<script lang="ts">
	import type { BracketCar } from '#lib/screens/resultados/bracket.ts';

	let {
		car,
		teamAddress,
		link = $bindable(),
		onClose
	}: {
		car: BracketCar;
		teamAddress: string;
		/** The link to the team's page, for whoever moves the keyboard there. */
		link?: HTMLElement;
		onClose: () => void;
	} = $props();
</script>

<div class="marked-car" role="group" aria-label="Carro marcado">
	<span class="plate">{car.carNumber}</span>
	<span class="names">
		<span class="team">{car.teamName}</span>
		<span class="school">{car.schoolName}</span>
	</span>
	<a href={teamAddress} bind:this={link}>Ver equipe</a>
	<button type="button" aria-label="Tirar a marca" onclick={onClose}>×</button>
</div>

<style>
	.marked-car {
		position: fixed;
		right: var(--space-2);
		bottom: calc(var(--space-2) + env(safe-area-inset-bottom));
		left: var(--space-2);
		z-index: 10;
		display: flex;
		align-items: center;
		gap: var(--space-2);
		min-height: 56px;
		padding: var(--space-1) var(--space-1) var(--space-1) var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-panel);
		background: var(--surface-raised);
		box-shadow: var(--shadow-overlay);
	}
	.plate {
		display: grid;
		flex: none;
		place-items: center;
		min-width: 34px;
		height: 26px;
		padding: 0 4px;
		border-radius: var(--radius-plate);
		background: var(--plate);
		color: var(--on-plate);
		font: 700 20px/1 var(--font-display);
	}
	/* The whole names, on as many lines as they need. */
	.names {
		display: grid;
		flex: 1;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.team {
		font: 600 16px/20px var(--font-data);
	}
	.school {
		color: var(--ink-muted);
		font: 500 13px/16px var(--font-data);
	}
	a {
		display: flex;
		flex: none;
		align-items: center;
		min-height: 44px;
		padding: 0 var(--space-2);
		color: var(--link);
		font: 600 15px/20px var(--font-data);
	}
	button {
		flex: none;
		width: 44px;
		height: 44px;
		border: 0;
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink-muted);
		font: 400 26px/1 var(--font-body);
		cursor: pointer;
	}
	button:hover {
		background: var(--action-soft);
		color: var(--ink);
	}
	@media (min-width: 600px) {
		.marked-car {
			right: var(--space-6);
			left: auto;
			width: 420px;
		}
	}
</style>
