/** Deletes the robots' messages from Mailpit, and only those: node esvaziar-correio.ts */
const busca = `http://mailpit:8025/api/v1/search?query=${encodeURIComponent('to:"@robos.invalid"')}`
const quantas = async (): Promise<number> => ((await (await fetch(busca)).json()) as { messages_count: number }).messages_count
const antes = await quantas()
if (antes > 0) await fetch(busca, { method: 'DELETE' })
const sobraram = await quantas()
console.log(`No Mailpit: ${antes} mensagem(ns) para robôs, ${sobraram === 0 ? 'todas apagadas' : `${sobraram} NÃO apagadas`}.`)
process.exitCode = sobraram === 0 ? 0 : 1
