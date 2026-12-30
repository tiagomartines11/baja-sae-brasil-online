/**
 * The pages about the volunteers that this person may open. The menu and
 * Início both ask here, so neither forgets one.
 *
 * Only links: each page asks the server, which decides again.
 */
import { KITCHEN_PATH, LEADING_PATH, MANAGE_VOLUNTEERS_PATH } from './navigation.ts';

export interface OwnPage {
	label: string;
	path: string;
	/** Which list of Início it goes in: something to work on, or managing the event and its people. */
	section: 'work' | 'manage';
}

interface Person {
	user: { leads_activity: boolean } | null;
	mayDo: (permission: string) => boolean;
}

export function ownPages(person: Person): OwnPage[] {
	const manages = person.mayDo('voluntario.manage');
	// SAE's staff see HR's pages, and change nothing there.
	const consults = manages || person.mayDo('voluntario.read');
	const readsKitchen = person.mayDo('voluntario.read_kitchen') || person.mayDo('voluntario.read_sensitive');
	// Who may write the demand of a whole event and is not HR has no other page for it.
	const leads = person.user?.leads_activity === true || (person.mayDo('voluntario.demand') && !manages);
	return [
		...(leads ? [{ label: 'Atividades que lidero', path: LEADING_PATH, section: 'work' as const }] : []),
		...(readsKitchen ? [{ label: 'Lista da cozinha', path: KITCHEN_PATH, section: 'work' as const }] : []),
		...(consults ? [{ label: 'Gestão de voluntários', path: MANAGE_VOLUNTEERS_PATH, section: 'manage' as const }] : [])
	];
}
