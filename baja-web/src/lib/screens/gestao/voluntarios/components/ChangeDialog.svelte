<!--
	Everything HR does with one person or one place, in a window that always has
	the same size (the whole screen, on a phone). Only what is inside changes, so
	that no button ever moves under a finger.

	    somebody ─ Mudar de lugar ─ where? ─────────────┐
	             ─ Trocar com alguém ─ with whom? ──────┤   until   what
	             ─ Substituir ─ who? ─ where do they go?┼─ when? ─ changes ─ saved
	             ─ Tirar ─ where do they go? ───────────┤
	    a place  ─ Colocar alguém ─ who? ───────────────┘

	Nothing is saved before the last step: allocationChange.svelte.ts. The board
	behind shows the change when the window closes.
-->
<script lang="ts" module>
	import type { AllocatedPerson, Allocation, AllocationChange, AllocationLine } from '../allocation.ts';

	export type Start = { person: AllocatedPerson; day: string | null } | { line: AllocationLine } | { change: AllocationChange };
</script>

<script lang="ts">
	import { tick, untrack } from 'svelte';
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import type { components } from '#lib/api/app-api.d.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { activitiesOf, dayOf, fewNames, firstName, lineOf, linesOf, placeName, whichDay, WHO_TELLS, type AllocationTarget } from '../allocation.ts';
	import { Change } from '../allocationChange.svelte.ts';
	import { API } from '../words.ts';
	import ChangeReview from './ChangeReview.svelte';
	import PeoplePicker, { type Group } from './PeoplePicker.svelte';
	import PersonHistory from './PersonHistory.svelte';
	import PlacePicker from './PlacePicker.svelte';

	let { program, round, board, start, onclose }: {
		program: string;
		round: number;
		board: Allocation;
		/** Somebody HR pressed, a place that needs people, or a change that is already chosen. */
		start: Start;
		/** @param saved the board after a change, or null: nothing was saved. @param isOld somebody else changed it: look again */
		onclose: (saved: Allocation | null, outcome: string, isOld: boolean) => void;
	} = $props();

	type Step = 'person' | 'where' | 'swap' | 'replace' | 'place' | 'leaves' | 'history' | 'chosen';
	// svelte-ignore state_referenced_locally (what was pressed, while the window is open)
	const opened = start;
	const person = 'person' in opened ? opened.person : null;
	let day = $state('person' in opened ? opened.day : 'line' in opened ? opened.line.day : null);
	/** The steps so far. The last one is on the screen. */
	let steps = $state.raw<Step[]>(['person' in opened ? 'person' : 'line' in opened ? 'place' : 'chosen']);
	/** Who takes the place, in a replacement. */
	let enters = $state.raw<AllocatedPerson | null>(null);
	const step = $derived(steps[steps.length - 1]);
	const line = $derived('line' in opened ? opened.line : person === null ? undefined : lineOf(board, person.id, day));
	const name = $derived(person === null ? '' : firstName(person.name));

	const change = new Change((path, body) => session.send('POST', `${API}/round/allocation/${path}?prog=${program}`, { round, ...body }));
	const isChoosing = $derived(change.step === 'choosing');
	const standard = $derived(linesOf(board, day).find(({ kind, is_closed }) => kind === 'default' && !is_closed));

	// ---- Who could go ---------------------------------------------------------
	type Who = components['schemas']['WhoCouldGo']['people'];
	let who = $state.raw<Who | null>(null);
	async function loadWho(place: AllocationLine) {
		who = null;
		change.error = '';
		try {
			who = (await session.send<{ people: Who }>('POST', `${API}/round/allocation/who?prog=${program}`, { round, line: place.id })).people;
		} catch (cause) {
			change.error = cause instanceof ApiError ? cause.message : 'Não foi possível abrir a lista. Tente de novo.';
		}
	}
	const byId = $derived(new Map(board.people.map((one) => [one.id, one])));
	const times = (count: number) => (count === 0 ? 'nunca fez' : count === 1 ? 'fez 1 vez' : `fez ${count} vezes`);
	const daysWith = (count: number) => (count === 0 ? 'sem nenhum dia ainda' : count === 1 ? '1 dia' : `${count} dias`);
	const free = $derived<Group>({
		title: 'Livres neste dia',
		empty: 'Ninguém está livre neste dia.',
		people: (who ?? []).flatMap(({ person: id, experience, preference, days, warnings }) => {
			const one = byId.get(id);
			return one === undefined ? [] : [{ person: one, warnings, note: [times(experience), preference === null ? '' : `${preference}ª preferência`, daysWith(days)].filter((part) => part !== '').join(' · ') }];
		})
	});
	/** Whoever works somewhere else on the same day. */
	const busy = $derived<Group>({
		title: 'Trabalham em outro lugar neste dia',
		empty: 'Ninguém.',
		people: linesOf(board, day).filter(({ id }) => id !== line?.id).flatMap((other) => other.placed.flatMap(({ person: id }) => {
			const one = byId.get(id);
			return one === undefined ? [] : [{ person: one, note: placeName(other), warnings: [] }];
		}))
	});

	// ---- From step to step ----------------------------------------------------
	let dialog = $state<HTMLDialogElement>();
	let heading = $state<HTMLElement>();
	$effect(() => dialog?.showModal());
	const screenName = $derived(isChoosing ? step : change.step);
	// Each step starts at its top, for the eye, the keyboard and a screen reader.
	$effect(() => {
		void screenName;
		untrack(() => void tick().then(() => heading?.focus()));
	});

	function go(next: Step) {
		change.error = '';
		steps = [...steps, next];
		if ((next === 'replace' || next === 'place') && line !== undefined) void loadWho(line);
	}
	function back() {
		change.error = '';
		if (step === 'chosen') dialog?.close();
		else if (!isChoosing) change.step = 'choosing';
		else steps = steps.slice(0, -1);
	}
	if ('line' in opened) void loadWho(opened.line);
	else if ('change' in opened) void change.rehearse(opened.change);

	function choosePlace(to: AllocationTarget) {
		if (person === null) return;
		void change.rehearse(line === undefined ? { kind: 'place', person: person.id, to } : { kind: 'move', person: person.id, line: line.id, to });
	}
	function choosePerson(one: AllocatedPerson) {
		if (step === 'place' && line !== undefined) return void change.rehearse({ kind: 'place', person: one.id, to: placeTarget(line) });
		if (person === null || line === undefined) return;
		if (step === 'swap') {
			const other = lineOf(board, one.id, day);
			if (other !== undefined) void change.rehearse({ kind: 'swap', person: person.id, line: line.id, other: one.id, other_line: other.id });
			return;
		}
		enters = one;
		go('leaves');
	}
	/** On a full place, or on an extra one, which is for one person: an extra place beside it. */
	function placeTarget(place: AllocationLine): AllocationTarget {
		if (place.kind === 'default' && place.day !== null) return { kind: 'default', day: place.day };
		if (place.missing > 0) return { kind: 'line', line: place.id };
		const isNormal = place.from === board.hours?.from && place.to === board.hours?.to;
		return { kind: 'activity', activity: place.activities[0].id, day: place.day, hours: isNormal || place.from === null || place.to === null ? null : { from: place.from, to: place.to } };
	}
	function chooseLeaving(to: AllocationTarget) {
		if (person === null || line === undefined) return;
		void change.rehearse(steps.includes('replace') && enters !== null ? { kind: 'replace', person: person.id, line: line.id, enters: enters.id, to } : { kind: 'remove', person: person.id, line: line.id, to });
	}

	// ---- The end --------------------------------------------------------------
	const title = $derived.by(() => {
		if (!isChoosing) return { until: 'Este lugar já começou', review: 'Confira antes de salvar', unknown: 'A conexão caiu', old: 'Alguém mudou isto antes de você', done: 'Mudança salva', choosing: '' }[change.step];
		if (step === 'place') return `Quem vai para ${line === undefined ? '' : activitiesOf(line)}?`;
		return { person: person?.name ?? '', where: `Para onde ${name} vai?`, swap: `Com quem ${name} troca?`, replace: `Quem fica no lugar de ${name}?`, leaves: `E ${name}, vai para onde?`, history: `Histórico de ${name}`, chosen: 'Vendo o que muda…' }[step];
	});
	const under = $derived(step === 'chosen' || change.step === 'review' || change.step === 'until' || step === 'history' || change.step === 'done' ? '' : [whichDay(day), line === undefined ? '' : placeName(line)].filter((part) => part !== '').join(' · '));
	const tellLabel = $derived(change.untellable.length === 0 ? 'Salvar e avisar' : `Salvar e avisar só ${fewNames(change.tellable)}`);
	/** The line above the buttons. Always there, so the buttons stay where they are. */
	const note = $derived.by(() => {
		if (change.busy === 'rehearsing') return 'Vendo o que muda…';
		if (change.busy === 'saving') return 'Salvando…';
		if (change.busy === 'checking') return 'Vendo se foi salvo…';
		if (change.step !== 'review') return '';
		if (!board.may_tell) return WHO_TELLS;
		return change.hasMessage ? 'A mensagem só vai com “Salvar e avisar”.' : '';
	});

	function finish() {
		const told = change.people.filter((one) => change.told.includes(one.person));
		onclose(change.board, change.step === 'done' ? `Mudança salva: ${fewNames(change.people)}. ${told.length === 0 ? 'Ninguém foi avisado.' : `Aviso enviado para ${fewNames(told)}.`}` : '', change.boardMayBeOld);
	}
</script>

<dialog bind:this={dialog} aria-labelledby="change-title" onclose={finish} oncancel={(event) => change.busy === 'saving' && event.preventDefault()}>
	<header>
		<div>
			<h2 id="change-title" tabindex="-1" bind:this={heading}>{title}</h2>
			<p>{under}</p>
		</div>
		<button type="button" class="button" disabled={change.busy === 'saving'} onclick={() => dialog?.close()}>Fechar</button>
	</header>

	{#key screenName}
		<div class="inside">
			{#if change.step === 'until'}
				<p>Até que horas cada pessoa trabalhou lá? Isto conta para o certificado.</p>
				{#each change.asksUntil as one (one.person)}
					<fieldset>
						<legend>{one.name}</legend>
						<label class="field"><span>Até que horas?</span><input class="input" type="time" disabled={change.absent[one.person]} bind:value={change.until[one.person]} /></label>
						<label class="choice"><input type="checkbox" bind:checked={change.absent[one.person]} />Não trabalhou</label>
					</fieldset>
				{/each}
			{:else if change.step === 'review'}
				<ChangeReview {change} mayTell={board.may_tell} />
			{:else if change.step === 'unknown'}
				<p>Não chegou resposta: a mudança pode ter sido salva ou não. Quando o sinal voltar, veja antes de fazer de novo.</p>
			{:else if change.step === 'old'}
				<p>{change.error}</p>
				<p>Nada foi salvo. Feche para ver como está agora.</p>
			{:else if change.step === 'done'}
				<ul class="done">
					{#each change.people as one (one.person)}
						<li>
							<div><strong>{one.name}</strong><span>{change.told.includes(one.person) ? 'Aviso enviado. O e-mail sai em alguns minutos.' : one.would_be_told || one.cannot_tell !== null ? 'Ainda sem aviso.' : 'Nada a avisar.'}</span></div>
							<WhatsAppButton phone={one.phone} name={one.name} />
						</li>
					{/each}
				</ul>
			{:else if step === 'person' && person !== null}
				<div class="card">
					<PersonPhoto code={person.photo} name={person.name} pixels={112} />
					<div>
						{#if person.nickname !== null}<span>{person.nickname}</span>{/if}
						<span>{person.role ?? 'Sem cargo'}</span>
						<span>{person.has_confirmed ? 'Confirmou presença' : 'Ainda não confirmou presença'}</span>
						{#if person.phone !== null}<span>{person.phone}</span>{/if}
						<WhatsAppButton phone={person.phone} name={person.name} />
					</div>
				</div>
				{#if board.days.length > 0}
					<div class="days" role="group" aria-label="Dia">
						{#each board.days as value (value)}<button type="button" aria-pressed={value === day} onclick={() => (day = value)}><strong>{whichDay(value)}</strong><span>{dayOf(board, person, value).text}</span></button>{/each}
					</div>
				{/if}
				<div class="actions">
					{#if line === undefined}
						<button type="button" class="button primary" onclick={() => go('where')}>Colocar em um lugar</button>
					{:else}
						<button type="button" class="button" onclick={() => go('where')}>Mudar de lugar</button>
						<button type="button" class="button" onclick={() => go('swap')}>Trocar com alguém</button>
						<button type="button" class="button" onclick={() => go('replace')}>Substituir</button>
						<button type="button" class="button" onclick={() => go('leaves')}>Tirar deste lugar</button>
					{/if}
					<button type="button" class="button quiet" onclick={() => go('history')}>Ver histórico</button>
				</div>
			{:else if step === 'where'}
				<PlacePicker {board} {day} except={line?.id ?? null} onchoose={choosePlace} />
			{:else if step === 'swap'}
				<PeoplePicker groups={[busy]} onchoose={choosePerson} />
			{:else if step === 'replace' || step === 'place'}
				{#if who !== null}
					<PeoplePicker groups={step === 'replace' ? [free, { ...busy, title: 'Trabalham em outro lugar neste dia, e sairiam de lá' }] : [free]} onchoose={choosePerson} />
				{:else if change.error === ''}
					<div role="status" aria-label="Carregando">{#each [1, 2, 3, 4, 5] as row (row)}<span class="placeholder"></span>{/each}</div>
				{:else if line !== undefined}
					<button type="button" class="button" onclick={() => line !== undefined && loadWho(line)}>Tentar de novo</button>
				{/if}
			{:else if step === 'leaves'}
				<div class="actions">
					{#if standard !== undefined && day !== null && standard.id !== line?.id}
						<button type="button" class="button" onclick={() => day !== null && chooseLeaving({ kind: 'default', day })}>Lugar padrão do dia: {activitiesOf(standard)}</button>
					{/if}
					<button type="button" class="button" onclick={() => chooseLeaving({ kind: 'nowhere' })}>Nenhuma atividade{day === null ? '' : ' neste dia'}</button>
				</div>
				<p>{name} continua com o lugar no evento.{standard === undefined && day !== null ? ' Este dia não tem lugar padrão: ele é escolhido nos ajustes da seleção.' : ''}</p>
			{:else if step === 'history' && person !== null}
				<PersonHistory {program} {round} person={person.id} />
			{/if}
		</div>
	{/key}

	<footer>
		<p class="note" class:error={change.error !== ''} role="status">{change.step === 'old' ? '' : change.error || note}</p>
		<div class="buttons">
			<div>
				{#if (isChoosing && steps.length > 1) || change.step === 'until' || change.step === 'review'}
					<button type="button" class="button quiet" disabled={change.busy !== ''} onclick={back}>Voltar</button>
				{/if}
			</div>
			<div class="forward">
			{#if change.step === 'review'}
				{#if board.may_tell && change.tellable.length > 0}
					<button type="button" class="button primary" disabled={change.busy !== ''} onclick={() => change.save(true)}>{tellLabel}</button>
					<button type="button" class="button" disabled={change.busy !== ''} onclick={() => change.save(false)}>Salvar sem avisar</button>
				{:else}
					<button type="button" class="button primary" disabled={change.busy !== ''} onclick={() => change.save(false)}>Salvar sem avisar</button>
				{/if}
			{:else if change.step === 'until'}
				<button type="button" class="button primary" disabled={change.busy !== ''} onclick={() => change.giveHours()}>Continuar</button>
			{:else if change.step === 'unknown'}
				<button type="button" class="button primary" disabled={change.busy !== ''} onclick={() => change.check()}>Ver se foi salvo</button>
			{:else if change.step === 'old' || change.step === 'done'}
				<button type="button" class="button primary" onclick={() => dialog?.close()}>{change.step === 'old' ? 'Ver como está agora' : 'Pronto'}</button>
			{/if}
			</div>
		</div>
	</footer>
</dialog>

<style>
	dialog[open] {
		display: grid;
		grid-template-rows: auto 1fr auto;
	}
	dialog {
		width: 100vw;
		max-width: none;
		height: 100dvh;
		max-height: none;
		margin: 0;
		padding: 0;
		border: 0;
		background: var(--surface-raised);
		color: var(--ink);
	}
	dialog::backdrop {
		background: rgba(5, 10, 18, 0.55);
	}
	@media (min-width: 600px) {
		dialog {
			width: 560px;
			height: min(760px, calc(100dvh - 2 * var(--space-6)));
			margin: auto;
			border: 1px solid var(--line-strong);
			border-radius: var(--radius-panel);
			box-shadow: var(--shadow-overlay);
		}
	}
	header {
		display: flex;
		align-items: start;
		justify-content: space-between;
		gap: var(--space-3);
		padding: var(--space-4) var(--space-4) var(--space-2);
		border-bottom: 1px solid var(--line);
	}
	header .button {
		flex: none;
	}
	h2 {
		font: 600 20px/26px var(--font-data);
		overflow-wrap: anywhere;
	}
	h2:focus {
		outline: none;
	}
	header p {
		min-height: 22px;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	.inside {
		min-height: 0;
		overflow-y: auto;
		overscroll-behavior: contain;
		padding: var(--space-4);
	}
	footer {
		padding: 0 var(--space-4) var(--space-4);
		border-top: 1px solid var(--line);
	}
	.note {
		display: flex;
		align-items: center;
		height: 52px;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 20px;
	}
	.error {
		color: var(--danger);
	}
	/* "Voltar" has a corner of its own, and there is always room for the two buttons of the last step: none of them moves when another appears. */
	.buttons {
		display: grid;
		grid-template-columns: 88px 1fr;
		gap: var(--space-2);
		min-height: 96px;
	}
	.forward {
		display: grid;
		align-content: start;
		gap: var(--space-2);
	}
	fieldset {
		margin: var(--space-4) 0 0;
		padding: var(--space-3);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	legend,
	strong {
		font: 600 16px/24px var(--font-data);
	}
	.field {
		display: grid;
		gap: var(--space-1);
		margin-bottom: var(--space-2);
	}
	.card {
		display: flex;
		gap: var(--space-4);
		min-height: 148px;
	}
	.card span {
		display: block;
	}
	.days {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
		gap: var(--space-2);
		margin: var(--space-4) 0;
	}
	.days button {
		min-height: 60px;
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 400 15px/20px var(--font-body);
		text-align: left;
		cursor: pointer;
	}
	.days button[aria-pressed='true'] {
		border-color: var(--action);
		background: var(--action-soft);
		box-shadow: inset 0 0 0 1px var(--action);
	}
	.days strong,
	.days span,
	.done span {
		display: block;
	}
	.actions {
		display: grid;
		gap: var(--space-2);
		margin-bottom: var(--space-3);
	}
	.placeholder {
		height: 58px;
		margin-bottom: var(--space-2);
	}
	.done {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.done li {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
	}
	.done span {
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
