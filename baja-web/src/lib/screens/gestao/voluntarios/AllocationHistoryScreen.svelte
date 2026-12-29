<!--
	"Depois do evento": writes what each person was allocated to in their history.
	It says how much before, and somebody presses. Again writes only what is missing.
-->
<script lang="ts">
	import type { components } from '#lib/api/app-api.d.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import type { Allocation } from './allocation.ts';
	import AllocationFrame from './components/AllocationFrame.svelte';
	import type { RoundHead } from './rounds.ts';
	import { API, type ManagedProgram } from './words.ts';

	type History = components['schemas']['AllocationHistory'];
	type Written = components['schemas']['AllocationHistoryWritten'];

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const screen = loadScreen<History>(() => `${API}/round/history?prog=${program.id}&round=${round.id}`);
	// Only for the count of who still has to be told, which is on every page.
	const board = loadScreen<Allocation>(() => `${API}/round/allocation?prog=${program.id}&round=${round.id}`);

	let isAsking = $state(false);
	let receipt = $state('');
	/** What came back, until the window closes: only then the page changes. */
	let news = $state.raw<History | null>(null);
	const records = (count: number) => (count === 1 ? '1 registro' : `${count} registros`);

	async function write(seen: number) {
		const answer = await session.send<Written>('POST', `${API}/round/history/write?prog=${program.id}`, { round: round.id, seen });
		news = answer;
		receipt = answer.written === 1 ? '1 registro gravado.' : `${answer.written} registros gravados.`;
	}
	function closed() {
		isAsking = false;
		if (news !== null) screen.data = news;
		news = null;
	}
</script>

<AllocationFrame program={program.id} round={round.id} here="historico" counts={board.data}>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#snippet children(data: History)}
			<p>Aqui você grava no histórico de cada pessoa o que ela fez neste evento, e as próximas seleções usam isso.</p>
			<p class="muted">É um registro para cada atividade em cada dia, depois que o evento acaba. Ele diz “alocado”, e não “presente”: vem da alocação, e o sistema ainda não sabe quem faltou.</p>
			{#if data.cannot !== null}<div class="notice"><Notice title="Ainda não dá para gravar">{data.cannot}</Notice></div>{/if}
			<dl>
				<div><dt>Para gravar</dt><dd>{data.new}</dd></div>
				<div><dt>Já gravados</dt><dd>{data.same}</dd></div>
				<div><dt>Gravados, mas a alocação não diz mais</dt><dd>{data.extra}</dd></div>
			</dl>
			{#if data.extra > 0}<p>Nada do histórico é apagado sozinho. Confira o cadastro de quem mudou de lugar depois da gravação.</p>{/if}
			{#if data.may_write}
				<p class="action"><button type="button" class="button primary" disabled={data.cannot !== null || data.new === 0} onclick={() => (isAsking = true)}>Gravar no histórico</button></p>
			{:else}<p class="action">Quem grava é quem tem o papel “RH de voluntários”.</p>{/if}
		{/snippet}
	</LoadedPage>
</AllocationFrame>

{#if isAsking && screen.data !== null}
	{@const seen = screen.data.new}
	<ConfirmDialog title="Gravar {records(seen)}?" confirmLabel="Gravar" busyLabel="Gravando…" errorLines={3} confirm={() => write(seen)} {receipt} onclose={closed}>
		<p>Cada pessoa passa a ver no perfil dela o que fez neste evento. Gravar de novo depois só acrescenta o que faltar.</p>
	</ConfirmDialog>
{/if}

<style>
	p,
	dl,
	.notice {
		max-width: 760px;
	}
	.notice,
	.action {
		margin-top: var(--space-4);
	}
	.muted {
		color: var(--ink-muted);
	}
	dl {
		margin: var(--space-4) 0;
	}
	dl div {
		display: flex;
		justify-content: space-between;
		gap: var(--space-4);
		padding: var(--space-2) 0;
		border-top: 1px solid var(--line);
	}
	dd {
		margin: 0;
		font-weight: 600;
		font-variant-numeric: tabular-nums;
	}
</style>
