<!-- An event being set up: its sign-ups, each with its parts. -->
<script lang="ts">
	import { dayRange } from '#lib/screens/voluntarios/dates.ts';
	import { campaignLine, eventDays, setupAddress, type SetupEvent } from './setup.ts';
	import { AUDIENCE, type ManagedProgram } from './words.ts';

	let { program, event }: { program: ManagedProgram; event: SetupEvent } = $props();
</script>

<p class="days">{eventDays(event)}</p>
<p class="new"><a class="button" href={setupAddress(program.id, event.id, 'novo')}>Novo evento a partir deste</a></p>

{#each event.campaigns as campaign (campaign.id)}
	<section>
		<h2>{campaign.name}</h2>
		<p>{campaignLine(campaign, new Date())}</p>
		<p class="muted">{AUDIENCE[campaign.audience]}</p>
		<ul>
			{#each campaign.rounds as round (round.id)}<li><strong>{round.name}</strong> <span class="muted">{dayRange(round.from, round.to)}</span></li>{/each}
		</ul>
	</section>
{/each}

<style>
	.days {
		font: 600 18px/28px var(--font-data);
	}
	.new {
		margin: var(--space-3) 0 var(--space-6);
	}
	section {
		max-width: 760px;
		padding: var(--space-4) 0;
		border-top: 1px solid var(--line-strong);
	}
	h2 {
		font: 600 20px/28px var(--font-data);
	}
	.muted {
		color: var(--ink-muted);
	}
	ul {
		margin: var(--space-3) 0 0;
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-2) 0;
		border-top: 1px solid var(--line);
	}
</style>
