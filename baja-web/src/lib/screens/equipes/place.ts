/**
 * The addresses of the registry of permanent teams (docs/equipes.md):
 *
 *   /gestao/equipes?prog=BAJA               the teams of a program
 *   /gestao/equipes?prog=BAJA&ver=escolas   the schools, of every program
 *   /gestao/equipes?prog=BAJA&ver=carros    the cars without a team
 *   /gestao/equipes?prog=BAJA&escola=12     one school ("nova" for one more)
 *   /gestao/equipe?prog=BAJA&id=12          one team ("nova" for one more)
 */
type Parameters = Pick<URLSearchParams, 'get'>;

export const VIEWS = [
	{ view: 'equipes', label: 'Equipes' },
	{ view: 'escolas', label: 'Escolas' },
	{ view: 'carros', label: 'Carros sem equipe' }
] as const;
export type View = (typeof VIEWS)[number]['view'];

/** Null when the address does not name a program. */
export function programIn(parameters: Parameters): string | null {
	const program = parameters.get('prog')?.toUpperCase() ?? '';
	return /^[A-Z0-9_]{1,16}$/.test(program) ? program : null;
}

export function viewIn(parameters: Parameters): View {
	return VIEWS.find(({ view }) => view === parameters.get('ver'))?.view ?? 'equipes';
}

/** The id in this parameter, "new", or null when it has neither. */
export function recordIn(parameters: Parameters, name: 'id' | 'escola'): number | 'new' | null {
	const text = parameters.get(name) ?? '';
	if (text === 'nova') return 'new';
	return /^[1-9][0-9]{0,8}$/.test(text) ? Number(text) : null;
}

export const registryAddress = (program: string, view: View = 'equipes') => `/gestao/equipes?prog=${program}${view === 'equipes' ? '' : `&ver=${view}`}`;
export const schoolAddress = (program: string, id: number | 'new') => `/gestao/equipes?prog=${program}&escola=${id === 'new' ? 'nova' : id}`;
export const teamAddress = (program: string, id: number | 'new') => `/gestao/equipe?prog=${program}&id=${id === 'new' ? 'nova' : id}`;
