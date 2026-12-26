<!-- The list of registrations: search, filters, and approving several at once. -->
<script lang="ts">
	import { onMount } from 'svelte';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import RegistrationTable from './components/RegistrationTable.svelte';
	import { listOf } from './registrationList.svelte.ts';
	import { CPF, ranksOf, STATE, type ManagedProgram } from './words.ts';

	let { program }: { program: ManagedProgram } = $props();
	// svelte-ignore state_referenced_locally (another program makes another screen: ManagedPage)
	const list = listOf(program.id);
	let text = $state(list.filters.text);
	let isApproving = $state(false);

	// Again each time the page opens: the record just left may have been decided.
	onMount(() => void list.load());

	const states = Object.entries(STATE).filter(([state]) => state !== 'rascunho');
	const total = $derived(list.current?.total ?? 0);
	const marked = $derived(list.markedItems);

	function search(event: SubmitEvent) {
		event.preventDefault();
		void list.filter({ text });
	}
</script>

<h1>Cadastros de voluntários</h1>

<form class="filters" onsubmit={search} role="search">
	<label class="search">
		<span>Nome, apelido ou e-mail</span>
		<span class="with-button">
			<input class="input" type="search" autocomplete="off" bind:value={text} />
			<button type="submit" class="button">Buscar</button>
		</span>
	</label>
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
</form>

<!-- Above the list, and always the same height: whatever happens to the list
     moves nothing here. -->
<div class="toolbar">
	<div class="count">
		<strong role="status">{list.current === null ? '' : total === 1 ? '1 pessoa' : `${total} pessoas`}</strong>
		{#if list.current !== null && list.current.pages > 1}
			<button type="button" class="button" disabled={list.isLoading || list.current.page === 1} onclick={() => list.load((list.current?.page ?? 2) - 1)}>Anterior</button>
			<span>Página {list.current.page} de {list.current.pages}</span>
			<button type="button" class="button" disabled={list.isLoading || list.current.page === list.current.pages} onclick={() => list.load((list.current?.page ?? 0) + 1)}>Próxima</button>
		{/if}
	</div>
	{#if program.may_approve}
		<button type="button" class="button primary" disabled={marked.length === 0 || list.isLoading} onclick={() => (isApproving = true)}>
			{marked.length < 2 ? 'Aprovar o marcado' : `Aprovar os ${marked.length} marcados`}
		</button>
	{/if}
</div>
<p class="outcome" role="status" class:error={list.error !== ''}>{list.error || list.outcome}</p>

{#if list.current === null}
	{#if list.error === ''}
		<div class="loading" role="status" aria-label="Carregando">{#each [1, 2, 3, 4] as row (row)}<span class="placeholder"></span>{/each}</div>
	{:else}
		<button type="button" class="button" onclick={() => list.load()}>Tentar de novo</button>
	{/if}
{:else if list.current.items.length === 0}
	<p>{list.filters.state === 'em_analise' ? 'Ninguém está esperando, com esses filtros.' : 'Ninguém, com esses filtros.'}</p>
{:else}
	<RegistrationTable {list} mayApprove={program.may_approve} />
{/if}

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
	.filters {
		display: grid;
		gap: var(--space-3);
	}
	.filters label {
		display: grid;
		align-content: start;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 24px;
	}
	.with-button {
		display: flex;
		gap: var(--space-2);
	}
	.with-button .button {
		flex: none;
		min-height: var(--size-touch);
	}
	@media (min-width: 600px) {
		.filters {
			grid-template-columns: repeat(4, 1fr);
		}
		.search {
			grid-column: 1 / -1;
			max-width: 520px;
		}
	}
	@media (min-width: 1100px) {
		.filters {
			grid-template-columns: 2fr repeat(4, 1fr);
		}
		.search {
			grid-column: auto;
		}
	}
	.toolbar {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
		min-height: 44px;
		margin-top: var(--space-6);
	}
	.count {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: 44px;
	}
	.outcome {
		min-height: 48px;
		padding: var(--space-3) 0;
		color: var(--ink-muted);
	}
	.outcome.error {
		color: var(--danger);
	}
	.loading {
		display: grid;
		gap: var(--space-2);
	}
	.loading .placeholder {
		height: 56px;
	}
	ul {
		margin: 0;
		padding-left: var(--space-6);
	}
</style>
