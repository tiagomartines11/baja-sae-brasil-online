/**
 * What each card of "Meu perfil" says, and how its content is read.
 *
 * Which cards and which fields somebody sees is the server's to decide
 * (`card.fields`): nothing here may assume that the person is a volunteer.
 */
import { site } from '#site';
import type { components } from '#lib/api/app-api.d.ts';
import { API_BASE } from '#lib/config.ts';
import { showPhone } from '#lib/validation/phone.ts';

export type Profile = components['schemas']['Profile'];
export type Card = components['schemas']['ProfileCard'];
export type CardCode = Card['code'];
export type CardOf<Code extends CardCode> = Extract<Card, { code: Code }>;
export type Education = components['schemas']['Education'];

export const PROFILE_PATH = '/perfil';

export const CARD_TEXTS: Record<CardCode, { title: string; /** In an empty card: what it is good for. */ invitation: string }> = {
	contact: { title: 'Contato', invitation: 'Para falarmos com você quando for preciso.' },
	identity: { title: 'Identificação', invitation: 'Para sabermos quem é você.' },
	photo: { title: 'Foto', invitation: 'Para os outros voluntários reconhecerem você.' },
	education: { title: 'Formação', invitation: 'O que você estuda ou estudou.' },
	work: { title: 'Trabalho', invitation: 'Onde você trabalha e as áreas em que tem experiência.' },
	history: { title: `Histórico no ${site.shortName}`, invitation: 'Os eventos em que você já esteve, em qualquer papel.' },
	teams: { title: 'Vínculo com equipes', invitation: 'Para ninguém avaliar uma equipe com que tem ligação.' },
	preferences: { title: 'Preferências', invitation: 'Convites por e-mail e tamanho de camiseta.' }
};

/**
 * The only address a photo has: our API, which checks who is asking.
 *
 * @param size small: 256 pixels, for lists. large: up to 1200
 */
export const photoAddress = (code: string, size: 'small' | 'large'): string => `${API_BASE}/app/photo?code=${code}&size=${size}`;

/** The question about teams, the same in the profile and in the sign-up. HR wrote it. */
export const TEAMS_QUESTION = {
	title: 'Você tem ligação ativa com alguma equipe? Se sim, por favor descreva.',
	help: 'Sua resposta será avaliada pelo nosso time de RH. Essa verificação é importante para mantermos a isonomia e imparcialidade da atuação dos voluntários. A omissão de um vínculo levará ao banimento como voluntário.',
	text: 'Descreva a sua ligação',
	/** What to say when something is left blank. */
	missing: { has_tie: 'Escolha "Não" ou "Sim".', text: 'Conte com qual equipe e qual é a ligação.' }
};
/** What they answered, to read. Null: they never did. */
export const teamsAnswer = ({ has_tie, text }: { has_tie: boolean | null; text: string | null }): string | null => (has_tie === false ? 'Não' : text);

export interface Row {
	key: string;
	question: string;
	lines: string[];
	problem?: string;
}

/** What is on file, to read: one row for each thing this person is asked. */
export function cardRows(card: Card): Row[] {
	const rows: Row[] = [];
	const add = (field: string, question: string, ...lines: (string | null)[]) => {
		if (field in card.fields) rows.push({ key: field, question, lines: lines.filter((line): line is string => Boolean(line)), problem: problemOf(card, field) });
	};
	switch (card.code) {
		case 'contact':
			add('phone', 'Telefone', card.data.phone_shown ?? (card.data.phone === null ? null : showPhone(card.data.phone)));
			// The others have their own buttons: MoreEmails.svelte.
			add('emails', 'E-mail', ...card.data.emails.filter(({ is_main }) => is_main).map(({ email }) => email));
			break;
		case 'identity':
			add('name', 'Nome completo', card.data.name);
			add('nickname', 'Como prefere ser chamado', card.data.nickname);
			add('cpf', 'CPF', card.data.has_no_cpf ? 'Sem CPF (estrangeiro)' : card.data.cpf);
			break;
		case 'education':
			add('items', 'Cursos', ...card.data.items.map((item) => describeCourse(item, [...card.data.levels, ...card.data.old_levels])));
			break;
		case 'work':
			add('company', 'Empresa', card.data.company);
			add('city', 'Cidade', card.data.city);
			add('areas', 'Áreas de experiência', ...card.data.areas);
			add('other_areas', 'Outras áreas', card.data.other_areas);
			break;
		case 'teams':
			add('text', 'Sua ligação com equipes', teamsAnswer(card.data));
			break;
		case 'preferences':
			add('receives_invitations', 'Convites por e-mail', card.data.receives_invitations ? 'Quero receber' : 'Não quero receber');
			add('shirt', 'Camiseta', card.data.shirt);
			break;
		case 'photo':
			break; // a picture: PhotoField.svelte
		case 'history':
			break; // a list with its own buttons: HistoryCard.svelte
	}
	return rows;
}

/**
 * "Is this still right?", about courses that are on file and nobody
 * confirmed. Null when there is nothing to ask, or something to correct first.
 */
export const toConfirm = (card: Card): string | null => (card.code === 'education' && !card.is_empty ? (card.problems.items ?? null) : null);

/** The first problem of a field, or of anything inside it ("items.1.year"). */
function problemOf(card: Card, field: string): string | undefined {
	if (toConfirm(card) !== null) return undefined; // a question, not something wrong
	return Object.entries(card.problems).find(([key]) => key === field || key.startsWith(`${field}.`))?.[1];
}

const labelOf = (options: { code: string; label: string }[], code: string): string => options.find((option) => option.code === code)?.label ?? code;

export function describeCourse({ level, course, school, year, finished }: Education, levels: { code: string; label: string }[]): string {
	const end = year === null ? (finished === false ? 'em andamento' : null) : finished === false ? `termina em ${year}` : String(year);
	return [labelOf(levels, level), course, school, end].filter((part) => part !== null && part !== '').join(', ');
}

/** How it went, in words for the person it is about. */
export const RESULT_TEXTS: Record<NonNullable<CardOf<'history'>['data']['facts'][number]['result']>, string> = {
	entregue: 'Entregue', entregue_atrasado: 'Entregue com atraso', nao_entregue: 'Não entregue', presente: 'Você esteve lá', ausente: 'Você não pôde ir'
};
