<?php

/**
 * Servidor SMTP mínimo para o teste do smtp_driver: aceita uma conexão, responde
 * como um servidor sem TLS e sem autenticação, e grava em JSON o que recebeu
 * (MAIL FROM, RCPT TO e o DATA).
 *
 *   php smtp_sink.php <porta> <arquivo de saída> <arquivo de pronto>
 */

[$script, $port, $output, $ready] = $argv + [null, null, null, null];

$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $error);

if ($server === false) {
    fwrite(STDERR, "não abriu a porta {$port}: {$error}\n");
    exit(1);
}

file_put_contents($ready, 'ok');

$connection = @stream_socket_accept($server, 30);

if ($connection === false) {
    exit(1);
}

stream_set_timeout($connection, 30);

$received = ['ehlo' => null, 'mail_from' => null, 'rcpt_to' => [], 'data' => ''];
$send     = static fn (string $line) => fwrite($connection, $line . "\r\n");

$send('220 sink.local ESMTP pronto');

while (($line = fgets($connection)) !== false) {
    $command = strtoupper(substr(trim($line), 0, 4));

    if ($command === 'EHLO' || $command === 'HELO') {
        $received['ehlo'] = trim(substr(trim($line), 5));
        $send('250-sink.local');
        $send('250 8BITMIME');
    } elseif ($command === 'MAIL') {
        $received['mail_from'] = trim(substr(trim($line), 10));
        $send('250 OK');
    } elseif ($command === 'RCPT') {
        $received['rcpt_to'][] = trim(substr(trim($line), 8));
        $send('250 OK');
    } elseif ($command === 'DATA') {
        $send('354 termine com <CRLF>.<CRLF>');

        while (($dataLine = fgets($connection)) !== false) {
            if (rtrim($dataLine, "\r\n") === '.') {
                break;
            }

            $received['data'] .= $dataLine;
        }

        $send('250 OK aceito');
    } elseif ($command === 'QUIT') {
        $send('221 tchau');
        break;
    } else {
        $send('250 OK');
    }
}

// Grava num temporário e renomeia: o teste espera o arquivo aparecer e lê na hora,
// então ele nunca pode existir pela metade.
file_put_contents($output . '.tmp', json_encode($received));
rename($output . '.tmp', $output);
fclose($connection);
