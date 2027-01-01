<?php

namespace Paymenter\Extensions\Servers\BloxentMachines;

use App\Helpers\ExtensionHelper;
use App\Models\Extension;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;

/**
 * One place where machines are made. A machine is made in small steps: each is written into its memo before it is sent, so that
 * whatever breaks in between, the next look goes on from there and never makes a second machine.
 * Refused: it did not happen. Unsure: nobody knows.
 */
abstract class Maker
{
    public const array KINDS = [
        'proxmox' => ['Proxmox VE (your own nodes)', Makers\Proxmox::class],
        'virtfusion' => ['VirtFusion (your own nodes)', Makers\VirtFusion::class],
        'virtualizor' => ['Virtualizor (your own nodes)', Makers\Virtualizor::class],
        'hetzner' => ['Hetzner Cloud', Makers\Hetzner::class],
        'robot' => ['Hetzner Robot (whole servers)', Makers\Robot::class],
        'ovh' => ['OVHcloud VPS', Makers\Ovh::class],
        'digitalocean' => ['DigitalOcean', Makers\DigitalOcean::class],
        'linode' => ['Linode (Akamai Cloud)', Makers\Linode::class],
    ];

    /** Only for tests: a place that is pretended. */
    public static ?self $pretend = null;

    /** @param array<string, mixed> $set */
    final public function __construct(protected readonly array $set, public readonly int $account = 0) {}

    /** @param array<string, mixed>|null $set settings that are not saved yet */
    public static function of(?Extension $server, ?array $set = null): self
    {
        $set ??= ExtensionHelper::settingsToArray($server?->settings);
        $class = self::KINDS[$set['kind'] ?? ''][1] ?? throw new Refused('setup', 'Choose where the machines are made.');

        return self::$pretend ?? new $class($set, (int) $server?->id);
    }

    protected function is(string $key): string
    {
        return trim((string) ($this->set[$key] ?? ''));
    }

    /** Own nodes sign their certificates themselves. Looking away is not an option here. */
    protected function trust(): string|bool
    {
        $ca = $this->is('ca');
        if ($ca === '') {
            return true;
        }
        if (! str_contains($ca, 'BEGIN CERTIFICATE') || str_contains($ca, 'PRIVATE KEY') || ! openssl_x509_read($ca)) {
            throw new Refused('setup', 'This is not a certificate. Paste the certificate, never a key.');
        }
        $file = storage_path('framework/cache/bxmachines-'.hash('sha256', $ca).'.pem');
        if (! is_file($file)) {
            file_put_contents("$file.new", $ca."\n");
            rename("$file.new", $file);
        }

        return $file;
    }

    /** What works here: password, snapshots, copies, chart, names, rules, rescue, discs, screen, drop. */
    abstract public function can(string $what, Machine $machine): bool;

    /** Throws when nobody lets us in. */
    abstract public function hello(): string;

    /** The fields of a product. */
    abstract public function fields(array $values): array;

    /** @return array<string, string> the systems a customer may choose from */
    abstract public function systems(array $product): array;

    /** The next step of making, setting up again or changing the size. True when all is done. */
    abstract public function make(Machine $machine): bool;

    /** The next step of deleting. True when it is gone. */
    abstract public function wipe(Machine $machine): bool;

    /** @return ?array{on: ?bool, busy: bool, cpu: ?float, memory: ?int, memory_all: ?int, since: ?int} null when it is not there any longer */
    abstract public function look(Machine $machine): ?array;

    /** start, shutdown, restart or stop. Gives the job, or nothing when it is done at once. */
    abstract public function power(Machine $machine, string $what): ?string;

    /** Null while it runs, nothing when it went well, else the reason. */
    abstract public function done(Machine $machine, string $job): ?string;

    /** Is the job of this step over? When it failed, the next try begins at $back. */
    protected function waited(Machine $machine, string $back): bool
    {
        $job = $machine->memo['job'] ?? null;
        if (! $job) {
            return true;
        }
        $end = $this->done($machine, $job);
        if ($end === null) {
            return false;
        }
        if ($end !== '') {
            $machine->to($back);
            throw new Refused(preg_match('/space|not enough/i', $end) ? 'full' : 'no', $end);
        }

        return true;
    }

    /** A new password for the first user. @return array{0: string, 1: ?string} the password and the job */
    public function password(Machine $machine): array
    {
        throw new Refused('cannot');
    }

    /** @return list<array{id: string, name: string, at: ?int, size: ?float}> */
    public function kept(Machine $machine, string $kind): array
    {
        return [];
    }

    /** Keeps the state of now, as a snapshot or a copy. */
    public function keep(Machine $machine, string $kind, string $name): ?string
    {
        throw new Refused('cannot');
    }

    /** Back to a snapshot or a copy. */
    public function back(Machine $machine, string $kind, string $id): ?string
    {
        throw new Refused('cannot');
    }

    public function drop(Machine $machine, string $kind, string $id): ?string
    {
        throw new Refused('cannot');
    }

    /** @return array<string, list<array{0: int, 1: float}>> cpu in percent, memory in percent, in and out in bytes per second */
    public function chart(Machine $machine, string $span): array
    {
        return [];
    }

    /** The name an address answers with. */
    public function name(Machine $machine, string $address, string $name): ?string
    {
        throw new Refused('cannot');
    }

    /** How many of a kind a customer may have. */
    public function most(Machine $machine, string $kind): int
    {
        return (int) $machine->want($kind, 0);
    }

    /**
     * The doors of a machine as they stand in its row: only these are open, or nothing is closed.
     * Always the whole list, so that doing it twice does no harm.
     */
    public function rules(Machine $machine): ?string
    {
        throw new Refused('cannot');
    }

    /** Into the small system for repairs, or out of it. Restarts the machine. @return array{0: ?string, 1: ?string} the password for it and the job */
    public function rescue(Machine $machine, bool $on): array
    {
        throw new Refused('cannot');
    }

    /** @return array<string, string> discs that can be put in */
    public function discs(Machine $machine): array
    {
        return [];
    }

    /** Puts a disc in, or takes it out. It counts from the next restart. */
    public function disc(Machine $machine, ?string $id): ?string
    {
        throw new Refused('cannot');
    }

    /** The way to the screen, good for seconds. Straight from the browser, or with "door" through this shop. @return array{url: string, word: string, door?: array<string, mixed>} */
    public function screen(Machine $machine): array
    {
        throw new Refused('cannot');
    }

    /** Waits a moment for a job that something else has to follow at once. */
    protected function soon(Machine $machine, ?string $job, int $seconds = 12): void
    {
        for ($end = microtime(true) + $seconds; $job; usleep(700_000)) {
            $is = $this->done($machine, $job);
            if ($is === '') {
                return;
            }
            if ($is !== null) {
                throw new Refused('no', $is);
            }
            if (microtime(true) > $end) {
                throw new Refused('slow', 'It takes longer than usual.');
            }
        }
    }

    /** What a pause does beyond switching off. */
    public function hold(Machine $machine, bool $on): void {}
}
