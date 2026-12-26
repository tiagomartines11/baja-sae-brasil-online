import { blank, right, wrong, type Checked } from './checked.ts';

/** Domains that are only ever a slip of the finger, and what was meant. */
const SLIPS: Record<string, string> = {
	'gmail.com.br': 'gmail.com', 'gmail.con': 'gmail.com', 'gmail.co': 'gmail.com', 'gmail.cm': 'gmail.com',
	'gmial.com': 'gmail.com', 'gmai.com': 'gmail.com', 'gmal.com': 'gmail.com', 'gamil.com': 'gmail.com',
	'gnail.com': 'gmail.com', 'gmaill.com': 'gmail.com',
	'hotmail.con': 'hotmail.com', 'hotmial.com': 'hotmail.com', 'hotmal.com': 'hotmail.com', 'hotmai.com': 'hotmail.com',
	'hormail.com': 'hotmail.com', 'outlok.com': 'outlook.com', 'outlook.con': 'outlook.com', 'outloook.com': 'outlook.com',
	'yahoo.con': 'yahoo.com', 'yaho.com': 'yahoo.com', 'yahoo.com.b': 'yahoo.com.br', 'icloud.con': 'icloud.com'
};

/** Only the shape. Whether the mailbox exists, only a message sent to it tells. */
export function checkEmail(typed: string): Checked {
	const text = typed.trim();
	if (text === '') return blank;
	if (/\s/.test(text)) return wrong('O e-mail não pode ter espaços.');
	const [user, domain, ...more] = text.split('@');
	if (domain === undefined) return wrong('Falta o @ no e-mail.');
	if (more.length > 0) return wrong('O e-mail só tem um @.');
	if (user === '') return wrong('Falta o que vem antes do @.');
	if (!/^[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,}$/i.test(domain)) return wrong('Confira o que vem depois do @. Exemplo: nome@exemplo.com.');
	if (!/^[a-z0-9!#$%&'*+/=?^_`{|}~-]+(\.[a-z0-9!#$%&'*+/=?^_`{|}~-]+)*$/i.test(user)) return wrong('Confira o que vem antes do @.');
	const meant = SLIPS[domain.toLowerCase()];
	return right(text, text, meant === undefined ? null : `${user}@${meant}`);
}
