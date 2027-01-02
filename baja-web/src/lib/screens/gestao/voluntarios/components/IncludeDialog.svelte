<!--
	Somebody who never signed up has to work. HR stands at the event's desk, with
	a phone in the hand.

	    search ─ found ───── (teams) ─┐
	           ─ nobody ─── the form ─┴─ where? ─ what changes ─ saved

	ALWAYS SEARCH FIRST. The form opens only when nobody was found, so that nobody
	gets a second record. The page says that this skips the normal sign-up, that
	the registration still waits for HR, and that the person completes it by a
	link that only their e-mail gets.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { allocationAddress, FIRST_SENDING, firstName, openingDay, placeName, placeTarget, whichDay, type Allocation, type AllocationLine, type AllocationTarget } from '../allocation.ts';
	import { Change, type Inclusion } from '../allocationChange.svelte.ts';
	import { BY, foundText, inclusionPost, type By, type Found, type Included, type Search } from '../inclusion.ts';
	import { roundAddress } from '../rounds.ts';
	import { API } from '../words.ts';
	import PlacePicker from './PlacePicker.svelte';
	import StepDialog from './StepDialog.svelte';

	let { program, round, board, line, onclose }: { program: string; round: number; board: Allocation; /** Null: HR still chooses where. */ line: AllocationLine | null; onclose: (saved: Allocation | null, outcome: string, isOld: boolean) => void } = $props();

	const send = <Answer>(path: string, body: Record<string, unknown>) => session.send<Answer>('POST', `${API}/round/allocation/${path}?prog=${program}`, { round, ...body });
	type Step = 'search' | 'found' | 'form' | 'teams' | 'where';
	let steps = $state.raw<Step[]>(['search']);
	const step = $derived(steps[steps.length - 1]);

	let by = $state<By>('cpf');
	let typed = $state('');
	let isSearching = $state(false);
	let found = $state.raw<Found[]>([]);
	/** The one HR pressed. Null: somebody new, as in the form. */
	let chosen = $state.raw<Pick<Found, 'record' | 'name' | 'asks_teams'> | null>(null);
	const form = $state({ name: '', phone: '', email: '', cpf: '', without_cpf: false });
	let hasTies = $state<boolean | null>(null);
	let ties = $state('');

	/** After a lost connection: by what finds them for sure. */
	const again = (): Search => (chosen !== null ? { by, typed } : form.cpf.trim() === '' ? { by: 'email', typed: form.email } : { by: 'cpf', typed: form.cpf });
	const change = new Change(inclusionPost(send, again), true);
	const included = $derived(change.rehearsal as Included | null);
	const name = $derived(firstName(chosen?.name ?? form.name.trim()));

	async function search(event: SubmitEvent) {
		event.preventDefault();
		[isSearching, change.error] = [true, ''];
		try {
			found = (await send<{ people: Found[] }>('include/find', { by, typed })).people;
			chosen = null;
			if (found.length === 0) Object.assign(form, { cpf: '', email: '', phone: '', [by]: typed });
			steps = ['search', found.length === 0 ? 'form' : 'found'];
		} catch (cause) {
			change.error = cause instanceof ApiError ? Object.values(cause.fields).join(' ') || cause.message : 'Não deu certo. Tente de novo.';
		} finally {
			isSearching = false;
		}
	}
	function choose(person: Pick<Found, 'record' | 'name' | 'asks_teams'>) {
		chosen = person;
		if (person.asks_teams && hasTies === null) steps = [...steps, 'teams'];
		else goOn();
	}
	function goOn() {
		change.error = '';
		if (line === null) steps = [...steps, 'where'];
		else void rehearse(placeTarget(line, board.hours));
	}
	function checkTeams(event: SubmitEvent) {
		event.preventDefault();
		goOn();
	}

	/** Where they go, once it is chosen: to look again after something typed was corrected. */
	let to: AllocationTarget | null = null;
	async function rehearse(place: AllocationTarget) {
		to = place;
		const wanted: Inclusion = {
			kind: 'include',
			who: chosen !== null ? { record: chosen.record } : { name: form.name, phone: form.phone, email: form.email, cpf: form.without_cpf ? null : form.cpf, without_cpf: form.without_cpf },
			teams: hasTies === null ? null : { has_ties: hasTies, ties: hasTies ? ties : null },
			to: place
		};
		await change.rehearse(wanted);
		if (Object.keys(change.fields).length === 0) return;
		// Something typed is wrong: back to where it was typed, with the message beside it.
		if (chosen === null) change.error = 'Corrija o que está em vermelho.';
		change.step = 'choosing';
		steps = chosen === null ? ['search', 'form'] : ['search', 'found', 'teams'];
	}
	function correct(field: string, better: string) {
		Object.assign(form, { [field]: better });
		if (to !== null) void rehearse(to);
	}
	/** The search had not found them: from now on they are looked for by what is the same. */
	function useSimilar(person: Included['similar'][number]) {
		[by, typed] = [person.same[0], form[person.same[0]]];
		chosen = person;
		if (to !== null) void rehearse(to);
	}
	const NAMES: Record<string, string> = { name: 'Nome', phone: 'Celular', email: 'E-mail', cpf: 'CPF' };
	const title = $derived({ search: 'Incluir quem não se inscreveu', found: found.length === 1 ? 'É esta pessoa?' : 'É uma destas pessoas?', form: 'Quem é a pessoa?', teams: `${name} tem ligação com alguma equipe?`, where: `Para onde ${name} vai?` }[step]);
</script>

<StepDialog {change} mayTell={board.may_tell} {step} {title} under={line === null ? '' : [whichDay(line.day), placeName(line)].join(' · ')} back={steps.length > 1 ? () => (steps = steps.slice(0, -1)) : null} messages={allocationAddress(program, round, 'avisos')} {onclose}>
	{#if step === 'search'}
		<p class="skips">Isto pula a inscrição normal. Use só quando falta gente e não há mais tempo.</p>
		<p>Primeiro, veja se a pessoa já está no sistema.</p>
		<form onsubmit={search}>
			<fieldset>
				<legend>Procurar por</legend>
				<div class="by">{#each BY as { value, text } (value)}<label class="choice"><input type="radio" name="by" {value} bind:group={by} onchange={() => (typed = '')} />{text}</label>{/each}</div>
			</fieldset>
			<label class="field"><span>{BY.find(({ value }) => value === by)?.text} da pessoa</span><input class="input" required autocomplete="off" maxlength="200" inputmode={by === 'email' ? 'email' : 'tel'} bind:value={typed} /></label>
			<button type="submit" class="button primary" disabled={isSearching}>Procurar</button>
		</form>
	{:else if step === 'found'}
		{#each found as person (person.record)}
			<section>
				<strong>{person.name}{person.nickname === null ? '' : ` (${person.nickname})`}</strong>
				<p>{foundText(person)}</p>
				{#if person.state === 'can_include'}<button type="button" class="button primary" disabled={change.busy !== ''} onclick={() => choose(person)}>É esta pessoa</button>{/if}
				{#if person.state === 'signed_up'}<a href={roundAddress(program, round, 'espera')}>Abrir a lista de espera</a>{/if}
			</section>
		{/each}
		{#if by !== 'cpf'}<p>Não é? Famílias às vezes usam o mesmo e-mail ou celular. Volte e procure pelo CPF ou por outro dado.</p>{/if}
	{:else if step === 'form' || step === 'teams'}
		<form id="who-form" onsubmit={checkTeams}>
			{#if step === 'form'}
				<p>Ninguém foi encontrado. Escreva os dados que a pessoa disser.</p>
				{@render field('name', 'text', 'text')}
				{@render field('phone', 'tel', 'tel')}
				{@render field('email', 'email', 'email')}
				{@render field('cpf', 'text', 'numeric')}
				<label class="choice"><input type="checkbox" bind:checked={form.without_cpf} />É de outro país e não tem CPF</label>
				<h3>Tem ligação ativa com alguma equipe?</h3>
			{:else}<p>A pessoa ainda não respondeu isto. Pergunte a ela.</p>{/if}
			<fieldset>
				<legend class="visually-hidden">Ligação com equipes</legend>
				<label class="choice"><input type="radio" name="ties" required value={false} bind:group={hasTies} />Não</label>
				<label class="choice"><input type="radio" name="ties" required value={true} bind:group={hasTies} />Sim</label>
			</fieldset>
			<span class="wrong">{change.fields.has_ties ?? ''}</span>
			{#if hasTies}<label class="field"><span>Qual equipe, e que ligação?</span><textarea class="input" rows="3" required maxlength="1000" bind:value={ties}></textarea><span class="wrong">{change.fields.ties ?? ''}</span></label>{/if}
		</form>
	{:else}
		<PlacePicker {board} day={openingDay(board)} onchoose={rehearse} />
	{/if}

	{#snippet forward()}
		{#if step === 'form' || step === 'teams'}<button type="submit" form="who-form" class="button primary" disabled={change.busy !== ''}>Continuar</button>{/if}
	{/snippet}

	{#snippet review()}
		{#if board.may_tell && board.told === 0 && change.tellable.length > 0}<p>{FIRST_SENDING}</p>{/if}
		{#if included !== null}
			<p class="skips">Isto pula a inscrição normal.{#if included.sends_link}&nbsp;O cadastro de {name} continua “em análise”, e {name} recebe por e-mail um link para completar.{/if}</p>
			{#each Object.entries(included.suggestions) as [field, better] (field)}
				<section><p>{NAMES[field] ?? field}: a pessoa quis dizer <strong>{better}</strong>?</p><button type="button" class="button" disabled={change.busy !== ''} onclick={() => correct(field, better)}>Sim, corrigir</button></section>
			{/each}
			{#each included.similar as person (person.record)}
				<section>
					<strong>Pode ser {person.name}?</strong>
					<p>Tem o mesmo {person.same.map((one) => (one === 'email' ? 'e-mail' : 'celular')).join(' e o mesmo ')}. {foundText(person)}</p>
					{#if person.state === 'can_include'}<button type="button" class="button" disabled={change.busy !== ''} onclick={() => useSimilar(person)}>Sim, usar este cadastro</button>{/if}
				</section>
			{/each}
		{/if}
	{/snippet}
	{#snippet done()}
		{#each change.notes as note (note)}<p class="after">⚠ {note}</p>{/each}
		{#if included?.sends_link}<p class="after">{name} recebe por e-mail um link para completar o cadastro. Se não chegar, abra o nome no quadro e mande de novo.</p>{/if}
	{/snippet}
</StepDialog>

{#snippet field(key: 'name' | 'phone' | 'email' | 'cpf', type: 'text' | 'tel' | 'email', inputmode: 'text' | 'tel' | 'email' | 'numeric')}
	<label class="field"><span>{NAMES[key]}</span><input class="input" {type} {inputmode} autocomplete="off" maxlength="200" required={key !== 'cpf' || !form.without_cpf} disabled={key === 'cpf' && form.without_cpf} bind:value={form[key]} /><span class="wrong">{change.fields[key] ?? ''}</span></label>
{/snippet}

<style>
	.skips {
		margin-bottom: var(--space-3);
		padding: var(--space-3);
		border-radius: var(--radius-control);
		background: var(--warn-soft);
	}
	.after {
		margin-top: var(--space-3);
	}
	section {
		margin-bottom: var(--space-3);
		padding: var(--space-3);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		overflow-wrap: anywhere;
	}
	strong,
	h3 {
		font: 600 16px/24px var(--font-data);
	}
	fieldset {
		margin: var(--space-3) 0;
		padding: 0;
		border: 0;
	}
	.by {
		display: grid;
		grid-template-columns: repeat(3, 1fr);
		gap: var(--space-2);
	}
	.field {
		display: grid;
		gap: var(--space-1);
		margin-bottom: var(--space-1);
		font-size: 15px;
	}
	/* Its line is always there: a message does not push the next field. */
	.wrong {
		min-height: 22px;
		color: var(--danger);
		font-size: 15px;
		line-height: 22px;
	}
	a {
		color: var(--link);
	}
</style>
