<!--
	/meus-dados: what we have about the person, and the two things they change
	right here. Not under /voluntarios on purpose: team members will use it too.
-->
<script lang="ts">
	import { site } from '#site';
	import type { components } from '#lib/api/app-api.d.ts';
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import AnswerList from '#lib/screens/voluntarios/components/AnswerList.svelte';
	import { REGISTRATION_PATH } from '#lib/screens/voluntarios/nextStep.ts';
	import { goWhenUnknown } from '#lib/screens/voluntarios/unknownPerson.svelte.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';

	type MyData = components['schemas']['MyData'];

	const screen = loadScreen<MyData>(() => '/my-data');
	goWhenUnknown(screen);

	const LEVELS: Record<string, string> = {
		tecnico: 'Técnico', graduacao: 'Graduação', especializacao: 'Especialização', mestrado: 'Mestrado', doutorado: 'Doutorado'
	};
	const line = (parts: (string | number | null)[]) => parts.filter((part) => part !== null && part !== '').join(', ');

	function rows(data: MyData) {
		const row = (question: string, lines: (string | null)[]) => ({ key: question, question, lines: lines.filter((text) => text !== null) });
		return [
			row('Nome', [data.name]),
			row('Como prefere ser chamado', [data.nickname]),
			row('E-mail', data.emails.map(({ email, is_main }) => (is_main && data.emails.length > 1 ? `${email} (escrevemos para este)` : email))),
			row('Telefone', [data.phone]),
			row('CPF', [data.cpf]),
			row('Identidade', [data.identity_checked ? 'Conferida' : 'Ainda não conferida']),
			row('Formação', data.education.map((e) => line([LEVELS[e.level] ?? e.level, e.course, e.school, e.year, e.finished === false ? 'em andamento' : null]))),
			row('Vínculo com equipes', [data.team_relation]),
			...(data.teams.length === 0 ? [] : [row('Equipes no histórico', data.teams.map((t) => line([t.kind, t.team, t.school])))]),
			row('Áreas de experiência', data.areas)
		];
	}

	let isBusy = $state(false);
	let isDeleting = $state(false);
	let error = $state('');

	async function setInvitations(receive: boolean) {
		isBusy = true;
		error = '';
		try {
			const answer = await session.send<{ receives_invitations: boolean }>('PUT', '/my-data/invitations', { receive });
			if (screen.data !== null) screen.data = { ...screen.data, ...answer };
		} catch (cause) {
			error = cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.';
		} finally {
			isBusy = false;
		}
	}
	async function deleteKept() {
		await session.send('DELETE', '/my-data/kept-answers', {});
		if (screen.data !== null) screen.data = { ...screen.data, kept_answers: [] };
	}
</script>

<svelte:head><title>Meus dados - {site.name}</title></svelte:head>

<div class="page">
	<h1>Meus dados</h1>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver os seus dados.">
		{#snippet children(data: MyData)}
			<AnswerList rows={rows(data)} blank="Não informado" />
			<p class="actions"><a class="button" href={REGISTRATION_PATH}>Corrigir meus dados</a></p>

			<h2>Alimentação</h2>
			{#if data.kept_answers.length > 0}
				<p>Você pediu para guardarmos estas respostas para o próximo evento.</p>
				<AnswerList rows={data.kept_answers.map((kept, index) => ({ key: String(index), question: kept.question, lines: [kept.answer] }))} />
				<p class="actions"><button type="button" class="button" onclick={() => (isDeleting = true)}>Apagar</button></p>
			{:else}
				<p>Não guardamos nenhuma resposta sobre a sua alimentação.</p>
			{/if}

			<h2>Convites</h2>
			<p class="invitations">{data.receives_invitations ? 'Você recebe convites por e-mail quando as inscrições de voluntários abrem.' : 'Você não recebe convites por e-mail.'}</p>
			<p class="actions">
				<button type="button" class="button" disabled={isBusy} onclick={() => setInvitations(!data.receives_invitations)}>
					{data.receives_invitations ? 'Parar de receber convites' : 'Voltar a receber convites'}
				</button>
			</p>
			<p class="error" role="alert">{error}</p>

			{#if isDeleting}
				<ConfirmDialog title="Apagar as respostas guardadas?" confirmLabel="Apagar" confirm={deleteKept} onclose={() => (isDeleting = false)}>
					<p>Na próxima inscrição, você responde de novo.</p>
				</ConfirmDialog>
			{/if}
		{/snippet}
	</LoadedPage>
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-3);
		font: 700 32px/40px var(--font-display);
	}
	h2 {
		margin: var(--space-8) 0 var(--space-2);
		font: 600 20px/28px var(--font-data);
	}
	.actions {
		margin-top: var(--space-4);
	}
	/* One sentence has two lines on a phone and the other has one. */
	@media (max-width: 599px) {
		.invitations {
			min-height: 48px;
		}
	}
	.error {
		min-height: 48px;
		margin-top: var(--space-2);
		color: var(--danger);
	}
</style>
