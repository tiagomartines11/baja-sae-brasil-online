/**
 * The buttons that make a value bold, red... in a formula. A formula joins
 * texts with ".", and the site draws a few marks of HTML
 * (resultados/displayText.ts); only those have a button:
 *
 *     $ACE   =>   '<b>' . $ACE . '</b>'
 */
export const FORMATS = {
	bold: { name: 'Negrito', before: '<b>', after: '</b>' },
	struck: { name: 'Riscado', before: '<s>', after: '</s>' },
	red: { name: 'Vermelho', before: '<span style="color:red">', after: '</span>' },
	orange: { name: 'Laranja', before: '<span style="color:orange">', after: '</span>' },
	green: { name: 'Verde', before: '<span style="color:green">', after: '</span>' },
	line: { name: 'Nova linha', before: '', after: '<br>' },
	cone: { name: 'Cone', before: '', after: ' <img class="cone">' },
	gate: { name: 'Porta', before: '', after: ' <img class="gate">' }
} as const;
export type Format = keyof typeof FORMATS;

export interface Edited {
	text: string;
	/** What is chosen afterwards. */
	start: number;
	end: number;
}

/** A name, a number, a text, or one call: nothing around it can take it apart. */
function isOnePiece(formula: string): boolean {
	if (/^(?:\$?[A-Za-z_]\w*|\d+(?:\.\d+)?|'(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*")$/.test(formula)) return true;
	if (!/^\w*\(.*\)$/s.test(formula)) return false;
	let open = 0;
	const outside = formula.replace(/'(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*"/g, (text) => '_'.repeat(text.length));
	for (let at = 0; at < outside.length; at++) {
		if (outside[at] === '(') open++;
		else if (outside[at] === ')' && --open === 0) return at === outside.length - 1;
	}
	return false;
}

/** Puts the mark around what is chosen in the formula, or around all of it. */
export function applyFormat(formula: string, start: number, end: number, format: Format): Edited {
	const { before, after } = FORMATS[format];
	const isAll = formula.slice(start, end).trim() === '';
	const [from, to] = isAll ? [0, formula.length] : [start, end];
	const chosen = formula.slice(from, to).trim();
	const piece = chosen === '' || isOnePiece(chosen) ? chosen : `(${chosen})`;
	const joined = [before && `'${before}'`, piece, `'${after}'`].filter((part) => part !== '').join(' . ');
	const isWhole = chosen === formula.trim();
	const put = isWhole ? joined : `(${joined})`;
	const text = formula.slice(0, isWhole ? 0 : from) + put + formula.slice(isWhole ? formula.length : to);
	const at = (isWhole ? 0 : from) + put.length;
	return { text, start: at, end: at };
}
