<!--
	The queues of an event that matter now (queues.ts), each leading to its page.

	While the page is on the screen it asks again once a minute. It only asks
	when the event has queues: most of the year no event does.
-->
<script lang="ts">
	import { site } from '#site';
	import { onMount, untrack } from 'svelte';
	import { fetchQueueList } from '#lib/api/client.ts';
	import type { ListedQueue } from '#lib/api/types.ts';
	import { clockTime, openingText } from '#lib/screens/fila/texts.ts';
	import { lineText, queuesToShow } from './queues.ts';

	const EVERY_MS = 60_000;

	let { eventId, first }: { eventId: string; /** What came with the page. Null when it did not come. */ first: ListedQueue[] | null } = $props();

	let all = $state.raw(untrack(() => first));
	let shown = $state.raw(untrack(() => queuesToShow(first ?? [])));
	let seenAt = $state(Date.now());
	let hasFailed = $state(untrack(() => first === null));

	onMount(() => {
		if (all?.length === 0 || all?.[0]?.event.finished) return;
		const cancel = new AbortController();
		let askedAt = Date.now();
		let isAsking = false;

		async function ask() {
			if (isAsking || document.hidden || Date.now() - askedAt < EVERY_MS) return;
			isAsking = true;
			askedAt = Date.now();
			try {
				const { queues } = await fetchQueueList(eventId, AbortSignal.any([cancel.signal, AbortSignal.timeout(20_000)]));
				if (cancel.signal.aborted) return;
				all = queues;
				shown = queuesToShow(queues, shown.map(({ id }) => id));
				seenAt = Date.now();
				hasFailed = false;
			} catch {
				hasFailed = true;
			} finally {
				isAsking = false;
			}
		}
		// Every few seconds it looks whether the minute is over, so that a
		// phone that was in a pocket asks soon after it comes out.
		const timer = setInterval(ask, 5000);
		document.addEventListener('visibilitychange', ask, { signal: cancel.signal });
		return () => {
			cancel.abort();
			clearInterval(timer);
		};
	});
</script>

{#if shown.length > 0 || (hasFailed && all === null)}
	<section>
		<h2>Filas</h2>
		{#if shown.length > 0}
			<ul>
				{#each shown as queue (queue.id)}
					{@const line = lineText(queue)}
					<li>
						<a href="{site.queuePath}?evt={queue.event.id}&fila={queue.id}" rel={site.queuePath.startsWith('/ir/') ? 'external' : undefined}>
							<strong>{queue.name}</strong>
							<span class="about"><span class:open={queue.open}>{openingText(queue, seenAt)}</span>{line === null ? '' : ` · ${line}`}</span>
						</a>
					</li>
				{/each}
			</ul>
		{/if}
		<!-- Its height is always there, so that nothing moves when it is filled. -->
		<p class="note" role="status">{hasFailed ? (all === null ? 'Não foi possível carregar as filas.' : `Sem sinal. Como estava às ${clockTime(seenAt)}.`) : ''}</p>
	</section>
{/if}

<style>
	section {
		margin-top: var(--space-6);
	}
	h2 {
		margin-bottom: var(--space-2);
		font: 600 22px/28px var(--font-data);
	}
	ul {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding: 0;
		list-style: none;
	}
	a {
		display: grid;
		min-height: 64px;
		padding: var(--space-2) var(--space-4);
		align-content: center;
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		text-decoration: none;
	}
	a:hover {
		border-color: var(--action);
	}
	strong {
		font: 600 17px/24px var(--font-data);
		overflow-wrap: anywhere;
	}
	.about,
	.note {
		color: var(--ink-muted);
		font: 500 14px/20px var(--font-data);
	}
	.note {
		min-height: 20px;
		margin-top: var(--space-1);
	}
	.open {
		color: var(--ok);
	}
</style>
