<!-- The rules as text: a version that applies has nothing to press. -->
<script lang="ts">
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import { CERTAINTY_CHOICE, graduatedLine, TIE_BREAKER, type Rules, type RulesPage } from '../rulesEditor.svelte.ts';

	let { rules, rounds, kind }: { rules: Rules; rounds: RulesPage['other_rounds']; kind: RulesPage['kind'] } = $props();
	const roundOf = (code: string) => rounds.find((round) => round.code === code)?.name ?? code;
	const { previous_round, report_rounds, scarce_days, least_days, certainty } = $derived(rules.settings);
</script>

<h3>Quem pode participar</h3>
<ol>
	{#each rules.eligibility as block, index (index)}
		<li>
			<strong>{block.kind === 'formado_ha' ? graduatedLine(block.years) : block.name}</strong>
			{#if block.kind === 'formula'}<code>{block.formula}</code>{/if}
			<span>{block.public_text === null ? 'Sem texto: quem não atende precisa de uma decisão.' : `Quem fica de fora lê: “${block.public_text}”`}</span>
		</li>
	{:else}<li>Qualquer pessoa inscrita.</li>{/each}
</ol>
<h3>Lugares para novatos</h3>
<p>{rules.newcomers_percent === 0 ? 'Nenhum reservado.' : `${rules.newcomers_percent}% do limite de pessoas.`}</p>
<h3>Prioridades</h3>
<ol>
	{#each rules.priorities as { name, formula }, index (index)}<li><strong>{name}</strong><code>{formula}</code></li>{:else}<li>Nenhuma: todas as pessoas juntas.</li>{/each}
</ol>
<h3>Desempates</h3>
<ol>
	{#each rules.tie_breakers as block, index (index)}
		<li>
			<strong>{block.kind === 'formula' ? block.name : TIE_BREAKER[block.kind].name}</strong>
			{#if block.kind === 'formula'}<code>{block.formula}</code>{/if}
			<span>{TIE_BREAKER[block.kind].text}{#if block.kind === 'pedido_do_chefe'}&nbsp;Valem até {block.limit}.{/if}</span>
		</li>
	{/each}
	<li><strong>Sorteio</strong></li>
</ol>
<h3>Ajustes das regras</h3>
<ul>
	<li>Rodada anterior: {previous_round === null ? 'nenhuma' : roundOf(previous_round)}.</li>
	<li>Rodadas de relatórios: {report_rounds === null ? 'as deste evento que já terminaram' : report_rounds.length === 0 ? 'nenhuma' : report_rounds.map(roundOf).join('; ')}.</li>
	{#if kind === 'presenca'}
		<li>Dias difíceis de preencher: {scarce_days.length === 0 ? 'nenhum' : scarce_days.map(dayLabel).join('; ')}.</li>
		<li>Mínimo de dias que a pessoa precisa cobrir: {least_days}.</li>
	{/if}
	<li>Conta como experiência: {certainty.map((level) => CERTAINTY_CHOICE[level].toLowerCase()).join('; ')}.</li>
</ul>

<style>
	h3 {
		margin: var(--space-6) 0 0;
		font: 600 20px/28px var(--font-data);
	}
	ol,
	ul {
		margin: var(--space-1) 0 0;
		padding-left: var(--space-6);
	}
	li {
		padding: var(--space-1) 0;
		overflow-wrap: anywhere;
	}
	strong,
	code,
	span {
		display: block;
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	code {
		font-size: 15px;
	}
	span {
		color: var(--ink-muted);
	}
</style>
