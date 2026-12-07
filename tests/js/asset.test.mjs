import { beforeEach, test } from 'node:test'
import assert from 'node:assert/strict'
import { asset, plugin_src, resource, src, theme_asset, theme_src } from '../../resources/js/asset.js'

beforeEach(() => {
    globalThis.MUCRM = {
        url: 'http://127.0.0.1/app',
        routes: {},
        assets: {
            public: 'http://127.0.0.1/app/public/',
            resource: 'http://127.0.0.1/app/public/assets',
            theme: 'http://127.0.0.1/app/themes/default/assets',
            modules: 'http://127.0.0.1/app/app/modules',
        },
    }
})

test('URLs de public, public/assets e do tema', () => {
    assert.equal(src('/uploads/a.webp'), 'http://127.0.0.1/app/public/uploads/a.webp')
    assert.equal(asset('uploads/a.webp'), src('uploads/a.webp'))
    assert.equal(src(), 'http://127.0.0.1/app/public')
    assert.equal(resource('img/banner.png'), 'http://127.0.0.1/app/public/assets/img/banner.png')
    assert.equal(theme_src('img/logo.svg'), 'http://127.0.0.1/app/themes/default/assets/img/logo.svg')
    assert.equal(theme_asset('img/logo.svg'), theme_src('img/logo.svg'))
})

test('assets de módulo', () => {
    assert.equal(plugin_src('shop', 'img/cart.svg'), 'http://127.0.0.1/app/app/modules/shop/views/assets/img/cart.svg')
    assert.throws(() => plugin_src('../shop', 'x'), /Nome de módulo inválido/)
    assert.throws(() => plugin_src('', 'x'), /Nome de módulo inválido/)
})
