<!-- /voluntarios/lideranca: how many people my activity needs, for who leads one. -->
<script lang="ts">
	import LedRounds from '#lib/screens/gestao/voluntarios/LedRounds.svelte';
</script>

<svelte:head><title>Atividades que lidero - Baja SAE BRASIL</title></svelte:head>

<div class="page">
	<h1>Atividades que lidero</h1>
	<LedRounds />
</div>

<style>
	.page {
		max-width: var(--size-content);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
</style>
