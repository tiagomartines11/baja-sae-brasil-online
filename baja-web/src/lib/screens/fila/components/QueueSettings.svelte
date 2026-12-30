<!--
	The queues of an event: creating, changing, opening and closing them. For
	who manages the event's queues.
-->
<script lang="ts">
	import { untrack } from 'svelte';
	import type { QueueSettings, QueueSettingsAnswer, QueueSettingsOutcome } from '#lib/api/appClient.ts';
	import { ApiError } from '#lib/api/client.ts';
	import EventEnded from '#lib/components/EventEnded.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import { OTHER_PERSON, session } from '#lib/session/session.svelte.ts';
	import { managerAddress, publicAddress, QUEUES_PATH } from '../place.ts';
	import { formOf, MODES, scheduleText, valuesOf, type SettingsForm } from '../settingsForm.ts';

	let { evt }: { evt: string } = $props();

	let answer = $state.raw<QueueSettingsAnswer | null>(null);
	let error = $state.raw<ApiError | null>(null);
	let attempt = $state(0);

	$effect(() => {
		void attempt;
		const cancel = new AbortController();
		error = null;
		session
			.get<QueueSettingsAnswer>(`/queue/settings?evt=${evt}`, cancel.signal)
			.then((loaded) => (answer = loaded))
			.catch((cause) => {
				if (!cancel.signal.aborted) error = cause instanceof ApiError ? cause : new ApiError('Não foi possível abrir as filas.', 0, null);
			});
		return () => cancel.abort();
	});
	const ownerIsBack = $derived(error?.code === OTHER_PERSON && session.problem === null);
	$effect(() => {
		if (ownerIsBack) untrack(() => attempt++);
	});

	// ---- The form --------------------------------------------------------------

	/** The queue being changed, "new" for one more, or null when the list is shown. */
	let editing = $state.raw<QueueSettings | 'new' | null>(null);
	let form = $state<SettingsForm | null>(null);
	let wrong = $state.raw<Record<string, string>>({});
	let said = $state.raw<{ kind: 'info' | 'danger'; text: string } | null>(null);
	let isSending = $state(false);
	let asksToDelete = $state(false);
	/** The event has ended: the settings are only shown. */
	const isLocked = $derived(answer?.finished === true);

	function edit(queue: QueueSettings | 'new') {
		if (answer === null) return;
		editing = queue;
		form = formOf(queue === 'new' ? answer.defaults : queue);
		wrong = {};
		said = null;
		asksToDelete = false;
		scrollTo(0, 0);
	}

	function close(text: string | null) {
		editing = null;
		form = null;
		said = text === null ? null : { kind: 'info', text };
	}

	async function send(method: 'POST' | 'PUT' | 'DELETE', path: string, body: Record<string, unknown>, done: string) {
		if (isSending) return;
		isSending = true;
		wrong = {};
		said = null;
		try {
			const outcome = await session.send<QueueSettingsOutcome>(method, path, body);
			if (answer !== null) answer = { ...answer, queues: outcome.queues };
			if (outcome.outcome === 'done') {
				close(done);
				return;
			}
			said = { kind: 'danger', text: outcome.message ?? 'Nada foi salvo.' };
			// Somebody else saved: what they saved is under what this person typed.
			// Saving again, having read the message, is then on purpose.
			const current = outcome.queues.find(({ id }) => editing !== null && editing !== 'new' && id === editing.id);
			if (current !== undefined) editing = current;
		} catch (cause) {
			wrong = cause instanceof ApiError ? cause.fields : {};
			said = { kind: 'danger', text: cause instanceof ApiError ? cause.message : 'Nada foi salvo.' };
		} finally {
			isSending = false;
			asksToDelete = false;
		}
	}

	function save(event: SubmitEvent) {
		event.preventDefault();
		if (form === null || editing === null) return;
		const values = valuesOf(form);
		if (editing === 'new') void send('POST', `/queue/settings?evt=${evt}`, values, `Fila "${values.name}" criada.`);
		else void send('PUT', `/queue/settings?evt=${evt}&id=${editing.id}`, { ...values, seen: editing.seen }, `Fila "${values.name}" salva.`);
	}
</script>

{#snippet problem(field: string)}
	<p class="wrong" id="{field}-wrong">{wrong[field] ?? ''}</p>
{/snippet}

{#snippet yesNo(label: string, help: string, isOn: boolean, set: (value: boolean) => void)}
	<label class="choice">
		<input type="checkbox" checked={isOn} onchange={(event) => set(event.currentTarget.checked)} />
		<span><strong>{label}</strong><small>{help}</small></span>
	</label>
{/snippet}

{#if error !== null && answer === null}
	<h1>Configurar filas</h1>
	{#if error.httpStatus === 403 && error.code !== OTHER_PERSON}
		<Notice kind="warn" title="Você não configura as filas deste evento">
			Se deveria, fale com quem organiza o evento. <a href={QUEUES_PATH}>Ver as minhas filas</a>
		</Notice>
	{:else}
		<Notice kind="danger" title="Não foi possível abrir as filas">{error.message}</Notice>
		<button type="button" class="button retry" onclick={() => attempt++}>Tentar de novo</button>
	{/if}
{:else if form !== null && editing !== null}
	{@const queue = editing}
	{@const current = form}
	<h1>{queue === 'new' ? 'Nova fila' : isLocked ? 'Ajustes da fila' : 'Mudar a fila'}</h1>
	{#if isLocked}<EventEnded />{/if}
	<form onsubmit={save}>
		<fieldset class="all" disabled={isLocked}>
			<label class="field" for="name">Nome</label>
			<input id="name" type="text" bind:value={current.name} maxlength="45" autocomplete="off" aria-describedby="name-wrong" />
			{@render problem('name')}

			<fieldset>
				<legend>Quando a fila dá senhas</legend>
				{#each MODES as { mode, label, help } (mode)}
					<label class="choice">
						<input type="radio" name="mode" value={mode} bind:group={current.mode} />
						<span><strong>{label}</strong><small>{help}</small></span>
					</label>
				{/each}
				{@render problem('mode')}
				<!-- Always there, so that choosing another mode moves nothing. -->
				<div class="times">
					<div>
						<label class="field" for="opens">Abre em</label>
						<input id="opens" type="datetime-local" bind:value={current.opensAt} disabled={current.mode !== 'opens_at'} aria-describedby="opens_at-wrong" />
						{@render problem('opens_at')}
					</div>
					<div>
						<label class="field" for="closes">Fecha em</label>
						<input id="closes" type="datetime-local" bind:value={current.closesAt} disabled={current.mode !== 'opens_at' && current.mode !== 'closes_at'} aria-describedby="closes_at-wrong" />
						{@render problem('closes_at')}
					</div>
				</div>
				<p class="help">No horário de Brasília.</p>
			</fieldset>

			<fieldset>
				<legend>Regras</legend>
				{@render yesNo('A equipe pode ir para o fim', 'Ela entrega a senha e recebe a última da fila, quantas vezes quiser, também depois de chamada.', current.allowsSwap, (value) => (current.allowsSwap = value))}
				{@render yesNo('Um carro pode ter mais de uma senha', 'Desligado, só pode tirar outra depois que a primeira terminar.', current.allowsMultiple, (value) => (current.allowsMultiple = value))}
				{@render yesNo('Pode chamar outro com alguém na porta', 'Desligado, é preciso resolver quem está em espera antes de chamar o próximo.', current.callsWhileWaiting, (value) => (current.callsWhileWaiting = value))}
				{@render yesNo('Quem é posto em espera tem um tempo para chegar', 'Quando o tempo acaba, o carro fica vermelho na tela, e quem cuida da fila decide.', current.hasLimit, (value) => (current.hasLimit = value))}
				<div class="limit">
					<label for="minutes">Minutos</label>
					<input id="minutes" type="number" min="0" max="600" bind:value={current.minutes} disabled={!current.hasLimit} aria-describedby="wait_seconds-wrong" />
					<label for="seconds">Segundos</label>
					<input id="seconds" type="number" min="0" max="59" bind:value={current.seconds} disabled={!current.hasLimit} aria-describedby="wait_seconds-wrong" />
				</div>
				{@render problem('wait_seconds')}
			</fieldset>

		</fieldset>

		<p class="said {said?.kind ?? ''}" role="status">{said?.text ?? ''}</p>
		<div class="end">
			{#if !isLocked}<button type="submit" class="button primary" disabled={isSending}>Salvar</button>{/if}
			<button type="button" class="button" onclick={() => close(null)}>{isLocked ? 'Voltar' : 'Voltar sem salvar'}</button>
			{#if !isLocked && queue !== 'new' && queue.numbers_given === 0}
				{#if asksToDelete}
					<button type="button" class="button danger" disabled={isSending} onclick={() => send('DELETE', `/queue/settings?evt=${evt}&id=${queue.id}`, {}, `Fila "${queue.name}" apagada.`)}>Apagar mesmo</button>
				{:else}
					<button type="button" class="button quiet" onclick={() => (asksToDelete = true)}>Apagar a fila</button>
				{/if}
			{/if}
		</div>
	</form>
{:else}
	<h1>Configurar filas</h1>
	<p class="said {said?.kind ?? ''}" role="status">{said?.text ?? ''}</p>
	{#if answer === null}
		<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 240px"></span></div>
	{:else}
		{#if isLocked}<EventEnded />{/if}
		<ul>
			{#each answer.queues as queue (queue.id)}
				<li>
					<h2>{queue.name}</h2>
					<p>{scheduleText(queue)}</p>
					<p class="help">Fila {queue.id} de {evt} · {queue.numbers_given === 1 ? '1 senha dada' : `${queue.numbers_given} senhas dadas`}</p>
					<div class="links">
						<button type="button" class="button" aria-label="{isLocked ? 'Ajustes da' : 'Mudar a'} fila {queue.name}" onclick={() => edit(queue)}>{isLocked ? 'Ajustes' : 'Mudar'}</button>
						<a class="button" href={managerAddress({ evt, id: queue.id })}>Gerenciar</a>
						<a class="button" href={publicAddress({ evt, id: queue.id })}>Ver</a>
					</div>
				</li>
			{/each}
		</ul>
		{#if answer.queues.length === 0}<p>Este evento ainda não tem filas.</p>{/if}
		{#if !isLocked}<button type="button" class="button primary new" onclick={() => edit('new')}>Criar uma fila</button>{/if}
	{/if}
{/if}

<style>
	fieldset.all {
		margin: 0;
		padding: 0;
		border: 0;
	}
	h1 {
		font: 700 32px/40px var(--font-display);
	}
	h2 {
		overflow-wrap: anywhere;
		font: 600 20px/28px var(--font-data);
	}
	ul {
		display: grid;
		gap: var(--space-3);
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-4);
		border-radius: var(--radius-panel);
		background: var(--surface);
	}
	.links,
	.end {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-top: var(--space-3);
	}
	.new,
	.retry {
		margin-top: var(--space-4);
	}
	.help {
		color: var(--ink-muted);
		font-size: 14px;
	}
	.field,
	.limit label {
		font: 600 15px/20px var(--font-data);
	}
	form {
		margin-top: var(--space-4);
	}
	input[type='text'],
	input[type='datetime-local'],
	input[type='number'] {
		width: 100%;
		height: var(--size-touch);
		margin-top: var(--space-1);
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 500 17px/24px var(--font-data);
	}
	input:disabled {
		opacity: 0.5;
	}
	fieldset {
		min-width: 0;
		margin: var(--space-3) 0 0;
		padding: 0;
		border: 0;
	}
	legend {
		padding: 0;
		font: 600 20px/28px var(--font-data);
	}
	.choice {
		display: flex;
		gap: var(--space-3);
		min-height: var(--size-touch);
		padding: var(--space-2) 0;
	}
	.choice input {
		flex: none;
		width: 22px;
		height: 22px;
		margin: 1px 0 0;
		accent-color: var(--action);
	}
	.choice strong {
		display: block;
		font: 600 16px/24px var(--font-data);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	.times {
		display: grid;
		gap: 0 var(--space-4);
	}
	@media (min-width: 600px) {
		.times {
			grid-template-columns: 1fr 1fr;
		}
	}
	.limit {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		padding-left: 34px;
	}
	.limit input {
		width: 80px;
	}
	.wrong {
		min-height: 20px;
		color: var(--danger);
		font: 600 14px/20px var(--font-data);
	}
	.said {
		min-height: 48px;
		align-content: center;
		font: 600 16px/24px var(--font-data);
	}
	.said.danger {
		color: var(--danger);
	}
	.said.info {
		color: var(--ok);
	}
	.button.danger {
		border-color: var(--danger);
		color: var(--danger);
	}
</style>
