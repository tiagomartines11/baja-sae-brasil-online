/** Are the server's numbers read right? With what the commands really print, and results worked out by hand. */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { resumir } from '../medidas.ts'

const linhas = [
  'T 1', 'S cpu  100 0 100 800 0 0 0 0 0 0', 'M MemTotal: 4096000', 'M MemAvailable: 2048000',
  'D baja-app|10.00%|100MiB / 4GiB',
  'T 4', 'S cpu  150 0 150 860 40 0 0 0 0 0', 'M MemTotal: 4096000', 'M MemAvailable: 1024000', // 100 of 200 ticks: 50%
  'D baja-app|150.00%|1.5GiB / 4GiB', 'D robos-9|20.00%|50MiB / 4GiB',
  'T 7', 'S cpu  240 0 150 870 40 0 0 0 0 0', 'M MemTotal: 4096000', 'M MemAvailable: 1536000', // 90 of 100: 90%
  'D baja-app|120.00%|200MiB / 4GiB', 'D robos-9|30.00%|50MiB / 4GiB',
  '{"banco":{"Threads_connected":3,"Threads_running":1,"Slow_queries":7,"Innodb_row_lock_waits":10,"max_connections":151},"php":{"active processes":1,"listen queue":0,"max children reached":2}}',
  '{"banco":{"Threads_connected":14,"Threads_running":6,"Slow_queries":7,"Innodb_row_lock_waits":13,"max_connections":151},"php":{"active processes":8,"listen queue":5,"max children reached":4}}',
]

test('processors, memory and connections', () => {
  const m = resumir(linhas, 2, 'robos-9')
  assert.deepEqual(m.cpu, { antes: 50, tipica: 90, pior: 90 })
  assert.deepEqual(m.disco, { antes: 20, tipica: 20, pior: 20 }, '40 of the first 200 ticks, and none of the others')
  assert.deepEqual(m.memoria_mb, { total: 4000, livre_antes: 2000, livre_pior: 1000 })
  assert.deepEqual(m.partes, [{ nome: 'baja-app', cpu_tipica: 1.2, cpu_pior: 1.5, memoria_pior_mb: 1536 }], 'the robots are not a part of the site')
  assert.equal(m.robos_cpu.pior, 0.3)
  assert.deepEqual(m.banco, { conexoes_pior: 14, limite: 151, trabalhando_pior: 6, esperas: 3, lentas: 0 }, 'only what happened during the run')
  assert.deepEqual(m.php, { ocupados_pior: 8, fila_pior: 5, bateu_no_limite: 2 })
})

test('without measurements it says so, and does not invent zeros', () => {
  const m = resumir([], 2, 'x')
  assert.equal(m.banco, null)
  assert.equal(m.php, null)
})
