<!--
	The last look before a change is saved: what changes and for whom, what is
	not right, why HR does it, and what each person will read.

	TWO KINDS OF BOX THAT MUST NEVER BE CONFUSED. A reason may be about
	somebody's health, and once a volunteer read it, it cannot be taken back:

	  - "Só o RH lê": dashed, on a dark background. The reason. It starts with
	    ready ones, so most of the time nobody types there
	  - "O que Ana vai ler": a solid coloured edge, once for each person, with
	    exactly their words, and HR's message to them inside
-->
<script lang="ts">
	import { dayLine, doneLines, firstName, OTHER_REASON, REASONS, whichDay, willRead, type AllocationDayChange, type ChangedPerson } from '../allocation.ts';
	import type { Change } from '../allocationChange.svelte.ts';

	let { change, mayTell }: { change: Change; mayTell: boolean } = $props();
	/** Who HR opened a message for. */
	let writing = $state<Record<number, boolean>>({});
	const short = ({ now, before }: AllocationDayChange, which: 'now' | 'before') => ({ now, before })[which]?.activities.join(' ou ') || 'nada';
</script>

<ul class="moves">
	{#each change.people as person (person.person)}
		{#each person.changes as day (day.day)}
			<li><strong>{person.name}</strong><span>{whichDay(day.day)}: {short(day, 'before')} → {short(day, 'now')}</span></li>
		{:else}
			<li><strong>{person.name}</strong><span>Troca de lugar dentro da mesma atividade</span></li>
		{/each}
	{/each}
</ul>

{#if change.asksReason}
	{#if (change.rehearsal?.confirm.length ?? 0) > 0}
		<div class="warnings"><strong>Atenção</strong><ul>{#each change.rehearsal?.confirm ?? [] as warning (warning)}<li>{warning}</li>{/each}</ul></div>
	{/if}
	<fieldset class="only-hr">
		<legend>Só o RH lê</legend>
		<p>Por que você faz esta mudança?{#if change.rehearsal?.is_extra}&nbsp;Ela abre um lugar extra.{/if}{#if !change.mustSayWhy}&nbsp;Você não precisa dizer.{/if}</p>
		{#if !change.mustSayWhy}<label class="choice"><input type="radio" name="reason" value="" bind:group={change.reason} />Sem motivo</label>{/if}
		{#each [...REASONS, OTHER_REASON] as reason (reason)}<label class="choice"><input type="radio" name="reason" value={reason} bind:group={change.reason} />{reason}</label>{/each}
		{#if change.reason === OTHER_REASON}
			<label class="other"><span>Qual? Não escreva nada sobre a saúde de ninguém.</span><input class="input" maxlength="500" bind:value={change.otherReason} /></label>
		{/if}
	</fieldset>
{/if}

{#each change.people as person (person.person)}{@render reads(person, firstName(person.name))}{/each}

{#snippet reads(person: ChangedPerson, name: string)}
	<section class="reads" class:not={!person.would_be_told}>
		<h3>{person.would_be_told ? (mayTell ? `O que ${name} vai ler` : `O que ${name} vai ler quando for a hora do aviso`) : `${name} não recebe aviso`}</h3>
		{#if person.cannot_tell !== null}
			<p class="warning">{person.cannot_tell}</p>
		{:else if !person.would_be_told}
			<p>Nada muda no que {name} lê.</p>
		{:else}
			{#each willRead(person) as day (day.day)}{@render oneDay(day, day.isEarlier)}{/each}
			{#if mayTell}
				{#if writing[person.person] || change.messages[person.person]}
					<label class="message"><span>Mensagem para {name} (vai na página e no e-mail)</span><textarea class="input" rows="3" maxlength="500" bind:value={change.messages[person.person]}></textarea></label>
				{:else}
					<button type="button" class="as-link" onclick={() => (writing[person.person] = true)}>+ Escrever uma mensagem para {name}</button>
				{/if}
			{/if}
		{/if}
	</section>
{/snippet}

{#snippet oneDay(day: AllocationDayChange, isEarlier: boolean)}
	<div class="day">
		<strong>{whichDay(day.day)}: {dayLine(day.now)}</strong>
		{#each doneLines(day.now) as done (done)}<span>{done}</span>{/each}
		{#if day.before !== null}<span>Antes: {dayLine(day.before)}</span>{/if}
		{#if isEarlier}<span>Isto mudou antes, e ainda não foi avisado.</span>{/if}
	</div>
{/snippet}

<style>
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.moves li {
		display: grid;
		margin-bottom: var(--space-2);
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	.warnings {
		margin-top: var(--space-3);
		padding: var(--space-3);
		border-radius: var(--radius-control);
		background: var(--warn-soft);
	}
	.warnings li::before {
		content: '⚠ ';
	}
	.only-hr {
		min-width: 0;
		margin: var(--space-4) 0 0;
		padding: 0 var(--space-3) var(--space-3);
		border: 2px dashed var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
	}
	legend,
	h3 {
		padding: 0 var(--space-2);
		font: 700 15px/24px var(--font-data);
		letter-spacing: 0.04em;
		text-transform: uppercase;
	}
	.only-hr .choice {
		margin-top: var(--space-1);
	}
	.other {
		display: grid;
		gap: var(--space-1);
		margin-top: var(--space-2);
		font-size: 15px;
	}
	.reads {
		margin-top: var(--space-4);
		padding: var(--space-3);
		border: 1px solid var(--link);
		border-left-width: 8px;
		border-radius: var(--radius-control);
		background: var(--info-soft);
	}
	.not {
		border-color: var(--line-strong);
		background: transparent;
	}
	.reads h3 {
		margin: 0;
		padding: 0;
	}
	.day {
		margin-top: var(--space-2);
	}
	.day strong,
	.day span {
		display: block;
	}
	.day span {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	.message {
		display: grid;
		gap: var(--space-1);
		margin-top: var(--space-3);
		font-size: 15px;
	}
	.warning {
		color: var(--warn);
	}
</style>
