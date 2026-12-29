<!--
	"Quem faz o quê": one day at a time, each place with its people. Everything
	is in one answer, so another day or a search asks the server for nothing. HR
	uses this standing, on a phone, with a bad signal.
-->
<script lang="ts">
	import { activitiesOf, asksFor, dayOf, dayState, fullness, hasProblem, hoursOf, isCalled, linesOf, openingDay, whichDay, type Allocation } from './allocation.ts';
	import type { Start } from './components/ChangeDialog.svelte';
	import DayButtons from './components/DayButtons.svelte';
	import WithBoard from './components/WithBoard.svelte';
	import type { RoundHead } from './rounds.ts';
	import type { ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	/** The day HR pressed. Until then, the one the board opens on. */
	let pressed = $state<string | null>(null);
	let text = $state('');
	let onlyProblems = $state(false);
</script>

<WithBoard program={program.id} mayPrepare={program.may_prepare} round={round.id} here="">
	{#snippet tools(board: Allocation, refresh: () => Promise<void>)}
		{#if board.days.length > 0}
			<DayButtons days={board.days.map((value) => ({ value, name: `${whichDay(value)}${value === board.now.day ? ' · hoje' : ''}`, text: dayState(board, value) }))} chosen={pressed ?? openingDay(board)} onchoose={(value) => (pressed = value)} />
		{/if}
		<div class="tools">
			<label><span>Buscar pessoa</span><input class="input" type="search" maxlength="100" bind:value={text} /></label>
			<button type="button" class="button" aria-pressed={onlyProblems} onclick={() => (onlyProblems = !onlyProblems)}>Só com problema</button>
			<button type="button" class="button" onclick={refresh}>Atualizar</button>
		</div>
	{/snippet}
	{#snippet children(board: Allocation, open: (start: Start) => void)}
		{@const day = pressed ?? openingDay(board)}
		{@const lines = linesOf(board, day)}
		{@const shown = onlyProblems ? lines.filter(hasProblem) : lines}
		{@const found = text.trim() === '' ? null : board.people.filter((person) => isCalled(person, text))}
		{@const people = new Map(board.people.map((person) => [person.id, person]))}
		{#if found !== null}
			<h2>{found.length === 1 ? '1 pessoa' : `${found.length} pessoas`} com este nome</h2>
			<ul class="people">
				{#each found as person (person.id)}<li><button type="button" class="name" onclick={() => open({ person, day })}><strong>{person.name}</strong><span>{dayOf(board, person, day).text}</span></button></li>{/each}
			</ul>
		{:else}
			{#each shown as line (line.id)}
				<section class="line" class:standard={line.kind === 'default'}>
					{#if line.kind === 'default'}<p class="about">Lugar padrão do dia, para quem não tem outro</p>{/if}
					<h2><span>{activitiesOf(line)}{#if hoursOf(line) !== ''}<small>{hoursOf(line)}</small>{/if}</span><span class="full" class:missing={line.missing > 0}>{fullness(line)}</span></h2>
					{#if asksFor(line) !== '' || line.note !== null}<p class="about">{[asksFor(line), line.note ?? ''].filter((part) => part !== '').join('. ')}</p>{/if}
					<ul class="people">
						{#each line.placed as placed (placed.person)}
							{@const person = people.get(placed.person)}
							{#if person !== undefined}
								<li>
									<button type="button" class="name" onclick={() => open({ person, day })}><strong>{person.name}</strong><span>{person.role ?? 'Sem cargo'}{placed.since === null ? '' : `, desde ${placed.since}`}</span></button>
									{#if person.included?.must_complete}<p class="warning">⚠ entrou sem inscrição, e falta completar o cadastro</p>{/if}
								{#each placed.warnings as warning (warning)}<p class="warning">⚠ {warning}</p>{/each}
								</li>
							{/if}
						{/each}
					</ul>
					{#if program.may_prepare && line.kind !== 'extra' && !line.is_closed}
						<button type="button" class="button add" onclick={() => open({ line })}>+ Colocar alguém{line.missing === 0 ? '' : line.missing === 1 ? ' (falta 1)' : ` (faltam ${line.missing})`}<span class="visually-hidden"> em {activitiesOf(line)}{hoursOf(line) === '' ? '' : `, ${hoursOf(line)}`}</span></button>
					{/if}
				</section>
			{:else}
				<p>{onlyProblems ? 'Nenhum problema neste dia.' : 'A demanda não pede ninguém neste dia.'}</p>
			{/each}
		{/if}
	{/snippet}
</WithBoard>

<style>
	.tools {
		display: grid;
		grid-template-columns: 1fr 1fr;
		align-items: end;
		gap: var(--space-2);
		max-width: 760px;
	}
	label {
		display: grid;
		grid-column: 1 / -1;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 24px;
	}
	@media (min-width: 600px) {
		.tools {
			grid-template-columns: 1fr auto auto;
		}
		label {
			grid-column: auto;
		}
	}
	.tools .button[aria-pressed='true'] {
		border-color: var(--action);
		background: var(--action-soft);
	}
	.line {
		max-width: 760px;
		padding: var(--space-3) 0 var(--space-6);
		border-top: 1px solid var(--line-strong);
	}
	.standard {
		margin-top: var(--space-6);
		border-top: 4px double var(--line-strong);
	}
	h2 {
		display: flex;
		align-items: baseline;
		justify-content: space-between;
		gap: var(--space-4);
		font: 600 18px/28px var(--font-data);
	}
	h2 small {
		margin-left: var(--space-2);
		color: var(--ink-muted);
		font-size: 16px;
		font-weight: 400;
	}
	.full {
		flex: none;
		font-variant-numeric: tabular-nums;
		color: var(--ink-muted);
	}
	.missing {
		color: var(--warn);
	}
	.about {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.people {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.name {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-4);
		width: 100%;
		min-height: var(--size-touch);
		padding: var(--space-1) var(--space-2);
		border: 0;
		border-bottom: 1px solid var(--line);
		background: none;
		color: var(--ink);
		font: 400 15px/22px var(--font-body);
		text-align: left;
		cursor: pointer;
		overflow-wrap: anywhere;
	}
	.name:hover {
		background: var(--action-soft);
	}
	.name strong {
		font: 600 16px/22px var(--font-data);
	}
	.name span {
		flex: none;
		max-width: 45%;
		color: var(--ink-muted);
		text-align: right;
	}
	.warning {
		padding: 0 var(--space-2) var(--space-1);
		color: var(--warn);
		font-size: 15px;
	}
	.add {
		margin-top: var(--space-2);
	}
</style>
