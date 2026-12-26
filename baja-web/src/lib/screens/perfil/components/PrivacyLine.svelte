<!-- SAE's own policy, shown before the first save. There is no other text: nobody here writes one. -->
<script lang="ts">
	import type { Profile } from '../cards.ts';

	let { privacy, action = 'salvar' }: { privacy: Profile['privacy']; /** What their button says. */ action?: string } = $props();
</script>

<p>
	Ao {action}, vale a
	{#if privacy.url === null}{privacy.title}{:else}<a href={privacy.url} target="_blank" rel="noopener noreferrer">{privacy.title}<span class="visually-hidden"> (abre em outra aba)</span></a>{/if}.
</p>

<style>
	p {
		margin-bottom: var(--space-2);
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	a {
		color: var(--link);
	}
</style>
