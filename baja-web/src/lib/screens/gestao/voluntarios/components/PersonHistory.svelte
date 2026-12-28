<!-- Everything about one person's allocation: where HR put them and why, and what they were told and answered. Only HR's pages have it. -->
<script lang="ts">
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { dayLine, whichDay, type PersonAllocation } from '../allocation.ts';
	import { API } from '../words.ts';

	let { program, round, person }: { program: string; round: number; person: number } = $props();
	const screen = loadScreen<PersonAllocation>(() => `${API}/round/allocation/person?prog=${program}&round=${round}&person=${person}`);
	const by = (who: string | null) => (who === null ? '' : ` por ${who}`);
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children({ places, told }: PersonAllocation)}
		<h3>Lugares (só o RH lê)</h3>
		<ul>
			{#each places as place, index (index)}
				<li>
					<strong>{whichDay(place.day)}: {place.activities.join(' ou ')}</strong>
					<span>{place.from_selection ? 'Pela seleção' : `Desde ${place.at === null ? '?' : momentLabel(place.at)}${by(place.by)}`}{place.reason === null ? '' : `. Motivo: ${place.reason}`}</span>
					{#if place.left !== null}<span>Saiu em {place.left.at === null ? '?' : momentLabel(place.left.at)}{by(place.left.by)}{place.left.reason === null ? '' : `. Motivo: ${place.left.reason}`}</span>{/if}
					{#if place.worked !== null}<span>Trabalhou das {place.worked.from} às {place.worked.to}</span>{/if}
				</li>
			{:else}<li>Nenhum ainda.</li>{/each}
		</ul>
		<h3>Avisos que a pessoa recebeu</h3>
		<ul>
			{#each told as version (version.number)}
				<li>
					<strong>{momentLabel(version.at)}{by(version.by)}</strong>
					{#each version.days as day (day.day)}<span>{whichDay(day.day)}: {dayLine(day)}</span>{/each}
					{#if version.message !== null}<span class="typed">Mensagem: {version.message}</span>{/if}
					{#each version.answers as answer, index (index)}
						<span>Resposta em {momentLabel(answer.at)}: {answer.answer === 'confirmed' ? 'confirmou' : `não pode${answer.days.length === 0 ? '' : ` em ${answer.days.map(whichDay).join(', ')}`}`}{answer.written_by === null ? '' : `, anotada por ${answer.written_by}`}</span>
						{#if answer.comment !== null}<span class="typed">“{answer.comment}”</span>{/if}
					{/each}
				</li>
			{:else}<li>Nenhum ainda.</li>{/each}
		</ul>
	{/snippet}
</LoadedPage>

<style>
	h3 {
		margin: var(--space-2) 0;
		font: 600 16px/24px var(--font-data);
	}
	ul {
		margin: 0 0 var(--space-4);
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-2) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	li span,
	strong {
		display: block;
	}
	li span {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	li .typed {
		white-space: pre-line;
	}
	strong {
		font: 600 15px/22px var(--font-data);
	}
</style>
