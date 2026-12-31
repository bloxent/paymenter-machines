<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Makers;

use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\BloxentMachines\Keeper;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
use Paymenter\Extensions\Servers\BloxentMachines\Refused;

/** docs.digitalocean.com, version 2. Names may come twice there, so every machine has a tag of its own that is looked for first. */
class DigitalOcean extends Cloud
{
    protected const string BASE = 'https://api.digitalocean.com/v2';

    protected function means(int $status, string $code): string
    {
        return match (true) {
            $status === 403 => 'setup',
            default => 'no',
        };
    }

    public function hello(): string
    {
        return count($this->sizes()).' sizes can be ordered.';
    }

    public function can(string $what, Machine $machine): bool
    {
        return in_array($what, ['rules', 'drop'], true) || ($what === 'snapshots' && (int) $machine->want('snapshots', 0) > 0);
    }

    private function remember(string $what, callable $do): array
    {
        return Cache::remember("bxmachines:do:$what:".hash('sha256', $this->is('secret')), 600, $do);
    }

    private function sizes(): array
    {
        return $this->remember('sizes', fn (): array => collect($this->all('/sizes', 'sizes', most: 200))->where('available', true)->keyBy('slug')->all());
    }

    public function fields(array $values): array
    {
        $size = $this->sizes()[$values['type'] ?? ''] ?? null;

        return [
            self::kind('Size') + ['options' => collect($this->sizes())->map(fn (array $one): string => "{$one['slug']}: {$one['vcpus']} cores, ".round($one['memory'] / 1024, 1)." GB memory, {$one['disk']} GB disk, ".self::euro($one['price_monthly'], 'USD').' a month')->all(), 'description' => 'The prices are what you pay DigitalOcean.'],
            ['name' => 'place', 'type' => 'select', 'label' => 'Place', 'required' => true, 'options' => $size ? array_combine($size['regions'], $size['regions']) : []],
            ['name' => 'systems', 'type' => 'select', 'label' => 'Systems', 'required' => true, 'multiple' => true, 'database_type' => 'array', 'options' => $this->images()],
            ['name' => 'snapshots', 'type' => 'number', 'label' => 'Snapshots per machine', 'default' => 0, 'min_value' => 0, 'max_value' => 20, 'required' => true, 'description' => 'DigitalOcean bills each by its size. 0 turns them off.'],
        ];
    }

    /** @return array<string, string> */
    private function images(): array
    {
        return $this->remember('images', fn (): array => collect($this->all('/images', 'images', ['type' => 'distribution'], 200))->where('status', 'available')->filter(fn (array $one): bool => ! empty($one['slug']))->mapWithKeys(fn (array $one): array => [$one['slug'] => trim(($one['distribution'] ?? '').' '.$one['name'])])->sort()->all());
    }

    public function systems(array $product): array
    {
        $all = $this->images();

        return collect((array) ($product['systems'] ?? []))->filter(fn ($id): bool => isset($all[$id]))->mapWithKeys(fn ($id): array => [$id => $all[$id]])->all();
    }

    private static function path(Machine $machine): string
    {
        return "/droplets/{$machine->far_id}";
    }

    private function there(Machine $machine): ?array
    {
        return collect($this->send('get', '/droplets', ['tag_name' => $machine->mark()])['droplets'] ?? [])->filter(fn (array $one): bool => in_array($machine->mark(), (array) ($one['tags'] ?? []), true))->sortBy('id')->first();
    }

    private function ours(Machine $machine): array
    {
        $is = $this->send('get', self::path($machine))['droplet'] ?? [];
        in_array($machine->mark(), (array) ($is['tags'] ?? []), true) || throw new Refused('foreign', "Droplet {$machine->far_id} does not carry our tag {$machine->mark()}.");

        return $is;
    }

    private function act(Machine $machine, string $type, array $data = []): ?string
    {
        return ((string) ($this->send('post', self::path($machine).'/actions', ['type' => $type] + $data)['action']['id'] ?? '')) ?: null;
    }

    public function done(Machine $machine, string $job): ?string
    {
        return match ($this->send('get', "/actions/$job")['action']['status'] ?? '') {
            'completed' => '', 'errored' => 'DigitalOcean says that it failed.', default => null,
        };
    }

    public function make(Machine $machine): bool
    {
        switch ($machine->at()) {
            case '':
                // Before anything is sent: DigitalOcean never tells a password.
                $machine->update(['word' => $machine->word ?? Keeper::word()]);
                $machine->to('create');

                return false;
            case 'create':
                if ($is = $this->there($machine)) {
                    $machine->update(['far_id' => (string) $is['id'], 'node' => $is['region']['slug'] ?? null]);
                    $machine->to('settle');

                    return false;
                }
                $sent = $machine->memo['sent'] ?? null;
                if ($sent && $sent > now()->timestamp - self::SILENCE) {
                    return false;
                }
                $machine->sent();
                try {
                    $said = $this->send('post', '/droplets', ['name' => $machine->want('host'), 'size' => $machine->want('type'), 'image' => $machine->want('system'), 'region' => $machine->want('place'), 'ipv6' => true, 'monitoring' => true, 'tags' => [$machine->mark()], 'user_data' => $this->first($machine, true)]);
                } catch (Refused $e) {
                    $machine->to('create');
                    throw $e;
                }
                $machine->update(['far_id' => (string) $said['droplet']['id'], 'node' => $machine->want('place')]);
                $machine->to('settle', ['job' => ((string) ($said['links']['actions'][0]['id'] ?? '')) ?: null]);

                return false;
            case 'settle':
                if (! $this->waited($machine, 'create')) {
                    return false;
                }
                $is = $this->ours($machine);
                $all = collect([...($is['networks']['v4'] ?? []), ...($is['networks']['v6'] ?? [])])->where('type', 'public')->pluck('ip_address')->filter()->values()->all();
                if (in_array($is['status'] ?? '', ['new', ''], true) || ($is['locked'] ?? false) || ! $all) {
                    return false;
                }
                $machine->update(['places' => $all]);

                return true;

            case 'size':
                $is = $this->ours($machine);
                if (($is['size_slug'] ?? '') === $machine->want('type')) {
                    $machine->to('sized');
                } elseif ($this->rests($machine)) {
                    $more = ($this->sizes()[$machine->want('type')]['disk'] ?? 0) > ($is['disk'] ?? 0);
                    $machine->to('sized', ['job' => $this->act($machine, 'resize', ['size' => $machine->want('type'), 'disk' => $more])]);
                }

                return false;
            case 'sized':
                if ($this->waited($machine, 'size')) {
                    $on = $this->look($machine)['on'] ?? false;
                    $machine->to('settle', ['job' => $on || $machine->held ? null : $this->power($machine, 'start')]);
                }

                return false;

            case 'anew':
                $this->ours($machine);
                $machine->to('settle', ['job' => $this->act($machine, 'rebuild', ['image' => $machine->want('system')])]);

                return false;
            case 'back':
                $this->ours($machine);
                $machine->to('settle', ['job' => $this->act($machine, 'restore', ['image' => (int) $machine->want('copy')])]);

                return false;
        }
        throw new Refused('no', "Nobody knows the step {$machine->at()}.");
    }

    public function wipe(Machine $machine): bool
    {
        $is = $this->there($machine);
        if (! $is) {
            $sent = $machine->memo['was']['sent'] ?? null;
            if ($sent && $sent >= now()->timestamp - self::SILENCE) {
                return false;
            }
            ($wall = $this->wall($machine)) && $this->send('delete', "/firewalls/{$wall['id']}");

            return true;
        }
        $machine->update(['far_id' => (string) $is['id']]);
        foreach ($this->all(self::path($machine).'/snapshots', 'snapshots') as $one) {
            $this->send('delete', "/snapshots/{$one['id']}");
        }
        $this->send('delete', self::path($machine));

        // The next look says whether it is really gone.
        return false;
    }

    public function look(Machine $machine): ?array
    {
        try {
            $is = $this->send('get', self::path($machine))['droplet'] ?? [];
        } catch (Refused $e) {
            return $e->reason === 'gone' ? null : throw $e;
        }

        return ['on' => match ($is['status'] ?? '') {
            'active' => true, 'off' => false, default => null
        }, 'busy' => ($is['locked'] ?? false) || ($is['status'] ?? '') === 'new', 'cpu' => null, 'memory' => null, 'memory_all' => null, 'since' => null];
    }

    public function power(Machine $machine, string $what): ?string
    {
        $this->ours($machine);

        return $this->act($machine, ['start' => 'power_on', 'shutdown' => 'shutdown', 'restart' => 'reboot', 'stop' => 'power_off'][$what]);
    }

    private function wall(Machine $machine): ?array
    {
        return $machine->rules === null ? null : collect($this->all('/firewalls', 'firewalls', most: 200))->firstWhere('name', $machine->mark());
    }

    public function rules(Machine $machine): ?string
    {
        $this->ours($machine);
        ['on' => $on, 'list' => $list] = $machine->doors();
        $wall = $this->wall($machine);
        if (! $on) {
            $wall && $this->send('delete', "/firewalls/{$wall['id']}");

            return null;
        }
        $all = ['addresses' => ['0.0.0.0/0', '::/0']];
        $body = ['name' => $machine->mark(), 'droplet_ids' => [(int) $machine->far_id], 'inbound_rules' => array_map(fn (array $one): array => ['protocol' => $one['proto'], 'ports' => $one['port'] ?? '0', 'sources' => $one['from'] ? ['addresses' => $one['from']] : $all], $list), 'outbound_rules' => array_map(fn (string $one): array => ['protocol' => $one, 'ports' => '0', 'destinations' => $all], ['tcp', 'udp', 'icmp'])];
        $wall ? $this->send('put', "/firewalls/{$wall['id']}", $body) : $this->send('post', '/firewalls', $body);

        return null;
    }

    public function kept(Machine $machine, string $kind): array
    {
        return collect($this->all(self::path($machine).'/snapshots', 'snapshots'))->map(fn (array $one): array => ['id' => (string) $one['id'], 'name' => (string) ($one['name'] ?? ''), 'at' => strtotime((string) ($one['created_at'] ?? '')) ?: null, 'size' => isset($one['size_gigabytes']) ? $one['size_gigabytes'] * 1e9 : null])->sortByDesc('at')->values()->all();
    }

    public function keep(Machine $machine, string $kind, string $name): ?string
    {
        $this->ours($machine);

        return $this->act($machine, 'snapshot', ['name' => $name ?: now()->format('Y-m-d H:i')]);
    }

    public function back(Machine $machine, string $kind, string $id): ?string
    {
        throw new Refused('steps');
    }

    public function drop(Machine $machine, string $kind, string $id): ?string
    {
        $this->send('delete', "/snapshots/$id");

        return null;
    }
}
