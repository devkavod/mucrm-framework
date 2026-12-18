<!DOCTYPE html>
<html lang="<?= e(str_replace('_', '-', \MUCRM\engine\support\translator::get_locale())) ?>">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="description" content="<?= description() ?>" />
    <meta name="application-name" content="<?= e(config('app.server.name', 'MUCRM')) ?>" />
    <link rel="icon" href="<?= e(src('images/favicon.ico')) ?>" type="image/x-icon" />
    <title><?= title() ?></title>

    <?= js_lang() ?>
    <?= js_recovery() ?>
    <?= vite() ?>
</head>

<body>
    <?= inertia_root() ?>
</body>

</html>
