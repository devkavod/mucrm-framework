import { beforeEach, test } from 'node:test'
import assert from 'node:assert/strict'
import {
    t,
    register,
    setLocale,
    setFallbackLocale,
    getLocale,
    bootFromPage,
    hydrateFromWindow,
    hasCatalog,
    flush,
} from '../../resources/js/lang.js'

beforeEach(() => {
    flush()
    delete globalThis.__MUCRM_TRANSLATOR__
    setLocale('pt_BR')
    setFallbackLocale('en')
    register('pt_BR', {
        validation: {
            required: 'O campo :attribute é obrigatório.',
            items: '{0} Nenhum item|{1} Um item|[2,*] :count itens',
            nested: { deep: 'fundo :name' },
        },
        app: { hello: 'Olá' },
    })
    register('en', {
        validation: {
            required: 'The :attribute field is required.',
            items: '{0} No items|{1} One item|[2,*] :count items',
        },
        app: { hello: 'Hello', only_en: 'EN only' },
    })
})

test('t() traduz com placeholders', () => {
    assert.equal(t('validation.required', { attribute: 'E-mail' }), 'O campo E-mail é obrigatório.')
    assert.equal(t('validation.nested.deep', { name: 'Ana' }), 'fundo Ana')
})

test('t.choice() pluraliza', () => {
    assert.equal(t.choice('validation.items', 0), 'Nenhum item')
    assert.equal(t.choice('validation.items', 1), 'Um item')
    assert.equal(t.choice('validation.items', 3), '3 itens')
})

test('fallbackLocale quando a chave falta no ativo', () => {
    setLocale('pt_BR')
    assert.equal(t('app.only_en'), 'EN only')
})

test('chave ausente devolve a própria chave com replace', () => {
    assert.equal(t('missing.key', { x: 1 }), 'missing.key')
})

test('setLocale / bootFromPage', () => {
    setLocale('en')
    assert.equal(getLocale(), 'en')
    assert.equal(t('app.hello'), 'Hello')
    assert.equal(t.choice('validation.items', 3), '3 items')

    bootFromPage({ locale: 'pt_BR', fallbackLocale: 'en' })
    assert.equal(getLocale(), 'pt_BR')
    assert.equal(t('app.hello'), 'Olá')
})

test('hydrateFromWindow registra catálogo sync (sem flash de chaves)', () => {
    flush()
    globalThis.__MUCRM_TRANSLATOR__ = {
        locale: 'en',
        fallbackLocale: 'pt_BR',
        catalogs: {
            en: { app: { hello: 'Hello sync' } },
        },
    }

    assert.equal(hydrateFromWindow(), true)
    assert.equal(hasCatalog('en'), true)
    assert.equal(getLocale(), 'en')
    assert.equal(t('app.hello'), 'Hello sync')
})
