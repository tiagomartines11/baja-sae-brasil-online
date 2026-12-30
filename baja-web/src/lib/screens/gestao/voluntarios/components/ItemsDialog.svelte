<!-- Every item of one person, done or not: to look at them, or to take back a tick. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import type { PersonItems as Items } from '../items.ts';
	import { API } from '../words.ts';
	import PersonItems from './PersonItems.svelte';

	let { program, mayPrepare, round, person, onclose }: { program: string; /** False: only to read. */ mayPrepare: boolean; round: number; person: { id: number; name: string }; onclose: () => void } = $props();
	const screen = loadScreen<Items>(() => `${API}/round/items/person?prog=${program}&round=${round}&person=${person.id}`);
</script>

<ConfirmDialog title="Pendências de {person.name}" cancelLabel="Fechar" errorLines={0} {onclose}>
	<!-- As tall while it loads, and a long one scrolls inside. -->
	<div class="all" aria-busy={screen.data === null && screen.error === null}>
		{#if screen.error !== null}<p>{screen.error.message}</p>
		{:else if screen.data !== null}
			{#if screen.data.items.length === 0}<p>Nada: só pedimos algo a quem tem lugar, depois da publicação.</p>
			{:else}<PersonItems {program} {round} person={person.id} name={person.name} items={screen.data.items} onchanged={mayPrepare ? (items) => (screen.data = { items }) : undefined} />{/if}
		{/if}
	</div>
</ConfirmDialog>

<style>
	.all {
		height: 340px;
		overflow-y: auto;
	}
</style>
