<!-- Who an event is for, and changing it. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { API, AUDIENCE, type Audience, type ManagedEvent, type ManagedProgram } from '../words.ts';

	let { program, event, onchanged }: { program: ManagedProgram; event: Pick<ManagedEvent, 'id' | 'audience'>; /** Without it, only to read. */ onchanged?: () => void } = $props();
	let isOpen = $state(false);
	let chosen = $state<Audience>('todos');

	async function save() {
		if (chosen === event.audience) return;
		await session.send('POST', `${API}/event/audience?prog=${program.id}`, { event: event.id, audience: chosen });
		onchanged?.();
	}
</script>

<div class="audience">
	<h3>Para quem é</h3>
	<p>{AUDIENCE[event.audience]}</p>
	{#if onchanged !== undefined}
		<button
			type="button"
			class="button"
			onclick={() => {
				chosen = event.audience;
				isOpen = true;
			}}>Mudar para quem é</button
		>
	{/if}
</div>

{#if isOpen}
	<ConfirmDialog title="Para quem é este evento?" confirmLabel="Guardar" confirm={save} onclose={() => (isOpen = false)}>
		{#each Object.entries(AUDIENCE) as [value, label] (value)}
			<label class="choice"><input type="radio" name="audience" {value} bind:group={chosen} /> {label}</label>
		{/each}
		<p>Só essas pessoas veem o evento. Quem já se inscreveu continua inscrito, e aparece em “Fora do público”.</p>
	</ConfirmDialog>
{/if}

<style>
	h3 {
		margin-top: var(--space-4);
		font: 600 16px/24px var(--font-data);
	}
	/* Two lines, whichever it is. */
	.audience p {
		min-height: 52px;
	}
</style>
