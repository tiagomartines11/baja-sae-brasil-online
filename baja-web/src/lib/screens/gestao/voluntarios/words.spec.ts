import { describe, expect, it } from 'vitest';
import { chooseEvent, comparedLine, eventState, factLine, historyLine, periodLine, problemOf, profileProblems, ranksOf, seatLine, standingLine, teamLine, toCheckLine, type RegistrationItem, linkLine, signsLine } from './words.ts';

// The lines HR reads about a person. A wrong word here could decide against
// somebody, so the unusual cases are the ones tested.

describe('what somebody did', () => {
	const worked = { year: 2026, day: null, event: 'Nacional', activity: 'Projeto', detail: null, certainty: 'confirmado', result: 'presente' } as const;

	it('says how sure we are', () => {
		expect(historyLine(worked)).toBe('2026, Nacional: Projeto (confirmado)');
		expect(historyLine({ ...worked, certainty: 'declarado', result: null })).toBe('2026, Nacional: Projeto (a pessoa contou)');
	});
	it('says when they did not come: that is not experience', () => {
		expect(historyLine({ ...worked, day: '2026-03-20', result: 'ausente' })).toBe('2026, Nacional, 20/03/2026: Projeto (confirmado, ausente)');
	});
	it('says that the event is not known, instead of leaving a hole', () => {
		expect(historyLine({ ...worked, event: null })).toBe('2026, evento não informado: Projeto (confirmado)');
	});
});

it('what is wrong in the profile is beside its row, also when it is inside a list', () => {
	const missing = (card: string, field: string, reason: string) => ({ card, field, reason, message: 'Para a pessoa.', why: '' });
	const problems = profileProblems({
		missing: [missing('contact', 'phone', 'wrong'), missing('identity', 'cpf', 'missing'), missing('teams', 'text', 'confirm')],
		wrong: [{ field: 'contact.phone', message: 'Faltam números.' }, { field: 'education.items.1.year', message: 'Este ano não existe.' }]
	} as Parameters<typeof profileProblems>[0]);
	expect(problemOf(problems, 'contact.phone')).toBe('Faltam números.');
	expect(problemOf(problems, 'identity.cpf')).toBe('Falta no perfil');
	expect(problemOf(problems, 'teams.text')).toContain('não confirmou');
	expect(problemOf(problems, 'education.items')).toBe('Este ano não existe.');
	expect(problemOf(problems, 'identity.name')).toBeUndefined();
});

it('a tie to a team without an end is a tie today', () => {
	const tie = { kind: 'Orientador', team: 'Equipe Inventada', school: null, from: '2020-01-01', to: null };
	expect(teamLine(tie)).toBe('Orientador, Equipe Inventada, 2020 a hoje');
	expect(teamLine({ ...tie, from: null })).toBe('Orientador, Equipe Inventada');
});

it('a standing says since when and until when', () => {
	expect(standingLine({ state: 'regular', since: null, until: null, has_reason: false })).toBe('Regular');
	expect(standingLine({ state: 'suspenso', since: '2026-05-01', until: '2027-05-01', has_reason: true })).toBe('Suspenso, desde 01/05/2026, até 01/05/2027');
});

it('without an education on file, HR chooses a rank, and HR of a regional asks the person', () => {
	expect(toCheckLine('no_rank', { registrations_of: null })).toContain('Escolha um ao aprovar');
	const regional = { registrations_of: { id: 'BAJA', name: 'Baja' } };
	expect(toCheckLine('no_rank', regional)).toContain('Peça a ela antes de aprovar');
	// What there is to check about anything else is the same for both.
	expect(toCheckLine('name_changed', regional)).toBe(toCheckLine('name_changed', { registrations_of: null }));
});

it('before approving many, how many get each rank: the one they have, or else the one suggested', () => {
	const item = (rank: string | null, suggested: string | null) =>
		({ rank: rank && { code: rank, name: rank }, suggested_rank: suggested && { id: 1, code: suggested, name: suggested } }) as RegistrationItem;
	expect(ranksOf([item(null, 'Assessor'), item('Juiz', 'Assessor'), item(null, 'Assessor')])).toEqual(['Assessor: 2 pessoas', 'Juiz: 1 pessoa']);
});

describe('an event', () => {
	const event = { state: 'aberta', opens_at: '2099-01-02T09:00:00-03:00', closes_at: '2099-01-20T23:59:00-03:00' };

	it('says whether sign-up is open: "aberta" is not enough, the dates count too', () => {
		expect(eventState(event, new Date('2099-01-01T12:00:00-03:00'))).toBe('As inscrições abrem em 02/01 às 09:00');
		expect(eventState(event, new Date('2099-01-10T12:00:00-03:00'))).toBe('Inscrições abertas até 20/01 às 23:59');
		expect(eventState(event, new Date('2099-01-21T00:00:00-03:00'))).toBe('As inscrições fecharam em 20/01 às 23:59');
		expect(eventState({ ...event, state: 'rascunho' }, new Date('2099-01-10T12:00:00-03:00'))).toBe('Ainda em preparação');
	});
});

it('when somebody can work: a whole day ends at 24:00 of that day, not at 00:00 of the next', () => {
	const period = { from: '2099-03-20T12:00:00-03:00', to: '2099-03-21T00:00:00-03:00', note: null };
	expect(periodLine(period)).toBe('20/03, 12:00 às 24:00');
	expect(periodLine({ ...period, to: '2099-03-22T18:00:00-03:00', note: 'chego de ônibus' })).toBe('20/03 12:00 até 22/03 18:00 (chego de ônibus)');
});

it('two records compared: the words of the server become ours, and what a person typed stays', () => {
	expect(comparedLine('education', 'graduacao, Mecânica, 2020')).toBe('Graduação, Mecânica, 2020');
	expect(comparedLine('registrations', 'BAJA (em_analise)')).toBe('BAJA (Em análise)');
	expect(comparedLine('created', '25/12/2026, importacao')).toBe('25/12/2026, de uma planilha');
	expect(comparedLine('teams', 'graduacao, Equipe Inventada')).toBe('graduacao, Equipe Inventada');
});

// Under the name of the event, which already says which one and when.
it('a line of the history, inside the block of its event', () => {
	expect(factLine({ activity: 'Projeto', detail: null, day: '2026-03-05', certainty: 'confirmado', result: 'presente' })).toBe('Projeto, 05/03/2026 (confirmado)');
	expect(factLine({ activity: 'Relatório', detail: null, day: null, certainty: 'alocado', result: 'nao_entregue' })).toBe('Relatório (estava na escala, não entregue)');
	// "Outra atividade" asks what it was, and HR reads the answer.
	expect(factLine({ activity: 'Outra atividade', detail: 'Montagem', day: null, certainty: 'declarado', result: null })).toBe('Outra atividade: Montagem (a pessoa contou)');
});

it('a seat in a committee, and until when', () => {
	expect(seatLine({ name: 'Comitê nacional', position: 'Coordenador', from: '2026-01-01', to: null })).toBe('Comitê nacional (Coordenador), desde 01/01/2026');
	expect(seatLine({ name: 'Comitê nacional', position: 'Membro', from: '2025-01-01', to: '2026-12-31' })).toBe('Comitê nacional (Membro), desde 01/01/2025, até 31/12/2026');
});

describe('which event a page opens on', () => {
	const events = [{ id: 9, state: 'rascunho' }, { id: 8, state: 'aberta' }, { id: 7, state: 'encerrada' }];
	// The newest one is next year's, which HR has only begun to set up.
	it('the newest that is not a draft, or the one in the address', () => {
		expect(chooseEvent(events, null)?.id).toBe(8);
		expect(chooseEvent(events.slice(0, 1), null)?.id).toBe(9);
		expect(chooseEvent(events, '9')?.id).toBe(9);
		expect(chooseEvent(events, '99')).toBeUndefined();
	});
});

describe('two records that may be one person', () => {
	it('says when nobody checked the CPF that both have', () => {
		expect(signsLine(['nome', 'cpf'], true)).toBe('mesmo nome, mesmo CPF (só digitado, ninguém conferiu)');
		expect(signsLine(['nome', 'cpf'])).toBe('mesmo nome, mesmo CPF');
		// Without the CPF among the signs there is nothing to say about it.
		expect(signsLine(['nome'], true)).toBe('mesmo nome');
	});

	// While HR waits for the person, one line says what became of the link, and what to do.
	it.each([
		['no_address', null, 'O cadastro de Rita não tem e-mail'],
		['queued', 'r@exemplo.invalid', 'O link vai para r@exemplo.invalid em instantes.'],
		['sent', 'r@exemplo.invalid', 'O link foi para r@exemplo.invalid e vale até 03/01 às 10:00.'],
		['not_sent', 'r@exemplo.invalid', 'Confira se o e-mail está certo.'],
		['expired', 'r@exemplo.invalid', 'O link que foi para r@exemplo.invalid venceu. Mande outro.']
	] as const)('the link is %s', (state, email, text) => {
		const waiting = { since: '2099-01-01T10:00:00-03:00', by: 'rh', stays: 'abc', email, state, valid_until: state === 'sent' ? '2099-01-03T10:00:00-03:00' : null, both_have_accounts: false };
		expect(linkLine(waiting, 'Rita')).toContain(text);
	});
});
