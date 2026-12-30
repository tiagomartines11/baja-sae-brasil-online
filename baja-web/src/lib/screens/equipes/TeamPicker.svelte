<!-- A window to choose which team a car is of. It only says what was chosen. -->
<script lang="ts" generics="Choice extends TeamChoice">
	import type { Snippet } from 'svelte';
	import QueueDialog from '#lib/screens/fila/components/QueueDialog.svelte';
	import { search, type TeamChoice } from './registry.ts';
	import type { Saving } from './saving.svelte.ts';

	let {
		title,
		car,
		teams,
		current,
		saving,
		onchoose,
		onclose,
		children
	}: {
		title: string;
		/** What it is called in the event; null for one not named yet. */
		car: { name: string | null; school: string | null } | null;
		teams: Choice[];
		/** The team it has now, or null. */
		current: number | null;
		saving?: Saving;
		/** Null: no team. */
		onchoose: (team: Choice | null) => void;
		onclose: () => void;
		/** Another way to answer, after the list. */
		children?: Snippet;
	} = $props();

	/** More than this and it is time to type another letter. */
	const MOST = 30;

	let typed = $state('');
	const found = $derived(search(teams, typed, (team) => team.text).filter(({ id }) => id !== current));
</script>

<QueueDialog {title} {onclose}>
	{#if car !== null}
		<p>{car.name}</p>
		<p class="help">{car.school}</p>
	{/if}
	<input type="search" aria-label="Buscar equipe" placeholder="Buscar equipe, escola ou cidade" bind:value={typed} autocomplete="off" />
	<p class="said" role="status">{saving?.said?.text ?? ''}</p>
	<ul>
		{#each found.slice(0, MOST) as team (team.id)}
			<li>
				<button type="button" disabled={saving?.isSending} onclick={() => onchoose(team)}>
					<strong>{team.name}{team.active ? '' : ' (inativa)'}</strong>
					<small>{team.school}</small>
				</button>
			</li>
		{/each}
	</ul>
	{#if found.length > MOST}<p class="help">E mais {found.length - MOST}. Digite uma parte do nome.</p>{/if}
	{#if found.length === 0}<p class="help">Nenhuma equipe com este nome.</p>{/if}
	{@render children?.()}
	<div class="end">
		{#if current !== null}
			<button type="button" class="button" disabled={saving?.isSending} onclick={() => onchoose(null)}>Deixar o carro sem equipe</button>
		{/if}
		<button type="button" class="button" onclick={onclose}>Fechar</button>
	</div>
</QueueDialog>

<style>
	p {
		overflow-wrap: anywhere;
	}
	.help {
		color: var(--ink-muted);
		font-size: 15px;
	}
	input {
		width: 100%;
		height: var(--size-touch);
		margin-top: var(--space-3);
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 500 17px/24px var(--font-data);
	}
	/* Room for the longest message, so that it does not push the teams. */
	.said {
		min-height: 96px;
		color: var(--danger);
		font: 600 15px/24px var(--font-data);
	}
	/* The same height whatever is found, so typing moves no button. */
	ul {
		height: 296px;
		margin: 0;
		padding: 0;
		overflow-y: auto;
		list-style: none;
	}
	li button {
		width: 100%;
		min-height: var(--size-touch);
		padding: var(--space-2) var(--space-3);
		border: 0;
		border-bottom: 1px solid var(--line);
		background: none;
		color: var(--ink);
		font: 500 16px/22px var(--font-data);
		text-align: left;
		cursor: pointer;
	}
	li button:hover {
		background: var(--row-hover);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
	}
	.end {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-top: var(--space-3);
	}
</style>
