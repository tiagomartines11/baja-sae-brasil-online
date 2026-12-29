/**
 * The functions worth showing: what is written, and where the cursor goes
 * ("|"); what it does, in words. The server knows a few more
 * (Baja\Formula\Allowlist); the tests check that it knows all of these.
 */
export const FUNCTIONS: [insert: string, help: string][] = [
	['MENOR([|])', 'Menor valor, sem os vazios'],
	['MAIOR([|])', 'Maior valor, sem os vazios'],
	['CONTAR([|])', 'Quantos não estão vazios'],
	['MAX(|, 0)', 'Nunca abaixo de zero'],
	['MIN(|, 100)', 'Nunca acima de 100'],
	['ROUND(|, 2)', 'Arredonda para 2 casas'],
	['(| ? 1 : 0)', 'Se… então… senão…'],
	['| === null', 'Está vazio?'],
	["| == 'SIM'", 'É igual a este texto?'],
	['ABS(|)', 'Tira o sinal de menos'],
	['CEIL(|)', 'Arredonda para cima'],
	['FLOOR(|)', 'Arredonda para baixo']
];
