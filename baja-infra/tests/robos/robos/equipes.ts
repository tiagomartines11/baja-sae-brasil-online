/**
 * What people answer when asked about their relations with teams: "não", or
 * "sim" with a text, in the ways people really write. And what the HR robot
 * decides about each text.
 *
 * The HR robot does not understand the text: like the plan of a play, the
 * decision is written here. What is tested is what the system does with it.
 * Every team is invented.
 */
export type Resultado = 'sem_impedimento' | 'restrito' | 'nao_elegivel'
export type Vinculo = 'nao' | 'em_branco' | 'ex_membro' | 'orientador' | 'ambigua' | 'enorme' | 'outra'

/** textos: only for a "sim". A "não" has none, and HR has nothing to decide about it. */
export const VINCULOS: Record<Vinculo, { peso: number; textos: string[]; decisoes: Resultado[] }> = {
  nao: { peso: 50, textos: [], decisoes: [] },
  // First "sim" with nothing written, which the system must refuse. Then "não".
  em_branco: { peso: 5, textos: [], decisoes: [] },
  ex_membro: { peso: 17, textos: ['Fui da Equipe Inventada até 2019.', 'fui capitão da Baja Imaginário\n(2016 a 2018)'], decisoes: ['restrito', 'sem_impedimento'] },
  orientador: { peso: 9, textos: ['Sou professor orientador da Equipe Inventada.', 'Oriento a Baja Imaginário desde 2020'], decisoes: ['nao_elegivel', 'restrito'] },
  // "Sim", and then words that say something else: only a person of HR can tell.
  ambigua: { peso: 11, textos: ['mais ou menos', 'Depende do que conta como vínculo?', 'conheço o pessoal', 'Não, mas meu irmão é da Equipe Inventada', '-'], decisoes: ['restrito', 'sem_impedimento', 'nao_elegivel'] },
  enorme: { peso: 2, textos: ['Entrei na Equipe Inventada no primeiro ano e fiquei até me formar. '.repeat(25).trim()], decisoes: ['restrito'] },
  outra: { peso: 6, textos: ['Patrocino a Equipe Inventada 🙂', "Minha empresa dá peças <b>de graça</b> à Baja Imaginário; é 'só' isso"], decisoes: ['nao_elegivel', 'restrito'] },
}
