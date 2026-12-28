<!--
	"Não posso em algum dia": which days, and why if they want to say. They keep
	their place. What was typed belongs to the page: closing does not lose it.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { titleOf } from '../activities.ts';

	let { days, chosen = $bindable(), comment = $bindable(), send, onclose }: {
		/** The ones with something to do. Empty for reports, which have no day. */
		days: string[];
		chosen: string[];
		comment: string;
		/** Throws when it was not done. */
		send: () => Promise<void>;
		onclose: () => void;
	} = $props();

	async function confirm() {
		if (days.length > 0 && chosen.length === 0) throw new ApiError('Marque em quais dias não dá para ir.', 0, null);
		await send();
	}
</script>

<ConfirmDialog title={days.length > 0 ? 'Em quais dias você não pode?' : 'Não vai conseguir fazer?'} confirmLabel="Avisar o RH" {confirm} {onclose}>
	<p>A sua vaga continua sua. O RH lê e escreve para você.</p>
	{#if days.length > 0}
		<fieldset>
			<legend class="visually-hidden">Dias em que você não pode</legend>
			{#each days as day (day)}
				<label class="choice"><input type="checkbox" value={day} bind:group={chosen} /><span>{titleOf(day)}</span></label>
			{/each}
		</fieldset>
	{/if}
	<label class="field">
		<span>Quer explicar? (opcional)</span>
		<textarea class="input" rows="3" maxlength="500" bind:value={comment}></textarea>
	</label>
</ConfirmDialog>

<style>
	fieldset {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding: 0;
		border: 0;
	}
	.field {
		display: grid;
		gap: var(--space-1);
	}
</style>
