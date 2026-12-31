<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Livewire;

use App\Livewire\Component;
use App\Models\Service;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\BloxentMachines\Keeper;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
use Paymenter\Extensions\Servers\BloxentMachines\Refused;
use Paymenter\Extensions\Servers\BloxentMachines\Unsure;

/** The machine on the page of its service. The browser only talks to the shop and never learns where the machine is made. */
class Panel extends Component
{
    #[Locked]
    public int $id;

    public ?string $word = null;

    public string $system = '';

    public string $keys = '';

    public bool $sure = false;

    public string $label = '';

    public string $span = 'hour';

    public bool $charts = false;

    /** @var array<string, string> */
    public array $names = [];

    private ?Machine $machine = null;

    public function mount(Service $service): void
    {
        $this->id = $service->id;
        $this->row();
    }

    private function row(): Machine
    {
        if ($this->machine) {
            return $this->machine;
        }
        $service = Service::findOrFail($this->id);
        $this->authorize('view', $service);

        return $this->machine = Machine::of($service) ?? abort(404);
    }

    /** One that may be used now. */
    private function open(): Machine
    {
        $row = $this->row();
        abort_unless($row->state === Machine::READY && ! $row->held && $row->service->status === Service::STATUS_ACTIVE, 403);

        return $row;
    }

    /** @return ?array<string, mixed> null when nobody answers */
    #[Computed]
    public function now(): ?array
    {
        $row = $this->row();
        if ($row->state !== Machine::READY || $row->held) {
            return null;
        }
        try {
            $this->finish($row);

            return Cache::remember("bxmachines:{$row->id}:look", 5, fn (): array => $row->maker()->look($row) ?? throw new Refused('gone'));
        } catch (Refused|Unsure $e) {
            return null;
        }
    }

    /** Is the job of the last click over? */
    private function finish(Machine $row): void
    {
        if (! $row->job) {
            return;
        }
        $end = $row->maker()->done($row, $row->job);
        if ($end === null && $row->job_at?->timestamp > now()->timestamp - 7200) {
            return;
        }
        $good = $end === '';
        $row->update(['job' => null, 'doing' => null, 'job_at' => null, 'next_word' => null] + ($good && $row->next_word ? ['word' => $row->next_word] : []));
        Cache::forget("bxmachines:{$row->id}:look");
        Cache::forget("bxmachines:{$row->id}:snapshots");
        Cache::forget("bxmachines:{$row->id}:copies");
        if (! $good) {
            report(new Refused('no', "{$row->mark()}: ".($end ?? 'It takes too long.')));
            $this->notify(__('bxmachines::t.failed'), 'error');
        }
    }

    /** @return list<array{id: string, name: string, at: ?int, size: ?float}> */
    public function kept(string $kind): array
    {
        $row = $this->row();
        try {
            return Cache::remember("bxmachines:{$row->id}:$kind", 60, fn (): array => $row->maker()->kept($row, $kind));
        } catch (Refused|Unsure) {
            return [];
        }
    }

    /** @return array<string, string> */
    #[Computed]
    public function systems(): array
    {
        $row = $this->row();
        try {
            return $row->maker()->systems(\App\Helpers\ExtensionHelper::settingsToArray($row->service->product->settings));
        } catch (Refused|Unsure) {
            return [];
        }
    }

    /** @return array<string, list<array{0: int, 1: float}>> */
    #[Computed]
    public function lines(): array
    {
        $row = $this->row();
        $span = in_array($this->span, ['hour', 'day', 'week'], true) ? $this->span : 'hour';
        try {
            return $this->charts ? Cache::remember("bxmachines:{$row->id}:chart:$span", 60, fn (): array => $row->maker()->chart($row, $span)) : [];
        } catch (Refused|Unsure) {
            return [];
        }
    }

    public function press(string $what): void
    {
        if (in_array($what, ['start', 'restart', 'shutdown', 'stop'], true)) {
            // Only a hard stop may come before the job in front of it is over.
            $this->does($what, fn (Machine $row): ?string => $row->maker()->power($row, $what), $what === 'stop');
        }
    }

    public function reveal(): void
    {
        $this->word = $this->word === null ? (string) $this->open()->word : null;
    }

    public function renew(): void
    {
        $this->word = null;
        $this->may('password') && $this->does('password', function (Machine $row): ?string {
            [$word, $job] = $row->maker()->password($row);
            $row->update($job ? ['next_word' => $word] : ['word' => $word]);

            return $job;
        });
    }

    public function name(string $address): void
    {
        $name = strtolower(trim($this->names[self::key($address)] ?? '', " .\t"));
        if (! $this->may('names') || ! in_array($address, (array) $this->open()->places, true)) {
            return;
        }
        if (! preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $name)) {
            $this->notify(__('bxmachines::t.name_wrong'), 'error');

            return;
        }
        $this->does('name', fn (Machine $row): ?string => $row->maker()->name($row, $address, $name));
    }

    public function keep(string $kind): void
    {
        if (! in_array($kind, ['snapshots', 'copies'], true) || ! $this->may($kind)) {
            return;
        }
        $row = $this->open();
        $label = trim(preg_replace('/[^\p{L}\p{N} ._-]/u', '', mb_substr($this->label, 0, 60)));
        try {
            $has = count($row->maker()->kept($row, $kind));
        } catch (Refused|Unsure $e) {
            $this->sorry($e);

            return;
        }
        if ($has >= (int) $row->want($kind)) {
            $this->notify(__('bxmachines::t.full'), 'error');

            return;
        }
        $this->does('keep', fn (Machine $row): ?string => $row->maker()->keep($row, $kind, $label));
        $this->label = '';
    }

    public function drop(string $kind, string $id): void
    {
        $this->mine($kind, $id) && $this->does('drop', fn (Machine $row): ?string => $row->maker()->drop($row, $kind, $id));
    }

    public function back(string $kind, string $id): void
    {
        if (! $this->mine($kind, $id)) {
            return;
        }
        $this->does('back', function (Machine $row) use ($kind, $id): ?string {
            try {
                return $row->maker()->back($row, $kind, $id);
            } catch (Refused $e) {
                // More than one step: the keeper goes through them.
                $e->reason === 'steps' || throw $e;
                Keeper::back($row, $id);

                return null;
            }
        });
    }

    public function again(): void
    {
        $keys = Keeper::keys($this->keys);
        if (! $this->sure || ! array_key_exists($this->system, $this->systems)) {
            $this->notify(__('bxmachines::t.choose'), 'error');

            return;
        }
        if ($keys === null) {
            $this->notify(__('bxmachines::t.key_wrong'), 'error');

            return;
        }
        $this->does('anew', function (Machine $row) use ($keys): ?string {
            Keeper::anew($row, $this->system, $keys ?: null);

            return null;
        });
        $this->reset('sure', 'system', 'keys', 'word');
    }

    public function may(string $what): bool
    {
        $row = $this->row();
        try {
            return $row->maker()->can($what, $row);
        } catch (Refused) {
            return false;
        }
    }

    private function mine(string $kind, string $id): bool
    {
        $row = $this->open();
        if (! in_array($kind, ['snapshots', 'copies'], true) || ! $this->may($kind)) {
            return false;
        }
        try {
            return collect($row->maker()->kept($row, $kind))->contains('id', $id);
        } catch (Refused|Unsure $e) {
            $this->sorry($e);

            return false;
        }
    }

    private function does(string $what, callable $do, bool $over = false): void
    {
        $row = $this->open();
        if (! \RateLimiter::attempt("bxmachines:{$row->id}:$what", 6, fn (): bool => true, 60)) {
            $this->notify(__('bxmachines::t.slow'), 'error');

            return;
        }
        $lock = Cache::lock("bxmachines:{$row->id}:click", 60);
        if (! $lock->get()) {
            $this->notify(__('bxmachines::t.busy'), 'error');

            return;
        }
        try {
            $row->refresh();
            $this->finish($row);
            if ($row->job && ! $over) {
                $this->notify(__('bxmachines::t.busy'), 'error');

                return;
            }
            $job = $do($row);
            $row->refresh();
            $row->state === Machine::READY && $row->update(['job' => $job, 'doing' => $job ? $what : null, 'job_at' => $job ? now() : null]);
            $this->notify(__("bxmachines::t.did_$what"));
        } catch (Refused|Unsure $e) {
            $this->sorry($e);
        } finally {
            $lock->release();
            foreach (['look', 'snapshots', 'copies'] as $one) {
                Cache::forget("bxmachines:{$row->id}:$one");
            }
            unset($this->now);
        }
    }

    /** The customer reads plain words, the owner the cause in the log. */
    private function sorry(\Exception $e): void
    {
        $word = $e instanceof Refused ? match ($e->reason) {
            'busy', 'slow' => 'busy', 'agent' => 'agent', default => 'sorry'
        } : 'silent';
        $word === 'busy' || report($e);
        $this->notify(__("bxmachines::t.$word"), 'error');
    }

    public static function key(string $address): string
    {
        return strtr($address, '.:', '_-');
    }

    public function render()
    {
        return view('bxmachines::panel', ['row' => $this->row()->refresh()]);
    }
}
