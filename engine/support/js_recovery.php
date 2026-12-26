<?php

namespace MUCRM\engine\support;

/**
 * Keeps the Inertia frontend from ending on a blank screen. Goes in the root view <head>,
 * before vite(): the script has to exist before the file that may fail.
 *
 * - A build file that does not load (deploy in progress, old tab, bad connection) reloads
 *   the page, up to 4 times. Past that, a message with a "try again" button.
 * - Brings, in the page's language, the texts that handleExpiredSession() (@mucrm/inertia)
 *   shows when the login expires.
 *
 * With npm run dev there is no reload: Vite shows its own error on the screen.
 * Texts: 'recovery' in lang/{locale}/errors.php (the app's file wins over the engine's).
 */
final class js_recovery
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
        | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

    private const TEXTS = ['failed', 'retry', 'stale', 'expired'];

    private const RETRY = <<<'JS'
(function (recovery) {
    var KEY = 'mucrm-load-retry', LIMIT = 4, running = false
    function show() {
        document.body.innerHTML = '<div role="alert" style="min-height:100vh;box-sizing:border-box;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:16px;padding:24px;text-align:center;font-family:system-ui,sans-serif;background:#fff;color:#18181b"><p style="margin:0"></p><button type="button" style="border:0;border-radius:8px;padding:12px 20px;font:inherit;font-weight:600;background:#18181b;color:#fff;cursor:pointer"></button></div>'
        document.querySelector('p').textContent = recovery.text.failed
        var button = document.querySelector('button')
        button.textContent = recovery.text.retry
        button.onclick = function () { location.reload() }
    }
    recovery.retry = function () {
        if (running) return
        running = true
        var tries = LIMIT
        try {
            var last = JSON.parse(sessionStorage.getItem(KEY) || '{}')
            tries = Date.now() - (last.at || 0) < 60000 ? last.tries || 0 : 0
            sessionStorage.setItem(KEY, JSON.stringify({ tries: tries + 1, at: Date.now() }))
        } catch (e) { tries = LIMIT }
        if (tries < LIMIT) setTimeout(function () { location.reload() }, 1000 * (tries + 1))
        else if (document.body) show()
        else addEventListener('DOMContentLoaded', show)
    }
    addEventListener('error', function (event) {
        var el = event.target
        if (el && el.tagName === 'SCRIPT' && el.type === 'module' && el.src.indexOf('/build/') > -1) recovery.retry()
    }, true)
})(window.__MUCRM_RECOVERY__)
JS;

    /** <script>window.__MUCRM_RECOVERY__={"text":{…}}; …</script> */
    public static function script(): string
    {
        $text = [];

        foreach (self::TEXTS as $key) {
            $text[$key] = (string) __('errors.recovery.' . $key);
        }

        return '<script>window.__MUCRM_RECOVERY__=' . json_encode(['text' => $text], self::JSON_FLAGS) . ';'
            . (vite::is_running_hot() ? '' : "\n" . self::RETRY . "\n")
            . '</script>';
    }
}
