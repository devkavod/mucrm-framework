import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import {
    materializeLangBundles,
    writeLangBundles,
    isLangSourceFile,
} from '../../resources/js/vite.js'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'

test('materializeLangBundles gera um asset hasheado por locale', () => {
    const catalogs = {
        pt_BR: { app: { hello: 'Olá' } },
        en: { app: { hello: 'Hello' } },
    }

    const { files, manifest } = materializeLangBundles(catalogs)

    assert.equal(files.length, 2)
    assert.ok(manifest.pt_BR.file.startsWith('assets/lang/pt_BR-'))
    assert.ok(manifest.en.file.startsWith('assets/lang/en-'))
    assert.match(files[0].source, /^export default \{/)
    assert.ok(files[0].source.includes('Olá') || files[1].source.includes('Olá'))

    const ptJson = JSON.stringify(catalogs.pt_BR)
    const expected = createHash('sha256').update(ptJson).digest('hex').slice(0, 16)
    assert.equal(manifest.pt_BR.hash, expected)
})

test('writeLangBundles grava manifest estável e remove legado', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mucrm-lang-vite-'))
    const legacy = path.join(dir, 'lang', 'pt_BR-old.js')
    fs.mkdirSync(path.dirname(legacy), { recursive: true })
    fs.writeFileSync(legacy, 'export default {};\n')

    writeLangBundles(dir, {
        pt_BR: { app: { hello: 'Oi' } },
    })

    const manifest = JSON.parse(fs.readFileSync(path.join(dir, 'lang', 'manifest.json'), 'utf8'))
    assert.ok(manifest.pt_BR.file.startsWith('assets/lang/'))
    assert.ok(fs.existsSync(path.join(dir, manifest.pt_BR.file)))
    assert.equal(fs.existsSync(legacy), false)

    fs.rmSync(dir, { recursive: true, force: true })
})

test('isLangSourceFile reconhece php/json sob lang/', () => {
    const root = path.join(os.tmpdir(), 'mucrm-lang-watch')
    const lang = path.join(root, 'lang')
    assert.equal(isLangSourceFile(path.join(lang, 'pt_BR', 'app.php'), [lang]), true)
    assert.equal(isLangSourceFile(path.join(lang, 'en', 'app.json'), [lang]), true)
    assert.equal(isLangSourceFile(path.join(root, 'app', 'http', 'x.php'), [lang]), false)
})
