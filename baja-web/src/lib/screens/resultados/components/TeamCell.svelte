<!--
	A team's name and school inside a table cell.

	Long names are cut with "…" to keep the column narrow. Pressing the cell
	opens a small panel with the full names, drawn by this page (not a browser
	or system dialog). It floats over the table, so nothing moves, and closes
	when the visitor presses anywhere else, presses Esc, or scrolls.
-->
<script lang="ts">
	import Plate from './Plate.svelte';

	let {
		carNumber,
		teamName,
		schoolName,
		resultsAddress
	}: {
		carNumber: number;
		teamName: string;
		schoolName: string;
		/** Address of the page with all of this team's results. */
		resultsAddress: string;
	} = $props();

	/** Where the panel is drawn, in pixels from the edges of the window. Null while closed. */
	let panelPlace = $state<{ left: number; width: number; top?: number; bottom?: number } | null>(null);

	let cellButton: HTMLButtonElement;
	let panel = $state<HTMLDivElement>();

	const WINDOW_MARGIN = 12;
	const GAP_FROM_CELL = 4;
	/** Tallest the panel is expected to be; used to decide whether it fits below the cell. */
	const EXPECTED_PANEL_HEIGHT = 210;

	function openPanel() {
		const cell = cellButton.getBoundingClientRect();
		const width = Math.min(360, window.innerWidth - 2 * WINDOW_MARGIN);
		// Line the panel up with the cell, but keep it inside the window.
		const left = Math.max(WINDOW_MARGIN, Math.min(cell.left, window.innerWidth - WINDOW_MARGIN - width));
		const fitsBelow = cell.bottom + GAP_FROM_CELL + EXPECTED_PANEL_HEIGHT < window.innerHeight;

		panelPlace = fitsBelow
			? { left, width, top: cell.bottom + GAP_FROM_CELL }
			: { left, width, bottom: window.innerHeight - cell.top + GAP_FROM_CELL };
	}

	function closePanel() {
		panelPlace = null;
	}

	function togglePanel() {
		if (panelPlace) closePanel();
		else openPanel();
	}

	// While the panel is open, watch for the things that close it.
	$effect(() => {
		if (!panelPlace) return;

		function closeIfPressedElsewhere(event: PointerEvent) {
			const pressed = event.target as Node;
			if (!cellButton.contains(pressed) && !panel?.contains(pressed)) closePanel();
		}
		function closeOnEscape(event: KeyboardEvent) {
			if (event.key !== 'Escape') return;
			closePanel();
			cellButton.focus();
		}

		document.addEventListener('pointerdown', closeIfPressedElsewhere);
		document.addEventListener('keydown', closeOnEscape);
		// The panel is fixed to the window, so it would drift away from its
		// row if anything scrolled: close it instead. "true" also catches the
		// table's own sideways scrolling.
		window.addEventListener('scroll', closePanel, true);
		window.addEventListener('resize', closePanel);

		return () => {
			document.removeEventListener('pointerdown', closeIfPressedElsewhere);
			document.removeEventListener('keydown', closeOnEscape);
			window.removeEventListener('scroll', closePanel, true);
			window.removeEventListener('resize', closePanel);
		};
	});
</script>

<button
	type="button"
	class="names"
	bind:this={cellButton}
	aria-haspopup="dialog"
	aria-expanded={panelPlace !== null}
	onclick={togglePanel}
>
	<span class="team-name">{teamName}</span>
	<span class="school">{schoolName}</span>
</button>

{#if panelPlace}
	<div
		class="panel"
		role="dialog"
		aria-label="Equipe {teamName}"
		bind:this={panel}
		style:left="{panelPlace.left}px"
		style:width="{panelPlace.width}px"
		style:top={panelPlace.top === undefined ? undefined : `${panelPlace.top}px`}
		style:bottom={panelPlace.bottom === undefined ? undefined : `${panelPlace.bottom}px`}
	>
		<Plate {carNumber} />
		<div class="full-names">
			<div class="full-team-name">{teamName}</div>
			<div class="full-school">{schoolName}</div>
			<a class="all-results" href={resultsAddress}>Ver todos os resultados</a>
		</div>
		<button type="button" class="close" onclick={closePanel} aria-label="Fechar">
			<span aria-hidden="true">×</span>
		</button>
	</div>
{/if}

<style>
	.names {
		display: grid;
		width: 100%;
		min-width: 0;
		margin: -4px;
		padding: 4px;
		border: 0;
		border-radius: 4px;
		background: transparent;
		color: inherit;
		font: inherit;
		text-align: left;
		cursor: pointer;
	}
	.team-name,
	.school {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.team-name {
		font: 600 16px/20px var(--font-data);
	}
	.school {
		color: var(--ink-muted);
		font: 500 13px/18px var(--font-data);
	}
	/* A disqualified team's row sets this on the table row (see ResultsTable). */
	:global(tr.disqualified) .team-name {
		text-decoration: line-through;
		color: var(--ink-muted);
	}

	.panel {
		position: fixed;
		z-index: 20;
		display: grid;
		grid-template-columns: auto minmax(0, 1fr) auto;
		align-items: start;
		gap: var(--space-3);
		padding: var(--space-3) var(--space-2) var(--space-3) var(--space-4);
		background: var(--surface-raised);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-panel);
		box-shadow: var(--shadow-overlay);
		/* The table sets these for its cells; the panel is ordinary text. */
		text-align: left;
		white-space: normal;
	}
	.full-team-name {
		font: 600 17px/22px var(--font-data);
		color: var(--ink);
	}
	.full-school {
		margin-top: 2px;
		color: var(--ink-muted);
		font: 400 14px/20px var(--font-body);
	}
	.all-results {
		display: inline-block;
		margin-top: var(--space-3);
		padding: 6px var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		color: var(--ink);
		font: 600 15px/20px var(--font-data);
		text-decoration: none;
	}
	.all-results:hover {
		background: var(--action-soft);
	}
	.close {
		display: grid;
		place-items: center;
		width: 40px;
		height: 40px;
		margin: -8px 0;
		border: 0;
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink-muted);
		font: 400 24px/1 var(--font-body);
		cursor: pointer;
	}
	.close:hover {
		background: var(--action-soft);
		color: var(--ink);
	}
</style>
