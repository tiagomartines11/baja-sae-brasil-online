<!-- Everything a line may say: several activities one after the other, its own hours, who may be on it, a note. And what already happened to it. -->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { dayLabel, momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { changeLines, dataOf, dataOfRole, roleChoices, roleOf, type Demand, type DemandChanges, type DemandLine, type Role } from '../demand.ts';
	import type { DemandBoard } from '../demandBoard.svelte.ts';
	import { hoursLine } from '../rounds.ts';
	import { API } from '../words.ts';

	let { demand, board, day: opened, line, query, onclose }: { demand: Demand; board: DemandBoard; day: string | null; line: DemandLine | null; query: string; onclose: () => void } = $props();

	// svelte-ignore state_referenced_locally (on purpose: what was on the screen when it opened)
	const before = line === null ? null : dataOf(line);
	let activities = $state<number[]>(before?.activities ?? []);
	let people = $state<number | null>(before?.people ?? null);
	// svelte-ignore state_referenced_locally
	let day = $state(before?.day ?? opened);
	let hasHours = $state((before?.hours ?? null) !== null);
	let from = $state(before?.hours?.from ?? '');
	let to = $state(before?.hours?.to ?? '');
	let role = $state<Role>(before === null ? null : roleOf(before));
	/** A line is for one rank, unless somebody says otherwise. */
	let rankOnly = $state(before === null || before.rank === null || before.rank_only);
	let credential = $state<number | null>(before?.credential ?? null);
	let note = $state(before?.note ?? '');

	let next = $state<number | null>(null);
	const nameOf = (id: number) => demand.activities.find((one) => one.id === id)?.name ?? '';
	function addActivity() {
		if (next !== null && !activities.includes(next)) activities = [...activities, next];
		next = null;
	}

	let changes = $state.raw<DemandChanges['changes'] | null>(null);
	let changesFailed = $state(false);
	async function loadChanges() {
		if (line === null || changes !== null) return;
		changesFailed = false;
		try {
			changes = (await session.get<DemandChanges>(`${API}/round/demand/changes${query}&round=${demand.id}&line=${line.id}`)).changes;
		} catch {
			changesFailed = true;
		}
	}

	async function send() {
		if (activities.length === 0) throw new ApiError('Escolha pelo menos uma atividade.', 0, null);
		if (!Number.isInteger(people)) throw new ApiError('Escreva quantas pessoas.', 0, null);
		if (hasHours && (from === '' || to === '')) throw new ApiError('Informe as duas horas, ou desmarque as horas próprias.', 0, null);
		await board.save(line, { activities, people: people ?? 0, day, hours: hasHours ? { from, to } : null, ...dataOfRole(role, rankOnly), credential, note: note.trim() === '' ? null : note.trim() });
	}
</script>

<ConfirmDialog title={line === null ? 'Nova linha' : 'Editar a linha'} confirmLabel="Salvar" confirm={send} {onclose}>
	<div class="field" role="group" aria-label="Atividades">
		<span>Atividades, na ordem em que as mesmas pessoas fazem</span>
		<ol>
			{#each activities as id (id)}
				<li>{nameOf(id)}<button type="button" class="as-link" onclick={() => (activities = activities.filter((one) => one !== id))}>Tirar<span class="visually-hidden"> {nameOf(id)}</span></button></li>
			{/each}
		</ol>
		<select class="input" aria-label="Acrescentar uma atividade" bind:value={next} onchange={addActivity}>
			<option value={null}>{activities.length === 0 ? 'Escolha' : 'E depois…'}</option>
			{#each demand.activities as { id, name, level, may_use } (id)}<option value={id} disabled={!may_use || activities.includes(id)}>{'\u00a0\u00a0\u00a0'.repeat(level)}{name}</option>{/each}
		</select>
	</div>
	<div class="pair">
		<label><span>Pessoas</span><input class="input" type="number" inputmode="numeric" min="1" max="1000" bind:value={people} /></label>
		{#if demand.days.length > 0}
			<label><span>Dia</span><select class="input" bind:value={day}>{#each demand.days as one (one)}<option value={one}>{dayLabel(one)}</option>{/each}</select></label>
		{/if}
	</div>
	{#if demand.days.length > 0}
		<label class="choice"><input type="checkbox" bind:checked={hasHours} /> <span>Horas próprias<small>{demand.hours === null ? 'O dia normal ainda não tem horas' : `O dia normal é ${hoursLine(demand.hours)}`}</small></span></label>
		{#if hasHours}
			<div class="pair">
				<label><span>Começa às</span><input class="input" type="time" bind:value={from} /></label>
				<label><span>Termina às</span><input class="input" type="time" bind:value={to} /></label>
			</div>
		{/if}
	{/if}
	<label>
		<span>Cargo</span>
		<select class="input" bind:value={role}>{#each roleChoices(demand) as { value, name } (value)}<option {value}>{name}</option>{/each}</select>
	</label>
	<label class="choice"><input type="checkbox" disabled={typeof role !== 'number'} bind:checked={() => typeof role === 'number' && rankOnly, (only) => (rankOnly = only)} /> <span>Só este cargo, e não os acima{#if demand.committee_name !== null}<small>Quem é do Comitê no evento também fica de fora</small>{/if}</span></label>
	{#if demand.credentials.length > 0}
		<label>
			<span>Credencial</span>
			<select class="input" bind:value={credential}><option value={null}>Nenhuma</option>{#each demand.credentials as { id, name } (id)}<option value={id}>{name}</option>{/each}</select>
		</label>
	{/if}
	<label><span>Nota</span><input class="input" type="text" maxlength="200" bind:value={note} /></label>
	{#if line !== null}
		<details ontoggle={(event) => event.currentTarget.open && loadChanges()}>
			<summary>O que já mudou</summary>
			<!-- As tall before the answer as after it. -->
			<div class="changes">
				{#if changesFailed}
					<p>Não foi possível carregar. Feche e abra de novo.</p>
				{:else if changes === null}
					<p>Carregando…</p>
				{:else}
					<ul>
						{#each changes as change, index (index)}
							<li>{#each changeLines(change) as what (what)}<span>{what}</span>{/each}<small>{momentLabel(change.at)}{#if change.by !== null}, por {change.by}{/if}</small></li>
						{/each}
					</ul>
				{/if}
			</div>
		</details>
	{/if}
</ConfirmDialog>

<style>
	.field,
	label:not(.choice) {
		display: grid;
		gap: var(--space-1);
		min-width: 0;
	}
	ol,
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	ol li {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
		min-height: 44px;
		font-weight: 600;
	}
	.pair {
		display: grid;
		grid-template-columns: 1fr 1fr;
		gap: var(--space-3);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	summary {
		padding: 10px 0;
		cursor: pointer;
	}
	.changes {
		height: 168px;
		overflow-y: auto;
		padding: var(--space-2);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	.changes li {
		display: grid;
		padding: var(--space-1) 0;
		overflow-wrap: anywhere;
	}
</style>
