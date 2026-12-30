<!--
	Which permanent team a car is of: a line that says it, and the window to
	choose. Who manages the program can create one more right there.
-->
<script lang="ts">
	import type { EventCars } from '#lib/api/appClient.ts';
	import TeamPicker from '#lib/screens/equipes/TeamPicker.svelte';
	import { teamChoices, type CarForm } from './cars.ts';
	import NewTeam from './NewTeam.svelte';

	let {
		page,
		form,
		title,
		wrong,
		onchoose,
		oncreate
	}: {
		page: EventCars;
		form: CarForm;
		/** Of the window. */
		title: string;
		wrong?: string;
		onchoose: (team: number | null) => void;
		/** A team was created: load the list again, and then choose it. */
		oncreate: (team: number) => void;
	} = $props();

	let open = $state<'list' | 'new' | null>(null);
	const choices = $derived(teamChoices(page.teams));
	const team = $derived(choices.find(({ id }) => id === form.team_id) ?? null);
</script>

<div class="team">
	<p class="label">Equipe permanente</p>
	<p class="name">{team?.name ?? 'Sem equipe'}</p>
	<p class="help" class:wrong={wrong !== undefined}>{wrong ?? team?.school ?? 'O carro pode ficar sem equipe.'}</p>
	<button type="button" class="button" onclick={() => (open = 'list')}>{team === null ? 'Escolher a equipe' : 'Mudar a equipe'}</button>
</div>

{#if open === 'list'}
	<TeamPicker
		{title}
		car={form.name === '' ? null : form}
		teams={choices}
		current={form.team_id}
		onchoose={(chosen) => {
			open = null;
			onchoose(chosen?.id ?? null);
		}}
		onclose={() => (open = null)}
	>
		{#if page.can_create_teams}
			<button type="button" class="button" onclick={() => (open = 'new')}>Criar uma equipe nova</button>
		{:else}
			<p class="help">A equipe não está na lista? Deixe o carro sem equipe. Quem cuida do programa cria a equipe e liga o carro depois.</p>
		{/if}
	</TeamPicker>
{:else if open === 'new'}
	<NewTeam
		program={page.program.id}
		name={form.name}
		oncreate={(created) => {
			open = null;
			oncreate(created);
		}}
		onclose={() => (open = null)}
	/>
{/if}

<style>
	.team {
		margin-top: var(--space-3);
	}
	.label {
		font: 600 15px/20px var(--font-data);
	}
	.name {
		font: 600 20px/28px var(--font-data);
		overflow-wrap: anywhere;
	}
	.help {
		min-height: 20px;
		margin-bottom: var(--space-2);
		color: var(--ink-muted);
		font: 500 14px/20px var(--font-data);
	}
	.help.wrong {
		color: var(--danger);
		font-weight: 600;
	}
</style>
