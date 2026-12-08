import { beforeEach, test } from 'node:test'
import assert from 'node:assert/strict'
import { asset, plugin_src, resource, src, storage_url, theme_asset, theme_src } from '../../resources/js/asset.js'

beforeEach(() => {
    globalThis.MUCRM = {
        url: 'http://127.0.0.1/app',
        routes: {},
        assets: {
            public: 'http://127.0.0.1/app/',
            resource: 'http://127.0.0.1/app/assets',
            theme: 'http://127.0.0.1/app/themes/default/assets',
            modules: 'http://127.0.0.1/app/modules',
            storage: 'https://img.loja.com',
        },
    }
})

test('storage_url: arquivo enviado, no disco padrão (R2, S3 ou public/uploads)', () => {
    assert.equal(storage_url('products/a.webp'), 'https://img.loja.com/products/a.webp')
    assert.equal(storage_url('/products/a.webp'), 'https://img.loja.com/products/a.webp')
    assert.equal(storage_url('https://exemplo.com/foto.jpg'), 'https://exemplo.com/foto.jpg')
    assert.equal(storage_url(''), '')
    assert.equal(storage_url(null), '')
})

test('URLs de public (raiz do site), public/assets e do tema', () => {
    assert.equal(src('/uploads/a.webp'), 'http://127.0.0.1/app/uploads/a.webp')
    assert.equal(asset('uploads/a.webp'), src('uploads/a.webp'))
    assert.equal(src(), 'http://127.0.0.1/app')
    assert.equal(resource('img/banner.png'), 'http://127.0.0.1/app/assets/img/banner.png')
    assert.equal(theme_src('img/logo.svg'), 'http://127.0.0.1/app/themes/default/assets/img/logo.svg')
    assert.equal(theme_asset('img/logo.svg'), theme_src('img/logo.svg'))
})

test('assets de módulo', () => {
    assert.equal(plugin_src('shop', 'img/cart.svg'), 'http://127.0.0.1/app/modules/shop/assets/img/cart.svg')
    assert.throws(() => plugin_src('../shop', 'x'), /Nome de módulo inválido/)
    assert.throws(() => plugin_src('', 'x'), /Nome de módulo inválido/)
})
