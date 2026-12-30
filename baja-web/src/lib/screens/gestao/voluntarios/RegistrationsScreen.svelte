<!--
	The list of registrations: search, filters, and approving several at once.
	With the filter about teams, it is the list of what people answered there,
	to evaluate.
-->
<script lang="ts">
	import { onMount, tick } from 'svelte';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import CountsForAll from './components/CountsForAll.svelte';
	import EvaluateDialog from './components/EvaluateDialog.svelte';
	import FilterBar from './components/FilterBar.svelte';
	import ListToolbar from './components/ListToolbar.svelte';
	import RegistrationTable from './components/RegistrationTable.svelte';
	import RelationTable from './components/RelationTable.svelte';
	import { listOf } from './registrationList.svelte.ts';
	import { ATTENTION, CPF, ranksOf, RELATION, STATE, type ManagedProgram, type RegistrationItem } from './words.ts';

	let { program }: { program: ManagedProgram } = $props();
	// svelte-ignore state_referenced_locally (another program makes another screen: ManagedPage)
	const list = listOf(program.id);
	let isApproving = $state(false);
	/** HR of a regional confirms this too: it counts for more than their program. */
	let isClearing = $state(false);
	let evaluating = $state.raw<RegistrationItem | null>(null);
	let heading = $state<HTMLElement>();

	// Again each time the page opens: the record just left may have been decided.
	onMount(() => void list.load());

	const states = Object.entries(STATE).filter(([state]) => state !== 'rascunho');
	const marked = $derived(list.markedItems);
	const above = $derived(program.registrations_of);
	/** Whom a regional waits for is for HR above it. */
	const attention = $derived(Object.entries(ATTENTION).filter(([value]) => above === null || value !== 'rank'));

	/** The line that opened the dialog may be gone: the keyboard then goes on from the top, and the page does not scroll. */
	async function closed() {
		evaluating = null;
		await tick();
		if (document.activeElement === document.body) heading?.focus({ preventScroll: true });
	}
</script>

<h1 bind:this={heading} tabindex="-1">Cadastros de voluntários</h1>
{#if above !== null}<p class="reach">Quem se inscreveu em um evento de {program.name}, ou já trabalhou em um. O cadastro é um só para toda a {above.name}.</p>{/if}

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
	{#if program.may_prepare}
		<label>
			<span>CPF</span>
			<select class="input" value={list.filters.cpf} onchange={(event) => list.filter({ cpf: event.currentTarget.value })}>
				<option value="">Todos</option>
				{#each Object.entries(CPF) as [value, name] (value)}<option {value}>{name}</option>{/each}
			</select>
		</label>
	{/if}
	<label>
		<span>Identidade</span>
		<select class="input" value={list.filters.identity} onchange={(event) => list.filter({ identity: event.currentTarget.value })}>
			<option value="">Todas</option>
			<option value="conferida">Conferida</option>
			<option value="nao_conferida">Não conferida</option>
		</select>
	</label>
	<label>
		<span>Vínculo com equipe</span>
		<select class="input" value={list.filters.relation} onchange={(event) => list.filterRelation(event.currentTarget.value)}>
			<option value="">Todos</option>
			<option value="aguarda">Por avaliar</option>
			{#each Object.entries(RELATION) as [value, { text }] (value)}<option {value}>{text}</option>{/each}
			<option value="sem_vinculo">Disse que não tem</option>
			<option value="nenhuma">Ainda não respondeu</option>
		</select>
	</label>
	<label>
		<span>Precisa de atenção</span>
		<select class="input" value={list.filters.attention} onchange={(event) => list.filterAttention(event.currentTarget.value)}>
			<option value="">Todos</option>
			{#each attention as [value, text] (value)}<option {value}>{text}</option>{/each}
		</select>
	</label>
</FilterBar>

<ListToolbar {list} nobody={list.filters.relation === 'aguarda' ? 'Nenhuma resposta por avaliar, com esses filtros.' : list.filters.state === 'em_analise' ? 'Ninguém está esperando, com esses filtros.' : 'Ninguém, com esses filtros.'}>
	{#snippet button()}
		{#if program.may_approve && list.isAboutRelations}
			<button type="button" class="button primary approve" disabled={marked.length === 0 || list.isLoading} onclick={() => (above === null ? list.clearMarked() : (isClearing = true))}>
				{marked.length === 0 ? 'Sem impedimento' : `Sem impedimento: ${marked.length}`}
			</button>
		{:else if program.may_approve}
			<button type="button" class="button primary approve" disabled={marked.length === 0 || list.isLoading} onclick={() => (isApproving = true)}>
				{marked.length < 2 ? 'Aprovar o marcado' : `Aprovar os ${marked.length} marcados`}
			</button>
		{/if}
	{/snippet}
	{#if list.isAboutRelations}
		<RelationTable {list} mayEvaluate={program.may_approve} onevaluate={(item) => (evaluating = item)} />
	{:else}
		<RegistrationTable {list} mayApprove={program.may_approve} />
	{/if}
</ListToolbar>

{#if evaluating !== null}
	{@const { name } = evaluating}
	<EvaluateDialog
		{program}
		item={evaluating}
		ondone={async (result) => {
			if (result !== null) list.outcome = `${name}: ${RELATION[result].text}.`;
			await list.load();
		}}
		onclose={closed}
	/>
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
		<CountsForAll {program} />
		<p>Elas recebem um e-mail avisando que há novidade.</p>
	</ConfirmDialog>
{/if}
{#if isClearing}
	<ConfirmDialog title={marked.length === 1 ? `${marked[0].name}: sem impedimento?` : `Sem impedimento para ${marked.length} pessoas?`} confirmLabel="Sem impedimento" confirm={() => list.clearMarked()} onclose={() => (isClearing = false)}>
		<CountsForAll {program} />
	</ConfirmDialog>
{/if}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	h1:focus {
		outline: none;
	}
	.reach {
		margin-bottom: var(--space-4);
		color: var(--ink-muted);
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
