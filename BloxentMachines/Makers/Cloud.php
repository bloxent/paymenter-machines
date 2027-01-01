<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Makers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Paymenter\Extensions\Servers\BloxentMachines\Maker;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
use Paymenter\Extensions\Servers\BloxentMachines\Refused;
use Paymenter\Extensions\Servers\BloxentMachines\Unsure;

/** What the rented clouds have in common. */
abstract class Cloud extends Maker
{
    protected const string BASE = '';

    /** So long one that nobody answered to may still turn up. */
    protected const int SILENCE = 300;

    /** What a clear no means: a word of this extension. */
    abstract protected function means(int $status, string $code): string;

    protected function base(): string
    {
        return static::BASE;
    }

    /** Their own words about what went wrong. */
    protected function says(Response $answer): string
    {
        return trim((string) ($answer->json('error.message') ?? $answer->json('message') ?? $answer->json('errors.0.reason') ?? $answer->reason()));
    }

    protected function send(string $method, string $path, array $data = [], array $heads = []): array
    {
        $this->is('secret') !== '' || throw new Refused('setup', 'The token is missing.');
        try {
            $answer = Http::withToken($this->is('secret'))->withHeaders($heads)->acceptJson()->withoutRedirecting()->connectTimeout(8)->timeout(30)->$method(config('bxmachines.base', $this->base()).$path, $data);
        } catch (ConnectionException) {
            throw new Unsure('Nobody answered.');
        }
        if ($answer->successful()) {
            return (array) $answer->json();
        }
        $code = (string) ($answer->json('error.code') ?? $answer->json('id') ?? '');
        $said = $this->says($answer);
        if ($answer->status() >= 500) {
            throw new Unsure("It answered with {$answer->status()}. $said");
        }
        throw new Refused(match ($answer->status()) {
            401 => 'setup', 404 => 'gone', 429 => 'slow', default => $this->means($answer->status(), $code),
        }, $said);
    }

    /** @return list<array<string, mixed>> all pages of a list */
    protected function all(string $path, string $key, array $ask = [], int $most = 50): array
    {
        $out = [];
        for ($page = 1; $page <= 20; $page++) {
            $said = $this->send('get', $path, $ask + ['page' => $page, 'per_page' => $most]);
            $out = [...$out, ...array_values((array) ($said[$key] ?? []))];
            if (! ($said['meta']['pagination']['next_page'] ?? $said['links']['pages']['next'] ?? null)) {
                break;
            }
        }

        return $out;
    }

    /** What the system does on its first start. The password goes in as a hash only: programs on the machine can read this text. */
    protected function first(Machine $machine, bool $password): string
    {
        $host = (string) $machine->want('host');
        $all = ['hostname' => strtok($host, '.')] + (str_contains($host, '.') ? ['fqdn' => $host] : []) + ['disable_root' => false];
        if ($keys = (array) $machine->want('keys')) {
            $all['ssh_authorized_keys'] = $keys;
        }
        if ($password) {
            $all += ['ssh_pwauth' => true, 'chpasswd' => ['expire' => false, 'users' => [['name' => 'root', 'password' => crypt((string) $machine->word, '$6$'.bin2hex(random_bytes(8)).'$'), 'type' => 'hash']]]];
        }

        // JSON is YAML, too.
        return "#cloud-config\n".json_encode($all, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /** Off, politely first. True when it is off. */
    protected function rests(Machine $machine): bool
    {
        $is = $this->look($machine);
        if ($is['busy'] ?? false) {
            return false;
        }
        if (! ($is['on'] ?? false)) {
            return true;
        }
        $asked = $machine->memo['asked'] ?? null;
        if (! $asked) {
            $this->power($machine, 'shutdown');
            $machine->update(['memo' => ['asked' => now()->timestamp] + $machine->memo]);
        } elseif ($asked < now()->timestamp - 90 && ! ($machine->memo['forced'] ?? false)) {
            $this->power($machine, 'stop');
            $machine->update(['memo' => ['forced' => true] + $machine->memo]);
        }

        return false;
    }

    protected static function kind(string $label): array
    {
        return ['name' => 'type', 'type' => 'select', 'label' => $label, 'required' => true, 'live' => true];
    }

    protected static function euro(int|float|string $price, string $sign): string
    {
        return number_format((float) $price, 2, '.', '').' '.$sign;
    }
}
