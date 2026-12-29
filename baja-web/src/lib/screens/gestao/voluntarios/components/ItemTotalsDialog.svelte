<!-- How many people gave each answer to one item, with no names: what whoever orders the shirts needs. About food it is not the caterer's list, and leads there. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { listAddress } from '#lib/screens/gestao/cozinha/addresses.ts';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { totalLines, type ItemTotals } from '../items.ts';
	import { API } from '../words.ts';
	import AnswerTotals from './AnswerTotals.svelte';

	let { program, round, item, onclose }: { program: string; round: number; item: { id: number; name: string }; onclose: () => void } = $props();
	const screen = loadScreen<ItemTotals>(() => `${API}/round/items/totals?prog=${program}&round=${round}&item=${item.id}`);
	const readsKitchen = $derived(session.mayDo('voluntario.read_kitchen') || session.mayDo('voluntario.read_sensitive'));
</script>

<ConfirmDialog title="Totais: {item.name}" cancelLabel="Fechar" errorLines={0} {onclose}>
	<!-- As tall while it loads, and a long one scrolls inside. With the keyboard too. -->
	<!-- svelte-ignore a11y_no_noninteractive_tabindex -->
	<div class="all" role="group" aria-label="Totais" tabindex="0" aria-busy={screen.data === null && screen.error === null}>
		{#if screen.error !== null}<p>{screen.error.message}</p>
		{:else if screen.data !== null}
			<ul>{#each totalLines(screen.data) as line (line)}<li>{line}.</li>{/each}</ul>
			{#if screen.data.is_for_kitchen}
				<p class="kitchen">Não use estes totais para a comida: o que poucas pessoas responderam aparece junto. O bufê precisa da
					{#if readsKitchen}<a href={listAddress(round)}>lista da cozinha</a>.{:else}lista da cozinha, que só abre para quem tem o papel “Lista da cozinha”. Peça a quem administra os papéis.{/if}
				</p>
			{/if}
			{#each screen.data.questions as question (question.code)}
				<AnswerTotals {question} />
			{:else}<p>Ninguém respondeu ainda.</p>{/each}
		{/if}
	</div>
</ConfirmDialog>

<style>
	.all {
		height: 340px;
		overflow-y: auto;
	}
	ul {
		margin: 0 0 var(--space-4);
		padding: 0;
		list-style: none;
	}
	li {
		line-height: 24px;
	}
	.kitchen a {
		color: var(--link);
	}
	.kitchen {
		margin-bottom: var(--space-4);
	}
</style>
