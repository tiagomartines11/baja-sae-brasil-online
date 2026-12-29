<!--
	"Depois do evento": writes what each person did in their history, from the
	attendance (AttendanceScreen.svelte). It says how much before, and somebody
	presses. Pressing again after a correction corrects the history too.
-->
<script lang="ts">
	import type { components } from '#lib/api/app-api.d.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import { longDayLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { allocationAddress, type Allocation } from './allocation.ts';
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
	const was = (count: number, verb: string) => `${records(count)} ${verb}${count === 1 ? '' : 's'}.`;
	/** What the button does now: "Gravar 12 registros e corrigir 1 registro" */
	const todo = (data: History) => [data.new > 0 ? `gravar ${records(data.new)}` : '', data.changed > 0 ? `corrigir ${records(data.changed)}` : ''].filter((part) => part !== '').join(' e ');
	const capital = (text: string) => text.charAt(0).toUpperCase() + text.slice(1);

	async function write(seen: string) {
		const answer = await session.send<Written>('POST', `${API}/round/history/write?prog=${program.id}`, { round: round.id, seen });
		news = answer;
		receipt = [answer.written > 0 || answer.corrected === 0 ? was(answer.written, 'gravado') : '', answer.corrected > 0 ? was(answer.corrected, 'corrigido') : ''].filter((part) => part !== '').join(' ');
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
			<p class="muted">É um registro para cada atividade em cada dia, conforme a <a href={allocationAddress(program.id, round.id, 'presenca')}>presença</a> marcada.</p>
			{#if data.cannot !== null}<div class="notice"><Notice title="Ainda não dá para gravar">{data.cannot}</Notice></div>
			{:else if data.leaders_until !== null}<div class="notice"><Notice kind="warn" title="A presença ainda pode mudar">Quem lidera marca até {longDayLabel(data.leaders_until)}. Se você gravar agora, volte depois e grave de novo: as mudanças entram no histórico.</Notice></div>{/if}
			<h2>O que foi marcado</h2>
			<dl>
				<div><dt>Veio, o dia todo ou parte<small>Fica “presente” no histórico.</small></dt><dd>{data.present}</dd></div>
				<div><dt>Não veio<small>Nada é gravado.</small></dt><dd>{data.absent}</dd></div>
				<div class:some={data.unmarked > 0}><dt>Não conferido<small>Fica “alocado”, que não diz se a pessoa veio.</small></dt><dd>{data.unmarked}</dd></div>
			</dl>
			<h2>O histórico</h2>
			<dl>
				<div><dt>Para gravar</dt><dd>{data.new}</dd></div>
				<div><dt>Para corrigir<small>A presença mudou depois da gravação.</small></dt><dd>{data.changed}</dd></div>
				<div><dt>Já gravados</dt><dd>{data.same}</dd></div>
				<div><dt>Gravados, mas a alocação não diz mais</dt><dd>{data.extra}</dd></div>
			</dl>
			{#if data.extra > 0}<p>Esses não são apagados sozinhos. Confira o cadastro de quem mudou de lugar depois da gravação.</p>{/if}
			{#if data.may_write}
				<p class="action"><button type="button" class="button primary" disabled={data.cannot !== null || data.new + data.changed === 0} onclick={() => (isAsking = true)}>Gravar no histórico</button></p>
			{:else}<p class="action">Quem grava é quem tem o papel “RH de voluntários”.</p>{/if}
		{/snippet}
	</LoadedPage>
</AllocationFrame>

{#if isAsking && screen.data !== null}
	{@const { mark, unmarked } = screen.data}
	<ConfirmDialog title="{capital(todo(screen.data))}?" confirmLabel="Gravar" busyLabel="Gravando…" errorLines={3} confirm={() => write(mark)} {receipt} onclose={closed}>
		{#if unmarked > 0}<p><strong>{unmarked === 1 ? '1 registro não foi conferido' : `${unmarked} registros não foram conferidos`}</strong> e {unmarked === 1 ? 'fica' : 'ficam'} como “alocado”.</p>{/if}
		<p>Cada pessoa passa a ver no perfil dela o que fez neste evento. Se a presença mudar, grave de novo: o histórico é corrigido.</p>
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
	a {
		color: var(--link);
	}
	h2 {
		margin-top: var(--space-6);
		font: 600 18px/28px var(--font-data);
	}
	.muted,
	small {
		color: var(--ink-muted);
	}
	small {
		display: block;
		font-size: 15px;
		line-height: 22px;
	}
	dl {
		margin: var(--space-2) 0 var(--space-4);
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
	.some dd {
		color: var(--warn);
	}
</style>
