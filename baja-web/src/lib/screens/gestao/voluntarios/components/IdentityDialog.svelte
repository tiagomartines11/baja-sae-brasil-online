<!--
	HR compares a document with the record. The CPF is typed from the document
	and the server says whether it is the one on file: nobody has to see the
	number we have.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { API, type ManagedProgram, type Registration } from '../words.ts';

	let { program, record, ondone, onclose }: { program: ManagedProgram; record: Registration; ondone: () => void; onclose: () => void } = $props();
	let means = $state('');
	let cpf = $state('');
	const CHOICES = [
		['gov.br', 'Pelo gov.br'],
		['e-cpf', 'Por um arquivo assinado com e-CPF'],
		['presencial', 'Pessoalmente, com um documento com foto']
	];

	async function check() {
		if (means === '') throw new ApiError('Escolha como você conferiu.', 0, null);
		await session.send('POST', `${API}/registration/check-identity?prog=${program.id}`, { id: record.id, means, cpf });
		ondone();
	}
</script>

<ConfirmDialog title="Conferir a identidade de {record.name}" confirmLabel="Confere" confirm={check} {onclose}>
	<fieldset>
		<legend>Como você conferiu?</legend>
		{#each CHOICES as [value, label] (value)}
			<label class="choice"><input type="radio" name="means" {value} bind:group={means} /> {label}</label>
		{/each}
	</fieldset>
	<label>
		<span>CPF que está no documento</span>
		<input class="input" inputmode="numeric" autocomplete="off" bind:value={cpf} />
	</label>
	<p>Confira também o nome. Não guardamos cópia do documento.</p>
	{#if record.cpf_typed_by_others}
		<p><strong>Outra pessoa escreveu este mesmo CPF.</strong> Se você conferir aqui, ele fica com {record.name}, e pedimos à outra pessoa que escreva o dela de novo.</p>
	{/if}
</ConfirmDialog>

<style>
	fieldset {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding: 0;
		border: 0;
	}
	legend {
		margin-bottom: var(--space-1);
		padding: 0;
	}
	label:not(.choice) {
		display: grid;
		gap: var(--space-1);
	}
</style>
