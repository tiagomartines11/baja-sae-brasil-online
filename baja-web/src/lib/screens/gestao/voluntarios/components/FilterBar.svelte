<!-- The search by name and, beside it, the filters of a list (children: a <label> each). -->
<script lang="ts">
	import type { Snippet } from 'svelte';

	let { text, onsearch, children }: { text: string; onsearch: (text: string) => void; children: Snippet } = $props();
	// svelte-ignore state_referenced_locally (what the list was searched with when the page opened)
	let typed = $state(text);

	function search(event: SubmitEvent) {
		event.preventDefault();
		onsearch(typed);
	}
</script>

<form class="filters" onsubmit={search} role="search">
	<label class="search">
		<span>Nome, apelido ou e-mail</span>
		<span class="with-button">
			<input class="input" type="search" autocomplete="off" bind:value={typed} />
			<button type="submit" class="button">Buscar</button>
		</span>
	</label>
	{@render children()}
</form>

<style>
	.filters {
		display: grid;
		gap: var(--space-3);
	}
	.filters :global(label) {
		display: grid;
		align-content: start;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 24px;
	}
	.with-button {
		display: flex;
		gap: var(--space-2);
	}
	.with-button .button {
		flex: none;
		min-height: var(--size-touch);
	}
	@media (min-width: 600px) {
		.filters {
			grid-template-columns: repeat(4, 1fr);
		}
		.search {
			grid-column: span 2;
		}
	}
	@media (min-width: 1100px) {
		.filters {
			grid-template-columns: repeat(6, 1fr);
		}
	}
</style>
