<!-- What HR sets in a round before anything else. Before a change is saved, the page says what else it changes. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import DefaultDays from './components/DefaultDays.svelte';
	import LinkEventButton from './components/LinkEventButton.svelte';
	import { changeLine, counted, effectsOf, hoursLine, type RoundHead, type RoundSettings } from './rounds.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const address = $derived(`${API}/round/settings?prog=${program.id}&round=${round.id}`);
	const screen = loadScreen<RoundSettings>(() => address);

	async function linked() {
		screen.data = await session.get<RoundSettings>(address);
		outcome = 'Salvo.';
	}

	let editing = $state<'hours' | 'limit' | 'approvals' | null>(null);
	let from = $state('');
	let to = $state('');
	let number = $state<number | null>(null);
	let outcome = $state('');

	function open(what: 'hours' | 'limit' | 'approvals', now: RoundSettings) {
		from = now.hours?.from ?? '';
		to = now.hours?.to ?? '';
		number = what === 'limit' ? now.limit : now.approvals;
		outcome = '';
		editing = what;
	}

	async function save() {
		const now = screen.data;
		if (now === null || editing === null) return;
		if (editing === 'hours' && (from === '' || to === '')) throw new ApiError('Informe as duas horas.', 0, null);
		if (editing !== 'hours' && !Number.isInteger(number)) throw new ApiError('Escreva um número inteiro.', 0, null);
		const answer = await session.send<RoundSettings>('POST', `${API}/round/${editing}?prog=${program.id}`, {
			round: round.id, seen: now[editing], [editing]: editing === 'hours' ? { from, to } : number
		});
		const out = answer.people_out ?? 0;
		outcome = out === 0 ? 'Salvo.' : `Salvo. ${out === 1 ? '1 pessoa já contada na demanda não pode' : `${out} pessoas já contadas na demanda não podem`} trabalhar em todas as novas horas.`;
		screen.data = answer;
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children(now: RoundSettings)}
		<!-- Always there, so that a message moves nothing. -->
		<p class="outcome" role="status">{outcome}</p>
		<div class="settings">
			<section>
				<h2>Evento no site</h2>
				<p class="value">{now.linked_event === null ? 'Ainda não escolhido' : (now.linked_event_name ?? now.linked_event)}</p>
				<p class="muted">De que evento são as provas, os dias e os resultados desta rodada.</p>
				{#if now.published_at === null}
					<LinkEventButton program={program.id} round={round.id} label={now.linked_event === null ? 'Escolher o evento' : 'Trocar o evento'} onlinked={linked} />
				{/if}
			</section>
			{#if now.kind === 'presenca'}
				<section>
					<h2>Horas de um dia normal</h2>
					<p class="value">{now.hours === null ? 'Ainda não informadas' : `Das ${now.hours.from} às ${now.hours.to}`}</p>
					<p class="muted">Valem para as linhas da demanda sem horas próprias: {counted(now.lines_with_normal_hours, 'linha', 'linhas')}.</p>
					{#if now.may_change}<button type="button" class="button" onclick={() => open('hours', now)}>Mudar as horas</button>{/if}
				</section>
			{/if}
			<section>
				<h2>Limite de pessoas</h2>
				<p class="value">{now.limit === null ? 'Ainda não informado' : counted(now.limit, 'pessoa', 'pessoas')}</p>
				<p class="muted">Quantas a rodada recebe. A reserva para novatos é uma parte deste número.</p>
				{#if now.may_change}<button type="button" class="button" onclick={() => open('limit', now)}>Mudar o limite</button>{/if}
			</section>
			<section>
				<h2>Aprovações</h2>
				<p class="value">{counted(now.approvals, 'pessoa', 'pessoas')}</p>
				<p class="muted">Quantas pessoas diferentes precisam aprovar a seleção.</p>
				{#if now.may_change_approvals}<button type="button" class="button" onclick={() => open('approvals', now)}>Mudar as aprovações</button>{/if}
			</section>
		</div>
		{#if now.default_days.length > 0}
			<DefaultDays
				program={program.id}
				settings={now}
				onsaved={(answer) => {
					screen.data = answer;
					outcome = 'Salvo.';
				}}
			/>
		{/if}
		{#if !now.may_change}<p class="muted">O resultado já foi publicado. Agora só o RH de voluntários pode mudar estes ajustes.</p>{/if}

		<h2>O que já mudou</h2>
		{#if now.changes.length === 0}
			<p class="muted">Nada ainda.</p>
		{:else}
			<ul>
				{#each now.changes as change, index (now.changes.length - index)}
					<li>{changeLine(change)}<span class="muted">{momentLabel(change.at)}{#if change.by !== null}, por {change.by}{/if}</span></li>
				{/each}
			</ul>
		{/if}
	{/snippet}
</LoadedPage>

{#if editing !== null && screen.data !== null}
	{@const now = screen.data}
	<ConfirmDialog
		title={editing === 'hours' ? 'Horas de um dia normal' : editing === 'limit' ? 'Limite de pessoas' : 'Aprovações'}
		confirmLabel="Salvar"
		confirm={save}
		onclose={() => (editing = null)}
	>
		{#if editing === 'hours'}
			<div class="pair">
				<label><span>Começa às</span><input class="input" type="time" bind:value={from} /></label>
				<label><span>Termina às</span><input class="input" type="time" bind:value={to} /></label>
			</div>
		{:else}
			<label>
				<span>{editing === 'limit' ? 'Quantas pessoas a rodada recebe' : 'Quantas pessoas precisam aprovar'}</span>
				<input class="input" type="number" inputmode="numeric" min="1" bind:value={number} />
			</label>
		{/if}
		{#if editing !== 'approvals'}
			{#each effectsOf(now, editing) as effect (effect)}<p>{effect}</p>{/each}
			{#if editing === 'hours' && now.hours !== null}<p class="muted">Agora: {hoursLine(now.hours)}.</p>{/if}
		{/if}
	</ConfirmDialog>
{/if}

<style>
	.outcome {
		min-height: 48px;
		color: var(--ok);
		font: 600 16px/24px var(--font-data);
	}
	.settings {
		display: grid;
		gap: var(--space-6);
		margin-bottom: var(--space-8);
	}
	@media (min-width: 800px) {
		.settings {
			grid-template-columns: repeat(3, 1fr);
		}
	}
	h2 {
		font: 600 18px/28px var(--font-data);
	}
	.value {
		font: 600 22px/32px var(--font-data);
	}
	.muted {
		color: var(--ink-muted);
	}
	button {
		margin-top: var(--space-3);
	}
	label {
		display: grid;
		gap: var(--space-1);
	}
	.pair {
		display: grid;
		grid-template-columns: 1fr 1fr;
		gap: var(--space-3);
	}
	ul {
		max-width: 760px;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: grid;
		padding: var(--space-2) 0;
		border-bottom: 1px solid var(--line);
	}
</style>
