<!-- After the result is out: the places nobody has, and calling somebody from the waitlist for one of them. -->
<script lang="ts">
	import Notice from '#lib/components/Notice.svelte';
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import CallDialog from './components/CallDialog.svelte';
	import ListToolbar from './components/ListToolbar.svelte';
	import { placeLine } from './demand.ts';
	import { PagedList } from './pagedList.svelte.ts';
	import { roundAddress, type RoundHead } from './rounds.ts';
	import { aboutWaiting, openPlaceLine, type OpenPlace, type OpenPlaces, type WaitingPerson } from './waitlist.ts';
	import { API, registrationAddress, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const address = $derived(`${API}/round/waitlist?prog=${program.id}&round=${round.id}`);
	const screen = loadScreen<OpenPlaces>(() => address);
	// svelte-ignore state_referenced_locally (another round makes another screen: WithRound)
	const about: Record<string, unknown> = { round: round.id };
	// svelte-ignore state_referenced_locally
	const list = new PagedList<WaitingPerson, Record<string, string>>(`${API}/round/waitlist/people?prog=${program.id}`, {}, about);

	/** The place HR is filling. It stays chosen when somebody takes the last of it. */
	let chosen = $state.raw<OpenPlace | null>(null);
	let calling = $state.raw<WaitingPerson | null>(null);
	/** Who was called since the list came. They stay in it until it is asked for again. */
	let called = $state.raw<readonly number[]>([]);
	const isOpen = $derived(screen.data?.open.some(({ line }) => line === chosen?.line) ?? false);

	async function choose(place: OpenPlace | undefined) {
		if (place === undefined) return;
		chosen = place;
		about.line = place.line;
		list.outcome = '';
		await show(1);
	}
	async function show(page?: number) {
		await list.load(page);
		if (list.error === '') called = [];
	}

	async function call(person: WaitingPerson, lines: number[], reason: string, warnings: string[] | null) {
		screen.data = await session.send<OpenPlaces>('POST', `${API}/round/waitlist/call?prog=${program.id}`, { round: round.id, person: person.id, lines, reason, warnings });
		called = [...called, person.id];
		list.error = '';
		list.outcome = `Chamada feita: ${person.name}. O e-mail sai em instantes.${isOpen ? '' : ' Este lugar está completo.'}`;
	}

	async function refresh() {
		list.outcome = '';
		try {
			const now = await session.get<OpenPlaces>(address);
			screen.data = now;
			const place = now.open.find(({ line }) => line === chosen?.line);
			if (place === undefined) list.outcome = 'Este lugar está completo. Escolha outro.';
			else {
				chosen = place;
				await show();
			}
		} catch (cause) {
			list.error = cause instanceof ApiError ? cause.message : 'Não foi possível atualizar. Tente de novo.';
		}
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children(page: OpenPlaces)}
		{#if page.published_at === null}
			<Notice title="O resultado ainda não saiu">{#if program.may_prepare}Até lá ninguém é chamado: para trocar alguém, mude a <a href={roundAddress(program.id, round.id, 'resultado')}>seleção</a>.{:else}Até lá ninguém é chamado.{/if}</Notice>
		{:else}
			<p class="places" class:changes={program.may_prepare}>
				<strong>{page.with_place}{page.limit === null ? '' : ` de ${page.limit}`} pessoas com lugar.</strong>{#if page.limit !== null && page.with_place >= page.limit}&nbsp;A rodada está cheia{#if program.may_prepare}: para chamar mais alguém, mude o limite nos <a href={roundAddress(program.id, round.id, 'ajustes')}>ajustes</a>{/if}.{/if}
			</p>
			{#if page.open.length === 0 && chosen === null}
				<p>Nenhum lugar vazio. Quando alguém desistir, ou a demanda crescer, ele aparece aqui.</p>
			{:else}
				<label class="choose">
					<span>{program.may_prepare ? 'Lugar para preencher' : 'Lugar vazio'}</span>
					<select class="input" value={chosen === null ? '' : String(chosen.line)} onchange={(change) => choose(page.open.find(({ line }) => String(line) === change.currentTarget.value))}>
						<option value="" disabled>Escolha</option>
						{#if chosen !== null && !isOpen}<option value={String(chosen.line)}>{placeLine(chosen)}. Completo</option>{/if}
						{#each page.open as place (place.line)}<option value={String(place.line)}>{openPlaceLine(place)}</option>{/each}
					</select>
				</label>
			{/if}
			{#if chosen !== null}
				<ListToolbar {list} nobody="Ninguém da espera cabe neste lugar: pode ser pelo dia, pelo cargo ou por uma credencial.">
					{#snippet button()}<button type="button" class="button" disabled={list.isLoading} onclick={refresh}>Atualizar a lista</button>{/snippet}
					{#key list.current}
						<ul class="people" class:is-loading={list.isLoading}>
							{#each list.current?.items ?? [] as person (person.id)}
								<li>
									<PersonPhoto code={person.photo} name={person.name} pixels={48} />
									<div class="who">
										{#if person.registration !== null}<a href={registrationAddress(program.id, person.registration)}>{person.name}</a>{:else}<strong>{person.name}</strong>{/if}
										<span class="line muted">{[person.nickname, person.role ?? 'Sem cargo'].filter((part) => part !== null).join(', ')}</span>
										<span class="line">{aboutWaiting(person)}</span>
										{#each person.warnings as warning (warning)}<span class="line warning">{warning}</span>{/each}
									</div>
									<div class="phone">{#if person.phone !== null}<span>{person.phone}</span><WhatsAppButton phone={person.phone} name={person.name} />{:else}<span class="muted">Sem telefone</span>{/if}</div>
									{#if page.may_decide}
										<div class="call">
											<!-- The same button afterwards: the focus comes back to it from the dialog. -->
											{#if called.includes(person.id) || isOpen}
												{@const done = called.includes(person.id)}
												<button type="button" class="button" class:primary={!done} aria-disabled={done} onclick={() => !done && (calling = person)}>{done ? 'Chamada feita' : 'Chamar'}<span class="visually-hidden"> {person.name}</span></button>
											{/if}
										</div>
									{/if}
								</li>
							{/each}
						</ul>
					{/key}
				</ListToolbar>
			{/if}
		{/if}
	{/snippet}
</LoadedPage>

{#if calling !== null && chosen !== null}
	{@const person = calling}
	<CallDialog {person} place={chosen} call={(lines, reason, warnings) => call(person, lines, reason, warnings)} onclose={() => (calling = null)} />
{/if}

<style>
	a {
		color: var(--link);
	}
	.places {
		margin-bottom: var(--space-3);
	}
	.changes {
		margin-bottom: 0;
		/* The second sentence comes and goes with a call. */
		min-height: 72px;
	}
	.choose {
		display: grid;
		max-width: 760px;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 24px;
	}
	.people {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.is-loading {
		opacity: 0.6;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-2) var(--space-4);
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	.who {
		/* Narrow enough to stay beside the photo on a phone. */
		flex: 1 1 220px;
	}
	.who a,
	.who strong {
		font: 600 16px/24px var(--font-data);
	}
	.line {
		display: block;
		line-height: 24px;
	}
	.muted {
		color: var(--ink-muted);
	}
	.warning {
		color: var(--warn);
	}
	.phone {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: 44px;
	}
	.call {
		display: flex;
		align-items: center;
		width: 150px;
		min-height: 48px;
	}
	@media (min-width: 600px) {
		.changes {
			min-height: 48px;
		}
	}
</style>
