/**
 * The photo in "Meu perfil", and the photos of others, which nobody may see
 * before they have a place in the same event. Called by cadastro.ts.
 */
import type { Cena } from './cena.ts'
import { FOTO_ERRADA, fotoDoRobo } from './foto.ts'
import type { Cartao } from './perfil.ts'
import type { Pessoa } from './pessoas.ts'
import { Sessao, type Resposta } from './sessao.ts'

type Resultado = Resposta<{ card: Cartao; fields?: Record<string, string> }>
const CODIGO = /^[0-9a-f]{32}$/
/** A code that no photo has: they are drawn at random. */
const DE_NINGUEM = '0'.repeat(32)

/** Chooses a photo and sends it. Some first choose a file that will not do. */
export async function mandarFoto(cena: Cena, pessoa: Pessoa, sessao: Sessao, privacidade: number): Promise<void> {
  const { diario, fotos } = cena
  const { conta, numero, erra } = pessoa
  if (erra.foto !== null) {
    const r = await mandar(sessao, privacidade, await FOTO_ERRADA[erra.foto](numero), [200, 413, 422])
    // Too heavy stops at the door (nginx), which knows nothing about fields.
    const explicou = r.codigo === 'too_large' || Boolean(r.dados.fields?.photo)
    diario.conferir('recusa_explicada', conta, erra.foto, explicou, r.codigo === null ? 'foi aceita' : 'foi recusada sem dizer que é a foto')
    erra.foto = null // Once is enough.
  }
  const foto = await fotoDoRobo(numero)
  const { dados } = await mandar(sessao, privacidade, foto, [200])
  const codigo = String(dados.card.data.photo)
  if (!CODIGO.test(codigo)) sessao.parar('mandar a foto', 'foi aceita, e o perfil continuou sem foto')
  diario.foto(foto.length)
  for (const [velho, dono] of fotos) if (dono === conta) fotos.delete(velho)
  fotos.set(codigo, conta)
  for (const tamanho of ['small', 'large'] as const) {
    const { status, veio } = await sessao.abrirFoto('ver a própria foto', codigo, tamanho)
    diario.conferir('foto_certa', conta, 'ver a própria foto', veio === 'image/jpeg', `resposta ${status}, e não veio uma foto`)
  }
}

/** Another photo in the place of the first, which must be gone, also for its owner. */
export async function trocarFoto(cena: Cena, pessoa: Pessoa, sessao: Sessao, privacidade: number): Promise<void> {
  const velha = codigoDe(cena, pessoa.conta)
  if (velha === undefined) return
  await mandarFoto(cena, pessoa, sessao, privacidade)
  await naoAbreMais(cena, pessoa, sessao, velha)
  cena.diario.feito('fotos trocadas pela própria pessoa')
}

/**
 * HR removed it: the person reads why, sends another, and is no longer told.
 *
 * @param motivo reads again what the first page says about it: the reason, or null
 */
export async function mandarOutra(cena: Cena, pessoa: Pessoa, sessao: Sessao, privacidade: number, velha: string, motivo: () => Promise<string | null>): Promise<void> {
  const { diario } = cena
  await naoAbreMais(cena, pessoa, sessao, velha)
  diario.conferir('foto_retirada', pessoa.conta, 'ler por que a foto foi retirada', (await motivo()) === MOTIVO, 'o motivo não estava na página')
  await mandarFoto(cena, pessoa, sessao, privacidade)
  diario.conferir('foto_retirada', pessoa.conta, 'mandar outra foto', (await motivo()) === null, 'mandou outra, e a página continua pedindo')
  diario.feito('fotos mandadas de novo a pedido do RH')
}
/** What HR writes when it removes a photo (rh.ts). The person reads it. */
export const MOTIVO = 'Recado de teste: mande uma foto só do seu rosto.'

/**
 * Tries to see the photo of somebody else. The refusal must be, letter by
 * letter, the one for a photo that does not exist: any difference would tell
 * that it does.
 */
export async function olharFotosAlheias(cena: Cena, pessoa: Pessoa, sessao: Sessao): Promise<void> {
  const { diario } = cena
  const naoExiste = await sessao.abrirFoto('tentar ver uma foto que não existe', DE_NINGUEM)
  const alheias = [...cena.fotos].filter(([, dono]) => dono !== pessoa.conta).slice(-3)
  for (const [codigo] of alheias) {
    for (const tamanho of ['small', 'large'] as const) {
      const r = await sessao.abrirFoto('tentar ver a foto de outra pessoa', codigo, tamanho)
      diario.conferir('foto_dos_outros', pessoa.conta, 'tentar ver a foto de outra pessoa', r.status === 404 && r.veio === naoExiste.veio, r.veio === 'image/jpeg' ? 'viu a foto' : `a resposta (${r.status}) é diferente da de uma foto que não existe`)
    }
  }
  // The same address, opened by somebody who did not even log in.
  const visitante = new Sessao(cena, pessoa.conta, true)
  for (const [codigo] of alheias.slice(0, 1)) {
    const { status, veio } = await visitante.abrirFoto('tentar ver uma foto sem entrar', codigo)
    diario.conferir('foto_dos_outros', pessoa.conta, 'tentar ver uma foto sem entrar', status === 401 && veio !== 'image/jpeg', `resposta ${status}, e devia ser 401`)
  }
  visitante.sair()
}

export const codigoDe = (cena: Cena, conta: string): string | undefined => [...cena.fotos].find(([, dono]) => dono === conta)?.[0]

async function naoAbreMais({ diario }: Cena, { conta }: Pessoa, sessao: Sessao, velha: string): Promise<void> {
  const { status } = await sessao.abrirFoto('abrir a foto antiga', velha)
  diario.conferir('foto_velha', conta, 'abrir a foto antiga', status === 404, `resposta ${status}, e devia ser 404`)
}

const mandar = (sessao: Sessao, privacidade: number, foto: Buffer, aceitos: number[]): Promise<Resultado> =>
  sessao.pedir('mandar a foto', 'PUT', 'profile/photo', { photo: foto.toString('base64'), privacy_id: privacidade }, aceitos)
