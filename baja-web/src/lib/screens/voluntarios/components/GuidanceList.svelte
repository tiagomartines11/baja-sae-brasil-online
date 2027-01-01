<!-- The WhatsApp groups and the "recados" for who works in each activity. Each one once, with its days. -->
<script lang="ts">
	import { namesOf, type Guidance } from '../activities.ts';
	import { dayLabel } from '../dates.ts';

	let { guidance }: { guidance: Guidance[] } = $props();
</script>

<ul>
	{#each guidance as { activities, whatsapp, note, days }, index (index)}
		<li>
			<strong>{namesOf(activities)}</strong>
			{#if days.length > 0}<span class="days">{namesOf(days.map(dayLabel))}</span>{/if}
			{#if note !== null}<p>Recado: {note}</p>{/if}
			<!-- noreferrer: WhatsApp does not learn from which page they came. -->
			{#if whatsapp !== null}<a class="button" href={whatsapp} target="_blank" rel="noopener noreferrer">Entrar no grupo de WhatsApp<span class="visually-hidden">: {namesOf(activities)} (abre em outra aba)</span></a>{/if}
		</li>
	{/each}
</ul>

<style>
	ul {
		display: grid;
		gap: var(--space-4);
		margin: 0;
		padding: 0;
		list-style: none;
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	.days {
		color: var(--ink-muted);
		font-size: 15px;
	}
	p {
		white-space: pre-line;
		overflow-wrap: anywhere;
	}
	.button {
		margin-top: var(--space-2);
	}
</style>
