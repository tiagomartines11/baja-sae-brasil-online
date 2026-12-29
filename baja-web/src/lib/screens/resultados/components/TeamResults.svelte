<!--
	One team's results in every prova of an event.

	At the top: the team, and its overall position and total. Then one line
	per prova, under the same groups as the results menu: position, the value
	the prova is ranked by, and the other columns as small "name / value"
	details. A tournament shows the team's matches, one line each. A prova where
	the team ran several times shows every run; a prova
	where it has no result shows a dash. In an event with classes, only the
	provas of the team's own class are listed.

	Each prova's name is a link to that prova's table, with the team's row
	highlighted there.
-->
<script lang="ts">
	import type { EventAnswer } from '#lib/api/types.ts';
	import { site } from '#site';
	import { groupsOfTeam, nameWithClass, overallResultados, type MenuGroup } from '#lib/screens/resultados/menu.ts';
	import type { TeamScreen } from '#lib/screens/resultados/teamScreen.svelte.ts';
	import { publicTeamAddress } from '#lib/screens/equipes-publicas/publicTeams.ts';
	import CellValue from './CellValue.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import Plate from './Plate.svelte';
	import TeamMatches from './TeamMatches.svelte';

	let {
		event,
		menu,
		classes,
		carNumber,
		team,
		tableAddressFor
	}: {
		event: EventAnswer;
		/** The event's results menu; the page follows its groups and order. */
		menu: MenuGroup[];
		/** The groups that are classes (classNames() in menu.ts). */
		classes: string[];
		carNumber: number;
		team: TeamScreen;
		/** Address of a prova's table with this team highlighted. */
		tableAddressFor: (resultadoId: string) => string;
	} = $props();

	/** Whether the team is in a table or a tournament. */
	function hasRows(resultadoId: string): boolean {
		const outcome = team.outcomes[resultadoId];
		if (outcome?.status === 'tournament') return outcome.tournament.matches.length > 0;
		return outcome?.status === 'loaded' && outcome.rows.length > 0;
	}

	/** The menu's groups, keeping only results tables and tournaments (no live races). */
	const groups = $derived.by(() => {
		const withTables = menu
			.map((group) => ({
				title: group.title,
				provas: group.entries
					.filter((entry) => entry.value.startsWith('r:'))
					.map((entry) => ({ resultadoId: entry.value.slice(2), name: entry.label }))
					.filter((prova) => team.outcomes[prova.resultadoId] !== undefined)
			}))
			.filter((group) => group.provas.length > 0);
		return groupsOfTeam(withTables, classes, hasRows);
	});

	/** The overall standings the team is in, for the summary at the top. */
	const overall = $derived.by(() => {
		const resultado = overallResultados(event, site.overallEndings).find(({ id }) => hasRows(id));
		const outcome = resultado && team.outcomes[resultado.id];
		if (!outcome || outcome.status !== 'loaded') return null;
		const className = resultado.group !== null && classes.includes(resultado.group) ? resultado.group : null;
		return { row: outcome.rows[0], teamCount: outcome.teamCount, className };
	});
</script>

<header class="team">
	<Plate {carNumber} />
	<div class="team-names">
		{#if team.identity}
			<h2>{team.identity.teamName}</h2>
			<p>{team.identity.schoolName}</p>
		{:else if team.isLoaded}
			<h2>Carro {carNumber}</h2>
			<p>Sem resultados neste evento</p>
		{:else}
			<span class="placeholder" style="width: 180px; height: 20px; margin: 4px 0"></span>
			<span class="placeholder" style="width: 240px; height: 14px; margin: 5px 0"></span>
		{/if}
	</div>
</header>
<!-- Always there, so the link pushes nothing down when it comes. -->
<p class="every-event">{#if team.permanentTeamId !== null}<a href={publicTeamAddress(team.permanentTeamId)}>Todos os eventos desta equipe</a>{/if}</p>

<!-- Fixed height, so the list under it stays put while the summary loads. -->
<div class="summary">
	<div class="summary-item">
		<span class="summary-label">{overall?.className ? nameWithClass('Geral', overall.className) : 'Geral'}</span>
		{#if overall}
			<span
				class="summary-value"
				class:gold={overall.row.podiumPlace === 1}
				class:silver={overall.row.podiumPlace === 2}
				class:bronze={overall.row.podiumPlace === 3}
			>
				{overall.row.positionText}
				<span class="of-teams">de {overall.teamCount}</span>
			</span>
		{:else}
			<span class="summary-value">–</span>
		{/if}
	</div>
	<div class="summary-item">
		<span class="summary-label">{overall?.row.primary?.header ?? 'Total'}</span>
		<span class="summary-value">
			{#if overall?.row.primary}<CellValue lines={overall.row.primary.lines} />{:else}–{/if}
		</span>
	</div>
</div>

{#if !team.isLoaded}
	<p class="progress" role="status">Carregando {team.tablesDone} de {team.tablesTotal} resultados</p>
	<div class="list" aria-hidden="true">
		{#each { length: 8 } as _, index (index)}
			<div class="prova"><span class="placeholder" style="height: 18px; width: {35 + ((index * 19) % 30)}%"></span></div>
		{/each}
	</div>
{:else if team.identity === null}
	<Notice title="Nenhum resultado para o carro {carNumber}">
		Confira o número, ou escolha a equipe a partir de uma tabela de resultados.
	</Notice>
{:else}
	<p class="progress">Toque no nome de uma prova para ver a tabela completa.</p>
	{#each groups as group (group.title)}
		{#if group.title !== null}<h3>{group.title}</h3>{/if}
		<div class="list">
			{#each group.provas as prova (prova.resultadoId)}
				{@const outcome = team.outcomes[prova.resultadoId]}
				<div class="prova">
					<a class="prova-name" href={tableAddressFor(prova.resultadoId)}>{prova.name}</a>
					{#if outcome.status === 'failed'}
						<p class="no-result">Não foi possível carregar este resultado.</p>
					{:else if outcome.status === 'tournament' && outcome.tournament.matches.length > 0}
						<TeamMatches tournament={outcome.tournament} />
					{:else if outcome.status === 'tournament' || outcome.rows.length === 0}
						<div class="run">
							<span class="position">–</span>
							<span class="primary">–</span>
						</div>
					{:else}
						{#each outcome.rows as row, rowIndex (rowIndex)}
							<div class="run">
								<span
									class="position"
									class:gold={row.podiumPlace === 1}
									class:silver={row.podiumPlace === 2}
									class:bronze={row.podiumPlace === 3}
								>
									{row.positionText}
								</span>
								<span class="primary">
									{#if row.primary}
										<span class="value-name">{row.primary.header}</span>
										<CellValue lines={row.primary.lines} />
									{/if}
								</span>
								<dl class="details">
									{#each row.details as detail, detailIndex (detailIndex)}
										<div class="detail">
											<dt>{detail.header}</dt>
											<dd><CellValue lines={detail.lines} /></dd>
										</div>
									{/each}
								</dl>
							</div>
						{/each}
					{/if}
				</div>
			{/each}
		</div>
	{/each}
{/if}

<style>
	.team {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: 52px;
	}
	.team-names {
		display: grid;
		min-width: 0;
	}
	.team h2 {
		font: 600 22px/28px var(--font-data);
	}
	.team p {
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}

	.every-event {
		display: flex;
		height: 44px;
		font-size: 15px;
		line-height: 44px;
	}
	.every-event a {
		color: var(--link);
	}

	.summary {
		display: grid;
		grid-template-columns: repeat(2, minmax(0, 220px));
		gap: var(--space-3);
		margin-top: var(--space-1);
	}
	.summary-item {
		display: grid;
		height: 76px;
		padding: var(--space-3) var(--space-4);
		background: var(--surface);
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
	}
	.summary-label {
		color: var(--ink-muted);
		font: 600 13px/16px var(--font-data);
	}
	.summary-value {
		font: 700 30px/34px var(--font-display);
		font-variant-numeric: tabular-nums;
	}
	.of-teams {
		color: var(--ink-muted);
		font: 500 14px/20px var(--font-data);
	}

	.progress {
		height: 20px;
		margin: var(--space-4) 0 var(--space-2);
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	h3 {
		margin: var(--space-6) 0 var(--space-2);
		font: 600 15px/20px var(--font-data);
	}

	.list {
		background: var(--surface);
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
	}
	/* A group without a title (such as "Geral") that comes right after another
	   group: the same gap a title would get, so it does not look like part of
	   the group above it. */
	.list + .list {
		margin-top: var(--space-6);
	}
	.prova {
		padding: var(--space-3) var(--space-4);
	}
	.prova + .prova {
		border-top: 1px solid var(--line);
	}
	.prova-name {
		display: inline-block;
		color: var(--ink);
		font: 600 16px/24px var(--font-data);
		text-decoration: underline;
		text-decoration-color: var(--line-strong);
		text-underline-offset: 3px;
	}
	.prova-name:hover {
		color: var(--link);
		text-decoration-color: currentColor;
	}
	.no-result {
		color: var(--ink-muted);
		font-size: 14px;
	}

	/* One run: position and main value on the first line, details under them. */
	.run {
		display: grid;
		grid-template-columns: 56px minmax(0, 1fr);
		align-items: baseline;
		column-gap: var(--space-3);
		padding-top: var(--space-2);
		font: 500 15px/20px var(--font-data);
		font-variant-numeric: tabular-nums;
	}
	/* A second run of the same prova is set apart by a faint line. */
	.run + .run {
		margin-top: var(--space-2);
		border-top: 1px dashed var(--line);
	}
	.position {
		color: var(--ink-muted);
		font: 700 20px/24px var(--font-display);
	}
	.primary {
		display: flex;
		align-items: baseline;
		gap: var(--space-2);
		font: 600 17px/24px var(--font-data);
	}
	.value-name {
		color: var(--ink-muted);
		font: 600 13px/16px var(--font-data);
	}
	.details {
		grid-column: 2;
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2) var(--space-6);
		margin: var(--space-2) 0 0;
	}
	.detail {
		display: grid;
	}
	dt {
		color: var(--ink-muted);
		font: 600 12px/16px var(--font-data);
	}
	dd {
		margin: 0;
	}

	/* Podium colours, defined per theme in base.css. */
	.gold {
		color: var(--podium-gold);
	}
	.silver {
		color: var(--podium-silver);
	}
	.bronze {
		color: var(--podium-bronze);
	}
</style>
