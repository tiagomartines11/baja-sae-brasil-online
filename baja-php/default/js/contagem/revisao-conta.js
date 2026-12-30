// The numbers of a car, said so that they add up. What the server sends for
// each car and counter (CounterAccounts in the engine) is where every
// official pass went, each in one place only:
//
//   52 + 2 perdidas + 1 fora do período + 1 só do revisor + 1 aguardando envio = 57
//
// Pure functions, tested with `node --test`; drawn by revisao-tabela.js.

import { tempoDeProva } from './revisao-formato.js';

// The kinds of pass a counter has nothing for, in the order they are said.
// `explica` ends the sentence of the detail under the row.
const TIPOS = [
  { campo: 'perdidas', um: 'perdida', varios: 'perdidas', explica: 'outras contagens viram e esta não' },
  { campo: 'fora_do_periodo', um: 'fora do período', varios: 'fora do período', explica: 'a fonte não estava contando nesse momento; não é falha' },
  { campo: 'so_revisor', um: 'só do revisor', varios: 'só do revisor', explica: 'nenhum contador registrou; um revisor adicionou' },
  { campo: 'aguardando', um: 'aguardando envio', varios: 'aguardando envio', explica: 'o aparelho ainda não enviou esse trecho' },
];

const plural = (quantos, um, varios) => `${quantos} ${quantos === 1 ? um : varios}`;

// Passes in a row travel as one stretch: [first number, last number, first ts, last ts].
const passagensDosTrechos = (trechos) => (trechos ?? []).reduce((soma, [de, ate]) => soma + ate - de + 1, 0);

// "57 passagens = 56 voltas + a passagem zero". Both numbers, always: a
// counter types passes and the results show laps, and one of them alone
// looked like a lap too many. With "a largada é a passagem zero" there is no
// pass zero and the two are the same.
export function frasePassagensEVoltas(carro) {
  const passagens = carro.passagens ?? carro.voltas ?? 0;
  const voltas = carro.voltas ?? 0;
  return `${plural(passagens, 'passagem', 'passagens')} = ${plural(voltas, 'volta', 'voltas')}${passagens > voltas ? ' + a passagem zero' : ''}`;
}

// The account of one source for one car; null when the server sent none
// (a paper total, a car nobody counted yet).
export const contaDaFonte = (carro, fonteId) => (carro.conta_por_fonte ?? {})[fonteId] ?? null;

// What the cell says. Only what is not zero is said, so a counter who has
// them all reads just "57".
export function textoDaConta(conta) {
  const parcelas = TIPOS
    .map((tipo) => ({ tipo, quantos: passagensDosTrechos(conta[tipo.campo]) }))
    .filter(({ quantos }) => quantos > 0);
  const total = parcelas.reduce((soma, { quantos }) => soma + quantos, conta.vistas);
  const soma = parcelas.length === 0
    ? String(conta.vistas)
    : `${[conta.vistas, ...parcelas.map(({ tipo, quantos }) => plural(quantos, tipo.um, tipo.varios))].join(' + ')} = ${total}`;
  const aParte = (conta.nao_oficiais ?? []).length;
  return aParte === 0 ? soma : `${soma} · ${plural(aParte, 'não oficial', 'não oficiais')}`;
}

// "passagem zero (0:00:20)", "volta 31 (2:14:05)", "voltas 3 a 8 (0:10:00 a 0:25:00)".
function textoDoTrecho([de, ate, deMs, ateMs], largadaMs) {
  const nome = (numero) => (numero === 0 ? 'passagem zero' : `volta ${numero}`);
  if (de === ate) {
    return `${nome(de)} (${tempoDeProva(deMs, largadaMs)})`;
  }
  const nomes = de === 0 ? `passagem zero à volta ${ate}` : `voltas ${de} a ${ate}`;
  return `${nomes} (${tempoDeProva(deMs, largadaMs)} a ${tempoDeProva(ateMs, largadaMs)})`;
}

// What a click on the cell opens: one line per kind, with the laps and times.
//   [{rotulo: '2 perdidas', texto: 'volta 31 (2:14:05), volta 40 (2:51:10)', explica}]
export function linhasDaConta(conta, largadaMs) {
  const linhas = TIPOS
    .filter((tipo) => passagensDosTrechos(conta[tipo.campo]) > 0)
    .map((tipo) => ({
      rotulo: plural(passagensDosTrechos(conta[tipo.campo]), tipo.um, tipo.varios),
      texto: conta[tipo.campo].map((trecho) => textoDoTrecho(trecho, largadaMs)).join(', '),
      explica: tipo.explica,
    }));
  const aParte = conta.nao_oficiais ?? [];
  if (aParte.length > 0) {
    linhas.push({
      rotulo: plural(aParte.length, 'não oficial', 'não oficiais'),
      texto: aParte.map((ts) => tempoDeProva(ts, largadaMs)).join(', '),
      explica: 'registros desta fonte para o carro que não estão em nenhuma passagem oficial; ficam fora da soma',
    });
  }
  return linhas;
}

// The warning of a row: official passes no counter recorded. Null when none.
// Said with laps and times, so that it can be checked at once.
export function avisoSemContador(carro, largadaMs) {
  const passagens = carro.passagens_sem_contador ?? [];
  if (passagens.length === 0) {
    return null;
  }
  const quais = passagens
    .map(({ numero_volta: numero, ts_ms: ts }) => `${numero === 0 ? 'passagem zero' : `volta ${numero}`}, ${tempoDeProva(ts, largadaMs)}`)
    .join('; ');
  return passagens.length === 1
    ? `Passagem que nenhum contador viu: adicionada pelo revisor (${quais})`
    : `${passagens.length} passagens que nenhum contador viu: adicionadas pelo revisor (${quais})`;
}

// The cell that is open, after a click on `carro` and `fonteId`: the same
// one again closes it.
export function alternarConta(aberta, carro, fonteId) {
  return aberta?.carro === carro && aberta?.fonteId === fonteId ? null : { carro, fonteId };
}
