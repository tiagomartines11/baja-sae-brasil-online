<!-- What the kitchen calls one text: names in use, a new one, or both. "Camarão e amendoim" is two. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import type { KitchenText } from './kitchen.ts';

	let { person, text, known, save, onclose }: {
		person: string;
		text: KitchenText;
		/** To choose from. */
		known: string[];
		/** Throws when it was not done. */
		save: (names: string[]) => Promise<void>;
		onclose: () => void;
	} = $props();

	// A suggestion is never ticked here: whoever opened this may want another.
	// svelte-ignore state_referenced_locally (one dialog for each text)
	let chosen = $state<string[]>([...text.names]);
	let other = $state('');
	const names = $derived([...chosen, ...(other.trim() === '' ? [] : [other.trim()])]);
</script>

<ConfirmDialog title="Como a cozinha deve ler?" confirmLabel={names.length === 0 && text.names.length > 0 ? 'Deixar sem nome' : 'Guardar'} confirm={() => save(names)} {onclose}>
	<p>{person} escreveu:</p>
	<blockquote>{text.text}</blockquote>
	{#if known.length > 0}
		<fieldset>
			<legend>Nomes em uso. Marque um ou mais.</legend>
			{#each known as name (name)}<label class="choice"><input type="checkbox" value={name} bind:group={chosen} /><span>{name}</span></label>{/each}
		</fieldset>
	{/if}
	<label class="field">
		<span>Outro nome</span>
		<input class="input" maxlength="60" autocomplete="off" bind:value={other} />
	</label>
</ConfirmDialog>

<style>
	blockquote {
		margin: 0;
		padding-left: var(--space-3);
		border-left: 3px solid var(--line-strong);
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	fieldset {
		display: grid;
		gap: var(--space-2);
		max-height: 264px;
		margin: 0;
		padding: 0;
		border: 0;
		overflow-y: auto;
	}
	.choice span {
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.field {
		display: grid;
		gap: var(--space-1);
	}
</style>
