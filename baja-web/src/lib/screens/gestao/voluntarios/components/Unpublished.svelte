<!--
	Above a result that nobody was told about yet, for SAE's staff (BAJAAPP-155).
	They read it as HR does, and have the person's phone beside it. HR knows.
-->
<script lang="ts">
	import Notice from '#lib/components/Notice.svelte';

	let { mayPrepare, isUnpublished }: { mayPrepare: boolean; isUnpublished: boolean } = $props();
</script>

{#if !mayPrepare && isUnpublished}
	<div><Notice kind="warn" title="Este resultado ainda não foi publicado. Não avise ninguém." /></div>
{/if}

<style>
	div {
		margin: var(--space-2) 0 var(--space-4);
	}
</style>
