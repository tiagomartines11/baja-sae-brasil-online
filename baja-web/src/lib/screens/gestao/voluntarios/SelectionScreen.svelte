<!-- Runs the selection of a round, shows who gets a place and why, and approves it. Nobody else learns of it before it is published. -->
<script lang="ts">
	import { tick } from 'svelte';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import MissingBeforeSelection from './components/MissingBeforeSelection.svelte';
	import SelectionPeople from './components/SelectionPeople.svelte';
	import SelectionSummary from './components/SelectionSummary.svelte';
	import Unpublished from './components/Unpublished.svelte';
	import type { RoundHead } from './rounds.ts';
	import { RESULT, type SelectionPage, type SelectionRun } from './selection.ts';
	import { selectionOf, type SelectionList } from './selectionList.svelte.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const address = $derived(`${API}/round/selection?prog=${program.id}&round=${round.id}`);
	const screen = loadScreen<SelectionPage>(() => address);
	const reload = async () => void (screen.data = await session.get<SelectionPage>(address));
	let asking = $state<'run' | 'approve' | null>(null);
	/** What the approval is about: the result that was on the screen when the question opened. */
	let read = $state.raw<SelectionRun | null>(null);

	function listOf(run: SelectionRun): SelectionList {
		const list = selectionOf(program.id, round.id, run);
		list.onchanged = (now) => {
			if (screen.data !== null) screen.data = { ...screen.data, selection: now };
		};
		return list;
	}

	async function run() {
		const isAgain = screen.data?.selection !== null;
		screen.data = await session.send<SelectionPage>('POST', `${API}/round/selection/run?prog=${program.id}`, { round: round.id, seen: screen.data?.selection?.id ?? null });
		const now = screen.data.selection;
		// The first time the list is not there yet, and asks by itself.
		if (now === null || !isAgain) return;
		const list = listOf(now);
		await list.load(1);
		list.outcome = 'A seleção rodou de novo. Esta é a lista nova.';
	}

	async function approve() {
		screen.data = await session.send<SelectionPage>('POST', `${API}/round/selection/approve?prog=${program.id}`, { round: round.id, selection: read?.id, mark: read?.mark });
	}

	/** From "who fits": to the whole waitlist, with the focus on its tab. */
	async function showWaitlist(list: SelectionList) {
		void list.filter({ result: 'lista_de_espera', text: '', priority: '', day: '', activity: '', decided: '' });
		await tick();
		document.getElementById('tab-lista_de_espera')?.focus();
	}

	async function refresh(list: SelectionList) {
		list.outcome = '';
		try {
			const now = await session.get<SelectionPage>(address);
			screen.data = now;
			if (now.selection !== null) list.follow(now.selection);
			await list.load();
		} catch (cause) {
			list.error = cause instanceof ApiError ? cause.message : 'Não foi possível atualizar. Tente de novo.';
		}
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children(page: SelectionPage)}
		{#if page.selection !== null}
			{@const list = listOf(page.selection)}
			<Unpublished mayPrepare={program.may_prepare} isUnpublished={page.published_at === null} />
			<SelectionSummary
				program={program.id}
				mayPrepare={program.may_prepare}
				{page}
				run={page.selection}
				onrun={() => (asking = 'run')}
				onwaitlist={() => showWaitlist(list)}
				onapprove={() => {
					read = page.selection;
					asking = 'approve';
				}}
			/>
			<SelectionPeople {list} run={page.selection} mayPrepare={program.may_prepare} mayDecide={page.may_decide && page.published_at === null} isOpen={page.selection.state === 'proposta'} onrefresh={() => refresh(list)} />
		{:else}
			<div class="first">
				{#if page.published_at !== null}
					<p>O resultado foi publicado sem uma seleção feita aqui.</p>
				{:else if !program.may_prepare}
					<p>A seleção ainda não rodou.</p>
					{#if page.missing.length > 0}<MissingBeforeSelection missing={page.missing} program={program.id} round={round.id} />{/if}
				{:else if page.missing.length > 0}
					<MissingBeforeSelection missing={page.missing} program={program.id} round={round.id} onlinked={reload} />
				{:else}
					<p>As regras escolhem quem tem lugar, e em que dia e atividade. Você confere, decide sobre quem precisar e aprova. Dá para rodar quantas vezes quiser.</p>
					<button type="button" class="button primary" onclick={() => (asking = 'run')}>Rodar a seleção</button>
				{/if}
			</div>
		{/if}
	{/snippet}
</LoadedPage>

{#if asking === 'run'}
	{@const last = screen.data?.selection ?? null}
	<ConfirmDialog title={last === null ? 'Rodar a seleção?' : 'Rodar a seleção de novo?'} confirmLabel="Rodar" busyLabel="Rodando…" confirm={run} onclose={() => (asking = null)}>
		<p>Leva alguns segundos. Quem se inscreveu não fica sabendo de nada.</p>
		{#if last !== null}<p>O que o RH já decidiu sobre pessoas continua valendo.</p>{/if}
		{#if last?.state === 'aprovada'}<p>A seleção aprovada vale até a nova ser aprovada.</p>{/if}
	</ConfirmDialog>
{:else if asking === 'approve' && read !== null}
	<ConfirmDialog title="Aprovar esta seleção?" confirmLabel="Aprovar" confirm={approve} onclose={() => (asking = null)}>
		<ul>
			{#each ['selecionado', 'lista_de_espera', 'nao_elegivel'] as const as result (result)}<li>{RESULT[result].tab}: {read.counts[result]}</li>{/each}
		</ul>
		<p>Ninguém recebe aviso ainda. O resultado só sai na publicação.</p>
	</ConfirmDialog>
{/if}

<style>
	.first {
		display: grid;
		justify-items: start;
		gap: var(--space-4);
		max-width: 640px;
		/* What comes in its place is much longer: what is below is already out of the way. */
		min-height: 100dvh;
		align-content: start;
	}
</style>
