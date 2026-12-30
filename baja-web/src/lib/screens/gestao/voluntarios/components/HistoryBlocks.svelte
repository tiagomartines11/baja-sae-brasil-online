<!--
	What somebody did, one block for each event. HR corrects what we recorded,
	and HR of a regional only what is of its own events (may_correct); what the
	person wrote is theirs. A line less moves nothing below the list.
-->
<script lang="ts">
	import { untrack } from 'svelte';
	import { HeldHeight } from '#lib/screens/perfil/heldHeight.svelte.ts';
	import { activityName, byEvent } from '#lib/screens/perfil/history.ts';
	import { factLine, type Registration } from '../words.ts';

	type Fact = Registration['history'][number];
	let { history, oncorrect }: { history: Fact[]; /** Without it, the list is only to read. */ oncorrect?: (fact: Fact) => void } = $props();

	const box = new HeldHeight();
	$effect.pre(() => {
		void history;
		untrack(() => box.beforeChange());
	});
</script>

<div bind:this={box.element} style:min-height={box.style}>
	<!-- Other lines are another list: what is left does not slide up. -->
	{#key history.map(({ id }) => id).join()}
		{#each byEvent(history) as block (block.key)}
			<div class="event">
				<h3>{block.name}</h3>
				<ul>
					{#each block.facts as fact (fact.id)}
						<li>
							<span>{factLine(fact)}</span>
							{#if oncorrect !== undefined && fact.may_correct}<button type="button" class="as-link" onclick={() => oncorrect(fact)}>Corrigir<span class="visually-hidden"> {activityName(fact)}, em {block.name}</span></button>{/if}
						</li>
					{/each}
				</ul>
			</div>
		{:else}
			<p>Nada registrado.</p>
		{/each}
	{/key}
</div>

<style>
	.event {
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	h3 {
		font: 600 16px/24px var(--font-data);
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	/* As tall with the button as without it. */
	li {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-4);
		min-height: 44px;
	}
	button {
		flex: none;
	}
</style>
