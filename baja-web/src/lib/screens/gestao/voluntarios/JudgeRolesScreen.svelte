<!--
	"Acesso à área dos juízes": who needs a role of the judge area because of where they
	work, and who has one that they do not need any more. Nothing is given or
	taken away by itself: somebody marks the people and presses the button.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import type { Allocation } from './allocation.ts';
	import AllocationFrame from './components/AllocationFrame.svelte';
	import { inParts, keyOf, needLine, outcomeLine, type ActivityRole, type JudgeRoles, type JudgeRolesDone, type RoleToGive, type RoleToTake } from './judgeRoles.ts';
	import { roundAddress, type RoundHead } from './rounds.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const path = $derived(`${API}/round/roles`);
	const query = $derived(`?prog=${program.id}`);
	const screen = loadScreen<JudgeRoles>(() => `${path}${query}&round=${round.id}`);
	// Only for the count of who still has to be told, which is on every page.
	const board = loadScreen<Allocation>(() => `${API}/round/allocation${query}&round=${round.id}`);

	let giving = $state<string[]>([]);
	let taking = $state<number[]>([]);
	let open = $state.raw<{ give: RoleToGive[] } | { take: RoleToTake[] } | { activity: ActivityRole } | null>(null);
	let role = $state('');
	let receipt = $state('');
	/** What came back, until the window closes: only then the lists change. */
	let news = $state.raw<JudgeRoles | null>(null);

	const accesses = (count: number) => (count === 1 ? '1 acesso' : `${count} acessos`);

	async function give(people: RoleToGive[]) {
		const send = (part: RoleToGive[]) => session.send<JudgeRolesDone>('POST', `${path}/give${query}`, { round: round.id, people: part.map(({ person, activity }) => ({ person, activity })) });
		receipt = outcomeLine(await inParts(people, send, (now) => (news = now)), 'give');
	}
	async function take(grants: RoleToTake[]) {
		const send = (part: RoleToTake[]) => session.send<JudgeRolesDone>('POST', `${path}/take${query}`, { round: round.id, grants: part.map(({ grant }) => grant) });
		receipt = outcomeLine(await inParts(grants, send, (now) => (news = now)), 'take');
	}
	async function choose(activity: ActivityRole) {
		news = await session.send<JudgeRoles>('POST', `${path}/choose${query}`, { round: round.id, activity: activity.id, seen: activity.role, role: role === '' ? null : role });
		receipt = 'Salvo. Ninguém ganhou nem perdeu acesso: veja as listas.';
	}
	function edit(activity: ActivityRole) {
		role = activity.role ?? '';
		open = { activity };
	}
	function closed() {
		open = null;
		if (news === null) return;
		screen.data = news;
		news = null;
		[giving, taking] = [[], []];
	}
</script>

<AllocationFrame program={program.id} round={round.id} here="papeis" counts={board.data}>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#snippet children(data: JudgeRoles)}
			{#if data.published_at === null}
				<Notice title="O resultado ainda não saiu">O acesso é para quem já tem lugar, depois da <a href={roundAddress(program.id, round.id, 'publicar')}>publicação</a>.</Notice>
			{/if}
			<p>Quem trabalha em algumas atividades precisa entrar na área dos juízes, para lançar notas, por exemplo: aqui você dá e tira esse acesso.</p>
			<p class="muted">Nada é dado ou tirado sozinho: alguém marca as pessoas e aperta o botão. O acesso dado aqui termina junto com o evento.</p>

			{@const mayGive = data.give.filter(({ cannot }) => cannot === null)}
			<section aria-labelledby="give">
				<h3 id="give">Quem precisa de acesso</h3>
				{#if data.give.length === 0}
					<p>Ninguém agora.</p>
				{:else}
					<div class="bar">
						<label class="choice"><input type="checkbox" disabled={mayGive.length === 0} checked={mayGive.length > 0 && giving.length === mayGive.length} onchange={(event) => (giving = event.currentTarget.checked ? mayGive.map(keyOf) : [])} />Marcar todos ({mayGive.length})</label>
						<button type="button" class="button primary" disabled={giving.length === 0} onclick={() => (open = { give: mayGive.filter((one) => giving.includes(keyOf(one))) })}>Dar {accesses(giving.length)}</button>
					</div>
					<ul>
						{#each data.give as one (keyOf(one))}
							<li>
								<input type="checkbox" aria-label="Marcar {one.name}: {one.role} em {one.place}" disabled={one.cannot !== null} value={keyOf(one)} bind:group={giving} />
								<div>
									<strong>{one.name}</strong>
									<span>{one.role} em {one.place}</span>
									<span class="muted">Trabalha em {one.activity_name}.{one.is_confirmed ? '' : ' Ainda não confirmou as atividades.'}{one.until === null ? '' : ` Até ${momentLabel(one.until)}.`}</span>
									{#if one.cannot !== null}<span class="warning">⚠ {one.cannot}</span>{/if}
								</div>
							</li>
						{/each}
					</ul>
				{/if}
			</section>

			{@const mayTake = data.take.filter(({ may_take }) => may_take)}
			<section aria-labelledby="take">
				<h3 id="take">Quem não precisa mais</h3>
				<p class="muted">Só o acesso dado por esta página. O que a pessoa recebeu de outro jeito não aparece, e ninguém mexe nele aqui.</p>
				{#if data.take.length === 0}
					<p>Ninguém agora.</p>
				{:else}
					<div class="bar">
						<label class="choice"><input type="checkbox" disabled={mayTake.length === 0} checked={mayTake.length > 0 && taking.length === mayTake.length} onchange={(event) => (taking = event.currentTarget.checked ? mayTake.map(({ grant }) => grant) : [])} />Marcar todos ({mayTake.length})</label>
						<button type="button" class="button" disabled={taking.length === 0} onclick={() => (open = { take: mayTake.filter(({ grant }) => taking.includes(grant)) })}>Tirar {accesses(taking.length)}</button>
					</div>
					<ul>
						{#each data.take as one (one.grant)}
							<li>
								<input type="checkbox" aria-label="Marcar {one.name}: tirar {one.role} em {one.place}" disabled={!one.may_take} value={one.grant} bind:group={taking} />
								<div>
									<strong>{one.name}</strong>
									<span>{one.role} em {one.place}</span>
									{#if one.until !== null}<span class="muted">Se ninguém tirar, termina em {momentLabel(one.until)}.</span>{/if}
									{#if !one.may_take}<span class="warning">⚠ Você não pode tirar este acesso. Peça a quem administra o evento.</span>{/if}
								</div>
							</li>
						{/each}
					</ul>
				{/if}
			</section>

			<section aria-labelledby="activities">
				<h3 id="activities">O acesso de cada atividade</h3>
				{#if !data.may_choose}<p class="muted">Quem escolhe é quem tem o papel “RH de voluntários”.</p>{/if}
				<ul>
					{#each data.activities as one (one.id)}
						<li>
							<div>
								<strong>{one.name}</strong>
								<span class="muted">{needLine(one)}</span>
							</div>
							{#if data.may_choose && (one.roles.length > 0 || one.role !== null)}<button type="button" class="button" onclick={() => edit(one)}>Mudar<span class="visually-hidden"> o acesso de {one.name}</span></button>{/if}
						</li>
					{/each}
				</ul>
			</section>
		{/snippet}
	</LoadedPage>
</AllocationFrame>

{#if open !== null}
	{#if 'give' in open}
		{@const people = open.give}
		<ConfirmDialog title="Dar {accesses(people.length)}?" confirmLabel="Dar" busyLabel="Dando…" errorLines={3} confirm={() => give(people)} {receipt} onclose={closed}>
			<ul class="chosen">{#each people as one (keyOf(one))}<li>{one.name}: {one.role} em {one.place}</li>{/each}</ul>
			<p>Quem ainda não entra na área dos juízes passa a entrar, com a conta do fórum.</p>
		</ConfirmDialog>
	{:else if 'take' in open}
		{@const grants = open.take}
		<ConfirmDialog title="Tirar {accesses(grants.length)}?" confirmLabel="Tirar" busyLabel="Tirando…" errorLines={3} confirm={() => take(grants)} {receipt} onclose={closed}>
			<ul class="chosen">{#each grants as one (one.grant)}<li>{one.name}: {one.role} em {one.place}</li>{/each}</ul>
			<p>A pessoa perde o acesso na hora.</p>
		</ConfirmDialog>
	{:else}
		{@const activity = open.activity}
		<ConfirmDialog title={activity.name} confirmLabel="Salvar" errorLines={4} confirm={() => choose(activity)} {receipt} onclose={closed}>
			<label class="field">
				<span>Acesso de que precisa quem trabalha aqui</span>
				<select class="input" bind:value={role}>
					<option value="">Nenhum</option>
					{#each activity.roles as { code, name } (code)}<option value={code}>{name}</option>{/each}
					{#if activity.role !== null && !activity.roles.some(({ code }) => code === activity.role)}<option value={activity.role}>{activity.role}</option>{/if}
				</select>
			</label>
			<p>Isto só muda as listas. Dar e tirar acesso é outro botão.</p>
		</ConfirmDialog>
	{/if}
{/if}

<style>
	p,
	section {
		max-width: 760px;
	}
	section {
		margin-top: var(--space-6);
	}
	h3 {
		font: 600 18px/28px var(--font-data);
	}
	.bar {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-2);
		margin-top: var(--space-2);
	}
	/* The number in it changes: the button does not. */
	.bar .button {
		min-width: 168px;
	}
	ul {
		margin: var(--space-3) 0 0;
		padding: 0;
		list-style: none;
	}
	section li {
		display: flex;
		align-items: flex-start;
		gap: var(--space-3);
		padding: var(--space-3) 0;
		border-top: 1px solid var(--line);
	}
	li div {
		flex: 1;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	li input {
		flex: none;
		width: 24px;
		height: 24px;
		margin: 0;
	}
	li .button {
		flex: none;
	}
	strong,
	li div span {
		display: block;
		line-height: 24px;
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	.muted {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.warning {
		color: var(--warn);
		font-size: 15px;
	}
	.chosen {
		max-height: 240px;
		margin: 0;
		overflow-y: auto;
	}
	.field {
		display: grid;
		gap: var(--space-1);
	}
</style>
