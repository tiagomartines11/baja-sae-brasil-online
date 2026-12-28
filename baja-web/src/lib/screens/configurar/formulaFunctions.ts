/**
 * The functions worth showing: what is written, and where the cursor goes
 * ("|"). The server knows a few more (Baja\Formula\Allowlist); the tests
 * check that it knows all of these.
 */
export const FUNCTIONS: [insert: string, help: string][] = [
	['MENOR([|])', 'O menor valor, sem contar os vazios'],
	['MAIOR([|])', 'O maior valor, sem contar os vazios'],
	['CONTAR([|])', 'Quantos valores não estão vazios'],
	['ROUND(|, 2)', 'Arredonda, aqui para 2 casas'],
	['MAX(|, 0)', 'O maior de dois números: aqui, nunca abaixo de zero'],
	['MIN(|, 0)', 'O menor de dois números'],
	['ABS(|)', 'Sem o sinal'],
	['CEIL(|)', 'Arredonda para cima'],
	['FLOOR(|)', 'Arredonda para baixo'],
	['(| ? 1 : 0)', 'Se for verdade, o primeiro; se não, o segundo'],
	['| === null', 'Está vazio?'],
	["| == 'SIM'", 'É igual a este texto?']
];
