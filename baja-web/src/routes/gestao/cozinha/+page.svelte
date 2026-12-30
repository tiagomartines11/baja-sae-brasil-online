<!-- /gestao/cozinha?rodada=12: what the caterer cooks. For who has the kitchen's role, which is not HR's. -->
<script lang="ts">
	import type { Kitchen } from '#lib/screens/gestao/cozinha/kitchen.ts';
	import KitchenPage from '#lib/screens/gestao/cozinha/KitchenPage.svelte';
	import KitchenScreen from '#lib/screens/gestao/cozinha/KitchenScreen.svelte';
</script>

<KitchenPage title="Lista da cozinha">
	{#snippet children(round: Kitchen)}<KitchenScreen {round} />{/snippet}
</KitchenPage>
