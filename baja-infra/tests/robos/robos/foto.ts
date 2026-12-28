/**
 * The photo of each robot: a drawing of a robot's head, made here. NEVER A
 * REAL FACE, not even one from a site of invented people.
 *
 * Two things matter in it:
 *   - it weighs as much as a real photo, so that sending 300 of them is as
 *     much work for the server. A clean drawing would be twenty times lighter,
 *     so it is full of speckles, like a photo taken in the dark;
 *   - along its bottom edge are ten squares, light or dark: the robot's number
 *     in binary. bastidores/FotoDeRobo.php reads them in the file that the
 *     system kept, and so knows whose photo it is.
 *
 * The page sends a square of 1200 by 1200 pixels, and so do we. It sends a
 * JPEG and we a PNG, which the system also takes: to write a PNG is a few
 * lines of code, and to write a JPEG is a library.
 */
import { promisify } from 'node:util'
import { crc32, deflate } from 'node:zlib'
import { Sorte } from './sorte.ts'

/** Pixels on each side. */
const LADO = 1200
/** How many squares the number has. The same in bastidores/FotoDeRobo.php. */
const QUADRADOS = 10
type Cor = readonly [number, number, number]
const FUNDO: Cor = [90, 130, 170]
const METAL: Cor = [175, 180, 190]
const ESCURO: Cor = [35, 40, 50]
const LUZ: Cor = [235, 200, 90]

/** The file that this robot sends. */
export async function fotoDoRobo(numero: number, lado = LADO): Promise<Buffer> {
  return png(comNumero(lado === LADO ? (cabeca ??= desenhar(LADO)) : desenhar(lado), lado, numero), lado)
}
/** The head is the same for all, so it is drawn only once. */
let cabeca: Buffer | null = null

/** What a photo may have wrong, in the words of the report => how that file is made. */
export const FOTO_ERRADA = {
  'não é uma foto': async () => Buffer.from('Isto é um texto, com nome de foto.'),
  'foto pequena demais': (numero) => fotoDoRobo(numero, 120),
  // The page always makes it smaller. This is somebody who goes around the page.
  'foto pesada demais': async () => Buffer.alloc(1_200_000, 7),
} satisfies Record<string, (numero: number) => Promise<Buffer>>
export type ErroFoto = keyof typeof FOTO_ERRADA

// ---- Drawing -----------------------------------------------------------------

/** Three bytes for each pixel, and one more at the start of each line, as a PNG wants. */
const posicao = (x: number, y: number, lado: number): number => y * (1 + lado * 3) + 1 + x * 3

function desenhar(lado: number): Buffer {
  const pontos = Buffer.alloc((1 + lado * 3) * lado)
  const acaso = new Sorte(1, 'foto granulada')
  // One speckle for every two by two pixels.
  const meio = Math.ceil(lado / 2)
  const grao = Uint8Array.from({ length: meio * meio }, () => acaso.inteiro(0, 3) * 7)
  for (let y = 0; y < lado; y++) {
    for (let x = 0; x < lado; x++) {
      pintar(pontos, posicao(x, y, lado), corEm(x / lado, y / lado), grao[(y >> 1) * meio + (x >> 1)]!)
    }
  }
  return pontos
}

function pintar(pontos: Buffer, onde: number, cor: Cor, brilho = 0): void {
  for (let i = 0; i < 3; i++) pontos[onde + i] = cor[i]! + brilho
}

/** The colour of a point; x and y go from 0 to 1. */
function corEm(x: number, y: number): Cor {
  const dentro = (de: number, ate: number, alto: number, baixo: number): boolean => x > de && x < ate && y > alto && y < baixo
  const perto = (cx: number, cy: number, raio: number): boolean => (x - cx) ** 2 + (y - cy) ** 2 < raio ** 2
  if (perto(0.5, 0.1, 0.04)) return LUZ // The antenna.
  if (perto(0.36, 0.4, 0.07) || perto(0.64, 0.4, 0.07)) return LUZ // The eyes.
  if (dentro(0.34, 0.66, 0.6, 0.66)) return ESCURO // The mouth.
  return dentro(0.2, 0.8, 0.22, 0.76) || dentro(0.49, 0.51, 0.1, 0.22) ? METAL : FUNDO
}

/** A copy of the drawing with the number in its last tenth. */
function comNumero(desenho: Buffer, lado: number, numero: number): Buffer {
  const pontos = Buffer.from(desenho)
  for (let y = Math.floor(lado * 0.9); y < lado; y++) {
    for (let x = 0; x < lado; x++) {
      const quadrado = Math.floor((x * QUADRADOS) / lado)
      pintar(pontos, posicao(x, y, lado), (numero >> (QUADRADOS - 1 - quadrado)) & 1 ? [255, 255, 255] : [0, 0, 0])
    }
  }
  return pontos
}

// ---- The file ----------------------------------------------------------------

/** Packed outside the program's own line of work, so that the other robots don't wait. */
const comprimir = promisify(deflate) as (pontos: Buffer) => Promise<Buffer>

async function png(pontos: Buffer, lado: number): Promise<Buffer> {
  const cabecalho = Buffer.alloc(13)
  cabecalho.writeUInt32BE(lado, 0)
  cabecalho.writeUInt32BE(lado, 4)
  cabecalho.set([8, 2], 8) // 8 bits for each of red, green and blue.
  return Buffer.concat([Buffer.from('\x89PNG\r\n\x1a\n', 'latin1'), pedaco('IHDR', cabecalho), pedaco('IDAT', await comprimir(pontos)), pedaco('IEND', Buffer.alloc(0))])
}

/** Each part of a PNG says how long it is, what it is, and a sum to check it. */
function pedaco(nome: string, conteudo: Buffer): Buffer {
  const corpo = Buffer.concat([Buffer.from(nome), conteudo])
  const [tamanho, soma] = [Buffer.alloc(4), Buffer.alloc(4)]
  tamanho.writeUInt32BE(conteudo.length)
  soma.writeUInt32BE(crc32(corpo))
  return Buffer.concat([tamanho, corpo, soma])
}
