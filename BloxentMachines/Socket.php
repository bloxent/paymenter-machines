<?php

namespace Paymenter\Extensions\Servers\BloxentMachines;

/** Our side of a web socket (RFC 6455), only as much as a screen needs: bytes there and bytes back. Without a path it is a plain line. */
final class Socket
{
    /** More than this in one piece is no screen. */
    private const int MOST = 33_554_432;

    /** @var resource */
    private $line;

    private string $in = '';

    private bool $plain = false;

    public function __construct(string $host, int $port, string $path, array $heads, string|bool $ca, int $seconds = 10)
    {
        if ($path === '') {
            $this->plain = true;
            $this->line = @stream_socket_client("tcp://$host:$port", $code, $why, $seconds) ?: throw new Unsure('The way to the screen did not open: '.($why ?: 'no answer'));
            stream_set_blocking($this->line, false);

            return;
        }
        $tls = ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => trim($host, '[]'), 'SNI_enabled' => true] + (is_string($ca) ? ['cafile' => $ca] : []);
        $line = @stream_socket_client("tls://$host:$port", $code, $why, $seconds, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $tls]));
        $this->line = $line ?: throw new Unsure('The way to the screen did not open: '.($why ?: (error_get_last()['message'] ?? 'no answer')));
        stream_set_timeout($this->line, $seconds);
        $key = base64_encode(random_bytes(16));
        $ask = "GET $path HTTP/1.1\r\nHost: $host:$port\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Protocol: binary\r\n";
        foreach ($heads as $name => $value) {
            $ask .= "$name: ".preg_replace('/[\r\n]/', '', $value)."\r\n";
        }
        fwrite($this->line, "$ask\r\n");
        $said = '';
        while (! str_contains($said, "\r\n\r\n")) {
            $more = fgets($this->line, 8192);
            if ($more === false || strlen($said) > 65536) {
                $this->close();
                throw new Unsure('The way to the screen closed again.');
            }
            $said .= $more;
        }
        $right = base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (! preg_match('#^HTTP/1\.1 101#', $said) || ! preg_match('/^sec-websocket-accept:\s*'.preg_quote($right, '/').'\s*$/im', $said)) {
            $this->close();
            throw new Unsure('The screen was refused: '.strtok($said, "\r\n"));
        }
        stream_set_blocking($this->line, false);
    }

    /** What came in, nothing when nothing did, null when the line is over. */
    public function read(float $wait): ?string
    {
        $out = $this->frames();
        if ($out === null || $out !== '') {
            return $out;
        }
        [$read, $none] = [[$this->line], null];
        // What TLS has read already is not seen by the wait, so it is asked for first.
        $more = fread($this->line, 262144);
        if ($more === '' || $more === false) {
            if (feof($this->line)) {
                return null;
            }
            if (! @stream_select($read, $none, $none, 0, (int) ($wait * 1e6))) {
                return '';
            }
            $more = fread($this->line, 262144);
            if (($more === '' || $more === false) && feof($this->line)) {
                return null;
            }
        }
        $this->in .= (string) $more;

        return $this->frames();
    }

    private function frames(): ?string
    {
        if ($this->plain) {
            [$out, $this->in] = [$this->in, ''];

            return $out;
        }
        $out = '';
        while (strlen($this->in) >= 2) {
            $kind = ord($this->in[0]) & 15;
            $size = ord($this->in[1]) & 127;
            $from = 2;
            if ($size > 125) {
                $wide = $size === 126 ? 2 : 8;
                if (strlen($this->in) < 2 + $wide) {
                    break;
                }
                $size = unpack($wide === 2 ? 'n' : 'J', substr($this->in, 2, $wide))[1];
                $from += $wide;
            }
            if ($size < 0 || $size > self::MOST) {
                return null;
            }
            if (strlen($this->in) < $from + $size) {
                break;
            }
            $body = substr($this->in, $from, $size);
            $this->in = substr($this->in, $from + $size);
            if ($kind === 8) {
                return $out === '' ? null : $out;
            }
            $kind === 9 ? $this->frame(10, $body) : ($kind < 3 && $out .= $body);
        }

        return $out;
    }

    public function write(string $body): void
    {
        $this->plain ? $this->send($body) : $this->frame(2, $body);
    }

    private function frame(int $kind, string $body): void
    {
        $size = strlen($body);
        $mask = random_bytes(4);
        $all = chr(128 | $kind).($size < 126 ? chr(128 | $size) : ($size < 65536 ? chr(254).pack('n', $size) : chr(255).pack('J', $size))).$mask.($body ^ str_pad('', $size, $mask));
        $this->send($all);
    }

    private function send(string $all): void
    {
        // "Nothing was written" also comes when the line is only busy for a moment. The same bytes are tried again then.
        for ($end = microtime(true) + 5; $all !== '';) {
            $sent = (int) @fwrite($this->line, $all);
            $all = substr($all, $sent);
            if ($sent === 0) {
                if (microtime(true) > $end || feof($this->line)) {
                    return;
                }
                usleep(2000);
            }
        }
    }

    public function close(): void
    {
        is_resource($this->line) && fclose($this->line);
    }
}
