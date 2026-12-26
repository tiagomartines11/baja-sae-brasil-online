import { right, withoutSpaces, wrong, type Checked } from './checked.ts';

/** The right ending, and how it is often mistyped. */
const SLIPS: Record<string, string[]> = {
	'gmail.com': ['gmial.com', 'gmai.com', 'gamil.com', 'gmal.com', 'gnail.com', 'gmaill.com', 'gmail.con', 'gmail.co', 'gmail.cm', 'gmail.com.br'],
	'hotmail.com': ['hotmial.com', 'hotmai.com', 'hotmal.com', 'homail.com', 'hotmail.con', 'hotmail.co', 'hotmail.cm'],
	'outlook.com': ['outlok.com', 'outlock.com', 'outloock.com', 'outlook.con', 'outlook.co'],
	'yahoo.com.br': ['yaho.com.br', 'yahho.com.br', 'yahoo.con.br', 'yahoo.com.b'],
	'icloud.com': ['iclod.com', 'icloud.con', 'icloud.co', 'iclould.com']
};
/** What may come before the "@", and each piece between the dots after it. */
const USER = /^[a-z0-9!#$%&'*+/=?^_`{|}~-]+(\.[a-z0-9!#$%&'*+/=?^_`{|}~-]+)*$/;
const ENDING = /^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]*[a-z0-9])?$/;

/** Only the shape. Whether the mailbox exists, only a message sent to it tells. */
export function checkEmail(typed: string): Checked {
	const email = withoutSpaces(typed).toLowerCase();
	if (email === '') return wrong('Escreva o seu e-mail.');
	if (!email.includes('@')) return wrong('Falta o @ no e-mail.');
	const [user, ending, ...more] = email.split('@');
	if (more.length > 0 || email.length > 254 || !USER.test(user) || !ENDING.test(ending)) return wrong('Confira o e-mail: ele deve ser como nome@exemplo.com.');
	const meant = Object.keys(SLIPS).find((good) => SLIPS[good].includes(ending));
	return right(email, email, meant === undefined ? null : `${user}@${meant}`);
}
