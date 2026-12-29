<!-- What changes from one list of links to another. -->
<script lang="ts">
	import { linkChanges } from './linkChanges.ts';
	import type { StoredLink } from './linksApi.ts';

	let { before, after }: { before: StoredLink[]; after: StoredLink[] } = $props();
	const changes = $derived(linkChanges(before, after));
</script>

{#if changes.length === 0}
	<p>Nada mudou nos links.</p>
{:else}
	<ul>
		{#each changes as change, place (place)}<li>{change}</li>{/each}
	</ul>
{/if}

<style>
	ul {
		margin: var(--space-1) 0 0;
		padding-left: var(--space-6);
	}
	li {
		margin-top: var(--space-1);
		overflow-wrap: anywhere;
	}
</style>
