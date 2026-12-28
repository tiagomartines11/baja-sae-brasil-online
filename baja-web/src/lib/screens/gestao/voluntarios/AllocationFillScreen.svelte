<!--
	"Preencher lugares": two ways to place several people at once. HR ticks, and
	nothing happens before that.

	  - the system suggests people for the empty places of the demand
	  - on each day, whoever has nothing goes to the default activity of the day

	Nobody is told by the first one. "Avisos" does that.
-->
<script lang="ts">
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import type { components } from '#lib/api/app-api.d.ts';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { whichDay, type Allocation, type Counts } from './allocation.ts';
	import type { Start } from './components/ChangeDialog.svelte';
	import DayButtons from './components/DayButtons.svelte';
	import WithBoard from './components/WithBoard.svelte';
	import { roundAddress, type RoundHead } from './rounds.ts';
	import { API, type ManagedProgram } from './words.ts';

	type Suggestions = components['schemas']['AllocationSuggestions'];
	type Left = components['schemas']['WhoIsLeft'];
	type Accepted = components['schemas']['AllocationAccepted'];

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const query = $derived(`prog=${program.id}&round=${round.id}`);
	const suggested = loadScreen<Suggestions>(() => `${API}/round/allocation/suggestions?${query}`);

	let view = $state<'empty' | 'left'>('empty');

	// ---- The empty places ----------------------------------------------------
	const keyOf = ({ person, line }: { person: number; line: number }) => `${person} ${line}`;
	let chosen = $state<string[]>([]);
	let isBusy = $state(false);
	let outcome = $state('');
	/** The ones HR accepted on this visit, and what became of them. They stay in the list, where they were. */
	let done = $state<Record<string, string>>({});
	const PLACED = 'Colocada. Ainda não foi avisada.';

	async function accept(count: (counts: Counts) => void) {
		const wanted = (suggested.data?.suggestions ?? []).filter((one) => chosen.includes(keyOf(one)));
		isBusy = true;
		try {
			const answer = await session.send<Accepted>('POST', `${API}/round/allocation/accept?prog=${program.id}`, { round: round.id, chosen: wanted.map(({ person, line }) => ({ person, line })) });
			for (const one of wanted) done[keyOf(one)] = answer.refused.find(({ person, line }) => person === one.person && line === one.line)?.why ?? PLACED;
			outcome = answer.placed === 1 ? '1 pessoa colocada. Ela ainda não foi avisada.' : `${answer.placed} pessoas colocadas. Elas ainda não foram avisadas.`;
			chosen = [];
			count(answer);
		} catch (cause) {
			outcome = cause instanceof ApiError ? cause.message : 'Não deu certo. Veja o quadro antes de tentar de novo.';
		} finally {
			isBusy = false;
		}
	}

	// ---- Whoever is left, on one day -----------------------------------------
	let pressed = $state<string | null>(null);
	let left = $state.raw<Left | null>(null);
	let leftError = $state('');
	let going = $state<number[]>([]);
	async function showLeft(day: string) {
		[pressed, left, leftError, going] = [day, null, '', []];
		try {
			const answer = await session.get<Left>(`${API}/round/allocation/left?${query}&day=${day}`);
			if (pressed === day) left = answer;
		} catch (cause) {
			if (pressed === day) leftError = cause instanceof ApiError ? cause.message : 'Não foi possível abrir. Tente de novo.';
		}
	}
	const times = (count: number) => (count === 0 ? 'nunca fez' : count === 1 ? 'já fez 1 vez' : `já fez ${count} vezes`);
</script>

<WithBoard program={program.id} round={round.id} here="preencher" onchanged={() => ([pressed, left] = [null, null])}>
	{#snippet children(board: Allocation, open: (start: Start) => void, count: (counts: Counts) => void)}
		{#if board.days.length > 0}
			<div class="views" role="group" aria-label="O que preencher">
				<button type="button" class="button" aria-pressed={view === 'empty'} onclick={() => (view = 'empty')}>Lugares vazios</button>
				<button type="button" class="button" aria-pressed={view === 'left'} onclick={() => (view = 'left')}>Quem está sem nada</button>
			</div>
		{/if}
		{#if view === 'empty'}{@render empty(count)}{:else}{@render withoutAnything(board, open)}{/if}
	{/snippet}
</WithBoard>

{#snippet empty(count: (counts: Counts) => void)}
	<section>
		<h2>Sugestões para os lugares vazios</h2>
		<LoadedPage screen={suggested} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
			{#snippet children({ suggestions }: Suggestions)}
				{@const open = suggestions.filter((one) => done[keyOf(one)] === undefined)}
				{#if suggestions.length === 0}
					<p>Nenhuma sugestão agora: ou não falta ninguém, ou ninguém livre combina com o que falta.</p>
				{:else}
					<div class="bar">
						<label class="choice"><input type="checkbox" disabled={open.length === 0} checked={open.length > 0 && chosen.length === open.length} onchange={(event) => (chosen = event.currentTarget.checked ? open.map(keyOf) : [])} />Marcar todas ({open.length})</label>
						<button type="button" class="button primary" disabled={isBusy || chosen.length === 0} onclick={() => accept(count)}>Colocar {chosen.length === 1 ? '1 pessoa' : `${chosen.length} pessoas`}</button>
					</div>
					<p class="outcome" role="status">{isBusy ? 'Colocando…' : outcome}</p>
					<ul>
						{#each suggestions as one (keyOf(one))}
							{@const result = done[keyOf(one)]}
							<li><label class="choice"><input type="checkbox" value={keyOf(one)} disabled={result !== undefined} bind:group={chosen} /><span><b>{one.name}</b>{whichDay(one.day)}: {one.activities.join(' ou ')}<small class:warning={result !== undefined && result !== PLACED}>{result ?? `${times(one.experience)}${one.preference === null ? '' : ` · ${one.preference}ª preferência`}`}</small></span></label></li>
						{/each}
					</ul>
				{/if}
			{/snippet}
		</LoadedPage>
	</section>
{/snippet}

{#snippet withoutAnything(board: Allocation, open: (start: Start) => void)}
	<section>
		<h2>Quem está sem nada no dia</h2>
		<p>Escolha o dia para ver quem iria para o lugar padrão.</p>
		<DayButtons days={board.days.map((value) => ({ value, name: whichDay(value), text: value === board.now.day ? 'hoje' : '' }))} chosen={pressed} onchoose={(day) => void showLeft(day)} />
		{#if leftError !== ''}
			<p>{leftError} O lugar padrão de cada dia é escolhido em <a href={roundAddress(program.id, round.id, 'ajustes')}>Ajustes</a>.</p>
		{:else if left !== null && pressed !== null}
			{@const day = pressed}
			{@const everybody = left.fit.map(({ person }) => person)}
			<h3>{left.activity}{left.room === null ? '' : left.room === 1 ? ': cabe mais 1 pessoa' : `: cabem mais ${left.room} pessoas`}</h3>
			{#if everybody.length > 0}
				<div class="bar">
					<label class="choice"><input type="checkbox" checked={going.length === everybody.length} onchange={(event) => (going = event.currentTarget.checked ? everybody : [])} />Marcar todas ({everybody.length})</label>
					<button type="button" class="button primary" disabled={going.length === 0} onclick={() => open({ change: { kind: 'left', day, people: going } })}>Ver o que muda</button>
				</div>
			{/if}
			<ul>
				{#each left.fit as one (one.person)}<li><label class="choice"><input type="checkbox" value={one.person} bind:group={going} /><PersonPhoto code={one.photo} name={one.name} pixels={32} /><span><b>{one.name}</b>{one.role ?? 'Sem cargo'}</span></label></li>{:else}<li>Ninguém está sem lugar neste dia.</li>{/each}
			</ul>
			{#if left.do_not_fit.length > 0}
				<h3>Não vão, e por quê</h3>
				<ul>{#each left.do_not_fit as one (one.person)}<li><b>{one.name}</b>{one.reasons.join(' ')}</li>{/each}</ul>
			{/if}
			{#if left.cannot_come > 0}<p>{left.cannot_come === 1 ? 'Mais 1 pessoa não pode vir neste dia.' : `Mais ${left.cannot_come} pessoas não podem vir neste dia.`}</p>{/if}
		{/if}
	</section>
{/snippet}

<style>
	section {
		max-width: 760px;
	}
	h2 {
		margin-bottom: var(--space-2);
		font: 600 20px/28px var(--font-data);
	}
	h3 {
		margin: var(--space-4) 0 var(--space-2);
		font: 600 17px/24px var(--font-data);
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		margin-bottom: var(--space-2);
	}
	b {
		display: block;
		font: 600 16px/22px var(--font-data);
	}
	/* The number in it changes: the button does not. */
	.bar .button {
		min-width: 184px;
	}
	.bar {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-2);
	}
	.outcome {
		min-height: 48px;
		padding-top: var(--space-2);
		color: var(--ok);
	}
	small.warning {
		color: var(--warn);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 15px;
	}
	.views {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-bottom: var(--space-4);
	}
	.views button[aria-pressed='true'] {
		border-color: var(--action);
		background: var(--action-soft);
	}
	a {
		color: var(--link);
	}
</style>
