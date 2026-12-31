<?php

namespace Paymenter\Extensions\Servers\BloxentMachines;

use App\Helpers\NotificationHelper;
use App\Models\Service;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Address;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
use Throwable;

/**
 * The life of a machine. Making takes minutes, so it goes on by itself in small steps. Deleting waits some days, after a letter,
 * and only the clock does it: a service that comes back in time has its machine again.
 */
final class Keeper
{
    /** So often in a row nobody may answer before a person is asked. */
    private const int SILENCES = 20;

    /** Longer than this no step may take. */
    private const int PATIENCE = 7200;

    public static function order(Service $service, array $settings, array $properties): Machine
    {
        if ((int) $service->quantity > 1) {
            throw new Exception('One service is one machine. Turn off "allow quantity" for this product.');
        }
        $has = Machine::of($service);
        if ($has?->state === Machine::ENDING) {
            return self::spare($has);
        }
        if ($has && ! in_array($has->state, [Machine::ENDED, Machine::GONE], true)) {
            $has->later(0);

            return $has;
        }
        $maker = Maker::of($service->product->server);
        $what = self::what($maker, $settings, $properties, $service);
        // Two calls at once must not make two machines.
        $machine = DB::transaction(function () use ($service, $what, $has): Machine {
            Service::whereKey($service->id)->lockForUpdate()->first();
            $now = Machine::of($service);
            if ($now && $now->id !== $has?->id) {
                return $now;
            }

            return Machine::create(['service_id' => $service->id, 'server_id' => $service->product->server_id, 'state' => Machine::MAKING, 'what' => $what, 'memo' => ['at' => ''], 'job_at' => now()]);
        });
        $machine->later(0);

        return $machine;
    }

    /** What was sold: the settings of the product, and over them what the customer chose or paid for. */
    public static function what(Maker $maker, array $settings, array $properties, Service $service, bool $new = true): array
    {
        $what = array_filter($settings, fn ($one): bool => $one !== null && $one !== '');
        foreach (['cores', 'memory', 'disk', 'rate', 'snapshots', 'copies'] as $key) {
            if (isset($properties[$key]) && is_numeric($properties[$key]) && $properties[$key] >= 0) {
                $what[$key] = $properties[$key] + 0;
            }
        }
        foreach (['type', 'place'] as $key) {
            if (is_string($properties[$key] ?? null) && preg_match('/^[a-z0-9-]{1,60}$/i', $properties[$key])) {
                $what[$key] = $properties[$key];
            }
        }
        if (! $new) {
            return $what;
        }
        $system = (string) ($properties['system'] ?? '');
        array_key_exists($system, $maker->systems($settings)) || throw new Exception('The system that was chosen is not offered any longer.');

        return ['system' => $system, 'host' => self::host($properties['host'] ?? null) ?? "s{$service->id}", 'keys' => self::keys($properties['keys'] ?? null) ?? []] + $what;
    }

    public static function host(?string $typed): ?string
    {
        $typed = strtolower(trim((string) $typed, " .\t"));

        return strlen($typed) <= 100 && preg_match('/^[a-z]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $typed) ? $typed : null;
    }

    /** @return ?list<string> null when one of them is none */
    public static function keys(?string $typed): ?array
    {
        $out = [];
        foreach (preg_split('/\R/', trim((string) $typed), -1, PREG_SPLIT_NO_EMPTY) as $line) {
            if (count($out) === 10 || ! preg_match('/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com) ([A-Za-z0-9+\/]{40,2000}={0,3})(?: ([\w@.+ -]{0,80}))?$/', trim($line), $is) || ! str_contains((string) base64_decode($is[2], true), $is[1])) {
                return null;
            }
            $out[] = trim("$is[1] $is[2] ".($is[3] ?? ''));
        }

        return $out;
    }

    /**
     * One door as somebody typed it. An address may be a single one or a whole network.
     *
     * @return ?array{proto: string, port: ?string, from: list<string>, note: string} null when it is none
     */
    public static function door(string $proto, ?string $port, ?string $from, ?string $note): ?array
    {
        $port = trim((string) $port);
        if ($proto === 'icmp') {
            $port = '';
        } elseif (! in_array($proto, ['tcp', 'udp'], true) || ! preg_match('/^(\d{1,5})(?:\s*-\s*(\d{1,5}))?$/', $port, $is) || $is[1] < 1 || ($is[2] ?? $is[1]) > 65535 || (isset($is[2]) && (int) $is[2] <= (int) $is[1])) {
            return null;
        } else {
            $port = (int) $is[1].(isset($is[2]) ? '-'.(int) $is[2] : '');
        }
        $all = [];
        foreach (preg_split('/[\s,;]+/', trim((string) $from), -1, PREG_SPLIT_NO_EMPTY) as $one) {
            [$ip, $size] = explode('/', $one, 2) + [1 => null];
            $bits = strlen((string) @inet_pton($ip)) * 8;
            if (! $bits || count($all) === 20 || ($size !== null && (! ctype_digit($size) || $size > $bits))) {
                return null;
            }
            // The clouds want a network to begin where it begins.
            $size = $size === null ? $bits : (int) $size;
            $mask = str_repeat("\xff", intdiv($size, 8)).($size % 8 ? chr(0xFF << (8 - $size % 8) & 0xFF) : '');
            $all[] = inet_ntop(inet_pton($ip) & str_pad($mask, intdiv($bits, 8), "\0"))."/$size";
        }

        return ['proto' => $proto, 'port' => $port ?: null, 'from' => array_values(array_unique($all)), 'note' => trim(preg_replace('/[^\p{L}\p{N} ._-]/u', '', mb_substr((string) $note, 0, 40)))];
    }

    /** Easy to type, hard to guess, and safe in every kind of file. */
    public static function word(): string
    {
        $from = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        return implode('', array_map(fn (): string => $from[random_int(0, strlen($from) - 1)], range(1, 20)));
    }

    /** Does the next thing for a machine, whatever that is. Safe at any time and as often as you like. */
    public static function step(Machine $machine): void
    {
        $lock = Cache::lock("bxmachines:{$machine->id}", 300);
        if (! $lock->get()) {
            return;
        }
        try {
            $machine->refresh();
            match ($machine->state) {
                Machine::MAKING, Machine::CHANGING => self::make($machine),
                Machine::ENDING => self::end($machine),
                Machine::READY => self::watch($machine),
                default => null,
            };
        } finally {
            $lock->release();
        }
    }

    /** One step, and what it means when it fails. True when the step says that all is done. */
    private static function dare(Machine $machine, callable $do): bool
    {
        try {
            $done = $do($machine->maker());
            $machine->tries && $machine->update(['tries' => 0]);
            $machine->note && $machine->update(['note' => null, 'said' => null]);
            if (! $done && $machine->job_at && $machine->job_at->timestamp < now()->timestamp - self::PATIENCE) {
                throw new Refused('long', 'It did not get ready within two hours.');
            }
            $done || $machine->later(6);

            return $done;
        } catch (Refused $e) {
            if ($e->reason === 'slow') {
                $machine->update(['note' => 'slow']);
                $machine->later(60);
            } else {
                self::stuck($machine, $e->reason, $e->getMessage());
            }
        } catch (Unsure $e) {
            $machine->update(['tries' => $machine->tries + 1, 'note' => 'silence', 'said' => mb_substr($e->getMessage(), 0, 300)]);
            $machine->tries >= self::SILENCES ? self::stuck($machine, 'silence', $e->getMessage()) : $machine->later(min(300, 15 * $machine->tries));
        }

        return false;
    }

    private static function make(Machine $machine): void
    {
        $service = $machine->service;
        if ($service->status === Service::STATUS_CANCELLED) {
            self::finish($machine);

            return;
        }
        if (! self::dare($machine, fn (Maker $maker): bool => $maker->make($machine))) {
            return;
        }
        $first = $machine->made_at === null;
        $machine->update(['state' => Machine::READY, 'memo' => null, 'job' => null, 'job_at' => null, 'made_at' => $machine->made_at ?? now()]);
        Cache::forget("bxmachines:{$machine->id}:look");
        $first && self::tell($machine, 'ready');
        if ($machine->held) {
            self::pause($machine);
        }
    }

    /** Once in a while: is it still there, and is one off that is not paid? */
    private static function watch(Machine $machine): void
    {
        try {
            $maker = $machine->maker();
            $is = $maker->look($machine);
            $machine->update(['seen_at' => now()]);
            if ($is === null) {
                $machine->update(['state' => Machine::GONE, 'note' => 'gone']);
                report(new Exception("A machine is not there any longer: {$machine->mark()}."));
            } elseif ($machine->held && $is['on'] && ! $is['busy']) {
                $maker->power($machine, 'stop');
            }
        } catch (Refused|Unsure $e) {
            $machine->update(['seen_at' => now(), 'note' => $e instanceof Refused ? $e->reason : 'silence', 'said' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    private static function pause(Machine $machine): void
    {
        $maker = $machine->maker();
        $maker->hold($machine, true);
        if ($maker->look($machine)['on'] ?? false) {
            $maker->power($machine, 'shutdown');
            // One that does not listen is switched off.
            $machine->later(180);
        }
    }

    /** Not paid: off, and our page starts nothing. */
    public static function hold(Machine $machine): void
    {
        $machine->update(['held' => true]);
        if ($machine->state === Machine::READY) {
            self::pause($machine);
        }
    }

    public static function free(Machine $machine): void
    {
        if ($machine->state === Machine::ENDING) {
            self::spare($machine);

            return;
        }
        $machine->update(['held' => false]);
        if ($machine->state === Machine::READY) {
            $maker = $machine->maker();
            $maker->hold($machine, false);
            ($maker->look($machine)['on'] ?? true) || $maker->power($machine, 'start');
        }
        Cache::forget("bxmachines:{$machine->id}:look");
    }

    /** The service is over. */
    public static function finish(Machine $machine): void
    {
        if (in_array($machine->state, [Machine::ENDING, Machine::ENDED, Machine::GONE], true)) {
            return;
        }
        $days = max(0, min(60, (int) $machine->setting('days', 7)));
        $new = $machine->made_at === null;
        $machine->update(['state' => Machine::ENDING, 'held' => true, 'memo' => ['was' => $machine->memo], 'job' => null, 'job_at' => null, 'ends_at' => $new ? now() : now()->addDays($days), 'tries' => 0, 'note' => null, 'said' => null]);
        if (! $new) {
            try {
                self::pause($machine);
            } catch (Refused|Unsure $e) {
                report($e);
            }
            $days && self::tell($machine, 'ending', ['day' => $machine->ends_at->isoFormat('LL')]);
        }
        $machine->later(5);
    }

    /** Back before its end. Once deleting has begun there is no way back. */
    public static function spare(Machine $machine): Machine
    {
        $lock = Cache::lock("bxmachines:{$machine->id}", 300);
        $lock->get() || throw new Exception('This machine is being worked on. Try it again in a minute.');
        try {
            $machine->refresh();
            if ($machine->state !== Machine::ENDING || isset($machine->memo['at'])) {
                throw new Exception('It is too late: this machine is being deleted.');
            }
            $was = $machine->memo['was'] ?? null;
            $machine->update(['state' => $machine->made_at ? Machine::READY : Machine::MAKING, 'memo' => $was, 'held' => false, 'ends_at' => null, 'told' => null]);
        } finally {
            $lock->release();
        }
        $machine->made_at ? self::free($machine) : $machine->later(0);

        return $machine;
    }

    private static function end(Machine $machine): void
    {
        if ($machine->ends_at?->isFuture()) {
            return;
        }
        if ($machine->service?->status === Service::STATUS_ACTIVE && ! isset($machine->memo['at'])) {
            // Somebody made it active again by hand.
            self::stuck($machine, 'active', 'The service is active again, so nothing was deleted.');

            return;
        }
        $machine->job_at || $machine->update(['job_at' => now()]);
        if (self::dare($machine, fn (Maker $maker): bool => $maker->wipe($machine))) {
            Address::give($machine);
            $machine->update(['state' => Machine::ENDED, 'memo' => null, 'job' => null, 'job_at' => null, 'word' => null, 'places' => null]);
        }
    }

    /** Everything new, on the same address. */
    public static function anew(Machine $machine, string $system, ?array $keys = null): void
    {
        self::change($machine, 'anew', ['system' => $system] + ($keys === null ? [] : ['keys' => $keys]));
    }

    public static function resize(Machine $machine, array $what): void
    {
        self::change($machine, 'size', array_diff_key($what, ['system' => 1, 'host' => 1, 'keys' => 1]));
    }

    /** A new password where the machine has to be off for it. */
    public static function reword(Machine $machine): void
    {
        self::change($machine, 'word', []);
    }

    /** The whole machine as it was on that day. */
    public static function back(Machine $machine, string $copy): void
    {
        self::change($machine, 'back', ['copy' => $copy]);
    }

    private static function change(Machine $machine, string $at, array $what): void
    {
        $lock = Cache::lock("bxmachines:{$machine->id}", 300);
        $lock->get() || throw new Refused('busy');
        try {
            $machine->refresh();
            $machine->state === Machine::READY || throw new Refused('busy');
            $machine->update(['state' => Machine::CHANGING, 'what' => $what + $machine->what, 'memo' => ['at' => $at], 'job' => null, 'job_at' => now(), 'tries' => 0, 'note' => null, 'said' => null]);
        } finally {
            $lock->release();
        }
        $machine->later(0);
    }

    private static function stuck(Machine $machine, string $why, string $said = ''): void
    {
        $machine->update(['was' => $machine->state, 'state' => Machine::STUCK, 'note' => $why, 'said' => mb_substr($said, 0, 300) ?: null]);
        report(new Exception("The machine {$machine->mark()} waits for you in the admin area: ".($said ?: $why)));
    }

    /** The owner has looked at it. */
    public static function again(Machine $machine): void
    {
        $was = $machine->was ?: ($machine->made_at ? Machine::READY : Machine::MAKING);
        if ($machine->state === Machine::GONE) {
            $was = Machine::READY;
        }
        $machine->update(['state' => $was, 'was' => null, 'tries' => 0, 'note' => null, 'said' => null, 'job_at' => now()]);
        self::step($machine);
    }

    /** The owner does not want to wait. */
    public static function now(Machine $machine): void
    {
        $machine->state === Machine::ENDING && $machine->update(['ends_at' => now()]);
        self::step($machine);
    }

    private static function tell(Machine $machine, string $what, array $more = []): void
    {
        if ($machine->told === $what) {
            return;
        }
        $machine->update(['told' => $what]);
        try {
            NotificationHelper::sendNotification("bxmachines_$what", $more + ['name' => $machine->want('host'), 'url' => route('services.show', $machine->service_id)], $machine->service->user);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** What the clock does, should a step have been lost. */
    public static function sweep(): void
    {
        $stop = microtime(true) + 50;
        $open = Machine::whereIn('state', [Machine::MAKING, Machine::CHANGING])->where('updated_at', '<', now()->subSeconds(90))->oldest('updated_at')->limit(20)->get();
        $over = Machine::where('state', Machine::ENDING)->where('ends_at', '<=', now())->where('updated_at', '<', now()->subSeconds(90))->oldest('updated_at')->limit(10)->get();
        $held = Machine::where('state', Machine::READY)->where(fn ($q) => $q->whereNull('seen_at')->orWhere('seen_at', '<', now()->subHour()))->where(fn ($q) => $q->where('held', true)->orWhereNull('seen_at')->orWhere('seen_at', '<', now()->subHours(12)))->oldest('seen_at')->limit(15)->get();
        foreach ($open->concat($over)->concat($held) as $one) {
            if (microtime(true) > $stop) {
                return;
            }
            $one->touch();
            self::step($one);
        }
    }
}
