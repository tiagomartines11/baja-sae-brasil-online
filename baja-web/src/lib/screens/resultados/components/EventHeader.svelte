<!--
	The event's name, where and when it happens, and whether it is running. At
	the top of the results and of the event's own page.
	The block is always as tall, with any event and while it loads, so the page
	under it stays where it is. For that, the name and the dates and place have
	a number of lines they never go over: a longer text is cut with "…".
-->
<script lang="ts">
	import type { EventAnswer } from '#lib/api/types.ts';
	import { eventPageAddress } from '#lib/site/navigation.ts';
	import { cleanName } from '#lib/screens/resultados/formatting.ts';
	import StatusFlag from '#lib/components/StatusFlag.svelte';

	let {
		event,
		hasFailed,
		title,
		linksToEventPage = false
	}: {
		/** Null until loaded. */
		event: EventAnswer | null;
		/** The event could not be loaded, so there is no point in showing "loading". */
		hasFailed: boolean;
		/** What the page is, for when there is no event to name. */
		title: string;
		linksToEventPage?: boolean;
	} = $props();

	const whenAndWhere = $derived(
		[event?.event.dates, event?.event.location]
			.filter((part) => part != null && part !== '')
			.map((part) => cleanName(part as string))
			.join(', ')
	);
</script>

<header>
	{#if hasFailed}
		<h1>{title}</h1>
	{:else if event === null}
		<span class="placeholder" style="width: min(420px, 90%); height: 30px; margin: 2px 0"></span>
		<span class="placeholder" style="width: min(300px, 70%); height: 16px; margin-top: 10px"></span>
	{:else}
		<h1>{cleanName(event.event.name)}</h1>
		<div class="facts">
			<!-- The flag comes first: its place then does not depend on how wide
			     the text after it is (which changes a little when the font loads). -->
			{#if event.event.test}
				<!-- In place of the other, or the block could get taller. -->
				<StatusFlag kind="warn" text={event.status.finished ? 'Evento de teste, encerrado' : 'Evento de teste'} />
			{:else if event.status.finished}
				<StatusFlag kind="done" text="Encerrado" />
			{:else}
				<StatusFlag kind="ok" text="Em andamento" />
			{/if}
			{#if linksToEventPage}<a href={eventPageAddress(event.event.id)}>Página do evento</a>{/if}
			<!-- Old events may have no recorded dates or place: show what there is. -->
			{#if whenAndWhere}<span class="when-and-where">{whenAndWhere}</span>{/if}
		</div>
	{/if}
</header>

<style>
	header {
		/* Two lines of name (68px), the space under it (8px), the flag (24px),
		   the gap (8px) and two lines of dates and place (40px). */
		min-height: 148px;
	}
	h1 {
		font: 700 30px/34px var(--font-display);
	}
	h1,
	.when-and-where {
		/* The browsers' only way to cut a text after some lines. */
		display: -webkit-box;
		-webkit-box-orient: vertical;
		-webkit-line-clamp: 2;
		line-clamp: 2;
		overflow: hidden;
	}
	.facts {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-2) var(--space-3);
		margin-top: var(--space-2);
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	.facts a {
		/* As tall as a finger needs, without taking that room in the line. */
		margin: -12px 0;
		padding: 12px 0;
		color: var(--link);
	}
	/* 960px is the design system's "desk" breakpoint (bp-desk). From there up
	   the name takes one line, and everything else shares another. */
	@media (min-width: 960px) {
		header {
			min-height: 84px;
		}
		h1 {
			font: 700 40px/44px var(--font-display);
		}
		h1,
		.when-and-where {
			-webkit-line-clamp: 1;
			line-clamp: 1;
		}
		.facts {
			flex-wrap: nowrap;
		}
		/* Only the dates and place give way when there is no room for all. */
		.facts > :global(:not(.when-and-where)) {
			flex: none;
		}
	}
</style>
