<!-- On every page that changes an event, after it ends: nothing here can be saved, and who can reopen it. -->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import Notice from './Notice.svelte';

	let { children }: { /** What can still be done here, if anything. */ children?: Snippet } = $props();
</script>

<Notice kind="warn" title="Este evento terminou: nada mais pode ser alterado nele">
	{@render children?.()}
	Para corrigir alguma coisa, peça a quem administra o evento para reabri-lo.
</Notice>
