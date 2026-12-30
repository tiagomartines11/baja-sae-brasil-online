<!--
	The public page of an event: where its results are, what the organisers put
	there (the regulation, the bulletins...), its queues and the official clock.

	  /evento?evt=26BR    one event
	  /evento             the site's default event

	docs/evento.md explains what comes from where.
-->
<script lang="ts">
	import { site } from '#site';
	import { untrack } from 'svelte';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import EventLinkSections from '#lib/eventLinks/EventLinkSections.svelte';
	import EventHeader from '#lib/screens/resultados/components/EventHeader.svelte';
	import EventPicker from '#lib/screens/resultados/components/EventPicker.svelte';
	import { fetchQueueList } from '#lib/api/client.ts';
	import type { ListedQueue } from '#lib/api/types.ts';
	import EventQueues from './EventQueues.svelte';
	import { EventScreen } from '#lib/screens/resultados/eventScreen.svelte.ts';
	import { buildEventsMenu } from '#lib/screens/resultados/eventsMenu.ts';
	import { eventResultsAddress, siteLinks } from '#lib/site/navigation.ts';

	const screen = new EventScreen();
	/** The event's queues as they came with the page. "undefined" until they do, null when they did not. */
	let queues = $state.raw<ListedQueue[] | null | undefined>(undefined);
	const eventId = $derived(screen.eventIdFor(browser ? page.url.searchParams.get('evt') : null));
	const hasNoEvents = $derived(eventId === null && screen.eventList !== null);
	const years = $derived(screen.eventList ? buildEventsMenu(screen.eventList, site.regionalStages) : null);
	/** Menu links that are not for who is at an event: this page itself, and the teams of every year. */
	const notDuringTheEvent = ['/evento', '/equipes'];
	const pages = $derived(siteLinks(site.menuLinks, browser ? window.location : null).filter((link) => !notDuringTheEvent.includes(link.address)));

	$effect(() => {
		const cancel = new AbortController();
		untrack(() => screen.loadEventList(cancel.signal));
		return () => cancel.abort();
	});
	$effect(() => {
		const asked = eventId;
		if (asked === null) return;
		const cancel = new AbortController();
		untrack(() => {
			queues = undefined;
			void screen.loadEvent(asked, cancel.signal);
			// The rest of the page does not wait long for them.
			fetchQueueList(asked, AbortSignal.any([cancel.signal, AbortSignal.timeout(5000)]))
				.then((answer) => (queues = answer.queues))
				.catch(() => {
					if (!cancel.signal.aborted) queues = null;
				});
		});
		return () => cancel.abort();
	});
</script>

<svelte:head><title>Evento - {site.name}</title></svelte:head>

<EventHeader event={screen.event} hasFailed={hasNoEvents || screen.eventError !== null} title="Evento" />

<div class="page">
	<EventPicker {years} selectedEventId={eventId} />

	<!-- Everything under here comes at once, so nothing is pushed down. -->
	{#if screen.eventError}
		<div class="problem">
			<Notice kind={screen.eventError.kind} title={screen.eventError.title}>
				{screen.eventError.text}
				{#each screen.eventError.links as link (link.address)}<a class="elsewhere" href={link.address} rel="external">{link.label}</a>{/each}
			</Notice>
		</div>
	{:else if hasNoEvents}
		<div class="problem"><Notice title="Ainda não há eventos aqui">A página de cada evento aparece quando ele for publicado.</Notice></div>
	{:else if screen.event === null || queues === undefined}
		<div class="loading" role="status" aria-label="Carregando">
			<span class="placeholder" style="height: 48px"></span>
			<span class="placeholder" style="height: 200px"></span>
		</div>
	{:else}
		<p class="results"><a class="button primary" href={eventResultsAddress(screen.event.event.id)}>Ver os resultados</a></p>
		<EventQueues eventId={screen.event.event.id} first={queues} />
		<EventLinkSections links={screen.event.links ?? []} />
		<nav aria-label="Durante o evento">
			{#each pages as link (link.label)}
				<a class="button" href={link.address} rel={link.isAnotherSite ? 'external' : undefined}>{link.label}</a>
			{/each}
		</nav>
	{/if}
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin-top: var(--space-4);
	}
	.problem,
	.results,
	.loading {
		margin-top: var(--space-6);
	}
	.results .button {
		min-height: 48px;
		width: 100%;
	}
	nav {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
		margin-top: var(--space-8);
	}
	nav .button {
		flex: 1 1 200px;
	}
	.loading {
		display: grid;
		gap: var(--space-6);
	}
	.elsewhere {
		margin-right: var(--space-3);
		color: var(--link);
	}
</style>
