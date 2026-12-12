import { test } from 'node:test'
import assert from 'node:assert/strict'
import { boot } from '../../resources/js/config.js'
import { to } from '../../resources/js/url.js'

test('boot lê url e assets do data-mucrm e as rotas do bundle', () => {
    delete globalThis.MUCRM
    globalThis.document = {
        querySelector() {
            return {
                getAttribute() {
                    return JSON.stringify({
                        url: 'http://127.0.0.1/app',
                        assets: { public: 'http://127.0.0.1/app' },
                    })
                },
            }
        },
    }
    globalThis.window = { location: { pathname: '/app/' } }

    boot({ home: { uri: '/', methods: ['GET'] } })

    assert.equal(to('home'), 'http://127.0.0.1/app/')
    assert.equal(globalThis.MUCRM.assets.public, 'http://127.0.0.1/app')
    assert.equal(globalThis.MUCRM.routes.home.uri, '/')
})
