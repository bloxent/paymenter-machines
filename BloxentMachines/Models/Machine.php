<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Models;

use App\Helpers\ExtensionHelper;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Paymenter\Extensions\Servers\BloxentMachines\Jobs\Step;
use Paymenter\Extensions\Servers\BloxentMachines\Maker;

/** One machine and the service it belongs to. */
class Machine extends Model
{
    public const string MAKING = 'making';

    public const string READY = 'ready';

    /** Set up again, or another size. */
    public const string CHANGING = 'changing';

    public const string STUCK = 'stuck';

    /** Over: switched off, and deleted when its days are over. */
    public const string ENDING = 'ending';

    public const string ENDED = 'ended';

    public const string GONE = 'gone';

    protected $table = 'ext_bxmachines_machines';

    protected $guarded = ['id'];

    protected $attributes = ['tries' => 0, 'held' => false];

    protected $casts = ['what' => 'array', 'memo' => 'array', 'places' => 'array', 'held' => 'boolean', 'word' => 'encrypted', 'next_word' => 'encrypted', 'made_at' => 'datetime', 'ends_at' => 'datetime', 'seen_at' => 'datetime', 'job_at' => 'datetime'];

    protected $hidden = ['word', 'next_word'];

    public static function of(Service $service): ?self
    {
        return self::where('service_id', $service->id)->latest('id')->first();
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    public function maker(): Maker
    {
        return Maker::of($this->server);
    }

    public function setting(string $key, mixed $else = null): mixed
    {
        $is = $this->server ? ExtensionHelper::settingsToArray($this->server->settings)[$key] ?? null : null;

        return $is === null || $is === '' ? $else : $is;
    }

    public function later(int $seconds = 5): void
    {
        Step::dispatch($this->id)->delay($seconds)->afterCommit();
    }

    /** Where the making stands. */
    public function at(): string
    {
        return $this->memo['at'] ?? '';
    }

    /** Written down before anything is sent. */
    public function to(string $at, array $more = []): void
    {
        $this->update(['memo' => ['at' => $at] + $more + array_diff_key($this->memo ?? [], ['sent' => 1, 'job' => 1])]);
    }

    public function sent(): void
    {
        $this->update(['memo' => ['sent' => now()->timestamp] + ($this->memo ?? [])]);
    }

    public function want(string $key, mixed $else = null): mixed
    {
        return $this->what[$key] ?? $else;
    }

    /** The name it has where it is made. Never that of the customer: this one is unique, and it is how it is found again. */
    public function mark(): string
    {
        return 'bx-'.Kept::shop().'-'.$this->id;
    }
}
