<!--
	The questions of one item, such as the diet. Short: only "Enviar" saves.

	What they told us before is filled in. For a sensitive answer the consent
	is not: they give it each time.
-->
<script lang="ts">
	import { tick } from 'svelte';
	import { beforeNavigate } from '$app/navigation';
	import type { components } from '#lib/api/app-api.d.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import { FormDraft } from '../formDraft.svelte.ts';
	import { signupPath } from '../nextStep.ts';
	import Questions from './Questions.svelte';

	let { data, query, onsent }: { data: components['schemas']['VolunteerItem']; query: string; onsent: () => void } = $props();
	// svelte-ignore state_referenced_locally (another item makes another form: see the page)
	const draft = new FormDraft({ form: data.form, privacy: null, answers: data.answers, saved: null, kept: [] }, '/volunteer/signup/item', query, false);
	let keeps = $state(false);
	let box = $state<HTMLElement>();
	let isSent = false;

	async function send(event: SubmitEvent) {
		event.preventDefault();
		if ((await draft.send({ keep: keeps })) !== null) {
			isSent = true;
			return onsent();
		}
		await tick();
		const wrong = box?.querySelector<HTMLElement>('[data-wrong="true"]');
		wrong?.scrollIntoView({ block: 'center' });
		wrong?.querySelector<HTMLElement>('input, textarea, button')?.focus({ preventScroll: true });
	}

	beforeNavigate(({ willUnload, cancel }) => {
		if (!willUnload && !isSent && draft.hasUnsaved && !confirm('Sair sem enviar? O que você respondeu será perdido.')) cancel();
	});
</script>

<svelte:window
	onbeforeunload={(event) => {
		if (!isSent && draft.hasUnsaved) event.preventDefault();
	}}
/>

<form novalidate onsubmit={send} bind:this={box}>
	{#if data.filled_from === 'last_time'}<Notice title="Preenchemos com o que você guardou do último evento">Confira antes de enviar.</Notice>
	{:else if data.filled_from === 'signup'}<Notice title="Preenchemos com o que você disse na inscrição">Confira e envie, para confirmar.</Notice>{/if}
	{#each draft.sections as section (section.number)}
		<section>
			<!-- One section with the name of the page itself says nothing new. -->
			{#if data.form.sections.length > 1}<h3>{section.title}</h3>{/if}
			{#if section.help}<p class="help">{section.help}</p>{/if}
			<Questions questions={section.questions} {draft} />
		</section>
	{/each}
	{#if data.may_keep}
		<label class="choice"><input type="checkbox" bind:checked={keeps} /> Guardar para o próximo evento</label>
		<!-- This is what they agree to when they tick it, so it is here and not in the consent: that one is also shown where there is no such choice. -->
		<p class="help">
			Fica uma cópia em sigilo, que só você vê e pode apagar no seu perfil quando quiser. Na próxima vez ela já vem preenchida, para você conferir. Depois de algum tempo sem uso, ela é apagada.
			{data.has_kept ? 'Se não marcar, apagamos a cópia que está guardada.' : 'Se não marcar, não fica cópia nenhuma.'}
		</p>
	{/if}
	<!-- Always as tall, whatever it says. -->
	<p class="status" class:bad={draft.status.kind === 'failed'} role="status">{draft.statusText}</p>
	<div class="actions">
		<button type="submit" class="button primary" disabled={draft.isSending}>Enviar</button>
		<a class="button quiet" href={signupPath(data.event.code)}>Voltar para a minha inscrição</a>
	</div>
</form>

{#if draft.refusal !== ''}
	<ConfirmDialog title="As respostas não foram enviadas" confirmLabel="Recarregar a página" cancelLabel="Fechar" confirm={async () => {
		isSent = true;
		location.reload();
	}} onclose={() => (draft.refusal = '')}>
		<p>{draft.refusal}</p>
	</ConfirmDialog>
{/if}

<style>
	section {
		margin-top: var(--space-4);
	}
	h3 {
		margin: 0 0 var(--space-1);
		font: 700 22px/28px var(--font-display);
	}
	.help {
		margin-top: var(--space-1);
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	.status {
		min-height: 44px;
		margin-top: var(--space-4);
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 20px;
	}
	.status.bad {
		color: var(--danger);
	}
	.actions {
		display: grid;
		gap: var(--space-2);
	}
	@media (min-width: 600px) {
		.actions {
			display: flex;
		}
	}
</style>
