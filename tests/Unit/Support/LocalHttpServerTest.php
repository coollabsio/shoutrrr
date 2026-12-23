<?php

declare(strict_types=1);

test('the local test server moves to another port when another process takes its port first', function (): void {
    $taken = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($taken, false);
    $takenPort = (int) substr($name, strrpos($name, ':') + 1);

    $server = startLocalHttpServer('echo "ours";', firstPort: $takenPort);

    try {
        expect($server['port'])->not->toBe($takenPort)
            ->and(file_get_contents("http://127.0.0.1:{$server['port']}/"))->toBe('ours');
    } finally {
        $server['stop']();
        fclose($taken);
    }
});
