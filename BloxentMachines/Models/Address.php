<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Models;

use App\Models\Server;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\BloxentMachines\Refused;

/** An address of your own that a machine on your own nodes gets. */
class Address extends Model
{
    public $timestamps = false;

    protected $table = 'ext_bxmachines_addresses';

    protected $guarded = ['id'];

    protected $casts = ['is_on' => 'boolean', 'rests_until' => 'datetime'];

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function six(): bool
    {
        return str_contains($this->address, ':');
    }

    /** One of version 4, and one of version 6 where there are any. The same ones when it asks again. */
    public static function take(Machine $machine): array
    {
        return DB::transaction(function () use ($machine): array {
            $mine = self::where('machine_id', $machine->id)->get();
            foreach ([4, 6] as $kind) {
                $has = self::where(['server_id' => $machine->server_id, 'version' => $kind]);
                if ($mine->contains('version', $kind) || ! (clone $has)->exists()) {
                    continue;
                }
                $one = $has->where('is_on', true)->whereNull('machine_id')->where(fn ($q) => $q->whereNull('rests_until')->orWhere('rests_until', '<', now()))->orderBy('id')->lockForUpdate()->first() ?? throw new Refused('addresses', "There is no address of version $kind left.");
                $one->update(['machine_id' => $machine->id, 'rests_until' => null]);
                $mine->push($one);
            }

            return $mine->all();
        });
    }

    /** An address rests a while, so that a new customer does not get what was meant for the old one. */
    public static function give(Machine $machine): void
    {
        self::where('machine_id', $machine->id)->update(['machine_id' => null, 'rests_until' => now()->addDays(3)]);
    }

    /**
     * "203.0.113.10-203.0.113.50/24", or single ones on their own lines.
     *
     * @return list<array{address: string, version: int, prefix: int}>
     */
    public static function read(string $typed): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', $typed, -1, PREG_SPLIT_NO_EMPTY) as $one) {
            if (! preg_match('#^([0-9a-f:.]+)(?:-([0-9a-f:.]+))?/(\d{1,3})$#i', $one, $is)) {
                throw new Refused('typed', "“{$one}” is not an address with its net, like 203.0.113.10/24.");
            }
            [$from, $to, $prefix] = [self::pack($is[1]), self::pack(($is[2] ?? '') ?: $is[1]), (int) $is[3]];
            if (! $from || ! $to || strlen($from) !== strlen($to) || $prefix < 8 || $prefix > strlen($from) * 8 || strcmp($from, $to) > 0) {
                throw new Refused('typed', "“{$one}” is not a range of addresses.");
            }
            for ($at = $from; strcmp($at, $to) <= 0; $at = self::next($at)) {
                $out[] = ['address' => inet_ntop($at), 'version' => strlen($at) === 4 ? 4 : 6, 'prefix' => $prefix];
                count($out) <= 4096 || throw new Refused('typed', 'At most 4096 addresses at once.');
                if ($at === $to) {
                    break;
                }
            }
        }

        return $out;
    }

    private static function pack(string $typed): ?string
    {
        return filter_var($typed, FILTER_VALIDATE_IP) ? inet_pton($typed) : null;
    }

    private static function next(string $at): string
    {
        for ($i = strlen($at) - 1; $i >= 0; $i--) {
            if ($at[$i] !== "\xff") {
                $at[$i] = chr(ord($at[$i]) + 1);

                return $at;
            }
            $at[$i] = "\0";
        }

        return $at;
    }
}
