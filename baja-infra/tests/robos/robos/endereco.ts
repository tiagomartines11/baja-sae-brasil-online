/**
 * HR corrects the address of somebody who has no account yet: it was typed
 * wrong, and the link to complete the registration went to it.
 *
 * The person here is robot 950 (inclusao.ts). HR corrects the address as many
 * times as it may in one day, and the last one is right.
 */
import { recadoPara } from './alocacao.ts'
import { NOTA_INTERNA, esperar } from './cena.ts'
import type { Pessoa } from './pessoas.ts'
import { PODE_RECUSAR, type Rodada } from './rodada.ts'
import type { Resposta } from './sessao.ts'

const LINK = '/voluntarios/entrar'
const PASSO = 'corrigir o e-mail de um cadastro'

/** Where HR writes by mistake, before getting it right. The person cannot read any of them. */
export const enderecosErrados = ({ conta }: Pessoa): [string, string, string] => [`${conta}-errado@robos.invalid`, `${conta}-errado-2@robos.invalid`, `${conta}-errado-3@robos.invalid`]

/** @returns the secret of the link that went to the first address, which must not work any more */
export async function corrigirEndereco(r: Rodada, quem: Pessoa): Promise<string> {
  const { correio, programa } = r.cena
  const [primeiro, ...outros] = enderecosErrados(quem)
  const certo = quem.email_no_cadastro!
  const velho = (await correio.segredo(primeiro, LINK)) ?? r.uma.parar(`RH: ${PASSO}`, 'o link não chegou ao endereço errado em 2 minutos')
  // The inclusion sends two: the link, and HR's note about the activities. After both, what comes is about the correction.
  if (!(await correio.esperarTexto(primeiro, recadoPara(quem.conta)))) r.uma.parar(`RH: ${PASSO}`, 'o recado não chegou ao endereço errado em 2 minutos')
  const recebidas = (await correio.textos(primeiro)).length

  const { dados } = await r.uma.pedir<{ items: { id: number; name: string }[] }>('RH: ver a lista', 'POST', `manage/volunteers/registrations?prog=${programa}`, { filters: { text: primeiro } })
  if (dados.items.length !== 1 || dados.items[0]!.name !== quem.nome) r.uma.parar(`RH: ${PASSO}`, 'a busca pelo e-mail não achou só o robô')
  const { id } = dados.items[0]!
  const trocar = (email: string, aceitos = [200]): Promise<Resposta<unknown>> =>
    r.uma.pedir(`RH: ${PASSO}`, 'POST', `manage/volunteers/registration/correct-email?prog=${programa}`, { id, email, reason: `${NOTA_INTERNA}: digitado errado` }, aceitos)
  const conferir = (passo: string, valeu: boolean, detalhe: string): boolean => r.conferir('endereco_corrigido', passo, valeu, detalhe, quem.conta)

  conferir('corrigir para o mesmo e-mail', (await trocar(primeiro, PODE_RECUSAR)).status === 422, 'não foi recusado')
  for (const email of [...outros, certo]) {
    const resposta = JSON.stringify((await trocar(email)).dados)
    conferir(PASSO, resposta === '{"corrected":true}', 'a resposta para o RH tem mais do que "corrigido"')
  }
  conferir('corrigir pela quarta vez no mesmo dia', (await trocar(primeiro, PODE_RECUSAR)).status !== 200, 'foi aceito')

  // The first address is told, and does not learn which is the right one, nor whose it is.
  const avisos = await avisosNovos(() => correio.textos(primeiro), recebidas)
  conferir('ler o aviso no endereço antigo', avisos.length === 1, `chegaram ${avisos.length} avisos, e devia ser um`)
  const conta = avisos.some((texto) => [quem.nome, certo, LINK, NOTA_INTERNA, ...outros].some((segredo) => texto.includes(segredo)))
  conferir('ler o aviso no endereço antigo', !conta, 'diz o nome, o e-mail novo ou o motivo, ou traz um link')
  r.feito('e-mails de cadastro corrigidos pelo RH', outros.length + 1)
  return velho
}

/** What came after the first `antes` messages. Waits up to one minute for something. */
async function avisosNovos(ler: () => Promise<string[]>, antes: number): Promise<string[]> {
  for (const ate = Date.now() + 60_000; Date.now() < ate; await esperar(1000)) {
    const textos = await ler()
    // The newest come first.
    if (textos.length > antes) return textos.slice(0, textos.length - antes)
  }
  return []
}
