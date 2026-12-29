<!--
	One thing a round asks after the selection: a new one, or changing one. HR
	writes it, reads what it does to people, and only then saves. Going back
	from there loses nothing.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { ITEM_KIND, readReminders, type ItemKind, type SetupItem, type SetupRound } from '../setup.ts';
	import { API } from '../words.ts';

	let { program, round, item, kind: first = 'equipe', onclose }: { /** Its code. */ program: string; round: SetupRound; /** Null: a new one. */ item: SetupItem | null; /** Of a new one. */ kind?: ItemKind; /** @param saved the round after it, or null: nothing was saved */ onclose: (saved: SetupRound | null) => void } = $props();

	const KINDS = Object.keys(ITEM_KIND) as ItemKind[];
	// svelte-ignore state_referenced_locally (it starts from these, and is typed over)
	const [isNew, start] = [item === null, item ?? { name: first === 'confirmacao' ? ITEM_KIND.confirmacao.name : '', help: null, kind: first, deadline: null, reminders: first === 'confirmacao' ? '7,3,1' : null, days_for_called: null, is_active: true }];
	let kind = $state<ItemKind>(start.kind);
	let name = $state(start.name);
	let help = $state(start.help ?? '');
	let deadline = $state(start.deadline ?? '');
	let reminders = $state((start.reminders ?? '').replaceAll(',', ', '));
	let called = $state<number | null>(start.days_for_called);
	let isActive = $state(start.is_active);
	let form = $state<number | null>(null);
	let text = $state<number | null>(null);

	let step = $state<'writing' | 'reading'>('writing');
	let effects = $state.raw<string[]>([]);
	/** Set when the window that is closing leads somewhere. */
	let next: 'reading' | null = null;
	let saved: SetupRound | null = null;
	/** The list changes its height, so it changes only when the person closes the window. */
	let receipt = $state('');

	const hasConfirmation = $derived(round.items.some((one) => one.kind === 'confirmacao' && one.is_active));
	function sent() {
		const days = readReminders(reminders);
		if (days === undefined) throw new ApiError('Lembretes: escreva os dias antes do prazo, como 7, 3, 1.', 0, null);
		return { round: round.id, name: name.trim(), help: help.trim() || null, deadline: deadline || null, reminders: deadline === '' ? null : days, days_for_called: deadline === '' ? null : called };
	}
	async function write() {
		if (item === null) {
			saved = await session.send<SetupRound>('POST', `${API}/setup/items?prog=${program}`, { ...sent(), kind, form: kind === 'perguntas' ? form : null, text: kind === 'documento' ? text : null });
			receipt = 'Adicionado.';
			return;
		}
		const change = { ...sent(), item: item.id, is_active: isActive };
		({ effects } = await session.send<{ effects: string[] }>('POST', `${API}/setup/item/review?prog=${program}`, change));
		if (effects.length > 0) next = 'reading';
		else await save();
	}
	async function save() {
		saved = await session.send<SetupRound>('POST', `${API}/setup/item?prog=${program}`, { ...sent(), item: item?.id, is_active: isActive, seen: item?.mark });
		receipt = 'Salvo.';
	}
	function closed() {
		if (step === 'writing' && next === 'reading') [step, next] = ['reading', null];
		else if (step === 'reading' && saved === null) step = 'writing';
		else onclose(saved);
	}
</script>

{#if step === 'writing'}
	<ConfirmDialog title={isNew ? 'O que pedir a mais?' : (item?.name ?? '')} confirmLabel={isNew ? 'Adicionar' : 'Continuar'} errorLines={3} confirm={write} {receipt} onclose={closed}>
		{#if isNew}
			<label>
				<span>Tipo</span>
				<select class="input" bind:value={kind}>
					{#each KINDS as one (one)}<option value={one} disabled={one === 'confirmacao' && hasConfirmation}>{ITEM_KIND[one].name}</option>{/each}
				</select>
			</label>
			<!-- Room for the longest, so that choosing moves nothing. -->
			<p class="kind">{ITEM_KIND[kind].text}</p>
			{#if kind === 'perguntas'}
				<label><span>Quais perguntas</span><select class="input" bind:value={form}><option value={null} disabled>Escolha</option>{#each round.forms as one (one.id)}<option value={one.id}>{one.name} ({one.used_in})</option>{/each}</select></label>
			{:else if kind === 'documento'}
				<label><span>Qual documento</span><select class="input" bind:value={text}><option value={null} disabled>Escolha</option>{#each round.texts as one (one.id)}<option value={one.id}>{one.title} (versão {one.version})</option>{/each}</select></label>
			{/if}
		{:else}
			<p>{ITEM_KIND[kind].name}. O tipo não muda: para outro, desligue este e adicione um novo.</p>
			<label class="choice"><input type="checkbox" bind:checked={isActive} /> Pedir este item</label>
		{/if}
		<label><span>Nome, como a pessoa lê</span><input class="input" maxlength="120" bind:value={name} /></label>
		<label><span>Explicação (se precisar)</span><textarea class="input" rows="2" maxlength="500" bind:value={help}></textarea></label>
		<label><span>Prazo</span><input class="input" type="datetime-local" max="9999-12-31T23:59" bind:value={deadline} /></label>
		<label><span>Lembretes por e-mail, dias antes do prazo</span><input class="input" inputmode="numeric" placeholder="7, 3, 1" disabled={deadline === ''} bind:value={reminders} /></label>
		<label><span>Dias para quem for chamado depois</span><input class="input" type="number" min="1" max="90" disabled={deadline === ''} bind:value={called} /></label>
	</ConfirmDialog>
{:else}
	<ConfirmDialog title="O que isto muda" confirmLabel="Salvar" cancelLabel="Voltar" errorLines={3} confirm={save} {receipt} onclose={closed}>
		{#each effects as effect, index (index)}<p>{effect}</p>{/each}
	</ConfirmDialog>
{/if}

<style>
	label:not(.choice) {
		display: grid;
		gap: var(--space-1);
		font-size: 15px;
	}
	.kind {
		min-height: 48px;
		color: var(--ink-muted);
	}
</style>
