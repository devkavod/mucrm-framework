<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>500 | Fatal Error</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,600,700,900&display=swap" rel="stylesheet" />
    <style>
        :root {
            --bg: #0a0a0a;
            --zinc-100: #f4f4f5;
            --zinc-200: #e4e4e7;
            --zinc-400: #a1a1aa;
            --zinc-500: #71717a;
            --zinc-600: #52525b;
            --zinc-700: #3f3f46;
            --zinc-800: #27272a;
            --zinc-900: #18181b;
            --zinc-950: #09090b;
            --red-500: #ef4444;
            --red-600: #dc2626;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            background: var(--bg);
            color: var(--zinc-400);
            font-family: 'Inter', sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        main {
            max-width: 1200px;
            margin: 0 auto;
            padding: 3rem 1.5rem;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            position: relative;
        }

        header {
            border-left: 4px solid var(--red-600);
            padding-left: 1.5rem;
            margin-bottom: 3rem;
        }

        .badge-row {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 1rem;
        }

        .badge {
            background: rgba(220, 38, 38, 0.1);
            color: var(--red-500);
            font-size: 10px;
            font-weight: 600;
            padding: 0.125rem 0.5rem;
            border-radius: 0.25rem;
        }

        .engine-version {
            color: var(--zinc-600);
            font-size: 12px;
            font-family: monospace;
        }

        h1 {
            color: var(--zinc-100);
            font-size: 1.875rem;
            font-weight: 600;
            letter-spacing: -0.025em;
            margin-bottom: 1rem;
            line-height: 1.2;
        }

        .file-info {
            font-family: monospace;
            font-size: 14px;
            color: var(--zinc-500);
        }

        .file-path {
            color: rgba(239, 68, 68, 0.8);
        }

        .grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 2rem;
        }

        @media (min-width: 1024px) {
            .grid {
                grid-template-columns: repeat(12, 1fr);
            }

            .col-stack {
                grid-column: span 4;
            }

            .col-context {
                grid-column: span 8;
            }
        }

        h2 {
            font-size: 10px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.1em;
            color: var(--zinc-600);
            margin-bottom: 1rem;
        }

        .stack-list {
            max-height: 600px;
            overflow-y: auto;
            padding-right: 0.5rem;
        }

        .stack-item {
            background: rgba(24, 24, 27, 0.3);
            border: 1px solid var(--zinc-900);
            padding: 0.75rem;
            border-radius: 0.5rem;
            margin-bottom: 0.5rem;
            display: flex;
            gap: 0.75rem;
        }

        .stack-idx {
            color: var(--zinc-800);
            font-family: monospace;
            font-size: 10px;
        }

        .stack-text {
            font-family: monospace;
            font-size: 11px;
            color: var(--zinc-500);
            word-break: break-all;
        }

        .highlight {
            color: var(--zinc-200);
        }

        .context-box {
            background: #111;
            border: 1px solid var(--zinc-800);
            border-radius: 0.75rem;
            overflow: hidden;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.5);
        }

        .context-header {
            background: rgba(24, 24, 27, 0.5);
            padding: 0.75rem 1rem;
            border-bottom: 1px solid var(--zinc-800);
            font-size: 10px;
            color: var(--zinc-500);
            font-family: monospace;
        }

        .context-body {
            padding: 0;
            background: #0d0d0d;
        }

        .trace-entry {
            padding: 1.25rem 1.5rem;
            border-bottom: 1px solid rgba(255, 255, 255, 0.03);
        }

        .trace-entry:last-child {
            border-bottom: none;
        }

        .trace-file {
            display: block;
            font-family: monospace;
            font-size: 11px;
            color: var(--zinc-600);
            margin-bottom: 8px;
        }

        .trace-file b {
            color: var(--red-600);
            margin-right: 4px;
            font-weight: normal;
        }

        .trace-method {
            display: block;
            font-family: monospace;
            font-size: 13px;
            color: var(--zinc-200);
            padding-left: 1rem;
            border-left: 2px solid var(--red-600);
            word-break: break-all;
            line-height: 1.5;
        }

        .btn {
            padding: 0.625rem 1.5rem;
            border-radius: 0.5rem;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            border: none;
            transition: all 0.2s;
            text-decoration: none;
            display: inline-block;
        }

        .btn-primary {
            background: var(--zinc-100);
            color: var(--zinc-950);
        }

        .btn-primary:hover {
            background: #fff;
            transform: scale(1.02);
        }

        .btn-outline {
            border: 1px solid var(--zinc-800);
            color: var(--zinc-500);
        }

        .btn-outline:hover {
            border-color: var(--zinc-600);
            color: var(--zinc-300);
        }

        footer {
            margin-top: auto;
            padding: 2.5rem 0;
            border-top: 1px solid var(--zinc-900);
            display: flex;
            justify-content: space-between;
            font-size: 10px;
            color: var(--zinc-800);
            font-weight: 700;
            letter-spacing: 0.1em;
        }

        /* Estilos Produção */
        .prod-container {
            text-align: center;
            margin: auto;
            z-index: 10;
        }

        .prod-title {
            color: var(--zinc-100);
            font-size: 3.5rem;
            font-weight: 900;
            margin-bottom: 1rem;
            tracking-tighter;
        }

        .prod-text {
            color: var(--zinc-500);
            max-width: 400px;
            margin: 0 auto 2.5rem auto;
            line-height: 1.6;
        }

        .bg-glow {
            position: absolute;
            inset: 0;
            background: radial-gradient(circle at center, rgba(185, 28, 28, 0.03) 0%, transparent 70%);
            z-index: 0;
            pointer-events: none;
        }

        ::-webkit-scrollbar {
            width: 4px;
        }

        ::-webkit-scrollbar-thumb {
            background: #18181b;
            border-radius: 10px;
        }
    </style>
</head>

<body>

    <?php
    $exceptionMessage = $message ?? ($error ?? 'Erro interno do servidor');
    $exceptionFile    = $file ?? '';
    $exceptionLine    = $line ?? 0;
    $exceptionTrace   = $trace ?? '';
    ?>

    <?php if (config("system.debug") === true): ?>
    <main>
        <header>
            <div class="badge-row">
                <span class="badge">500 | FATAL ERROR</span>
                <span class="engine-version">MUCRM Game Framework</span>
            </div>
            <h1><?= htmlspecialchars((string) $exceptionMessage) ?></h1>
            <div class="file-info">
                <span class="file-path"><?= htmlspecialchars((string) $exceptionFile, ENT_QUOTES, 'UTF-8') ?></span> : <span><?= htmlspecialchars((string) $exceptionLine, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        </header>

        <div class="grid">
            <div class="col-stack">
                <h2>Stack Trace</h2>
                <div class="stack-list">
                    <?php foreach (explode("\n", $exceptionTrace) as $index => $step): ?>
                        <div class="stack-item">
                            <span class="stack-idx"><?= $index ?></span>
                            <div class="stack-text <?= str_contains($step, 'MUCRM') ? 'highlight' : '' ?>">
                                <?= htmlspecialchars(trim($step)) ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="col-context">
                <h2>Contexto</h2>
                <div class="context-box">
                    <div class="context-header">Componentes do Sistema (Namespace MUCRM)</div>
                    <div class="context-body">
                        <?php
                        foreach (explode("\n", $exceptionTrace) as $index => $step):
                            if (str_contains($step, 'MUCRM')):
                                $parts = explode(': ', trim($step), 2);
                                $fPath = $parts[0] ?? '';
                                $mCall = $parts[1] ?? '';
                                ?>
                                <div class="trace-entry">
                                    <div class="trace-file"><b>#<?= $index ?></b> <?= htmlspecialchars($fPath) ?></div>
                                    <div class="trace-method"><?= htmlspecialchars($mCall) ?></div>
                                </div>
                        <?php
                            endif;
                        endforeach;
        ?>
                    </div>
                </div>

                <div style="margin-top: 2rem; display: flex; gap: 1rem;">
                    <a onclick="location.reload()" class="btn btn-primary">Recarregar</a>
                        <a href="https://stackoverflow.com/search?q=php+<?= urlencode((string) $exceptionMessage) ?>" target="_blank" class="btn btn-outline">Stack Overflow</a>
                </div>
            </div>
        </div>

        <footer>
            <span>MUCRM GAME FRAMEWORK</span>
            <span>POWERED BY MUCRM Game Framework</span>
        </footer>
    </main>
    <?php else: ?>
    <main>
        <div class="bg-glow"></div>
        <div class="prod-container">
            <h1 class="prod-title">500</h1>
            <h2 style="color: var(--zinc-200); margin-bottom: 1rem; text-transform: none; font-size: 1.5rem;">Erro Interno do Servidor</h2>
            <p class="prod-text">
                O motor encontrou uma falha inesperada. Nossa equipe técnica já foi notificada para resolver o problema.
            </p>
            <a href="<?= e(route('/')) ?>" class="btn btn-primary">
                ← Voltar para a Segurança
            </a>
        </div>

        <footer>
            <span>MUCRM GAME FRAMEWORK</span>
            <span>SISTEMA PROTEGIDO</span>
        </footer>
    </main>
    <?php endif; ?>

</body>

</html>