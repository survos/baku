<?php

declare(strict_types=1);

// A stand-in for one Baku session socket, for BakuSocketTest. Usage: php fake_baku_session.php RUNTIME SESSION PLAN.
// PLAN is a JSON file: a list with one entry per connection, each a list of replies to write after reading the
// request. A reply is {"json": …} (one framed JSON object), {"raw": base64} (bytes with no frame) or "close".
// Each request is appended to RUNTIME/requests.jsonl. The process exits after the last connection.

[$_, $root, $session, $planFile] = $argv;
$plan = json_decode((string) file_get_contents($planFile), true, flags: JSON_THROW_ON_ERROR);
@mkdir("$root/sessions", 0700, true);
@mkdir("$root/sockets", 0700, true);
$path = "$root/sockets/$session.sock";
@unlink($path);
$server = stream_socket_server("unix://$path", $no, $err) ?: exit("listen: $err\n");
file_put_contents("$root/sessions/$session.json", json_encode(['session_id' => $session, 'socket_path' => $path,
    'token' => 'fake-token-0123456789abcdef0123', 'protocol' => 6]));
fwrite(STDOUT, "ready\n");

$read = function ($c, int $n): string {
    $b = '';
    while (strlen($b) < $n) {
        $chunk = fread($c, $n - strlen($b));
        if ('' === $chunk || false === $chunk) {
            return $b;
        }
        $b .= $chunk;
    }

    return $b;
};
foreach ($plan as $replies) {
    $c = stream_socket_accept($server, 30);
    if (false === $c) {
        fwrite(STDERR, "accept failed\n");
        exit(1);
    }
    $len = unpack('N', $read($c, 4))[1];
    file_put_contents("$root/requests.jsonl", $read($c, $len)."\n", FILE_APPEND);
    foreach ($replies as $r) {
        if ('close' === $r) {
            break;
        }
        if (isset($r['sleep'])) {
            usleep((int) ($r['sleep'] * 1e6));
            continue;
        }
        $bytes = isset($r['raw']) ? base64_decode($r['raw']) : (static fn ($j) => pack('N', strlen($j)).$j)(json_encode($r['json']));
        @fwrite($c, $bytes);
    }
    fclose($c);
}
unlink($path);
