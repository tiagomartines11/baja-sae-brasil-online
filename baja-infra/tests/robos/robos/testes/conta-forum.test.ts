/** Does the robot send what the forum's page had already filled in? Without those fields phpBB refuses. */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { camposProntos } from '../conta-forum.ts'

test('takes the hidden fields and the chosen options of the sign-up form, and of no other form', () => {
  const html = `
    <form action="./search.php"><input type="hidden" name="sid" value="outro" /></form>
    <form method="post" action="./ucp.php?mode=register&amp;sid=1">
      <input type="text" name="username" value="" />
      <input type="hidden" name="form_token" value="a&amp;b" />
      <select name="lang"><option value="en">English</option><option value="pt_br" selected="selected">Português</option></select>
    </form>`
  assert.deepEqual(camposProntos(html), { form_token: 'a&b', lang: 'pt_br' })
})
