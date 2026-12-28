<!--
	The results page.

	The address chooses what is shown:
	  ?evt=26BR              the event (default: the one the API marks as the site's default)
	  ?evt=26BR&r=26BR_END   one resultado of it
	  ?evt=26BR&live=END     the live race of a prova
	  ?evt=26BR&equipe=28    every result of one team (car number 28)
	  ...&r=26BR_END&destaque=28   a resultado with one team's row marked,
	                               or its way through a tournament

	This file decides WHEN data is loaded. HOW it is loaded and kept is in
	src/lib/screens/resultados/resultsScreen.svelte.ts.
-->
<script lang="ts">
	import { site } from '#site';
	import { untrack } from 'svelte';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import { REFRESH_INTERVAL_MS } from '#lib/config.ts';
	import { buildEventsMenu, defaultEventId } from '#lib/screens/resultados/eventsMenu.ts';
	import {
		buildMenu,
		classNames,
		defaultSelectionValue,
		labelForSelectionValue,
		parseSelectionValue
	} from '#lib/screens/resultados/menu.ts';
	import { hasRoomForProvaState, lastChangeText, provaStateFlag } from '#lib/screens/resultados/provaState.ts';
	import { ResultsScreen } from '#lib/screens/resultados/resultsScreen.svelte.ts';
	import { TeamScreen } from '#lib/screens/resultados/teamScreen.svelte.ts';
	import EventHeader from '#lib/screens/resultados/components/EventHeader.svelte';
	import EventPicker from '#lib/screens/resultados/components/EventPicker.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import RaceBoard from '#lib/screens/resultados/components/RaceBoard.svelte';
	import ResultPicker from '#lib/screens/resultados/components/ResultPicker.svelte';
	import ResultsTable from '#lib/screens/resultados/components/ResultsTable.svelte';
	import StatusFlag from '#lib/components/StatusFlag.svelte';
	import TableSkeleton from '#lib/screens/resultados/components/TableSkeleton.svelte';
	import TeamResults from '#lib/screens/resultados/components/TeamResults.svelte';
	import Tournament from '#lib/screens/resultados/components/Tournament.svelte';
	import UpdateBar from '#lib/screens/resultados/components/UpdateBar.svelte';

	const screen = new ResultsScreen();
	const team = new TeamScreen();

	// ---- What the address asks for ---------------------------------------
	// The page is first built without a browser (see +layout.ts), where there
	// is no address to read; then it shows the default event's loading state.
	const addressParameters = $derived(browser ? page.url.searchParams : new URLSearchParams());

	/**
	 * The event to show. From the address when it names one; otherwise the
	 * site's default event, which we only know once the list of events has
	 * loaded (null until then). If the list cannot be loaded, the fallback of
	 * the site's settings is used so the page still works.
	 */
	const eventId = $derived.by(() => {
		const fromAddress = addressParameters.get('evt');
		if (fromAddress) return fromAddress;
		if (screen.eventList) return defaultEventId(screen.eventList);
		return screen.eventListFailed ? site.fallbackEventId : null;
	});

	/** A site whose program has no event yet: the list came, and it is empty. */
	const hasNoEvents = $derived(eventId === null && screen.eventList !== null);
	/** There is no event to show, and there will not be one unless the visitor does something. */
	const nothingToShow = $derived(hasNoEvents || screen.eventError !== null);

	const eventsMenu = $derived(screen.eventList ? buildEventsMenu(screen.eventList, site.regionalStages) : null);

	const menu = $derived(screen.event ? buildMenu(screen.event) : null);
	const classes = $derived(screen.event ? classNames(screen.event, site.overallEndings) : []);

	/** A car number given in the address, or null when it is missing or not a number. */
	function carNumberFrom(parameter: string | null): number | null {
		return parameter !== null && /^[0-9]{1,4}$/.test(parameter) ? Number(parameter) : null;
	}

	/** Set when the address asks for the page of one team. */
	const teamCarNumber = $derived(carNumberFrom(addressParameters.get('equipe')));
	/** Set when the address asks for one team's row to be marked in a table. */
	const highlightedCarNumber = $derived(carNumberFrom(addressParameters.get('destaque')));

	/** The choice as text ("r:26BR_GER" or "live:END"); see src/lib/screens/resultados/menu.ts. */
	const selectionValue = $derived.by(() => {
		if (!screen.event) return null;
		// The team page shows no single result, so nothing is selected.
		if (teamCarNumber !== null) return null;
		const liveProva = addressParameters.get('live');
		if (liveProva) return `live:${liveProva}`;
		const resultado = addressParameters.get('r');
		if (resultado) return `r:${resultado}`;
		return defaultSelectionValue(screen.event, site.overallEndings);
	});

	/** What the choice is: a table, a race or a tournament. */
	const selection = $derived(screen.event && selectionValue ? parseSelectionValue(selectionValue, screen.event) : null);

	const isLive = $derived(screen.event !== null && !screen.event.status.finished);

	// ---- Loading ----------------------------------------------------------
	// Load the list of events once, for the event menu and the default event.
	$effect(() => {
		if (!browser) return;
		const cancel = new AbortController();
		untrack(() => screen.loadEventList(cancel.signal));
		return () => cancel.abort();
	});

	// Load the event whenever the address names another one.
	$effect(() => {
		if (!browser) return;
		const requestedEventId = eventId;
		if (requestedEventId === null) return;
		const cancel = new AbortController();
		untrack(() => screen.loadEvent(requestedEventId, cancel.signal));
		return () => cancel.abort();
	});

	// Load what the visitor chose, and keep it fresh while the event is running.
	$effect(() => {
		const event = screen.event;
		const chosenValue = selectionValue;
		if (!event || !chosenValue) return;

		const selection = parseSelectionValue(chosenValue, event);
		if (!selection) return;

		const cancel = new AbortController();
		const load = () => untrack(() => screen.loadView(event.event.id, selection, cancel.signal));

		untrack(() => screen.clearView());
		load();

		let refreshTimer: ReturnType<typeof setInterval> | undefined;
		if (!event.status.finished) {
			const everyMs = selection.kind === 'race' ? REFRESH_INTERVAL_MS.race : REFRESH_INTERVAL_MS.table;
			refreshTimer = setInterval(() => {
				// No point in asking while the tab is in the background.
				if (!document.hidden) load();
			}, everyMs);
		}

		return () => {
			cancel.abort();
			clearInterval(refreshTimer);
		};
	});

	// Load one team's results when the address asks for a team.
	$effect(() => {
		const event = screen.event;
		const carNumber = teamCarNumber;
		if (!event || carNumber === null) return;
		const cancel = new AbortController();
		untrack(() => team.load(event, carNumber, cancel.signal));
		return () => cancel.abort();
	});

	// ---- What the visitor does ---------------------------------------------
	/** The address of the page with all the results of a team. */
	function addressForTeam(carNumber: number): string {
		return `?evt=${eventId}&equipe=${carNumber}`;
	}

	/** The address of a results table with the current team's row marked. */
	function addressForTableOfTeam(resultadoId: string): string {
		return `?evt=${eventId}&r=${resultadoId}&destaque=${teamCarNumber}`;
	}

	/** The address that shows a choice of the results menu ("r:26BR_GER" or "live:END"). */
	function addressForSelection(value: string): string {
		const [kind, id] = value.split(':');
		const parameter = kind === 'live' ? 'live' : 'r';
		return `?evt=${eventId}&${parameter}=${id}`;
	}

	// ---- Text for the strip above the table --------------------------------
	const timeOfDay = new Intl.DateTimeFormat('pt-BR', { timeStyle: 'medium' });
	const lastUpdateText = $derived.by(() => {
		if (!screen.lastUpdatedAt) return 'Carregando';
		if (screen.refreshError) return `Sem atualização. Dados das ${timeOfDay.format(screen.lastUpdatedAt)}.`;
		if (!isLive) return site.demonstration ? 'Resultado de demonstração' : 'Resultado oficial';
		return `Atualizado às ${timeOfDay.format(screen.lastUpdatedAt)}`;
	});

	// ---- Height of the side column ------------------------------------------
	// The side column must end at the bottom of the window, so that a long
	// list of results scrolls inside it instead of being cut off. How much
	// room that leaves depends on where the column currently is: lower down
	// while the page is at its top (under the event's title), at the very top
	// once the page has scrolled. So the room is measured again whenever the
	// page scrolls or the window changes size.
	let sideColumn = $state<HTMLElement>();

	function measureSideColumnRoom() {
		if (!sideColumn) return;
		const distanceFromWindowTop = Math.max(0, sideColumn.getBoundingClientRect().top);
		const room = window.innerHeight - distanceFromWindowTop;
		sideColumn.style.setProperty('--room-to-window-bottom', `${room}px`);
	}

	$effect(() => {
		if (!sideColumn) return;
		measureSideColumnRoom();
		// "passive" tells the browser this listener never blocks scrolling.
		window.addEventListener('scroll', measureSideColumnRoom, { passive: true });
		window.addEventListener('resize', measureSideColumnRoom);
		return () => {
			window.removeEventListener('scroll', measureSideColumnRoom);
			window.removeEventListener('resize', measureSideColumnRoom);
		};
	});

	/** Width of the main area, measured by the browser; the table adapts to it. */
	let sectionWidth = $state(0);

	const heading = $derived(
		selectionValue && menu ? labelForSelectionValue(selectionValue, menu, classes) : ''
	);

	// ---- The state of the prova the table is made of ------------------------
	const provaState = $derived(screen.view?.kind === 'table' ? screen.view.provaState : null);
	const provaFlag = $derived(provaStateFlag(provaState, !isLive));
	/** Whether lines are kept free for it, decided before the table arrives. */
	const keepsRoomForProva = $derived(
		screen.event !== null && hasRoomForProvaState(screen.event, selection?.kind === 'table' ? selection.resultadoId : null)
	);
</script>

<svelte:head><title>{heading ? `${heading} - ` : ''}Resultados - {site.name}</title></svelte:head>

<EventHeader event={screen.event} hasFailed={nothingToShow} />

<div class="columns">
	<aside bind:this={sideColumn}>
		<div class="event-picker">
			<EventPicker years={eventsMenu} selectedEventId={eventId} />
		</div>
		<div class="picker"><ResultPicker menu={nothingToShow ? [] : menu} {classes} selectedValue={selectionValue} addressFor={addressForSelection} /></div>

	</aside>

	<section bind:clientWidth={sectionWidth}>
		{#if teamCarNumber !== null && !screen.eventError}
			{#if screen.event && menu}
				<TeamResults
					event={screen.event}
					{menu}
					{classes}
					carNumber={teamCarNumber}
					{team}
					tableAddressFor={addressForTableOfTeam}
				/>
			{/if}
		{:else}
		<div class="heading">
			<h2>{heading}</h2>
			<!-- These lines always take their height, with or without something in them. -->
			<div class="heading-flags" class:two-flags={keepsRoomForProva && screen.event?.status.spoilers_active}>
				{#if provaFlag}<StatusFlag kind={provaFlag.kind} text={provaFlag.text} />{/if}
				{#if screen.view?.kind === 'table' && screen.view.spoilersActive}
					<StatusFlag kind="info" text="Pontuações ocultas até a premiação" />
				{/if}
			</div>
			{#if keepsRoomForProva}
				<div class="prova-facts" class:two-facts={isLive}>
					{#if provaState}
						<span>{lastChangeText(provaState) ?? ''}</span>
						{#if isLive}<span>Sujeito a alterações</span>{/if}
					{/if}
				</div>
			{/if}
		</div>

		{#if screen.viewError}
			<Notice kind="danger" title="Não foi possível carregar este resultado">{screen.viewError}</Notice>
		{:else if screen.eventError}
			<!-- Here and not at the top of the page: nothing comes after this
			     place, so the message pushes nothing down when it appears. -->
			<Notice kind={screen.eventError.kind} title={screen.eventError.title}>
				{screen.eventError.text}
				{#each screen.eventError.links as link (link.address)}<a class="elsewhere" href={link.address} rel="external">{link.label}</a>{/each}
			</Notice>
		{:else if hasNoEvents}
			<Notice title="Ainda não há eventos aqui">Os resultados aparecem quando o primeiro evento for publicado.</Notice>
		{:else if screen.event !== null}
			<!-- Drawn only once the event is known: a running event's strip is
			     taller than a finished one's, so drawing it earlier would mean
			     guessing its height and moving the table when the guess is wrong. -->
			<UpdateBar
				{isLive}
				{lastUpdateText}
				hasOrder={selection?.kind !== 'tournament' && screen.view?.kind !== 'tournament'}
				isOrderOutOfDate={screen.isOrderOutOfDate}
				reordersByItself={screen.reordersByItself}
				onReorder={() => screen.reorderNow()}
				onToggleAutomatic={(enabled) => screen.setReordersByItself(enabled)}
			/>

			{#if screen.view === null}
				<TableSkeleton />
			{:else if screen.view.kind === 'table'}
				{@const rowsByKey = screen.view.rowsByKey}
				{#if screen.shownOrder.length === 0}
					<Notice title="Ainda não há resultados aqui">Eles aparecem assim que os juízes lançarem as primeiras notas.</Notice>
				{:else}
					<ResultsTable
						valueColumns={screen.view.valueColumns}
						rows={screen.shownOrder.flatMap((key: string) => rowsByKey.get(key) ?? [])}
						availableWidth={sectionWidth}
						sortChoice={screen.sortChoice}
						onSort={(choice) => screen.setSortChoice(choice)}
						teamAddressFor={addressForTeam}
						{highlightedCarNumber}
					/>
				{/if}
			{:else if screen.view.kind === 'race'}
				{@const carsByKey = screen.view.carsByKey}
				<RaceBoard
					clockReading={screen.view.clockReading}
					cars={screen.shownOrder.flatMap((key: string) => carsByKey.get(key) ?? [])}
					isSimulation={screen.view.isSimulation}
					availableWidth={sectionWidth}
					teamAddressFor={addressForTeam}
				/>
			{:else}
				<Tournament
					bracket={screen.view.bracket}
					availableWidth={sectionWidth}
					{highlightedCarNumber}
					teamAddressFor={addressForTeam}
				/>
			{/if}
		{/if}
		{/if}
	</section>
</div>

<style>
	.columns {
		display: grid;
		gap: var(--space-4);
		margin-top: var(--space-4);
	}
	section {
		min-width: 0;
	}
	aside {
		display: flex;
		flex-direction: column;
	}
	.heading h2 {
		/* One line, always: a long name is cut with "…" instead of wrapping. */
		height: 28px;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
		font: 600 22px/28px var(--font-data);
	}
	.heading-flags {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-1) var(--space-2);
		height: 24px;
		margin-top: var(--space-1);
	}
	.prova-facts {
		display: flex;
		flex-wrap: wrap;
		gap: 0 var(--space-4);
		height: 20px;
		margin-top: var(--space-1);
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	/* A phone has no room for two of them side by side. */
	@media (max-width: 599.98px) {
		.heading-flags.two-flags {
			height: calc(48px + var(--space-1));
		}
		.prova-facts.two-facts {
			height: 40px;
		}
	}
	.elsewhere {
		margin-right: var(--space-3);
		color: var(--link);
	}
	/* The event comes first and the list of results last: the list has an
	   unknown length, and nothing sits under it to be pushed. */
	.picker {
		margin-top: var(--space-4);
	}

	/* 960px is the design system's "desk" breakpoint (bp-desk). */
	@media (min-width: 960px) {
		.columns {
			grid-template-columns: 216px minmax(0, 1fr);
			gap: var(--space-8);
		}
		/* The side column stays on screen while a long table scrolls past.
		   It is never taller than the window: the event menu stays at its
		   top, and if the list of results is too long to fit, the list (only)
		   scrolls by itself. */
		aside {
			position: sticky;
			top: 0;
			align-self: start;
			/* --room-to-window-bottom is kept up to date by the script above.
			   100dvh is only the value used before the script has run. */
			max-height: var(--room-to-window-bottom, 100dvh);
			padding: var(--space-4) 0;
			/* Cancels the padding above when the column is in its resting place. */
			margin-top: calc(-1 * var(--space-4));
		}
		.picker {
			display: flex;
			flex-direction: column;
			min-height: 0;
		}

	}
</style>
