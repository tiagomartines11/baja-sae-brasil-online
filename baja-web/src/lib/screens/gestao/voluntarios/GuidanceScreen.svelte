<!--
	The WhatsApp group and the "recado" of each activity (note, in the API). HR writes any of them, and
	who leads an activity writes its own. The people who work there read both on
	their page, once they are told about their places.

	WHOEVER HAS THE LINK CAN ENTER THE GROUP. So it is only here and on the page
	of who works there: never in an e-mail, an address or an error.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { demandQuery } from './demandBoard.svelte.ts';
	import { groupLine, nestedPair, noteLine, type GuidedActivity as Activity, type Guidance } from './guidance.ts';
	import { API } from './words.ts';

	let { program, round, activity = null }: { program: string; round: number; /** For who leads one: their permission is only there. */ activity?: number | null } = $props();
	const query = $derived(demandQuery(program, activity));
	const screen = loadScreen<Guidance>(() => `${API}/round/guidance${query}&round=${round}`);

	let editing = $state.raw<Activity | null>(null);
	let whatsapp = $state('');
	let note = $state('');
	/** What came back, until the window closes: only then the list changes. */
	let news = $state.raw<Guidance | null>(null);
	function edit(one: Activity) {
		[editing, whatsapp, note] = [one, one.whatsapp ?? '', one.note ?? ''];
	}
	async function save(one: Activity) {
		news = await session.send<Guidance>('POST', `${API}/round/guidance/save${query}`, { round, activity: one.id, seen: { whatsapp: one.whatsapp, note: one.note }, whatsapp: whatsapp.trim(), note: note.trim() });
	}
	function closed() {
		editing = null;
		if (news !== null) screen.data = news;
		news = null;
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver esta página.">
	{#snippet children({ activities }: Guidance)}
		{@const pair = nestedPair(activities)}
		<div class="intro">
			<p>Cada atividade pode ter um grupo de WhatsApp, para as pessoas combinarem entre si, e um recado, com o que elas precisam saber. Por exemplo: “Encontro às 7h40 na porta 3. Traga boné e protetor solar.”</p>
			<p>Quem trabalha na atividade vê os dois na própria página.{#if pair !== null}&#32;O que você escreve em uma atividade vale também para as que estão dentro dela: o de {pair.above} vale para {pair.under}, a não ser que {pair.under} tenha o seu.{/if}</p>
		</div>
		<ul>
			{#each activities as one (one.id)}
				<li style:padding-left="{one.level * 20}px">
					<div>
						<strong>{one.name}</strong>
						<span>{groupLine(one)}</span>
						<span>{noteLine(one)}</span>
						{#if one.read.note !== null}<span class="typed">“{one.read.note}”</span>{/if}
					</div>
					<button type="button" class="button" onclick={() => edit(one)}>Mudar<span class="visually-hidden"> o grupo e o recado de {one.name}</span></button>
				</li>
			{/each}
		</ul>
	{/snippet}
</LoadedPage>

{#if editing !== null}
	{@const one = editing}
	<ConfirmDialog title={one.name} confirmLabel="Salvar" errorLines={3} confirm={() => save(one)} receipt="Salvo. Quem trabalha nesta atividade já lê assim." onclose={closed}>
		<label><span>Link do grupo de WhatsApp</span><input class="input" type="url" inputmode="url" autocomplete="off" maxlength="200" placeholder="https://chat.whatsapp.com/…" bind:value={whatsapp} /></label>
		<p>Quem tem este link consegue entrar no grupo. Só quem trabalha na atividade o vê.</p>
		{#if one.read.whatsapp_from !== null || one.read.note_from !== null}<p>O que ficar vazio usa o da atividade de cima.</p>{/if}
		<label><span>Recado para quem trabalha lá</span><textarea class="input" rows="5" maxlength="300" bind:value={note}></textarea></label>
	</ConfirmDialog>
{/if}

<style>
	.intro {
		display: grid;
		gap: var(--space-2);
		max-width: 760px;
		margin-bottom: var(--space-4);
	}
	ul {
		max-width: 760px;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-4);
		padding: var(--space-2) 0;
		border-top: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	strong,
	li span {
		display: block;
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	li div span {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.typed {
		white-space: pre-line;
	}
	li .button {
		flex: none;
	}
	label {
		display: grid;
		gap: var(--space-1);
		margin: var(--space-3) 0 var(--space-1);
		font-size: 15px;
	}
</style>
