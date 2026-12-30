<!--
	What HR decides about one answer on teams. None of the three results is
	chosen beforehand, and the text is there whole.

	Like DecisionDialog, it sends what was on the screen when it OPENED: if the
	person answered something else, or a colleague evaluated it, nothing is
	saved and the message says so.
-->
<script lang="ts">
	import { onMount } from 'svelte';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { teamsAnswer } from '#lib/screens/perfil/cards.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import CountsForAll from './CountsForAll.svelte';
	import { API, RELATION, tookItBack, type ManagedProgram, type RegistrationItem, type RelationResult } from '../words.ts';

	let {
		program,
		item,
		ondone,
		onclose
	}: {
		program: ManagedProgram;
		item: Pick<RegistrationItem, 'id' | 'name' | 'relation'>;
		/** What the page shows is old: load it again. With the result, when it was this dialog. */
		ondone: (result: RelationResult | null) => void | Promise<void>;
		onclose: () => void;
	} = $props();

	// svelte-ignore state_referenced_locally (on purpose: see above)
	const opened = { id: item.id, name: item.name, relation: item.relation };
	const seen = opened.relation?.result ?? null;
	let result = $state<RelationResult | ''>('');
	let reason = $state('');
	let teams = $state('');
	let activities = $state<number[]>([]);
	/** Null while they load. */
	let choices = $state.raw<{ id: number; name: string; level: number }[] | null>(null);
	let choicesError = $state('');

	const EXPLAINED: Record<RelationResult, string> = {
		sem_impedimento: 'Pode atuar em tudo',
		restrito: 'Pode atuar, menos com certas equipes ou atividades',
		nao_elegivel: 'Não pode ser selecionada enquanto o vínculo existir'
	};
	/** "No impediment" of an answer nobody had decided about speaks for itself. */
	const needsReason = $derived(!(result === 'sem_impedimento' && (seen === null || seen === result)));

	onMount(async () => {
		try {
			choices = (await session.get<{ activities: NonNullable<typeof choices> }>(`${API}/relations/activities?prog=${program.id}`)).activities;
		} catch {
			choicesError = 'Não foi possível carregar as atividades. Feche e abra de novo.';
		}
	});

	async function send() {
		if (result === '') throw new ApiError('Escolha um dos três resultados.', 0, null);
		const restriction = result === 'restrito' ? { teams: teams.split('\n').map((team) => team.trim()).filter((team) => team !== ''), activities } : {};
		try {
			await session.send('POST', `${API}/registration/evaluate-relation?prog=${program.id}`, { id: opened.id, relation: opened.relation?.id, seen, result, reason, ...restriction });
		} catch (cause) {
			if (cause instanceof ApiError && cause.code === 'out_of_date') void ondone(null);
			throw cause;
		}
		await ondone(result);
	}
</script>

<ConfirmDialog title="Avaliar o vínculo de {opened.name}" confirmLabel="Guardar a avaliação" confirm={send} {onclose}>
	<blockquote>{opened.relation === null ? '' : teamsAnswer(opened.relation)}</blockquote>
	{#if opened.relation !== null && tookItBack(opened.relation) !== null}<p>{tookItBack(opened.relation)}</p>{/if}
	<fieldset>
		<legend>Resultado</legend>
		{#each Object.entries(RELATION) as [value, { text }] (value)}
			<label class="choice">
				<input type="radio" name="result" {value} bind:group={result} />
				<span>{text}<small>{EXPLAINED[value as RelationResult]}</small></span>
			</label>
		{/each}
	</fieldset>
	{#if result === 'restrito'}
		<label>
			<span>Equipes, uma por linha</span>
			<textarea class="input" rows="2" bind:value={teams}></textarea>
		</label>
		<fieldset>
			<legend>Atividades em que não pode atuar</legend>
			<!-- Always the same height, also while they load. -->
			<div class="activities">
				{#each choices ?? [] as { id, name, level } (id)}
					<label class="activity" style:padding-left="{level * 24}px"><input type="checkbox" value={id} bind:group={activities} /> {name}</label>
				{:else}
					<p>{choicesError || (choices === null ? 'Carregando…' : 'Este programa não tem atividades cadastradas.')}</p>
				{/each}
			</div>
			<p class="hint">Cada uma inclui as que estão abaixo dela.</p>
		</fieldset>
	{/if}
	<CountsForAll {program} />
	<label>
		<span>{needsReason ? 'Motivo' : 'Motivo (opcional)'}: <strong>só o RH lê</strong></span>
		<textarea class="input" rows="2" maxlength="1000" bind:value={reason}></textarea>
	</label>
</ConfirmDialog>

<style>
	blockquote {
		max-height: 168px;
		margin: 0;
		padding: var(--space-2) var(--space-4);
		overflow: auto;
		border-left: 3px solid var(--line-strong);
		background: var(--surface-sunken);
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	fieldset {
		display: grid;
		gap: var(--space-2);
		min-width: 0;
		margin: 0;
		padding: 0;
		border: 0;
	}
	legend {
		margin-bottom: var(--space-1);
		padding: 0;
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	label:not(.choice, .activity) {
		display: grid;
		gap: var(--space-1);
	}
	.activities {
		height: 180px;
		padding: 0 var(--space-3);
		overflow: auto;
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
	}
	.activity {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		min-height: 44px;
	}
	.activity input {
		flex: none;
		width: 20px;
		height: 20px;
		margin: 0;
		accent-color: var(--action);
	}
	.hint {
		color: var(--ink-muted);
		font-size: 14px;
	}
</style>
