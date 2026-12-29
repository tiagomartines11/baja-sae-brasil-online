<!--
	What HR decides about one or several people of a selection.

	It keeps the people as they were when it OPENED, with their marks. If a
	colleague decided about one of them meanwhile, nothing is done and the
	dialog says so.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { DECISION, type Candidate, type DecisionKind, type SelectionRun } from '../selection.ts';
	import type { SelectionList } from '../selectionList.svelte.ts';

	let { list, people, eligibility, onclose }: { list: SelectionList; people: Candidate[]; eligibility: SelectionRun['eligibility']; onclose: () => void } = $props();
	// svelte-ignore state_referenced_locally (on purpose: see above)
	const opened = people;
	const shown = opened.slice(0, 5);

	let decision = $state<DecisionKind | null>(null);
	let rule = $state('');
	let reason = $state('');

	async function send() {
		if (decision === null) throw new ApiError('Escolha uma decisão.', 0, null);
		if (decision === 'nao_elegivel' && rule === '') throw new ApiError('Escolha a regra.', 0, null);
		if (reason.trim() === '') throw new ApiError('Escreva o motivo.', 0, null);
		await list.decide(opened, decision, reason, decision === 'nao_elegivel' ? Number(rule) : null);
	}
</script>

<ConfirmDialog title={opened.length === 1 ? `Decidir sobre ${opened[0].name}` : `Decidir sobre ${opened.length} pessoas`} confirmLabel="Guardar a decisão" errorLines={4} confirm={send} {onclose}>
	{#if opened.length > 1}
		<p>{shown.map(({ name }) => name).join(', ')}{opened.length > shown.length ? ` e mais ${opened.length - shown.length}` : ''}.</p>
	{/if}
	<fieldset>
		<legend class="visually-hidden">Decisão</legend>
		{#each Object.entries(DECISION) as [kind, { text, what }] (kind)}
			{@const isPossible = kind !== 'nao_elegivel' || eligibility.length > 0}
			<label class="choice">
				<input type="radio" name="decision" value={kind} disabled={!isPossible} bind:group={decision} />
				<span><strong>{text}</strong><br />{isPossible ? what : 'Nenhuma regra desta rodada tem um texto que a pessoa possa ler.'}</span>
			</label>
		{/each}
	</fieldset>
	{#if decision === 'nao_elegivel'}
		<label class="field">
			<span>Regra: <strong>a pessoa vai ler este texto</strong></span>
			<select class="input" bind:value={rule}>
				<option value="" disabled>Escolha</option>
				{#each eligibility as { number, text } (number)}<option value={String(number)}>{text}</option>{/each}
			</select>
		</label>
	{/if}
	<label class="field">
		<span>Motivo: <strong>só o RH lê</strong></span>
		<textarea class="input" rows="2" maxlength="500" bind:value={reason}></textarea>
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
	.choice {
		display: flex;
		align-items: start;
		gap: var(--space-3);
		min-height: 44px;
		color: var(--ink-muted);
		cursor: pointer;
	}
	.choice strong {
		color: var(--ink);
	}
	.choice input {
		flex: none;
		width: 20px;
		height: 20px;
		margin: 2px 0 0;
		accent-color: var(--action);
	}
	.field {
		display: grid;
		gap: var(--space-1);
	}
</style>
