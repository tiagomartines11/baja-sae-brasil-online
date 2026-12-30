<!-- The pairs of records that may be the same person, waiting for somebody to look. -->
<script lang="ts">
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { API, pairAddress, signsLine, type ManagedProgram } from './words.ts';

	let { program }: { program: ManagedProgram } = $props();
	type Answer = { pairs: { id: number; names: string[]; signs: string[]; waiting_since: string | null }[]; hidden: number };
	const screen = loadScreen<Answer>(() => `${API}/duplicates?prog=${program.id}`);
</script>

<h1>Cadastros que podem ser da mesma pessoa</h1>
<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children({ pairs, hidden }: Answer)}
		{#if pairs.length === 0}
			<p>Nenhum para conferir.</p>
		{:else}
			<ul>
				{#each pairs as { id, names, signs, waiting_since } (id)}
					<li><a href={pairAddress(program.id, id)}>{names.join(' e ')}</a><span>{signsLine(signs)}</span>{#if waiting_since !== null}<strong>Esperando a pessoa confirmar, desde {momentLabel(waiting_since)}</strong>{/if}</li>
				{/each}
			</ul>
		{/if}
		{#if hidden > 0}
			<p class="muted">{hidden === 1 ? 'Há mais um, com' : `Há mais ${hidden}, com`} {program.registrations_of === null ? 'alguém de um programa que não é seu. Quem cuida de todos os programas decide.' : `alguém que não é deste regional. Quem decide é o RH da ${program.registrations_of.name}.`}</p>
		{/if}
	{/snippet}
</LoadedPage>

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	ul {
		margin: 0 0 var(--space-6);
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 0 var(--space-4);
		padding: var(--space-2) 0;
		border-bottom: 1px solid var(--line);
	}
	a {
		display: inline-flex;
		align-items: center;
		min-height: var(--size-touch);
		color: var(--link);
		font: 600 16px/24px var(--font-data);
	}
	strong {
		font-weight: 600;
	}
	span,
	.muted {
		color: var(--ink-muted);
	}
</style>
