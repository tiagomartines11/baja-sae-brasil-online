<!-- "Grupos de WhatsApp", among HR's pages of the allocation. Who leads an activity has the same inside "Atividades que lidero" (LedRounds.svelte). -->
<script lang="ts">
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import type { Allocation } from './allocation.ts';
	import AllocationFrame from './components/AllocationFrame.svelte';
	import GuidanceScreen from './GuidanceScreen.svelte';
	import type { RoundHead } from './rounds.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	// Only for the count of who still has to be told, which is on every page.
	const board = loadScreen<Allocation>(() => `${API}/round/allocation?prog=${program.id}&round=${round.id}`);
</script>

<AllocationFrame program={program.id} round={round.id} here="grupos" counts={board.data}><GuidanceScreen program={program.id} round={round.id} /></AllocationFrame>
