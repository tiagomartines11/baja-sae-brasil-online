/*
 * Tests for nextStep.ts: what each volunteer is told to do. A
 * returning volunteer should be done in about three minutes, so the page must
 * never send them to the wrong place.
 */
import { describe, expect, it } from 'vitest';
import { eventStep, nextStep, nothingToDo, notSignedUp, partText, registrationText, signupLinkText, type Me, type OpenEvent, type SignupPart, isTheirs, toDoText, type ToDo } from './nextStep';

const EVENT: OpenEvent = { code: 'nacional', name: 'Nacional', audience: null, opens_at: null, closes_at: null, parts: [] };
const OTHER: OpenEvent = { ...EVENT, code: 'sul', name: 'Regional Sul' };
const SENT_AT = '2027-01-10T10:00:00-03:00';

type State = NonNullable<Me['registration']>['state'];
const me = (state: State | null, sentAt: string | null = SENT_AT, signups: Me['signups'] = []): Me => ({
	first_name: 'Ana',
	photo_removed: null,
	photo_changed: null,
	cpf_asked_again: false,
	education: null,
	registration: state === null ? null : { state, label: '', sent_at: sentAt, message: null },
	signups
});
const signup = (state: 'draft' | 'sent' | 'withdrawn', hasChanges = false, isOpen = true): Me['signups'] => [
	{ event: { code: 'nacional', name: 'Nacional' }, is_open: isOpen, state, sent_at: null, has_unsent_changes: hasChanges, parts: [] }
];

describe('nextStep', () => {
	it('starts with the registration, also when nothing is open', () => {
		expect(nextStep(me(null), [])?.label).toBe('Fazer meu cadastro');
	});

	it('sends somebody approved years ago straight to the sign-up, which asks what is missing', () => {
		expect(nextStep(me('aprovado', null), [EVENT])).toBeNull();
		expect(eventStep(EVENT, me('aprovado', null))?.label).toBe('Fazer minha inscrição');
		expect(nextStep(me('aprovado', null), [])?.label).toBe('Conferir meu cadastro');
		expect(nextStep(me('aprovado'), [])).toBeNull();
	});

	it('does not make a new person wait for the approval before signing up', () => {
		expect(nextStep(me('em_analise'), [EVENT])).toBeNull();
		expect(eventStep(EVENT, me('em_analise'))?.label).toBe('Fazer minha inscrição');
	});

	it('puts what HR asked for before everything else', () => {
		expect(nextStep(me('falta_informacao'), [EVENT])?.label).toBe('Completar meu cadastro');
	});

	it('has nothing to ask of who is done, who left, and who was refused', () => {
		expect(nextStep(me('aprovado', SENT_AT, signup('sent')), [EVENT])).toBeNull();
		expect(nextStep(me('aprovado', SENT_AT, signup('withdrawn')), [EVENT])).toBeNull();
		expect(nextStep(me('recusado'), [EVENT])).toBeNull();
	});

	it('asks who got a place to confirm it, before anything about another event', () => {
		const chosen = signup('sent', false, false);
		chosen[0].event = { code: 'regional', name: 'Regional' };
		chosen[0].parts = [{ code: 'x', name: 'X', state: 'selecionado', label: 'Selecionado', contact: null, explanation: null, confirm: { deadline: null, is_late: false }, to_do: [], activities: null }];
		expect(nextStep(me('aprovado', SENT_AT, chosen), [EVENT])).toMatchObject({ label: 'Confirmar minha vaga: Regional', address: '/voluntarios/inscricao?evento=regional' });
		chosen[0].parts[0].confirm = null;
		expect(nextStep(me('aprovado', SENT_AT, chosen), [])).toBeNull();
	});

	// Answering what they do confirms the place too: two buttons for one thing would be one too many.
	it('sends who was told what they do there first, until they answer', () => {
		const told = signup('sent', false, false);
		const activities = { sent_at: SENT_AT, answer: null, may_answer: true, has_changed: false, deadline: null, is_late: false };
		told[0].parts = [{ code: 'x', name: 'X', state: 'selecionado', label: 'Selecionado', contact: null, explanation: null, confirm: { deadline: null, is_late: false }, to_do: [], activities }];
		const ana = me('aprovado', SENT_AT, told);
		expect(nextStep(ana, [OTHER])).toMatchObject({ label: 'Ver minhas atividades: Nacional', address: '/voluntarios/atividades?evento=nacional&parte=x' });
		told[0].parts[0].activities = { ...activities, has_changed: true };
		expect(nextStep(ana, [])?.reason).toContain('mudou');
		told[0].parts[0].activities = { ...activities, answer: 'cannot' };
		expect(nextStep(ana, [])?.label).toBe('Confirmar minha vaga: Nacional');
	});

	it('says what is missing for the event they have a place in, also while another one is open', () => {
		const chosen = signup('sent', false, false);
		chosen[0].parts = [{ code: 'x', name: 'X', state: 'confirmado', label: 'Confirmado', contact: null, explanation: null, confirm: null, to_do: [{ code: 'camiseta', name: 'Camiseta', help: null, kind: 'questions', deadline: null, is_done: false, is_late: false, document: null }], activities: null }];
		expect(nextStep(me('aprovado', SENT_AT, chosen), [OTHER])).toMatchObject({ label: 'Ver o que falta: Nacional', reason: 'Falta: Camiseta.' });
	});
});

// Somebody with two open sign-ups saw a button for the first one only, and
// thought that the second was not for them.
describe('each open event has its own button', () => {
	const EVENTS = [EVENT, OTHER];
	const labels = (one: Me) => EVENTS.map((event) => eventStep(event, one)?.label ?? null);
	const FRESH = 'Fazer minha inscrição';

	it('two open, and nothing begun', () => {
		const ana = me('aprovado');
		expect(labels(ana)).toEqual([FRESH, FRESH]);
		expect([nextStep(ana, EVENTS), nothingToDo(ana, EVENTS)]).toEqual([null, null]);
	});

	it('a draft only in the second: it is still among the open ones, and says so', () => {
		const ana = me('aprovado', SENT_AT, signup('draft'));
		expect([OTHER, EVENT].map((event) => eventStep(event, ana)?.label)).toEqual([FRESH, 'Continuar minha inscrição']);
		expect(eventStep(EVENT, ana)?.note).toBe('Você já começou. O que preencheu está salvo.');
		expect(notSignedUp([OTHER, EVENT], ana.signups)).toEqual([OTHER, EVENT]);
	});

	it('one sent, and one not started', () => {
		const ana = me('aprovado', SENT_AT, signup('sent'));
		expect(labels(ana)).toEqual([null, FRESH]);
		expect(notSignedUp(EVENTS, ana.signups)).toEqual([OTHER]);
		expect(nothingToDo(ana, EVENTS)).toBeNull(); // not "Tudo certo": there is one more
		expect(nothingToDo(ana, [EVENT])).toMatch(/^Tudo certo/);
	});

	it('changes that were not sent', () => {
		expect(eventStep(EVENT, me('aprovado', SENT_AT, signup('sent', true)))).toEqual({ label: 'Ver minha inscrição', note: 'Você mudou respostas e ainda não enviou as mudanças.' });
	});

	// Pressing it, they would only read that they have to register first.
	it.each([[null], ['rascunho'], ['recusado']] as const)('no button while the registration is %s', (state) => {
		expect(labels(me(state))).toEqual([null, null]);
	});
});

describe('after sign-up closed', () => {
	it('does not tell who is signed up that there is nothing', () => {
		expect(nothingToDo(me('aprovado'), [])).toMatch(/^Nenhuma inscrição aberta/);
		expect(nothingToDo(me('aprovado', SENT_AT, signup('sent', false, false)), [])).toMatch(/^Tudo certo/);
	});

	it('does not say that there is nothing to do right under a notice that asks for something', () => {
		expect(nothingToDo({ ...me('aprovado'), cpf_asked_again: true }, [])).toBeNull();
		expect(nothingToDo({ ...me('aprovado'), photo_removed: 'Não dá para ver o rosto.' }, [])).toBeNull();
	});

	it('offers to leave, and not to change', () => {
		expect(signupLinkText(signup('sent', false, true)[0])).toContain('mudar');
		expect(signupLinkText(signup('sent', false, false)[0])).toBe('Ver minha inscrição ou desistir');
		expect(signupLinkText(signup('withdrawn', false, false)[0])).toBe('Ver minha inscrição');
	});
});

describe('what a state means, in words', () => {
	const part = (state: SignupPart['state'], contact: string | null = null): SignupPart => ({ code: 'x', name: 'X', state, label: '', contact, explanation: null, confirm: null, to_do: [], activities: null });

	it('tells the waitlist that there is still a chance, and that we write', () => {
		expect(partText(part('lista_de_espera'))).toContain('últimos dias');
		expect(partText(part('lista_de_espera'))).toContain('escrevemos para você');
	});

	it('tells a refused person only who to write to', () => {
		expect(partText(part('recusado', 'rh@exemplo.invalid'))).toBe('Se tiver dúvidas, escreva para rh@exemplo.invalid.');
		expect(partText(part('recusado'))).toBeNull();
	});

	it('tells who a rule keeps out only what HR wrote for that rule', () => {
		const text = 'Quem se formou há menos de 2 anos não participa.';
		expect(partText({ ...part('nao_elegivel'), explanation: text })).toBe(text);
		expect(partText(part('nao_elegivel'))).toBeNull();
	});

	it('says until when to confirm, and that late is still possible', () => {
		const chosen = (deadline: string | null, isLate = false) => partText({ ...part('selecionado'), confirm: { deadline, is_late: isLate } });
		expect(chosen('2027-02-10T23:59:59-03:00')).toBe('Você tem uma vaga. Confirme até 10/02 às 23:59.');
		expect(chosen('2027-02-10T23:59:59-03:00', true)).toContain('ainda pode confirmar');
		expect(chosen(null)).toBe('Você tem uma vaga. Falta confirmar.');
		expect(partText(part('selecionado'))).toBe('Você tem uma vaga.');
	});

	it('says nothing about "waiting for approval" to who never sent it', () => {
		expect(registrationText({ state: 'em_analise', label: '', sent_at: null, message: null })).toBeNull();
	});
});

describe('what is still to do', () => {
	const item = (change: Partial<ToDo> = {}): ToDo => ({ code: 'x', name: 'Alimentação', help: null, kind: 'questions', deadline: '2099-02-20T23:59:59-03:00', is_done: false, is_late: false, document: null, ...change });
	const document = (state: NonNullable<ToDo['document']>['state']) => item({ kind: 'document', is_done: state === 'assinado', document: { state, address: null, received_on: state === 'assinado' ? '2099-02-10' : null, text: null } });

	it('says until when, and that late is not too late', () => {
		expect(toDoText(item())).toBe('Falta responder, até 20/02 às 23:59.');
		expect(toDoText(item({ is_late: true }))).toBe('O prazo para responder era 20/02 às 23:59, mas você ainda pode.');
		expect(toDoText(item({ deadline: null }))).toBe('Falta responder.');
		expect(toDoText(item({ is_done: true }))).toBe('Respondido.');
	});
	it('asks them to sign only what was sent to them', () => {
		expect((['pendente', 'enviado', 'assinado', 'recusado'] as const).filter((state) => isTheirs(document(state)))).toEqual(['enviado']);
		expect(toDoText(document('assinado'))).toMatch(/^Assinado\. Recebemos .*10\/02\.$/);
	});
});
