<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title) ?> | MUCRM Game Framework</title>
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
            /* Alterado para um glow avermelhado de alerta */
            --alert-glow: rgba(239, 68, 68, 0.12);
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            background-color: var(--bg);
            color: var(--zinc-400);
            font-family: 'Inter', sans-serif;
            -webkit-font-smoothing: antialiased;
            overflow: hidden;
        }

        main {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
        }

        .container {
            max-width: 32rem;
            width: 100%;
            text-align: center;
        }

        .icon-box {
            position: relative;
            display: inline-block;
            margin-bottom: 2rem;
        }

        .glow {
            position: absolute;
            inset: 0;
            background: var(--alert-glow);
            filter: blur(24px);
            border-radius: 9999px;
        }

        .icon-card {
            position: relative;
            width: 6rem;
            height: 6rem;
            background: var(--zinc-900);
            border: 1px solid var(--zinc-800);
            border-radius: 1.5rem;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.5);
        }

        .error-code {
            font-size: 3.5rem;
            font-weight: 900;
            color: var(--zinc-900);
            letter-spacing: -0.05em;
            line-height: 1;
            margin-bottom: 1rem;
            text-transform: uppercase;
        }

        h2 {
            color: var(--zinc-100);
            font-size: 1.5rem;
            font-weight: 600;
            letter-spacing: -0.025em;
            margin-bottom: 0.75rem;
        }

        p {
            color: var(--zinc-500);
            font-size: 0.875rem;
            line-height: 1.6;
            margin: 0 auto 2.5rem auto;
            max-width: 22rem;
        }

        .btn-action {
            background-color: var(--zinc-100);
            color: var(--zinc-950);
            padding: 0.85rem 2.5rem;
            border-radius: 0.5rem;
            font-size: 0.75rem;
            font-weight: 700;
            border: none;
            text-decoration: none;
            display: inline-block;
            cursor: pointer;
            transition: all 0.2s ease;
            box-shadow: 0 20px 25px -5px rgba(255, 255, 255, 0.05);
        }

        .btn-action:hover {
            background-color: #ffffff;
            transform: translateY(-2px);
        }

        .btn-action:active {
            transform: translateY(0px);
        }

        .brand-tag {
            margin-top: 4rem;
            font-size: 9px;
            font-weight: 700;
            color: var(--zinc-700);
            text-transform: uppercase;
            letter-spacing: 0.3em;
        }

        footer {
            position: fixed;
            bottom: 0;
            left: 0;
            width: 100%;
            padding: 2.5rem 0;
        }

        .footer-content {
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 1.5rem;
            display: flex;
            justify-content: space-between;
            font-size: 10px;
            color: var(--zinc-800);
            font-weight: 700;
            letter-spacing: 0.1em;
        }
    </style>
</head>

<body>

    <main>
        <div class="container">

            <div class="icon-box">
                <div class="glow"></div>
                <div class="icon-card">
                    <!-- Ícone de Escudo de Proteção -->
                    <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2"
                        stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                        <line x1="12" y1="8" x2="12" y2="12"/>
                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                    </svg>
                </div>
            </div>

            <h1 class="error-code">Licença</h1>
            <h2><?= e($title) ?></h2>
            <p><?= e($message) ?></p>

            <!-- Botão aponta para o suporte ou home conforme sua necessidade -->
            <a href="javascript:location.reload()" class="btn-action">
                TENTAR NOVAMENTE
            </a>

            <p class="brand-tag">MUCRM Game Framework</p>
        </div>
    </main>

    <footer>
        <div class="footer-content">
            <span>MUCRM GAME FRAMEWORK</span>
            <span>LICENCIAMENTO OBRIGATÓRIO ATIVO</span>
        </div>
    </footer>

</body>

</html>