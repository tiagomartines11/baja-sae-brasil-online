<!-- /gestao/cozinha/nomes?rodada=12: what the kitchen calls each text. For who may read people's restrictions. -->
<script lang="ts">
	import type { Kitchen } from '#lib/screens/gestao/cozinha/kitchen.ts';
	import KitchenPage from '#lib/screens/gestao/cozinha/KitchenPage.svelte';
	import NamesScreen from '#lib/screens/gestao/cozinha/NamesScreen.svelte';
</script>

<KitchenPage title="Nomes para a cozinha" needsNaming>
	{#snippet children(round: Kitchen)}<NamesScreen {round} />{/snippet}
</KitchenPage>
