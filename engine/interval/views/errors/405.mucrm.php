<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>405 | Método Não Permitido</title>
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
            --zinc-800: #27272a;
            --zinc-900: #18181b;
            --zinc-950: #09090b;
            --blue-glow: rgba(59, 130, 246, 0.1);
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
            max-width: 28rem;
            width: 100%;
            text-align: center;
        }

        /* Icon Wrapper */
        .icon-box {
            position: relative;
            display: inline-block;
            margin-bottom: 2rem;
        }

        .glow {
            position: absolute;
            inset: 0;
            background: var(--blue-glow);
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

        /* Títulos */
        .error-code {
            font-size: 4.5rem;
            font-weight: 900;
            color: var(--zinc-900);
            /* Estilo de baixo contraste que você curte */
            letter-spacing: -0.05em;
            line-height: 1;
            margin-bottom: 0.5rem;
        }

        h2 {
            color: var(--zinc-200);
            font-size: 1.25rem;
            font-weight: 600;
            letter-spacing: -0.025em;
            margin-bottom: 0.75rem;
        }

        p {
            color: var(--zinc-500);
            font-size: 0.875rem;
            line-height: 1.6;
            margin: 0 auto 2rem auto;
            max-width: 17.5rem;
        }

        /* Botão */
        .btn-refresh {
            background-color: var(--zinc-100);
            color: var(--zinc-950);
            padding: 0.75rem 2rem;
            border-radius: 0.5rem;
            font-size: 0.75rem;
            font-weight: 700;
            border: none;
            cursor: pointer;
            transition: all 0.2s ease;
            box-shadow: 0 20px 25px -5px rgba(255, 255, 255, 0.05);
            text-transform: uppercase;
        }

        .btn-refresh:hover {
            background-color: #ffffff;
            transform: scale(1.05);
        }

        .btn-refresh:active {
            transform: scale(0.95);
        }

        .brand-tag {
            margin-top: 3rem;
            font-size: 9px;
            font-weight: 700;
            color: var(--zinc-600);
            text-transform: uppercase;
            letter-spacing: 0.3em;
        }

        /* Footer */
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
            color: var(--zinc-600);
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
                    <!-- SVG fixo para não depender de Lucide/Icon Fonts -->
                    <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#52525b" stroke-width="2"
                        stroke-linecap="round" stroke-linejoin="round">
                        <path d="m2 2 20 20" />
                        <path d="M12 18h.01" />
                        <path d="M7 13.4a1 1 0 0 1 0-1.4c.4-.4.8-.5 1.2-.6" />
                        <path d="M2 9a12.8 12.8 0 0 1 1.8-1.1" />
                        <path d="M1.1 5C2.5 4 4 3.1 5.7 2.5" />
                        <path d="M8.5 2.5c1.1-.3 2.3-.5 3.5-.5 3.3 0 6.4 1.3 8.7 3.3" />
                        <path d="M16 11c.3.4.5.9.5 1.4s-.2.9-.5 1.4" />
                        <path d="M19 17c.5-.7.8-1.5.9-2.2" />
                        <path d="M22 9c-.2-1-.7-2-1.3-2.9" />
                    </svg>
                </div>
            </div>

            <h1 class="error-code">405</h1>
            <h2>Método não permitido</h2>
            <p>O motor não conseguiu processar esta requisição porque o método de envio está incorreto.</p>

            <button onclick="window.location.reload()" class="btn-refresh">
                Atualizar Página
            </button>

            <p class="brand-tag">MUCRM Game Framework</p>
        </div>
    </main>

    <footer>
        <div class="footer-content">
            <span>MUCRM GAME FRAMEWORK</span>
            <span>PROTEÇÃO CSRF ATIVA</span>
        </div>
    </footer>

</body>

</html>