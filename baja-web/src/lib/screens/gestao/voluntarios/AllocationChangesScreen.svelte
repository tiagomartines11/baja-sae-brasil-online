<!--
	"Mudanças", for HR: who changed the allocation, whom, when, from where and to
	where, with the reasons. It has a page of its own, so that the board stays
	short. It never changes by itself: "Atualizar" asks again.
-->
<script lang="ts">
	import { onMount } from 'svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import type { Allocation } from './allocation.ts';
	import { changesOf, MADE_BY } from './changes.ts';
	import AllocationFrame from './components/AllocationFrame.svelte';
	import ChangesEmail from './components/ChangesEmail.svelte';
	import ChangesTable from './components/ChangesTable.svelte';
	import type { RoundHead } from './rounds.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	// svelte-ignore state_referenced_locally (another round is another page: WithRound)
	const list = changesOf(`${API}/round/allocation/changes?prog=${program.id}`, round.id);
	// Only for the count of who still has to be told, which is on every page.
	const board = loadScreen<Allocation>(() => `${API}/round/allocation?prog=${program.id}&round=${round.id}`);
	onMount(() => void list.load(1));
</script>

<AllocationFrame program={program.id} round={round.id} here="mudancas" counts={board.data}>
	<p>Cada mudança desde a publicação do resultado. Quem lidera vê as das suas atividades, sem os motivos.</p>
	<ChangesEmail query="?prog={program.id}" round={round.id}>
		<div class="tools">
			<label>
				<span>Mostrar</span>
				<select class="input" value={list.filters.made_by} onchange={(event) => list.filter({ made_by: event.currentTarget.value })}>
					<option value="">Todas</option>
					{#each Object.entries(MADE_BY) as [code, name] (code)}<option value={code}>{name}</option>{/each}
				</select>
			</label>
			<button type="button" class="button" disabled={list.isLoading} onclick={() => list.load()}>Atualizar</button>
		</div>
		<ChangesTable {list} />
	</ChangesEmail>
</AllocationFrame>

<style>
	p {
		max-width: 760px;
	}
	.tools {
		display: flex;
		flex-wrap: wrap;
		align-items: end;
		gap: var(--space-3);
		margin-top: var(--space-3);
	}
	label {
		display: grid;
		min-width: 240px;
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
