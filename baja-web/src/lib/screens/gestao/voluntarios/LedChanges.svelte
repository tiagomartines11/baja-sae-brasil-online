<!-- "Mudanças", for who leads an activity: what changed in theirs, whoever changed it. Never why. -->
<script lang="ts">
	import { onMount } from 'svelte';
	import { changesOf } from './changes.ts';
	import ChangesEmail from './components/ChangesEmail.svelte';
	import ChangesTable from './components/ChangesTable.svelte';
	import { demandQuery } from './demandBoard.svelte.ts';
	import { API } from './words.ts';

	let { program, round, activity }: { program: string; round: number; activity: number } = $props();
	// svelte-ignore state_referenced_locally (another event is another list)
	const list = changesOf(`${API}/round/led/changes${demandQuery(program, activity)}`, round);
	onMount(() => void list.load(1));
</script>

<p>As mudanças nas suas atividades, desde que o RH avisou as pessoas pela primeira vez.</p>
<ChangesEmail query={demandQuery(program, activity)} {round}>
	<button type="button" class="button" disabled={list.isLoading} onclick={() => list.load()}>Atualizar</button>
	<ChangesTable {list} />
</ChangesEmail>
