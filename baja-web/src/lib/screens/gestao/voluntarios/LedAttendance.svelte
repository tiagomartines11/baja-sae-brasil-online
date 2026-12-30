<!-- For who leads an activity: who came to work in it. -->
<script lang="ts">
	import { onMount } from 'svelte';
	import { longDayLabel } from '#lib/screens/voluntarios/dates.ts';
	import { AttendanceBoard } from './attendanceBoard.svelte.ts';
	import AttendanceBar from './components/AttendanceBar.svelte';
	import AttendanceList from './components/AttendanceList.svelte';

	let { round, until }: { round: number; /** Null for who is also of HR. */ until: string | null } = $props();
	// svelte-ignore state_referenced_locally (another round is another component)
	const board = new AttendanceBoard(round, true);
	onMount(() => void board.open(null));
</script>

{#if until !== null}<p class="muted">Você pode marcar e corrigir até {longDayLabel(until)}. Depois, quem corrige é o RH.</p>{/if}
<AttendanceList {board} />
<AttendanceBar {board} />

<style>
	.muted {
		color: var(--ink-muted);
	}
</style>
