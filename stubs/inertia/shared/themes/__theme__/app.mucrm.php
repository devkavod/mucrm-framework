<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="description" content="<?= description() ?>" />
    <meta name="application-name" content="<?= e(config('app.server.name', 'MUCRM')) ?>" />
    <link rel="icon" href="<?= e(src('images/favicon.ico')) ?>" type="image/x-icon" />
    <title><?= title() ?></title>

    <?= js_routes() ?>
    <?= vite('__ENTRY__') ?>
</head>

<body>
    <?= inertia_root() ?>
</body>

</html>
