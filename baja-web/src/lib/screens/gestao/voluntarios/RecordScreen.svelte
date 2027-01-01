<!--
	One registration and its person: what helps to decide, the decision, and
	everything we have about them.

	A whole CPF, a diet or the reason of a standing are not on this page. They
	are asked for one at a time (RevealDialog).

	Who only reads gets less from the server, and no button (BAJAAPP-155).
-->
<script lang="ts">
	import { tick } from 'svelte';
	import Notice from '#lib/components/Notice.svelte';
	import StatusFlag from '#lib/components/StatusFlag.svelte';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import AnswerList from '#lib/screens/voluntarios/components/AnswerList.svelte';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { MANAGE_VOLUNTEERS_PATH } from '#lib/site/navigation.ts';
	import DecisionDialog, { type Decision } from './components/DecisionDialog.svelte';
	import Concerns from './components/Concerns.svelte';
	import EmailDialog from './components/EmailDialog.svelte';
	import EvaluateDialog from './components/EvaluateDialog.svelte';
	import ExceptionDialog from './components/ExceptionDialog.svelte';
	import IdentityDialog from './components/IdentityDialog.svelte';
	import HistoryBlocks from './components/HistoryBlocks.svelte';
	import HistoryDialog from './components/HistoryDialog.svelte';
	import MistakeDialog from './components/MistakeDialog.svelte';
	import NameDialog from './components/NameDialog.svelte';
	import RelationEvaluation from './components/RelationEvaluation.svelte';
	import RevealDialog from './components/RevealDialog.svelte';
	import RemovePhotoDialog from './components/RemovePhotoDialog.svelte';
	import ChangePhotoDialog from './components/ChangePhotoDialog.svelte';
	import Unpublished from './components/Unpublished.svelte';
	import { photoAddress, teamsAnswer } from '#lib/screens/perfil/cards.ts';
	import { API, CPF, educationLine, MEANS, pairAddress, PART_STATE, signsLine, standingLine, STATE, teamLine, toCheckLine, type ManagedProgram, type Registration, problemOf, profileProblems, relationState, seatLine } from './words.ts';

	let { program, id }: { program: ManagedProgram; id: string } = $props();
	const screen = loadScreen<Registration>(() => `${API}/registration?prog=${program.id}&id=${encodeURIComponent(id)}`);

	/** For a regional: the program whose HR decides the rank, and opens a registration again. */
	const above = $derived(program.registrations_of);

	type Reveal = { title: string; read: (purpose: string) => Promise<string[]> };
	let open = $state.raw<Decision | 'identity' | 'email' | 'relation' | 'name' | 'mistake' | 'correction' | 'exception' | 'photo' | 'new-photo' | null>(null);
	/** The line of the history that a dialog is about. */
	let line = $state.raw<Registration['history'][number] | null>(null);
	/** The event somebody was just let into. */
	let news = $state('');
	let reveal = $state.raw<Reveal | null>(null);
	let heading = $state<HTMLElement>();

	const ask = <Answer,>(path: string, body: object) => session.send<Answer>('POST', `${API}/registration/${path}?prog=${program.id}`, { id: Number(id), ...body });
	function openLine(what: 'mistake' | 'correction', fact: Registration['history'][number]) {
		line = fact;
		open = what;
	}
	const readCpf = (): Reveal => ({ title: 'CPF completo', read: async (purpose) => [(await ask<{ cpf: string | null }>('read-cpf', { purpose })).cpf ?? 'Não há CPF neste cadastro.'] });
	const readReason = (): Reveal => ({ title: 'Motivo da situação', read: async (purpose) => [(await ask<{ reason: string }>('read-standing-reason', { purpose })).reason] });
	const readAnswers = (signup: number): Reveal => ({
		title: 'Respostas reservadas',
		read: async (purpose) => {
			const { answers } = await ask<{ answers: { question: string; answer: string | null; is_confirmed: boolean }[] }>('read-answers', { signup, purpose });
			return answers.map((a) => `${a.question} ${a.answer === null ? 'Sem resposta' : a.is_confirmed ? a.answer : `${a.answer} (ainda não confirmada)`}`);
		}
	});

	// On a phone the rest of the record is below the decision. A decided
	// registration has fewer buttons and nothing to check, so the box keeps
	// the height it had, or everything below would jump up.
	let box = $state<HTMLElement>();
	let boxHeight = $state(0);
	$effect(() => {
		if (open !== null && box !== undefined) boxHeight = box.offsetHeight;
	});

	// The button that opened a dialog may be gone when the record comes back
	// changed, which is after the dialog closed. The keyboard then goes on
	// from the name, and the page does not scroll.
	let hasDecided = false;
	function closed() {
		open = null;
		hasDecided = true;
		void keepFocus();
	}
	async function keepFocus() {
		await tick();
		if (hasDecided && open === null && document.activeElement === document.body) heading?.focus({ preventScroll: true });
	}
	$effect(() => {
		if (screen.data !== null) void keepFocus();
	});

	const row = (question: string, lines: (string | null)[], problem?: string) => ({ key: question, question, lines: lines.filter((line) => line !== null && line !== '') as string[], problem });
	/** Each has its own row or section below. What is not one of them goes in a row of its own. */
	const SHOWN = ['identity.name', 'contact.phone', 'contact.emails', 'identity.cpf', 'education.items', 'teams.text', 'photo.photo'];
	const others = (problems: Map<string, string>) => [...problems].filter(([key]) => !SHOWN.some((field) => key === field || key.startsWith(`${field}.`))).map(([, problem]) => problem);
	/** With an account, the address is the forum's, and only the person changes it. */
	const mayCorrectEmail = ({ account }: Registration) => program.may_approve && account.state === 'none';
	const accountLine = ({ state, username }: Registration['account']) =>
		state === 'none' ? null : state === 'unknown' ? 'O fórum não respondeu. Recarregue a página.' : state === 'inactive' ? 'Ligada a uma conta que não está ativa' : username;
</script>

<p class="back"><a href="{MANAGE_VOLUNTEERS_PATH}?prog={program.id}">Voltar para a lista</a></p>
{#if screen.error?.code === 'forbidden' || screen.error?.code === 'invalid_parameter'}
	<Notice kind="warn" title="Este cadastro não existe, ou não é deste programa" />
{:else}
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver este cadastro.">
		{#snippet children(data: Registration)}
			{@const problems = profileProblems(data)}
			{@const isDecided = data.state === 'aprovado' || data.state === 'recusado'}
			<h1 bind:this={heading} tabindex="-1">{data.name}{#if data.nickname !== null}<span class="nickname">{data.nickname}</span>{/if}</h1>
			<div class="columns">
				<section class="decision" aria-label="Decisão" bind:this={box} style:min-height="{boxHeight}px">
					<p class="state"><StatusFlag kind={STATE[data.state].flag} text={STATE[data.state].text} /><span>{data.sent_at === null ? 'Nunca enviado' : `Enviado em ${momentLabel(data.sent_at)}`}</span></p>
					{#if data.duplicates !== null && (data.duplicates.pairs.length > 0 || data.duplicates.hidden > 0)}
						<h2>Pode ser a mesma pessoa que</h2>
						<ul>
							{#each data.duplicates.pairs as pair, index (index)}<li><a href={pairAddress(program.id, pair.id)}>{pair.name}</a> ({signsLine(pair.signs)}){#if pair.waiting_since !== null}. Esperando a pessoa confirmar desde {momentLabel(pair.waiting_since)}{/if}</li>{/each}
							{#if data.duplicates.hidden > 0}<li>{data.duplicates.hidden === 1 ? 'Uma pessoa' : `${data.duplicates.hidden} pessoas`} {above === null ? 'de outro programa, que você não pode ver' : `que não é deste regional. Quem decide é o RH da ${above.name}`}</li>{/if}
						</ul>
					{/if}
					<!-- Last, because it is what gets shorter: only the empty room before the buttons grows. -->
					{#if !isDecided && (data.to_check.length > 0 || data.waits_for_rank)}
						<h2>Para conferir</h2>
						<!-- A shorter list is another list: no line slides up. -->
						{#key data.to_check.length}
							<ul>
								{#if data.waits_for_rank}<li>Um regional espera por esta pessoa. Uma planilha antiga sugere um cargo para ela, e só o RH daqui decide.</li>{/if}
								{#each data.to_check as reason (reason)}<li>{toCheckLine(reason, program)}</li>{/each}
							</ul>
						{/key}
					{/if}
					{#if program.may_approve}
						<div class="actions">
							{#if isDecided && above !== null}
								<p class="muted">Quem pode reabrir este cadastro é o RH da {above.name}.</p>
							{:else if isDecided}
								<button type="button" class="button" onclick={() => (open = 'reopen')}>Reabrir o cadastro</button>
							{:else}
								{#if above !== null && data.to_check.includes('no_rank')}
									<button type="button" class="button primary" onclick={() => (open = 'education')}>Pedir a formação</button>
								{:else if !data.to_check.includes('rank_elsewhere')}
									<button type="button" class="button primary" onclick={() => (open = 'approve')}>Aprovar</button>
								{/if}
								<button type="button" class="button" onclick={() => (open = 'ask')}>Pedir uma informação</button>
								<button type="button" class="button" onclick={() => (open = 'refuse')}>Não aprovar</button>
							{/if}
						</div>
					{:else if program.may_prepare && !isDecided}
						<p class="muted who-decides">Quem decide é o RH de voluntários.</p>
					{/if}
				</section>

				<div class="record">
					<Concerns
						record={data}
						mayApprove={program.may_approve}
						mayPrepare={program.may_prepare}
						onname={() => (open = 'name')}
						oncorrect={(fact) => openLine('correction', fact)}
						onright={(fact) => openLine('mistake', fact)}
					/>
					<section>
						<h2>Para decidir</h2>
						<AnswerList
							blank="Não informado"
							rows={[
								row('Formação', data.education.map(educationLine), problemOf(problems, 'education.items')),
								...(data.teams.length === 0 ? [] : [row('Equipes no histórico', data.teams.map(teamLine))]),
								row('Cargo', [data.rank !== null ? data.rank.name : data.suggested_rank !== null ? `Ainda sem cargo. Sugerido: ${data.suggested_rank.name}` : 'Ainda sem cargo']),
								...(data.committees.length === 0 ? [] : [row('Comitês', data.committees.map(seatLine))]),
								row('Situação', [standingLine(data.standing)]),
								row('Áreas de experiência', data.areas),
								...(data.other_areas === null ? [] : [row('Outras áreas, escritas pela pessoa', [data.other_areas])]),
								...(data.motivation === null ? [] : [row('Por que quer participar', [data.motivation])])
							]}
						/>
						{#if data.standing.has_reason && program.may_read_sensitive}
							<div class="buttons"><button type="button" class="button" onclick={() => (reveal = readReason())}>Ver o motivo da situação</button></div>
						{/if}
					</section>

					<section aria-labelledby="history">
						<h2 id="history">Já trabalhou em</h2>
						<HistoryBlocks history={data.history} oncorrect={program.may_prepare ? (fact) => openLine('correction', fact) : undefined} />
						{#if program.may_prepare && data.history.some((fact) => fact.is_own)}<p class="muted">O que a própria pessoa contou, só ela pode mudar.</p>{/if}
						{#if above !== null && program.may_prepare && data.history.some((fact) => !fact.is_own && !fact.may_correct)}<p class="muted">Aqui você corrige o que é dos eventos de {program.name}. O resto é com o RH da {above.name}.</p>{/if}
					</section>

					<section aria-label="Vínculo com equipes">
						<h2>Vínculo com equipes</h2>
						{#if data.relation === null || data.relation_record === null}
							<p class="muted">A pessoa ainda não respondeu a esta pergunta.</p>
						{:else}
							<blockquote>{teamsAnswer(data.relation)}</blockquote>
							<p class="muted">Respondido em {momentLabel(data.relation_record.answered_at)}</p>
							<!-- Before the evaluation, which has more lines in one case than in another. -->
							{#if program.may_approve && (data.relation.is_waiting || data.relation.result !== null)}
								<div class="buttons"><button type="button" class="button" onclick={() => (open = 'relation')}>{data.relation.result === null ? 'Avaliar' : 'Mudar a avaliação'}</button></div>
							{/if}
							<div class="evaluation" class:may-change={program.may_approve}>
								{#if data.relation_record.evaluation === null}
									<StatusFlag kind={relationState(data.relation).flag} text={relationState(data.relation).text} />
								{:else}
									<RelationEvaluation evaluation={data.relation_record.evaluation} />
								{/if}
							</div>
							<!-- They took back what they had said: whoever decides needs to know what it was. -->
							{#if data.relation_record.replaced !== null && data.relation_record.replaced.text !== data.relation_record.previous?.text}
								<h3>Antes a pessoa tinha respondido</h3>
								<blockquote>{data.relation_record.replaced.text}</blockquote>
								<p class="muted">Em {momentLabel(data.relation_record.replaced.at)}. Ninguém avaliou essa resposta.</p>
							{/if}
							{#if data.relation_record.previous !== null}
								<h3>Última resposta avaliada</h3>
								<blockquote>{data.relation_record.previous.text}</blockquote>
								<RelationEvaluation evaluation={data.relation_record.previous.evaluation} />
							{/if}
						{/if}
					</section>

					{#snippet whatsapp()}<WhatsAppButton phone={data.phone} name={data.name} />{/snippet}
					{#if data.photo !== null}
						<section aria-labelledby="photo">
							<h2 id="photo">Foto</h2>
							<div class="photo" class:may-change={program.may_approve}>
								<div class="frame">{#if data.photo.photo !== null}<img src={photoAddress(data.photo.photo, 'large')} alt="Foto de {data.name}" width="160" height="160" />{/if}</div>
								<div>
									<!-- Before the text, which changes with what is done: the buttons stay where they are. -->
									{#if program.may_approve}
										<div class="buttons">
											<button type="button" class="button" onclick={() => (open = 'new-photo')}>{data.photo.photo === null ? 'Colocar uma foto' : 'Trocar a foto'}</button>
											{#if data.photo.photo !== null}<button type="button" class="button" onclick={() => (open = 'photo')}>Retirar a foto</button>{/if}
										</div>
									{/if}
									{#if data.photo.photo !== null}
										{#if data.photo.changed !== null}
											<p class="muted">Escolhida pelo RH em {momentLabel(data.photo.changed.at)}</p>
											<details><summary>Ver o motivo</summary><p>{data.photo.changed.reason}</p></details>
										{:else}
											<p class="muted">{#if data.photo.sent_at !== null}Enviada em {momentLabel(data.photo.sent_at)}{/if}</p>
										{/if}
									{:else if data.photo.removed !== null}
										<p>Retirada pelo RH em {momentLabel(data.photo.removed.at)}. A pessoa ainda não enviou outra.</p>
										<!-- Closed: a long one would push what is below when the photo goes. -->
										<details><summary>Ver o motivo</summary><p>{data.photo.removed.reason}</p></details>
									{:else}
										<p class="muted">A pessoa ainda não enviou.</p>
									{/if}
								</div>
							</div>
						</section>
					{/if}

					<section>
						<h2>Dados</h2>
						<AnswerList
							blank="Não informado"
							rows={[
								row('Nome completo', [data.name], problemOf(problems, 'identity.name')),
								row('E-mail', data.emails, problemOf(problems, 'contact.emails')),
								{ ...row('Telefone', [data.phone], problemOf(problems, 'contact.phone')), button: whatsapp },
								...(data.cpf === null ? [] : [row('CPF', [data.cpf === 'informado' ? data.cpf_masked : CPF[data.cpf]], problemOf(problems, 'identity.cpf'))]),
								// Two lines before and after, so that checking it moves nothing below.
								row('Identidade', data.identity === null ? ['Ainda não conferida', program.may_prepare ? 'Vale gov.br, e-CPF ou documento com foto' : null] : [`Conferida em ${momentLabel(data.identity.at)}${data.identity.by === null ? '' : `, por ${data.identity.by}`}`, MEANS[data.identity.means] ?? data.identity.means]),
								row('Conta do fórum', [accountLine(data.account)]),
								row('Empresa', [[data.company, data.company_city].filter(Boolean).join(', ')]),
								row('Associado à SAE BRASIL', [data.sae_member === null ? null : data.sae_member ? 'Sim' : 'Não']),
								...(others(problems).length === 0 ? [] : [row('Também está errado no perfil', others(problems))])
							]}
						/>
						{#if mayCorrectEmail(data) || (data.cpf_masked !== null && (program.may_prepare || program.may_read_cpf))}
							<div class="buttons">
								{#if program.may_read_cpf && data.cpf_masked !== null}<button type="button" class="button" onclick={() => (reveal = readCpf())}>Ver o CPF completo</button>{/if}
								{#if program.may_prepare && data.cpf_masked !== null}<button type="button" class="button" onclick={() => (open = 'identity')}>Conferir a identidade</button>{/if}
								{#if mayCorrectEmail(data)}<button type="button" class="button" onclick={() => (open = 'email')}>Corrigir o e-mail</button>{/if}
							</div>
						{/if}
					</section>

					<section>
						<h2>Inscrições</h2>
						{#if data.signups.length === 0}<p class="muted">Nenhuma.</p>{:else}<p class="muted">A pessoa só vê o resultado depois de publicado.</p>{/if}
						<Unpublished mayPrepare={program.may_prepare} isUnpublished={data.signups.some(({ parts }) => parts.some((part) => part.is_unpublished))} />
						{#each data.signups as signup (signup.id)}
							<div class="signup">
								<strong>{signup.event_name}</strong>
								<span class="muted">{signup.state === 'cancelada' ? 'Cancelada' : signup.sent_at === null ? 'Importada' : `Enviada em ${momentLabel(signup.sent_at)}`}</span>
								<ul>{#each signup.parts as part, index (index)}<li>{part.name}: {PART_STATE[part.state]}{#if !program.may_prepare && part.is_unpublished}, ainda não publicado{/if}</li>{/each}</ul>
								{#if signup.has_sensitive_answers && program.may_read_sensitive}
									<button type="button" class="button" onclick={() => (reveal = readAnswers(signup.id))}>Ver respostas reservadas</button>
								{/if}
							</div>
						{/each}
						{#if program.may_prepare}
							<div class="buttons"><button type="button" class="button" onclick={() => (open = 'exception')}>Abrir uma exceção de público</button></div>
							<p class="muted news" role="status">{news}</p>
						{/if}
					</section>

					<section>
						<h2>O que já aconteceu</h2>
						<ol>
							{#each data.changes.toReversed() as change, index (index)}
								<li>
									<strong>{STATE[change.to].text}</strong>
									<span class="muted">{momentLabel(change.at)}{change.by === null ? (change.origin === 'pessoa' ? ', pela própria pessoa' : '') : `, por ${change.by}`}</span>
									{#if change.message !== null}<p>Para a pessoa: {change.message}</p>{/if}
									{#if change.note !== null}<p>Só para o RH: {change.note}</p>{/if}
								</li>
							{/each}
						</ol>
					</section>
				</div>
			</div>

			{#if open === 'identity'}
				<IdentityDialog {program} record={data} ondone={() => screen.reload()} onclose={closed} />
			{:else if open === 'email'}
				<EmailDialog
					name={data.name}
					current={data.emails[0] ?? null}
					send={async (change) => {
						await session.send('POST', `${API}/registration/correct-email?prog=${program.id}`, { id: data.id, ...change });
						screen.reload();
					}}
					onclose={closed}
				/>
			{:else if open === 'relation'}
				<EvaluateDialog {program} item={data} ondone={() => screen.reload()} onclose={closed} />
			{:else if open === 'name'}
				<NameDialog {program} record={data} ondone={() => screen.reload()} onclose={closed} />
			{:else if open === 'mistake'}
				{#if line !== null}<MistakeDialog {program} record={data} fact={line} ondone={() => screen.reload()} onclose={closed} />{/if}
			{:else if open === 'correction'}
				{#if line !== null}<HistoryDialog {program} record={data} fact={line} ondone={() => screen.reload()} onclose={closed} />{/if}
			{:else if open === 'photo'}
				<RemovePhotoDialog {program} record={data} ondone={() => screen.reload()} onclose={closed} />
			{:else if open === 'new-photo'}
				<ChangePhotoDialog {program} record={data} ondone={() => screen.reload()} onclose={closed} />
			{:else if open === 'exception'}
				<ExceptionDialog {program} record={data} ondone={(event) => (news = `Agora esta pessoa pode se inscrever em: ${event}.`)} onclose={closed} />
			{:else if open !== null}
				<DecisionDialog decision={open} {program} record={data} ondone={() => screen.reload()} onclose={closed} />
			{/if}
			{#if reveal !== null}<RevealDialog title={reveal.title} read={reveal.read} onclose={() => (reveal = null)} />{/if}
		{/snippet}
	</LoadedPage>
{/if}

<style>
	.back a {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
	}
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	h1:focus {
		outline: none;
	}
	.nickname {
		margin-left: var(--space-3);
		color: var(--ink-muted);
		font: 400 18px/24px var(--font-body);
	}
	h2 {
		margin: 0 0 var(--space-1);
		font: 600 18px/28px var(--font-data);
	}
	.columns {
		display: grid;
		gap: var(--space-8);
	}
	.record {
		display: grid;
		gap: var(--space-8);
		min-width: 0;
	}
	/* On a phone the decision comes first; on a computer it stays at the side
	   while the rest is read, and changing it moves nothing there. */
	@media (min-width: 900px) {
		.columns {
			grid-template-columns: minmax(0, 1fr) 320px;
			align-items: start;
		}
		.decision {
			position: sticky;
			top: var(--space-6);
			grid-column: 2;
			grid-row: 1;
		}
		.record {
			grid-column: 1;
			grid-row: 1;
		}
	}
	h3 {
		margin: var(--space-4) 0 var(--space-1);
		font: 600 16px/24px var(--font-data);
	}
	blockquote {
		margin: var(--space-2) 0;
		padding: var(--space-2) var(--space-4);
		border-left: 3px solid var(--line-strong);
		background: var(--surface-sunken);
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	/* The room of a whole evaluation: saving one moves nothing below. */
	.evaluation {
		margin-top: var(--space-3);
	}
	.evaluation.may-change {
		min-height: 144px;
	}
	.decision {
		display: flex;
		flex-direction: column;
		padding: var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
		background: var(--surface);
	}
	.decision h2 {
		margin-top: var(--space-4);
	}
	.decision li {
		margin-bottom: var(--space-2);
	}
	.state {
		display: grid;
		justify-items: start;
		gap: var(--space-2);
	}
	.actions {
		display: grid;
		align-content: start;
		gap: var(--space-2);
		/* The room of three buttons, also when there is one: opening the
		   registration again does not push what is below. */
		min-height: calc(3 * 44px + 2 * var(--space-2));
		margin-top: auto;
		padding-top: var(--space-4);
		box-sizing: content-box;
	}
	/* At the bottom, as the buttons are: what is above may get shorter. */
	.who-decides {
		margin-top: auto;
		padding-top: var(--space-4);
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-top: var(--space-3);
	}
	.photo {
		display: grid;
		grid-template-columns: 160px minmax(0, 1fr);
		gap: var(--space-4);
		overflow-wrap: anywhere;
	}
	.photo .buttons {
		margin: 0 0 var(--space-2);
	}
	/* On a phone, the room of two buttons and of the longest text beside them: changing the photo moves nothing below. */
	@media (max-width: 599px) {
		.photo.may-change {
			min-height: 232px;
		}
	}
	.frame {
		width: 160px;
		height: 160px;
		overflow: hidden;
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
		background: var(--surface-sunken);
	}
	.frame img {
		display: block;
		width: 100%;
		height: 100%;
		object-fit: cover;
	}
	summary {
		padding: 10px 0;
		color: var(--link);
		cursor: pointer;
	}
	details p {
		white-space: pre-line;
	}
	.muted {
		color: var(--ink-muted);
	}
	/* Two lines: saying it moves nothing below. */
	.news {
		min-height: 48px;
		margin-top: var(--space-2);
	}
	ul {
		margin: 0;
		padding-left: 20px;
	}
	ol {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	ol li,
	.signup {
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
	}
	.signup .button {
		margin-top: var(--space-3);
	}
	ol p {
		white-space: pre-line;
		overflow-wrap: anywhere;
	}
</style>
