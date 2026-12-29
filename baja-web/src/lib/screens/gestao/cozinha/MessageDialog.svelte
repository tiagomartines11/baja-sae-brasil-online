<!--
	The kitchen's list as a text for WhatsApp. It asks for the numbers again when
	it opens: the page behind may be open since the morning, and the text says at
	what time it was copied. The text is shown first, because it is sent to
	somebody outside.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { copyText } from '#lib/components/copyText.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { API, type Kitchen, type KitchenList } from './kitchen.ts';
	import { kitchenMessage } from './kitchenMessage.ts';

	let { round, oncopied, onclose }: {
		round: Kitchen;
		oncopied: () => void;
		onclose: () => void;
	} = $props();
	const screen = loadScreen<KitchenList>(() => `${API}/list?round=${round.id}`);
	let box = $state<HTMLTextAreaElement>();
	const now = () => new Date().toISOString();

	async function copy() {
		if (box === undefined || screen.data === null) throw new ApiError('Os números ainda não chegaram.', 0, null);
		box.value = kitchenMessage(round, screen.data, now());
		if (!(await copyText(box))) throw new ApiError('O navegador não deixou copiar. O texto está selecionado: copie por ele.', 0, null);
		oncopied();
	}
</script>

<ConfirmDialog title="Copiar para o WhatsApp" confirmLabel="Copiar" confirm={copy} {onclose}>
	<div class="room">
		<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver a lista da cozinha.">
			{#snippet children(list: KitchenList)}
				<textarea class="input" readonly aria-label="Texto para o WhatsApp" bind:this={box} value={kitchenMessage(round, list, now())}></textarea>
			{/snippet}
		</LoadedPage>
	</div>
	<p>Só tem números, sem o nome de ninguém. São dados de saúde: mande só para quem prepara a comida.</p>
</ConfirmDialog>

<style>
	/* The same before and after the numbers arrive, so that the buttons stay where they are. */
	.room {
		height: 300px;
		overflow: hidden;
	}
	textarea {
		display: block;
		width: 100%;
		height: 100%;
		resize: none;
		font: inherit;
		line-height: 24px;
	}
</style>
