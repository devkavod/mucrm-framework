<?php

/**
 * O outro processo do deadlock: trava a linha 2, avisa e pede a linha 1, que o teste já travou.
 * Recebe a conexão em RIVAL_DSN, RIVAL_USER e RIVAL_PASS.
 */

$pdo = new PDO((string) getenv('RIVAL_DSN'), getenv('RIVAL_USER') ?: null, getenv('RIVAL_PASS') ?: null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

if (getenv('RIVAL_DRIVER') === 'pgsql') {
    $pdo->exec("SET deadlock_timeout = '20s'"); // quem percebe o deadlock primeiro é o teste
}

$pdo->beginTransaction();
// Muitas linhas alteradas: o MySQL cancela a transação que mexeu em menos.
$pdo->exec("UPDATE accounts SET name = 'rival' WHERE id >= 2");
echo "ready\n";
$pdo->exec("UPDATE accounts SET name = 'rival' WHERE id = 1");
$pdo->commit();
echo "done\n";
