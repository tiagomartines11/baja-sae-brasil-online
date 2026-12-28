<!--
	Who wrote what about their food, and what the kitchen calls it. What each
	person wrote is shown as it is, and nothing here changes it.
	It asks first what for, which is written down with who read whose answer.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { listAddress } from './addresses.ts';
	import { afterNaming, API, listed, waitingTexts, type Kitchen, type KitchenPeople, type KitchenText } from './kitchen.ts';
	import NameDialog from './NameDialog.svelte';

	let { round }: { round: Kitchen } = $props();

	let purpose = $state('');
	/** Reading less is better: the ones with a name already are only for who asks. */
	let onlyUnnamed = $state(true);
	let list = $state.raw<KitchenPeople | null>(null);
	/** Another list: its rows are new ones, and none of them slides to where it is now. */
	let lists = $state(0);
	let isBusy = $state(false);
	let error = $state('');
	let outcome = $state('');
	let naming = $state.raw<{ person: string; text: KitchenText } | null>(null);

	const messageOf = (cause: unknown) => (cause instanceof ApiError ? Object.values(cause.fields).join(' ') || cause.message : 'Não deu certo. Tente de novo em instantes.');

	async function open(event: SubmitEvent) {
		event.preventDefault();
		isBusy = true;
		error = outcome = '';
		try {
			list = await session.send<KitchenPeople>('POST', `${API}/people`, { round: round.id, purpose, only_unnamed: onlyUnnamed });
			lists++;
		} catch (cause) {
			error = messageOf(cause);
		} finally {
			isBusy = false;
		}
	}

	/** Throws when it was not done. */
	async function save(person: string, text: KitchenText, names: string[]) {
		const saved = await session.send<{ names: string[] }>('POST', `${API}/name`, { round: round.id, form: text.form, question: text.question, names });
		if (list !== null) list = afterNaming(list, text, saved.names);
		error = '';
		outcome = saved.names.length === 0 ? `${person}: ficou sem nome.` : `${person}: ${listed(saved.names)}.`;
	}

	/** @param next where the keyboard goes: the button that was pressed is gone afterwards */
	async function confirm(person: string, text: KitchenText, next: Element | null) {
		isBusy = true;
		try {
			await save(person, text, text.suggestion);
			if (next instanceof HTMLElement) next.focus();
		} catch (cause) {
			outcome = '';
			error = messageOf(cause);
		} finally {
			isBusy = false;
		}
	}
</script>

<p><a class="back" href={listAddress(round.id)}>Voltar para a lista da cozinha</a></p>
<p>Cada pessoa escreve do seu jeito. Diga aqui como a cozinha deve ler cada texto, e a lista soma por esses nomes. O que a pessoa escreveu não muda.</p>

<form onsubmit={open}>
	<label class="field">
		<span>Para que você precisa ver isto?</span>
		<input class="input" maxlength="120" autocomplete="off" bind:value={purpose} />
	</label>
	<label class="choice"><input type="checkbox" bind:checked={onlyUnnamed} /><span>Só quem escreveu algo ainda sem nome</span></label>
	<p class="hint">Fica registrado quem viu, quando e para quê.</p>
	<button type="submit" class="button" disabled={isBusy}>Ver respostas</button>
</form>

<!-- Always there, and always as tall: a message does not push the list. In sight also far down it. -->
<p class="message" class:is-error={error !== ''} role="status">{error || outcome}</p>

{#if list !== null}
	{@const waiting = waitingTexts(list.people)}
	<p class="count">{waiting === 0 ? 'Nenhum texto sem nome nesta lista.' : waiting === 1 ? '1 texto ainda sem nome.' : `${waiting} textos ainda sem nome.`}</p>
	{#key lists}
		<ul class="people">
			{#each list.people as person (person.id)}
				<li>
					<h2>{person.name}</h2>
					<p class="hint">
						{person.days.length > 0 ? person.days.map(dayLabel).join('; ') : 'Ainda sem dia de trabalho'}{person.is_confirmed ? '' : '. Respondeu ao se inscrever, e ainda não confirmou'}
					</p>
					{#if person.ticked.length > 0}<p>Marcou: {listed(person.ticked)}.</p>{/if}
					{#if person.is_untold}<p>Marcou “Outra” e não escreveu qual. Pergunte à pessoa.</p>{/if}
					{#each person.texts as text (`${text.form}-${text.question}`)}
						<div class="text">
							<blockquote>{text.text}</blockquote>
							<div class="names">
								{#if text.names.length > 0}
									<p>Para a cozinha: <strong>{listed(text.names)}</strong></p>
								{:else if text.suggestion.length > 0}
									<p>Ainda sem nome. Outro texto igual é <strong>{listed(text.suggestion)}</strong>. Este também?</p>
								{:else}
									<p>Ainda sem nome</p>
								{/if}
								<!-- First the one that is always there: it stays where it is when the other goes. -->
								<div class="buttons">
									<button type="button" class="button" aria-label="{text.names.length > 0 ? 'Mudar nome' : 'Dar nome'}: {person.name}" onclick={() => (naming = { person: person.name, text })}>{text.names.length > 0 ? 'Mudar nome' : 'Dar nome'}</button>
									{#if text.names.length === 0 && text.suggestion.length > 0}
										<button type="button" class="button" disabled={isBusy} aria-label="Confirmar {listed(text.suggestion)}: {person.name}" onclick={(event) => confirm(person.name, text, event.currentTarget.previousElementSibling)}>Confirmar</button>
									{/if}
								</div>
							</div>
						</div>
					{/each}
				</li>
			{/each}
		</ul>
	{/key}
{/if}

{#if naming !== null}
	{@const { person, text } = naming}
	<NameDialog {person} {text} known={list?.names ?? []} save={(names) => save(person, text, names)} onclose={() => (naming = null)} />
{/if}

<style>
	.back {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
	}
	form {
		display: grid;
		gap: var(--space-2);
		max-width: 480px;
		margin-top: var(--space-4);
	}
	form .button {
		justify-self: start;
	}
	.field {
		display: grid;
		gap: var(--space-1);
	}
	.hint {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.message {
		position: sticky;
		top: 0;
		min-height: 48px;
		background: var(--bg);
		margin: var(--space-3) 0;
		line-height: 24px;
	}
	.is-error {
		color: var(--danger);
	}
	.count {
		font-weight: 600;
	}
	.people {
		margin: var(--space-2) 0 0;
		padding: 0;
		list-style: none;
	}
	.people li {
		padding: var(--space-4) 0;
		border-top: 1px solid var(--line);
	}
	h2 {
		font: 600 18px/28px var(--font-data);
		overflow-wrap: anywhere;
	}
	.text {
		margin-top: var(--space-2);
	}
	blockquote {
		margin: 0;
		padding-left: var(--space-3);
		border-left: 3px solid var(--line-strong);
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	/* As tall with a name, without one, and with a suggestion: naming one text does not move the next. */
	.names {
		display: grid;
		align-content: start;
		gap: var(--space-2);
		min-height: 100px;
		margin-top: var(--space-2);
	}
	.names p {
		overflow-wrap: anywhere;
	}
	/* On a phone, right under what the person wrote: the words below grow without moving them. */
	.buttons {
		display: flex;
		order: -1;
		flex-wrap: wrap;
		gap: var(--space-2);
	}
	/* As wide for "Dar nome" as for "Mudar nome". */
	.buttons button {
		width: 128px;
	}
	@media (min-width: 720px) {
		.names {
			grid-template-columns: 1fr 264px;
			align-content: start;
			min-height: 56px;
		}
		.buttons {
			order: 0;
		}
	}
</style>
