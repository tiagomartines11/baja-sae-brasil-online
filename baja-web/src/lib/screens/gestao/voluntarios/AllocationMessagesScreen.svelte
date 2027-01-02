<!--
	"Avisos": what each person would read now, who was told and what they
	answered. HR tells one, several or everybody. The first sending of the whole
	allocation is here too. Until then no volunteer reads anything about it.

	A ROW STAYS WHERE IT IS after somebody is told or an answer is written down,
	also when it no longer fits the choice above. Choosing again puts it right.

	THE E-MAIL leaves half a minute after HR presses, and the page does not follow
	it by itself: "Atualizar" asks again.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import StatusFlag from '#lib/components/StatusFlag.svelte';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import type { components } from '#lib/api/app-api.d.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { clockLabel, momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { allocationAddress, dayLine, doneLines, emailLine, fewNames, FILTERS, FIRST_SENDING, firstName, isCalled, isIn, SITUATION, whichDay, WHO_TELLS, type AllocationMessage, type Filter } from './allocation.ts';
	import AllocationFrame from './components/AllocationFrame.svelte';
	import AnswerDialog from './components/AnswerDialog.svelte';
	import EmailServiceNotice from './components/EmailServiceNotice.svelte';
	import { roundAddress, type RoundHead } from './rounds.ts';
	import { API, type ManagedProgram } from './words.ts';

	type Messages = components['schemas']['AllocationMessages'];
	type Told = components['schemas']['AllocationTold'];

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const screen = loadScreen<Messages>(() => `${API}/round/allocation/messages?prog=${program.id}&round=${round.id}`);

	/** Null: HR has not chosen. Then whoever has to be told, or everybody when there is nobody. */
	let pressed = $state<Filter | null>(null);
	/** Who was in the list when it was opened, or null before that. */
	let listed = $state.raw<ReadonlySet<number> | null>(null);
	let text = $state('');
	let marked = $state<number[]>([]);
	let telling = $state.raw<AllocationMessage[] | null>(null);
	let answering = $state.raw<AllocationMessage | null>(null);
	let message = $state('');
	let receipt = $state('');
	/** What came back, until the window closes: only then the list changes. */
	let news = $state.raw<Messages | null>(null);

	const filterOf = (data: Messages): Filter => pressed ?? (data.untold > 0 ? 'avisar' : 'todos');
	const mayBeTold = (person: AllocationMessage) => person.is_untold && person.cannot_tell === null;
	// Before the first change on this visit, the list follows the answer. Then it stays.
	const rows = $derived.by(() => {
		if (screen.data === null) return [];
		const filter = filterOf(screen.data);
		return screen.data.people.filter((person) => (listed === null ? isIn(person, filter) : listed.has(person.id)) && isCalled(person, text));
	});

	function choose(filter: Filter) {
		[pressed, listed, marked] = [filter, null, []];
	}
	/** The window closed. If something was saved, the list shows it now. The rows stay. */
	function closed() {
		[telling, answering] = [null, null];
		const answer = news;
		if (answer === null) return;
		news = null;
		keepRows();
		screen.data = answer;
		marked = marked.filter((id) => answer.people.some((person) => person.id === id && mayBeTold(person)));
	}
	function keepRows() {
		if (screen.data === null) return;
		const filter = filterOf(screen.data);
		listed ??= new Set(screen.data.people.filter((person) => isIn(person, filter)).map(({ id }) => id));
		pressed = filter;
	}
	function refresh() {
		keepRows();
		screen.reload();
	}
	const readAt = $derived(screen.data === null ? '' : clockLabel(new Date().toISOString()));
	async function tell(people: AllocationMessage[]) {
		const answer = await session.send<Told>('POST', `${API}/round/allocation/tell?prog=${program.id}`, { round: round.id, message: message.trim(), people: people.map(({ id, mark }) => ({ id, mark })) });
		news = answer;
		message = '';
		receipt = answer.sent === 1 ? 'Aviso enviado para 1 pessoa. O e-mail sai em cerca de 30 segundos.' : `Aviso enviado para ${answer.sent} pessoas. Os e-mails começam a sair em cerca de 30 segundos.`;
	}
</script>

<AllocationFrame program={program.id} round={round.id} here="avisos" counts={screen.data}>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#snippet children(data: Messages)}
			{#if data.published_at === null}
				<Notice title="O resultado ainda não saiu">Os avisos começam depois da <a href={roundAddress(program.id, round.id, 'publicar')}>publicação</a>.</Notice>
			{:else}
				{@const filter = filterOf(data)}
				{@const free = rows.filter(mayBeTold)}
				{@const chosen = data.people.filter((person) => marked.includes(person.id) && mayBeTold(person))}
				<EmailServiceNotice service={data.email_service} />
				<div class="tools">
					<label class="field"><span>Mostrar</span><select class="input" value={filter} onchange={(event) => choose(event.currentTarget.value as Filter)}>
						{#each FILTERS as { value, text: name } (value)}<option {value}>{name} ({data.people.filter((person) => isIn(person, value)).length})</option>{/each}
					</select></label>
					<label class="field"><span>Buscar pessoa</span><input class="input" type="search" maxlength="100" bind:value={text} /></label>
				</div>
				{#if data.may_tell}
					<div class="bar">
						<label class="choice"><input type="checkbox" disabled={free.length === 0} checked={free.length > 0 && free.every(({ id }) => marked.includes(id))} onchange={(event) => (marked = event.currentTarget.checked ? free.map(({ id }) => id) : [])} />Marcar todas ({free.length})</label>
						<button type="button" class="button primary" disabled={chosen.length === 0} onclick={() => (telling = chosen)}>Avisar {chosen.length === 1 ? '1 pessoa' : `${chosen.length} pessoas`}</button>
					</div>
					{#if data.told === 0}<p>{FIRST_SENDING}</p>{/if}
				{:else}<p class="bar">{WHO_TELLS}</p>{/if}
				<p class="bar read"><span role="status">{screen.error === null ? `Lista das ${readAt}` : 'Não foi possível atualizar. Tente de novo.'}</span><button type="button" class="button" onclick={refresh}>Atualizar</button></p>
				<ul>
					{#each rows as person (person.id)}{@render row(person, data.may_tell)}{:else}<li>{text.trim() === '' ? 'Ninguém nesta situação.' : 'Ninguém com este nome.'}</li>{/each}
				</ul>
			{/if}
		{/snippet}
	</LoadedPage>
</AllocationFrame>

{#snippet row(person: AllocationMessage, mayTell: boolean)}
	{@const situation = SITUATION[person.situation]}
	<li>
		<div class="head">
			{#if mayTell}<input type="checkbox" aria-label="Marcar {person.name}" disabled={!mayBeTold(person)} value={person.id} bind:group={marked} />{/if}
			<PersonPhoto code={person.photo} name={person.name} />
			<div class="who">
				<strong>{person.name}</strong>
				<StatusFlag kind={situation.flag} text={situation.text} />
			</div>
		</div>
		<div class="reads">
			{#if person.told_at !== null && person.changes.length > 0}
				<span class="title">Mudou desde o aviso de {momentLabel(person.told_at)}. Vai ler:</span>
				{#each person.changes as change (change.day)}
					<span><b>{whichDay(change.day)}: {dayLine(change.now)}</b>{#each doneLines(change.now) as done (done)}. {done}{/each}. Antes: {dayLine(change.before)}</span>
				{/each}
			{:else}
				<span class="title">{person.told_at === null ? 'Ainda não sabe de nada. Vai ler:' : `Leu, no aviso de ${momentLabel(person.told_at)}:`}</span>
				{#each person.days as day (day.day)}<span><b>{whichDay(day.day)}: {dayLine(day)}</b>{#each doneLines(day) as done (done)}. {done}{/each}</span>{:else}<span>Nenhuma atividade ainda</span>{/each}
			{/if}
			{#if person.email !== null}
				{@const email = emailLine(person.email)}
				<span class:warning={email.isBad}>{email.isBad ? '⚠ ' : ''}{email.text}</span>
			{/if}
			{#if person.cannot_tell !== null}<span class="warning">⚠ {person.cannot_tell}</span>{/if}
			{#if person.answer !== null}
				<span class="title">{person.answer.answer === 'confirmed' ? 'Confirmou' : `Não pode${person.answer.days.length === 0 ? '' : ` em ${person.answer.days.map(whichDay).join(', ')}`}`}, {momentLabel(person.answer.at)}{person.answer.written_by === null ? '' : `, anotado por ${person.answer.written_by}`}</span>
				{#if person.answer.comment !== null}<span class="typed">“{person.answer.comment}”</span>{/if}
			{/if}
		</div>
		<div class="actions">
			<WhatsAppButton phone={person.phone} name={person.name} />
			{#if mayTell && person.told_at !== null}<button type="button" class="button" onclick={() => (answering = person)}>Anotar resposta<span class="visually-hidden"> de {person.name}</span></button>{/if}
			<a href="{allocationAddress(program.id, round.id, 'pessoas')}&pessoa={person.id}">Mudar os lugares<span class="visually-hidden"> de {person.name}</span></a>
		</div>
	</li>
{/snippet}

{#if telling !== null}
	{@const people = telling}
	<ConfirmDialog title="Avisar {fewNames(people)}?" confirmLabel="Enviar aviso" busyLabel="Enviando…" confirm={() => tell(people)} receipt={receipt || 'Aviso enviado.'} onclose={closed}>
		<p>{people.length === 1 ? `${firstName(people[0].name)} recebe um e-mail e passa a ver os seus dias na página de voluntário.` : 'Cada pessoa recebe um e-mail e passa a ver os seus dias na página de voluntário.'}</p>
		{#if screen.data?.told === 0}<p>{FIRST_SENDING}</p>{/if}
		<label class="field"><span>{people.length === 1 ? `Mensagem que ${firstName(people[0].name)} vai ler (opcional)` : `Mensagem que todas as ${people.length} pessoas vão ler (opcional)`}</span><textarea class="input" rows="4" maxlength="500" bind:value={message}></textarea></label>
	</ConfirmDialog>
{/if}
{#if answering !== null}<AnswerDialog program={program.id} round={round.id} person={answering} onsaved={(answer) => (news = answer)} onclose={closed} />{/if}

<style>
	.tools {
		display: grid;
		gap: var(--space-2);
		max-width: 760px;
	}
	.field {
		display: grid;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 24px;
	}
	@media (min-width: 600px) {
		.tools {
			grid-template-columns: 1fr 1fr;
		}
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
		max-width: 760px;
		margin-top: var(--space-3);
	}
	.read {
		justify-content: end;
		gap: var(--space-3);
		color: var(--ink-muted);
		font-size: 15px;
	}
	ul {
		max-width: 760px;
		margin: var(--space-2) 0 0;
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-3) 0;
		border-top: 1px solid var(--line-strong);
		overflow-wrap: anywhere;
	}
	.head {
		display: flex;
		align-items: center;
		gap: var(--space-3);
	}
	.head input {
		flex: none;
		width: 24px;
		height: 24px;
	}
	.who {
		display: flex;
		flex: 1;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: 0 var(--space-3);
	}
	strong {
		font: 600 17px/24px var(--font-data);
	}
	.reads {
		margin: var(--space-2) 0;
		font-size: 15px;
		line-height: 22px;
	}
	.reads > span {
		display: block;
	}
	b {
		font-weight: 600;
	}
	.title {
		color: var(--ink-muted);
	}
	.typed {
		white-space: pre-line;
	}
	.warning {
		color: var(--warn);
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-2) var(--space-4);
	}
	a {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
	}
</style>
