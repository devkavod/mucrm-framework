<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>419 | Sessão Expirada</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,700&display=swap" rel="stylesheet" />

    <style>
        :root {
            --bg: #0a0a0a;
            --zinc-100: #f4f4f5;
            --zinc-400: #a1a1aa;
            --zinc-500: #71717a;
            --zinc-600: #52525b;
            --zinc-800: #27272a;
            --zinc-950: #09090b;
            --amber-500: #f59e0b;
            --amber-600: #d97706;
        }

        * { margin: 0; padding: 0; box-box: border-box; }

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
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 0 1.5rem;
            position: relative;
        }

        .content {
            text-align: center;
            max-width: 1200px;
            z-index: 10;
        }

        .badge-container {
            display: flex;
            items-align: center;
            justify-content: center;
            gap: 0.75rem;
            margin-bottom: 1.5rem;
        }

        .badge {
            background: rgba(217, 119, 6, 0.1);
            color: var(--amber-500);
            font-size: 10px;
            font-weight: 600;
            padding: 0.125rem 0.5rem;
            border-radius: 0.25rem;
            border: 1px solid rgba(217, 119, 6, 0.2);
            text-transform: uppercase;
        }

        .engine-tag {
            color: var(--zinc-600);
            font-size: 12px;
            font-family: monospace;
            text-transform: uppercase;
            letter-spacing: -0.025em;
        }

        h1 {
            color: var(--zinc-100);
            font-size: 3rem;
            font-weight: 700;
            letter-spacing: -0.025em;
            line-height: 1.2;
            margin-bottom: 1.5rem;
        }

        p {
            color: var(--zinc-500);
            max-width: 28rem;
            margin: 0 auto 2rem auto;
            font-size: 0.875rem;
            line-height: 1.6;
        }

        .btn-back {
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
        }

        .btn-back:hover {
            background-color: #ffffff;
            transform: scale(1.05);
        }

        .btn-back:active {
            transform: scale(0.95);
        }

        .bg-glow {
            position: absolute;
            inset: 0;
            z-index: -1;
            background: radial-gradient(circle at center, rgba(185, 28, 28, 0.05) 0%, transparent 70%);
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
            color: var(--zinc-600);
            font-weight: 700;
            letter-spacing: 0.1em;
        }

        @media (max-width: 640px) {
            h1 { font-size: 2.25rem; }
        }
    </style>
</head>

<body>

    <main>
        <div class="content">
            <div class="badge-container">
                <span class="badge">419 | SESSION EXPIRED</span>
                <span class="engine-tag">MUCRM Security</span>
            </div>

            <h1>Página Expirada</h1>

            <p>
                Por motivos de segurança, sua sessão de formulário expirou.
                Isso acontece quando você fica muito tempo com uma página aberta ou tenta enviar dados após o tempo limite.
            </p>
        </div>

        <div class="bg-glow"></div>
    </main>

    <footer>
        <div class="footer-content">
            <span>MUCRM GAME FRAMEWORK</span>
            <span>PROTEÇÃO CSRF ATIVA</span>
        </div>
    </footer>

</body>
</html>