/**
 * What a person can read about the result, compared with what HR's pages say
 * about them: nothing before it is out, and exactly their own after it.
 */
import type { Parte } from './cadastro.ts'
import { compararPaginas, type Vista } from './comparar.ts'
import type { Diario } from './diario.ts'

/** Account => the state inside the system, which the person may not always know. */
export type Estados = ReadonlyMap<string, string>
/** Which part of which event: the other event of the robots may have a part with the same name. */
export interface Onde {
  evento: string
  parte: string
}

/** Before publishing: everybody reads "Inscrito", with nothing else to it, and the selected read the same page as the others. */
export function nadaMudou(vistas: readonly Vista[], dentro: Estados, onde: Onde, diario: Diario): void {
  for (const v of vistas) {
    const [le, estado] = [aParte(v, onde), dentro.get(v.conta)]
    if (le === undefined || estado === undefined || estado === 'desistiu') continue
    const calada = le.state === 'inscrito' && le.explanation === null && le.confirm === null && le.to_do.length === 0 && le.activities === null
    diario.conferir('selecao_escondida', v.conta, 'ler a página antes da publicação', calada, `leu "${le.state}", ou algo mais sobre a vaga, e o resultado não saiu`)
  }
  compararPaginas(vistas.map((v) => ({ ...v, resultado: dentro.get(v.conta) ?? 'não se inscreveu' })), diario, 'selecao_escondida')
}

/**
 * After it, each one reads their own result. "Recusado" is only HR's word:
 * to the person it is another. And only who is not eligible reads why.
 */
export function lemOResultado(vistas: readonly Vista[], dentro: Estados, onde: Onde, diario: Diario): void {
  for (const v of vistas) {
    const [le, estado] = [aParte(v, onde), dentro.get(v.conta)]
    if (estado === undefined) continue
    const certo = le?.state === estado && (le.explanation !== null) === (estado === 'nao_elegivel')
    diario.conferir('resultado_certo', v.conta, 'ler o resultado', certo, `leu "${le?.state}"${le?.explanation == null ? '' : ', com um motivo'}, e o certo era "${estado}"`)
  }
}

/** By the name, which is what both HR and the person see. */
export function aParte(v: Pick<Vista, 'inscricoes'>, { evento, parte }: Onde): Parte | undefined {
  return v.inscricoes.find((i) => i.event.code === evento)?.parts.find((p) => p.name === parte)
}
