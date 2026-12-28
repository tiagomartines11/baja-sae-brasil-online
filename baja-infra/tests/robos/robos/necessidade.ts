/**
 * What the robots' event needs: how many people, where and when, and the
 * rules of who goes first. Invented, but with one of each thing HR's pages
 * offer, so that a season goes through all of them.
 *
 * It only makes lists. selecao.ts sends them.
 */

/** The normal day. The robots say "08:00 to 18:00" when they are free all day. */
export const HORAS = { from: '08:00', to: '18:00' }
/** How many requests of head judges may count. */
export const PEDIDOS = 2

/** What HR's page offers to write a line with. */
export interface Opcoes {
  days: string[]
  activities: { id: number; name: string; parent: number | null; level: number; may_use: boolean }[]
  ranks: { id: number; name: string }[]
  credentials: { id: number; name: string }[]
}
/** As POST round/demand/save takes it. */
export interface Linha {
  activities: number[]
  people: number
  day: string
  hours: { from: string; to: string } | null
  committee: boolean
  rank: number | null
  rank_only: boolean
  credential: number | null
  note: string | null
}
export type Regras = Record<string, unknown>

/** Fewer places than people, so that there is a waitlist; and enough for people to change places with. */
export const limite = (inscritos: number): number => Math.max(4, Math.floor(inscritos / 3))

export const linha = (activities: number[], day: string, people = 1, mais: Partial<Linha> = {}): Linha => ({
  activities, day, people, hours: null, committee: false, rank: null, rank_only: false, credential: null, note: null, ...mais,
})

/** The first day, activity by activity. HR copies it to the others. */
export function umDia({ days, activities, ranks }: Opcoes, limite: number): Linha[] {
  const porDia = Math.max(3, Math.floor((limite * 7) / 10)) // Less than the limit: not everybody can come every day.
  return activities
    .map(({ id }, i) => linha([id], days[0]!, Math.floor(porDia / activities.length) + (i < porDia % activities.length ? 1 : 0),
      // The first activity wants some experience: the second rank or higher.
      { rank: i === 0 ? (ranks[1]?.id ?? null) : null }))
    .filter((l) => l.people > 0)
}

/** One line of each unusual kind. */
export function diferentes({ days, activities, credentials }: Opcoes): Linha[] {
  const [abre, encerra] = [days[0]!, days.at(-1)!]
  const [primeira, ultima] = [activities[0]!.id, activities.at(-1)!.id]
  return [
    linha([...new Set([ultima, primeira])], abre, 1, { note: 'Duas atividades, uma depois da outra' }),
    linha([ultima], encerra, 1, { hours: { from: '14:00', to: '17:00' } }),
    // Nobody can do these two, and they must stay empty: no robot is free at night, and none has a credential.
    linha([ultima], abre, 1, { hours: { from: '22:00', to: '02:00' } }),
    ...credentials.slice(0, 1).map((c) => linha([ultima], abre, 1, { credential: c.id })),
  ]
}

/**
 * One of each kind of block. Only the first rule may keep somebody out by
 * itself, because it has a text for them to read.
 */
export function regras(days: string[]): Regras {
  return {
    eligibility: [
      { kind: 'formula', name: 'Um dia inteiro', formula: '$dias_inteiros >= 1', public_text: 'Teste: esta parte do evento precisa de pelo menos um dia inteiro.' },
      { kind: 'formula', name: 'Situação', formula: "$situacao != 'suspenso'", public_text: null },
    ],
    newcomers_percent: 10,
    priorities: [
      { name: 'Comitê nacional', formula: '$comite_nacional' },
      { name: 'Quem já veio', formula: '$eventos >= 1 || $participacoes_declaradas >= 1' },
      { name: 'Primeiro dia', formula: '$dias_escassos >= 1' },
    ],
    tie_breakers: [{ kind: 'encaixe' }, { kind: 'pedido_do_chefe', limit: PEDIDOS }, { kind: 'ficou_de_fora' }, { kind: 'formula', name: 'Mais eventos', formula: '$eventos' }],
    settings: { scarce_days: [days[0]], least_days: 1 },
  }
}
