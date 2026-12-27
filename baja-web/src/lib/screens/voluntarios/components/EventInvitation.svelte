<!--
	An event whose sign-up is open: what it has, when, and until when to sign
	up. Each has its own button, for whoever may use it.
-->
<script lang="ts">
	import { dayRange, momentLabel } from '../dates.ts';
	import { signupPath, type EventStep, type OpenEvent } from '../nextStep.ts';

	let { event, step = null }: { event: OpenEvent; /** Null: a visitor, or somebody who has to register first. */ step?: EventStep | null } = $props();
</script>

<article>
	<h3>{event.name}</h3>
	{#if event.audience !== null}<p class="audience">{event.audience}</p>{/if}
	{#if event.closes_at !== null}<p class="until">Inscrições até {momentLabel(event.closes_at)}</p>{/if}
	<ul>
		{#each event.parts as part (part.code)}
			<li>
				<strong>{part.name}</strong>
				<span>{dayRange(part.first_day, part.last_day)}{part.on_site ? '' : ', de casa'}</span>
			</li>
		{/each}
	</ul>
	{#if step !== null}
		{#if step.note !== null}<p class="note">{step.note}</p>{/if}
		<a class="button primary" href={signupPath(event.code)} aria-label="{step.label}: {event.name}">{step.label}</a>
	{/if}
</article>

<style>
	article {
		padding: var(--space-4);
		border: 1px solid var(--line);
		border-left: 4px solid var(--action);
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	h3 {
		margin: 0;
		font: 700 22px/28px var(--font-display);
	}
	.audience {
		font: 600 16px/24px var(--font-data);
	}
	.until {
		color: var(--ink-muted);
	}
	ul {
		display: grid;
		gap: var(--space-2);
		margin: var(--space-3) 0 0;
		padding: 0;
		list-style: none;
	}
	.note {
		margin-top: var(--space-3);
	}
	.button {
		width: 100%;
		min-height: 52px;
		margin-top: var(--space-3);
	}
	li {
		display: grid;
	}
	li strong {
		font: 600 16px/22px var(--font-data);
	}
	li span {
		color: var(--ink-muted);
	}
	@media (min-width: 600px) {
		.button {
			width: auto;
		}
	}
</style>
