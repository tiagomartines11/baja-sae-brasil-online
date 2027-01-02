/**
 * The board of the allocation, who works where on each day, as HR's page gets
 * it, and what a change does to it. Only questions about it: nothing here
 * talks to the site.
 */
import type { Dia } from './atividades.ts'

export interface Lugar {
  id: number
  kind: 'asked' | 'extra' | 'default'
  day: string
  from: string | null
  to: string | null
  activities: { id: number; name: string }[]
  is_closed: boolean
  missing: number
  placed: { person: number; must_move: boolean }[]
}
export interface Quadro {
  now: { day: string; time: string }
  days: string[]
  activities: { id: number; name: string }[]
  lines: Lugar[]
  /** Everybody with a place in the event. free: the days on which they can come and have nothing to do. included: HR put them there without a sign-up. */
  people: { id: number; name: string; has_confirmed: boolean; free: { day: string }[]; included: { must_complete: boolean } | null }[]
}

/** One line of the list of who was told, and of what they answered. */
export interface Aviso {
  id: number
  name: string
  situation: 'nothing_to_do' | 'never_told' | 'changed' | 'cannot' | 'no_answer' | 'confirmed'
  mark: string
  days: (Dia & { day: string })[]
  cannot_tell: string | null
  told_at: string | null
  answer: { answer: 'confirmed' | 'cannot'; days: string[] } | null
}

/** Who was told something between the two lists. The hour goes to the second: twice in the same second looks like once. */
export function souberam(antes: readonly Aviso[], depois: readonly Aviso[]): number[] {
  const quando = new Map(antes.map((a) => [a.id, a.told_at]))
  return depois.filter((d) => d.told_at !== null && quando.has(d.id) && quando.get(d.id) !== d.told_at).map((d) => d.id)
}

/** Person => the lines they are on, in order. Two people in the same places have the same text. */
export function lugares(q: Quadro): Map<number, string> {
  const de = new Map<number, string>(q.people.map((p) => [p.id, '']))
  for (const l of [...q.lines].sort((a, b) => a.id - b.id)) {
    for (const { person } of l.placed) de.set(person, `${de.get(person) ?? ''} ${l.id}`)
  }
  return de
}

/** Who is not where they were. */
export function mudaram(antes: Quadro, depois: Quadro): number[] {
  const [a, d] = [lugares(antes), lugares(depois)]
  return [...new Set([...a.keys(), ...d.keys()])].filter((id) => (a.get(id) ?? '') !== (d.get(id) ?? ''))
}

/** Who is on more than one line of the same day. */
export function emDoisLugares(q: Quadro): number[] {
  const vistos = new Set<string>()
  const dois = new Set<number>()
  for (const l of q.lines) {
    for (const { person } of l.placed) {
      const chave = `${person} ${l.day}`
      if (vistos.has(chave)) dois.add(person)
      vistos.add(chave)
    }
  }
  return [...dois]
}

export const lugarDe = (q: Quadro, pessoa: number, dia: string): Lugar | undefined => q.lines.find((l) => l.day === dia && l.placed.some((p) => p.person === pessoa))

export interface Dupla {
  dia: string
  um: number
  outro: number
  linhas: [number, number]
}

/**
 * Two people with something to do on the same day, in different places, and none of `fora`. The first day comes
 * last: durante() needs people who did not change places on it.
 *
 * @param melhor two like these, if there are any
 */
export function dupla(q: Quadro, fora: ReadonlySet<number> = new Set(), melhor: (d: Dupla) => boolean = () => true): Dupla | null {
  let primeira: Dupla | null = null
  for (const dia of [...q.days.slice(1), ...q.days.slice(0, 1)]) {
    const doDia = q.lines.filter((l) => l.day === dia).flatMap((l) => l.placed.map((p) => ({ linha: l.id, pessoa: p.person }))).filter((p) => !fora.has(p.pessoa))
    for (const [i, um] of doDia.entries()) {
      for (const outro of doDia.slice(i + 1).filter((p) => p.linha !== um.linha)) {
        const achada: Dupla = { dia, um: um.pessoa, outro: outro.pessoa, linhas: [um.linha, outro.linha] }
        if (melhor(achada)) return achada
        primeira ??= achada
      }
    }
  }
  return primeira
}

/** Somebody with something to do, and where: one of `melhor` if there is any, and none of `fora`. The first day comes last, as in dupla(). */
export function alguemComLugar(q: Quadro, fora: ReadonlySet<number>, melhor: ReadonlySet<number>): { pessoa: number; lugar: Lugar } | null {
  const todos = [...q.days.slice(1), ...q.days.slice(0, 1)].flatMap((dia) => q.lines.filter((l) => l.day === dia)).flatMap((lugar) => lugar.placed.map((p) => ({ pessoa: p.person, lugar }))).filter((p) => !fora.has(p.pessoa))
  return todos.find((p) => melhor.has(p.pessoa)) ?? todos[0] ?? null
}

/** The page of somebody who leads activities: who works in them, on each day. why_not: nobody but HR may move them. */
export interface DoLider {
  why_not: string | null
  activities: { id: number; name: string; is_led: boolean }[]
  days: { day: string; activities: { id: number; people: { person: number; line: number; why_not: string | null }[] }[] }[]
}
type Movel = { dia: string; person: number; line: number; nela: number[] }

/** Who a leader may move. The first day comes last, as in dupla(): on it the work may have begun. */
function moveis(seu: DoLider, q: Quadro, fora: ReadonlySet<number>): Movel[] {
  const nela = new Map(q.lines.map((l) => [l.id, l.activities.map((a) => a.id)]))
  return [...seu.days.slice(1), ...seu.days.slice(0, 1)].flatMap(({ day, activities }) => activities.flatMap((a) => a.people)
    .filter((p) => p.why_not === null && !fora.has(p.person))
    .map(({ person, line }) => ({ dia: day, person, line, nela: nela.get(line) ?? [] })))
}

/**
 * A move a leader may make: of somebody in their activities, to another of them.
 *
 * @param serve only from these activities to that one
 */
export function alguemDoLider(seu: DoLider, q: Quadro, fora: ReadonlySet<number>, serve: (de: number[], para: number) => boolean = () => true): { kind: 'move'; person: number; line: number; to: { kind: 'same_hours'; activity: number } } | null {
  for (const { person, line, nela } of moveis(seu, q, fora)) {
    const para = seu.activities.find((a) => !nela.includes(a.id) && serve(nela, a.id))
    if (para !== undefined) return { kind: 'move', person, line, to: { kind: 'same_hours', activity: para.id } }
  }
  return null
}

/** Two people of their activities who may change places: on the same day, at the same hours, in different activities. */
export function parDoLider(seu: DoLider, q: Quadro, fora: ReadonlySet<number>): { kind: 'swap'; person: number; line: number; other: number; other_line: number } | null {
  const horas = new Map(q.lines.map((l) => [l.id, `${l.from} ${l.to}`]))
  const todos = moveis(seu, q, fora)
  for (const [i, um] of todos.entries()) {
    const outro = todos.slice(i + 1).find((o) => o.dia === um.dia && o.person !== um.person && horas.get(o.line) === horas.get(um.line) && !o.nela.some((a) => um.nela.includes(a)))
    if (outro !== undefined) return { kind: 'swap', person: um.person, line: um.line, other: outro.person, other_line: outro.line }
  }
  return null
}

/** Somebody with something to do on two days, and the two lines. */
export function emDoisDias(q: Quadro): { pessoa: number; linhas: [number, number] } | null {
  for (const { id } of q.people) {
    const [uma, outra] = q.lines.filter((l) => l.placed.some((p) => p.person === id))
    if (uma !== undefined && outra !== undefined && uma.day !== outra.day) return { pessoa: id, linhas: [uma.id, outra.id] }
  }
  return null
}

/** An hour before and an hour after now, on the same day, for a place that has already begun; null too close to midnight. */
export function emVoltaDeAgora(time: string): { from: string; to: string } | null {
  const [h, m] = time.split(':').map(Number) as [number, number]
  const agora = h * 60 + m
  if (agora < 10 || agora > 23 * 60 + 30) return null
  const hora = (minutos: number): string => `${String(Math.floor(minutos / 60)).padStart(2, '0')}:${String(minutos % 60).padStart(2, '0')}`
  return { from: hora(Math.max(0, agora - 60)), to: hora(Math.min(23 * 60 + 59, agora + 60)) }
}
