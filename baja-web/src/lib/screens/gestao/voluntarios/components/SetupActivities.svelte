<!-- The program's catalogue as a tree, with the activities of the round ticked. -->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import { askBeforeLeaving } from '#lib/screens/perfil/askBeforeLeaving.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { RoundActivities } from '../roundActivities.svelte.ts';
	import { counted } from '../rounds.ts';
	import type { SetupRound } from '../setup.ts';
	import { API } from '../words.ts';

	let { program, round, onsaved }: { /** Its code. */ program: string; round: SetupRound; onsaved: (round: SetupRound) => void } = $props();
	const editor = $derived(new RoundActivities(round.activities));
	askBeforeLeaving(() => editor.changes > 0);

	let isBusy = $state(false);
	let message = $state<{ text: string; isError: boolean }>({ text: '', isError: false });

	async function save() {
		isBusy = true;
		message = { text: '', isError: false };
		try {
			onsaved(await session.send<SetupRound>('POST', `${API}/setup/activities?prog=${program}`, { round: round.id, seen: round.mark, activities: editor.chosen }));
			message = { text: 'Salvo.', isError: false };
		} catch (cause) {
			message = { text: cause instanceof ApiError ? Object.values(cause.fields).join(' ') || cause.message : 'Não deu certo. Tente de novo em instantes.', isError: true };
		} finally {
			isBusy = false;
		}
	}
</script>

<p class="intro">Marque as que esta parte do evento tem. “Aparece na inscrição”: o voluntário pode escolher. “Avalia equipes”: quem é de uma equipe não pode ficar nela.</p>
<fieldset disabled={!round.may_change || isBusy}>
	<legend class="visually-hidden">Atividades de {round.name}</legend>
	<ul>
		{#each round.activities as activity (activity.id)}
			{@const now = editor.of(activity)}
			<li style:padding-left="{activity.level * 20}px">
				<label class="main">
					<input type="checkbox" checked={now.is_in_round} disabled={activity.held_by !== null} onchange={(change) => editor.change(activity, { is_in_round: change.currentTarget.checked })} />
					<span>{activity.name}{#if activity.held_by !== null}<small>Não pode sair: {activity.held_by}.</small>{/if}</span>
				</label>
				<!-- On a wide screen always there, so that ticking moves nothing. -->
				<span class="more" class:off={!now.is_in_round}>
					<label><input type="checkbox" checked={now.is_shown} disabled={!now.is_in_round} onchange={(change) => editor.change(activity, { is_shown: change.currentTarget.checked })} /> Aparece na inscrição<span class="visually-hidden">: {activity.name}</span></label>
					<label><input type="checkbox" checked={now.judges_teams} disabled={!now.is_in_round} onchange={(change) => editor.change(activity, { judges_teams: change.currentTarget.checked })} /> Avalia equipes<span class="visually-hidden">: {activity.name}</span></label>
				</span>
			</li>
		{/each}
	</ul>
</fieldset>
<p class="message" class:error={message.isError} role={message.isError ? 'alert' : 'status'}>{message.text}</p>
{#if round.may_change}
	<button type="button" class="button primary" disabled={isBusy || editor.changes === 0} onclick={save}>{isBusy ? 'Salvando…' : 'Salvar as atividades'}</button>
	<p class="muted">{editor.changes === 0 ? 'Nada mudou.' : `${counted(editor.changes, 'mudança', 'mudanças')} para salvar.`}</p>
{/if}

<style>
	.intro {
		margin-bottom: var(--space-3);
	}
	fieldset {
		min-width: 0;
		margin: 0;
		padding: 0;
		border: 0;
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 0 var(--space-4);
		border-top: 1px solid var(--line);
	}
	label {
		display: inline-flex;
		align-items: center;
		gap: var(--space-2);
		min-height: 44px;
		cursor: pointer;
	}
	.main {
		flex: 1 1 260px;
		overflow-wrap: anywhere;
	}
	input {
		flex: none;
		width: 20px;
		height: 20px;
		margin: 0;
		accent-color: var(--action);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	.more {
		display: flex;
		flex-wrap: wrap;
		gap: 0 var(--space-4);
		font-size: 15px;
	}
	.off {
		visibility: hidden;
	}
	/* On a phone it is a line of its own: 50 empty ones would be too long a page. */
	@media (max-width: 640px) {
		.off {
			display: none;
		}
	}
	.message {
		min-height: 48px;
		margin: var(--space-3) 0 var(--space-1);
	}
	.error {
		color: var(--danger);
	}
	.muted {
		margin-top: var(--space-1);
		color: var(--ink-muted);
	}
</style>
