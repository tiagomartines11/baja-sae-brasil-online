<!-- The list of registrations: search, filters, and approving several at once. -->
<script lang="ts">
	import { onMount } from 'svelte';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import FilterBar from './components/FilterBar.svelte';
	import ListToolbar from './components/ListToolbar.svelte';
	import RegistrationTable from './components/RegistrationTable.svelte';
	import { listOf } from './registrationList.svelte.ts';
	import { CPF, ranksOf, STATE, type ManagedProgram } from './words.ts';

	let { program }: { program: ManagedProgram } = $props();
	// svelte-ignore state_referenced_locally (another program makes another screen: ManagedPage)
	const list = listOf(program.id);
	let isApproving = $state(false);

	// Again each time the page opens: the record just left may have been decided.
	onMount(() => void list.load());

	const states = Object.entries(STATE).filter(([state]) => state !== 'rascunho');
	const marked = $derived(list.markedItems);
</script>

<h1>Cadastros de voluntários</h1>

<FilterBar text={list.filters.text} onsearch={(text) => list.filter({ text })}>
	<label>
		<span>Situação</span>
		<select class="input" value={list.filters.state} onchange={(event) => list.filter({ state: event.currentTarget.value })}>
			{#each states as [state, { text: name }] (state)}<option value={state}>{name}</option>{/each}
			<option value="">Todas</option>
		</select>
	</label>
	<label>
		<span>Cargo</span>
		<select class="input" value={list.filters.rank} onchange={(event) => list.filter({ rank: event.currentTarget.value })}>
			<option value="">Todos</option>
			<option value="sem">Sem cargo</option>
			{#each program.ranks as { code, name } (code)}<option value={code}>{name}</option>{/each}
		</select>
	</label>
	<label>
		<span>CPF</span>
		<select class="input" value={list.filters.cpf} onchange={(event) => list.filter({ cpf: event.currentTarget.value })}>
			<option value="">Todos</option>
			{#each Object.entries(CPF) as [value, name] (value)}<option {value}>{name}</option>{/each}
		</select>
	</label>
	<label>
		<span>Identidade</span>
		<select class="input" value={list.filters.identity} onchange={(event) => list.filter({ identity: event.currentTarget.value })}>
			<option value="">Todas</option>
			<option value="conferida">Conferida</option>
			<option value="nao_conferida">Não conferida</option>
		</select>
	</label>
</FilterBar>

<ListToolbar {list} nobody={list.filters.state === 'em_analise' ? 'Ninguém está esperando, com esses filtros.' : 'Ninguém, com esses filtros.'}>
	{#snippet button()}
		{#if program.may_approve}
			<button type="button" class="button primary approve" disabled={marked.length === 0 || list.isLoading} onclick={() => (isApproving = true)}>
				{marked.length < 2 ? 'Aprovar o marcado' : `Aprovar os ${marked.length} marcados`}
			</button>
		{/if}
	{/snippet}
	<RegistrationTable {list} mayApprove={program.may_approve} />
</ListToolbar>

{#if isApproving}
	<ConfirmDialog
		title={marked.length === 1 ? `Aprovar ${marked[0].name}?` : `Aprovar ${marked.length} cadastros?`}
		confirmLabel="Aprovar"
		confirm={() => list.approveMarked()}
		onclose={() => (isApproving = false)}
	>
		<p>Cada pessoa fica com o cargo que já tem, ou com o sugerido:</p>
		<ul>{#each ranksOf(marked) as line (line)}<li>{line}</li>{/each}</ul>
		<p>Elas recebem um e-mail avisando que há novidade.</p>
	</ConfirmDialog>
{/if}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	/* Wide enough for "Aprovar os 50 marcados": counting does not move it. */
	.approve {
		width: 220px;
	}
	ul {
		margin: 0;
		padding-left: var(--space-6);
	}
</style>
