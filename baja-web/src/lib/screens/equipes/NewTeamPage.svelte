<!-- One more permanent team. -->
<script lang="ts">
	import type { TeamRegistry } from '#lib/api/appClient.ts';
	import { Loaded } from './loaded.svelte.ts';
	import LoadFailed from './LoadFailed.svelte';
	import { registryAddress } from './place.ts';
	import TeamEditor from './TeamEditor.svelte';

	let { program }: { program: string } = $props();
	const registry = new Loaded<TeamRegistry>(() => `/teams?prog=${program}`);
</script>

<p><a href={registryAddress(program)}>← Equipes permanentes</a></p>
{#if registry.error !== null && registry.answer === null}
	<LoadFailed title="Nova equipe" error={registry.error} onretry={() => registry.again()} />
{:else}
	<h1>Nova equipe</h1>
	{#if registry.answer === null}
		<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 600px"></span></div>
	{:else}
		<TeamEditor {program} team={null} hasCars={false} schools={registry.answer.schools} onchange={() => registry.again()} />
	{/if}
{/if}

<style>
	h1 {
		font: 700 32px/40px var(--font-display);
	}
	a {
		color: var(--link);
	}
</style>
