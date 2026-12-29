<!--
	The same card was saved on another device while it was being filled in here.
	The person chooses. A dialog, because the answer may take a while to come,
	and nothing on the page may move by itself.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import AnswerList from '#lib/screens/voluntarios/components/AnswerList.svelte';
	import type { CardDraft } from '../cardDraft.svelte.ts';
	import { cardRows } from '../cards.ts';

	let { draft, mineLabel, onmine, onnewer }: { draft: CardDraft; mineLabel: string; onmine: () => void; onnewer: () => void } = $props();

	/** Done once the dialog is closed, so that the keyboard first goes back to where it was. */
	let chosen: (() => void) | null = null;
	function finish() {
		const choice = chosen;
		chosen = null;
		// "Cancelar": what was typed stays, and "Salvar" asks again.
		if (choice === null) draft.newer = null;
		else choice();
	}
</script>

{#if draft.newer !== null}
	<ConfirmDialog title="Isto mudou em outro aparelho" confirmLabel={mineLabel} confirm={async () => void (chosen = onmine)} onclose={finish}>
		<p>O que está salvo agora é:</p>
		<AnswerList rows={cardRows(draft.newer)} blank="Não informado" />
		<button
			type="button"
			class="button"
			onclick={(event) => {
				chosen = onnewer;
				event.currentTarget.closest('dialog')?.close();
			}}>Ficar com o que está salvo</button
		>
	</ConfirmDialog>
{/if}
