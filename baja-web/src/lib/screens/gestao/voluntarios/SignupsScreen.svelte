<!-- Who signed up for one event: how many per day, the list, and the spreadsheet. -->
<script lang="ts">
	import { onMount } from 'svelte';
	import type { components } from '#lib/api/app-api.d.ts';
	import { ApiError } from '#lib/api/client.ts';
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import DayTotals, { type Round } from './components/DayTotals.svelte';
	import FilterBar from './components/FilterBar.svelte';
	import ListToolbar from './components/ListToolbar.svelte';
	import SignupTable from './components/SignupTable.svelte';
	import Unpublished from './components/Unpublished.svelte';
	import { signupsOf } from './signupList.svelte.ts';
	import { API, PART_STATE, STATE, type ManagedEvent, type ManagedProgram } from './words.ts';

	let { program, event }: { program: ManagedProgram; event: ManagedEvent } = $props();
	// svelte-ignore state_referenced_locally (another event makes another screen: WithEvent)
	const list = signupsOf(program.id, event.id);
	const totals = loadScreen<{ rounds: Round[] }>(() => `${API}/event/totals?prog=${program.id}&event=${event.id}`);
	let isExporting = $state(false);
	let withContacts = $state(false);

	onMount(() => void list.load());

	const states = Object.entries(PART_STATE) as [components['schemas']['InternalState'], string][];
	/** The days of the round chosen, or of all of them, each once. */
	const daysOf = (rounds: Round[]) =>
		rounds.filter(({ code }) => list.filters.round === '' || code === list.filters.round).flatMap(({ days }) => days.map(({ day }) => day)).filter((day, index, all) => all.indexOf(day) === index).sort();

	/** Another part of the event has other days: a day that is not one of them would find nobody. */
	function chooseRound(rounds: Round[], round: string) {
		const days = rounds.find(({ code }) => code === round)?.days ?? [];
		const isStillThere = round === '' || days.some(({ day }) => day === list.filters.day);
		void list.filter({ round, day: isStillThere ? list.filters.day : '' });
	}

	/** The server makes the file; the browser saves it, as if it were a download. */
	async function download() {
		isExporting = true;
		list.outcome = '';
		list.error = '';
		try {
			const hasContacts = withContacts;
			const { file_name, content } = await list.export(hasContacts);
			const address = URL.createObjectURL(new Blob([content], { type: 'text/csv;charset=utf-8' }));
			const link = Object.assign(document.createElement('a'), { href: address, download: file_name });
			link.click();
			setTimeout(() => URL.revokeObjectURL(address), 10_000);
			list.outcome = hasContacts
				? 'Planilha pronta, com e-mails e telefones: apague depois de usar. O download foi registrado.'
				: 'Planilha pronta. Ela tem nomes de pessoas: apague depois de usar.';
		} catch (cause) {
			list.error = cause instanceof ApiError ? cause.message : 'Não foi possível fazer a planilha. Tente de novo.';
		} finally {
			isExporting = false;
		}
	}
</script>

<LoadedPage screen={totals} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children({ rounds }: { rounds: Round[] })}
		<DayTotals {rounds} />

		<h2>Quem se inscreveu</h2>
		<FilterBar text={list.filters.text} onsearch={(text) => list.filter({ text })}>
			<label>
				<span>Parte do evento</span>
				<select class="input" value={list.filters.round} onchange={(change) => chooseRound(rounds, change.currentTarget.value)}>
					<option value="">Todas</option>
					{#each rounds as { code, name } (code)}<option value={code}>{name}</option>{/each}
				</select>
			</label>
			<label>
				<span>Pode neste dia</span>
				<select class="input" value={list.filters.day} onchange={(change) => list.filter({ day: change.currentTarget.value })}>
					<option value="">Qualquer dia</option>
					{#each daysOf(rounds) as day (day)}<option value={day}>{dayLabel(day)}</option>{/each}
				</select>
			</label>
			<label>
				<span>Papel no evento</span>
				<select class="input" value={list.filters.role} onchange={(change) => list.filter({ role: change.currentTarget.value })}>
					<option value="">Todos</option>
					<option value="sem">Sem cargo</option>
					<option value="comite">Comitê</option>
					{#each program.ranks as { code, name } (code)}<option value={code}>{name}</option>{/each}
				</select>
			</label>
			<label>
				<span>Cadastro</span>
				<select class="input" value={list.filters.registration} onchange={(change) => list.filter({ registration: change.currentTarget.value })}>
					<option value="">Todos</option>
					{#each Object.entries(STATE).filter(([state]) => state !== 'rascunho') as [state, { text }] (state)}<option value={state}>{text}</option>{/each}
					<option value="sem">Sem cadastro</option>
				</select>
			</label>
			<label>
				<span>Situação</span>
				<select class="input" value={list.filters.round_state} onchange={(change) => list.filter({ round_state: change.currentTarget.value })}>
					<option value="">Todas</option>
					{#each states as [state, name] (state)}<option value={state}>{name}</option>{/each}
				</select>
			</label>
			<label>
				<span>Inscrição</span>
				<select class="input" value={list.filters.state} onchange={(change) => list.filter({ state: change.currentTarget.value })}>
					<option value="enviada">Valendo</option>
					<option value="cancelada">Cancelada</option>
					<option value="">Todas</option>
				</select>
			</label>
			{#if event.audience !== 'todos' || list.filters.out_of_audience !== ''}
				<label>
					<span>Público</span>
					<select class="input" value={list.filters.out_of_audience} onchange={(change) => list.filter({ out_of_audience: change.currentTarget.value })}>
						<option value="">Todos</option>
						<option value="sim">Fora do público do evento</option>
					</select>
				</label>
			{/if}
		</FilterBar>

		<!-- Everybody's data in one file is HR's: who only reads has the list. -->
		<ListToolbar {list} nobody="Ninguém, com esses filtros." button={program.may_prepare ? exporting : undefined}>
			<Unpublished mayPrepare={program.may_prepare} isUnpublished={list.current?.items.some(({ rounds: parts }) => parts.some((part) => part.is_unpublished)) ?? false} />
			<SignupTable {list} mayPrepare={program.may_prepare} />
		</ListToolbar>
	{/snippet}
</LoadedPage>

{#snippet exporting()}
	<div class="export">
		<label>
			<input type="checkbox" aria-describedby="contacts-note" bind:checked={withContacts} />
			Incluir e-mail e telefone
		</label>
		<span id="contacts-note">Fica registrado quem baixou.</span>
		<button type="button" class="button" disabled={isExporting || list.isLoading || (list.current?.total ?? 0) === 0} onclick={download}>Baixar a planilha</button>
	</div>
{/snippet}

<style>
	h2 {
		margin: var(--space-8) 0 var(--space-3);
		font: 600 20px/28px var(--font-data);
	}
	.export {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 0 var(--space-3);
	}
	.export label {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		min-height: 44px;
	}
	.export span {
		color: var(--ink-muted);
	}
</style>
