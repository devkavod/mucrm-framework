<?php
/**
 * Layout for the engine error pages (errors/404, errors/500...), like Laravel's
 * errors::minimal. Each page calls:
 *
 *   <?php layout('errors.minimal', [
 *       'title'   => 'Page not found',
 *       'code'    => 404,
 *       'message' => 'The address may be wrong, or the page was removed.',
 *   ]); ?>
 *
 * Variables: $title (tab and heading), $code, $message and $content (HTML the page
 * writes, optional). To restyle all of them: php mucrm publish:view errors.minimal
 */
?>
<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= (int) $code ?> | <?= e($title) ?></title>

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,600,700,900&display=swap" rel="stylesheet" />

    <style>
        :root {
            --bg: #0a0a0a;
            --zinc-100: #f4f4f5;
            --zinc-200: #e4e4e7;
            --zinc-500: #71717a;
            --zinc-700: #3f3f46;
            --zinc-800: #27272a;
            --zinc-950: #09090b;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            background: var(--bg);
            color: var(--zinc-500);
            font-family: 'Inter', sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        main {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 3rem 1.5rem;
            /* Soft blue glow behind the status code. */
            background: radial-gradient(circle at center, rgba(59, 130, 246, 0.08) 0%, transparent 45%);
        }

        .box {
            width: 100%;
            max-width: 28rem;
            text-align: center;
        }

        .code {
            font-size: 6rem;
            font-weight: 900;
            line-height: 1;
            letter-spacing: -0.05em;
            background: linear-gradient(180deg, var(--zinc-200) 0%, var(--zinc-700) 100%);
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
        }

        h1 {
            margin-top: 1rem;
            color: var(--zinc-200);
            font-size: 1.25rem;
            font-weight: 600;
            letter-spacing: -0.025em;
        }

        p {
            margin: 0.75rem auto 0;
            max-width: 22rem;
            font-size: 0.875rem;
            line-height: 1.6;
        }

        .content {
            margin-top: 2rem;
        }

        .btn {
            display: inline-block;
            margin-top: 2.5rem;
            padding: 0.85rem 2.5rem;
            border-radius: 0.5rem;
            background: var(--zinc-100);
            color: var(--zinc-950);
            font-size: 0.75rem;
            font-weight: 700;
            text-decoration: none;
            transition: transform 0.2s ease, background-color 0.2s ease;
        }

        .btn:hover {
            background: #fff;
            transform: scale(1.05);
        }

        footer {
            padding: 2rem 1.5rem;
            text-align: center;
            color: var(--zinc-700);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.2em;
            text-transform: uppercase;
        }
    </style>
</head>

<body>
    <main>
        <div class="box">
            <div class="code"><?= (int) $code ?></div>
            <h1><?= e($title) ?></h1>

            <?php if (!empty($message)): ?>
                <p><?= e($message) ?></p>
            <?php endif; ?>

            <?php if (trim($content ?? '') !== ''): ?>
                <div class="content"><?= $content ?></div>
            <?php endif; ?>

            <a href="<?= e(base_url()) ?>" class="btn">Voltar ao início</a>
        </div>
    </main>

    <footer>MUCRM Framework</footer>
</body>

</html>
