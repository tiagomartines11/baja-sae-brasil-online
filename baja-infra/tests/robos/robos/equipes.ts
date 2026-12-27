/**
 * What people answer when asked about their relations with teams, in the ways
 * people really write, and what the HR robot decides about each.
 *
 * The HR robot does not understand the text: like the plan of a play, the
 * decision is written here. What is tested is what the system does with it.
 * Every team is invented.
 */
export type Resultado = 'sem_impedimento' | 'restrito' | 'nao_elegivel'
export type Vinculo = 'nao' | 'nao_tenho' | 'ex_membro' | 'orientador' | 'ambigua' | 'em_branco' | 'enorme' | 'outra'

export const VINCULOS: Record<Vinculo, { peso: number; textos: string[]; decisoes: Resultado[] }> = {
  nao: { peso: 40, textos: ['Não', 'não', 'NÃO', 'nao'], decisoes: ['sem_impedimento'] },
  nao_tenho: { peso: 15, textos: ['não tenho', 'Nenhum', 'Não tenho nenhum vínculo.', '-'], decisoes: ['sem_impedimento'] },
  ex_membro: { peso: 15, textos: ['Fui da Equipe Inventada até 2019.', 'fui capitão da Baja Imaginário\n(2016 a 2018)'], decisoes: ['restrito', 'sem_impedimento'] },
  orientador: { peso: 8, textos: ['Sou professor orientador da Equipe Inventada.', 'Oriento a Baja Imaginário desde 2020'], decisoes: ['nao_elegivel', 'restrito'] },
  ambigua: { peso: 10, textos: ['mais ou menos', 'Depende do que conta como vínculo?', 'conheço o pessoal', 'Não, mas meu irmão é da Equipe Inventada'], decisoes: ['restrito', 'sem_impedimento', 'nao_elegivel'] },
  // First sent blank, which the system must refuse. Then this.
  em_branco: { peso: 5, textos: ['Não'], decisoes: ['sem_impedimento'] },
  enorme: { peso: 2, textos: ['Entrei na Equipe Inventada no primeiro ano e fiquei até me formar. '.repeat(25).trim()], decisoes: ['restrito'] },
  outra: { peso: 5, textos: ['Patrocino a Equipe Inventada 🙂', "Minha empresa dá peças <b>de graça</b> à Baja Imaginário; é 'só' isso"], decisoes: ['nao_elegivel', 'restrito'] },
}
