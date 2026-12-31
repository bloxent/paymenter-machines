<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Makers;

use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
use Paymenter\Extensions\Servers\BloxentMachines\Refused;

/** docs.hetzner.cloud, version 1. Names are unique in a project: that is what keeps a second machine from being made. */
class Hetzner extends Cloud
{
    protected const string BASE = 'https://api.hetzner.cloud/v1';

    private const string LABEL = 'bloxent-machine';

    protected function means(int $status, string $code): string
    {
        return match ($code) {
            'uniqueness_error' => 'exists',
            'resource_limit_exceeded' => 'limit',
            'resource_unavailable', 'placement_error' => 'full',
            'locked', 'conflict' => 'slow',
            'forbidden', 'maintenance' => 'setup',
            default => 'no',
        };
    }

    public function hello(): string
    {
        return count($this->types()).' kinds of servers can be ordered.';
    }

    public function can(string $what, Machine $machine): bool
    {
        return match ($what) {
            'password', 'chart', 'names', 'rules', 'rescue', 'discs', 'screen', 'drop' => true,
            'snapshots', 'copies' => (int) $machine->want($what, 0) > 0,
            default => false,
        };
    }

    private function remember(string $what, callable $do): array
    {
        return Cache::remember("bxmachines:hetzner:$what:".hash('sha256', $this->is('secret')), 600, $do);
    }

    private function types(): array
    {
        return $this->remember('types', fn (): array => collect($this->all('/server_types', 'server_types'))->keyBy('name')->all());
    }

    /** Where this kind can be ordered today. @return array<string, string> */
    private function places(string $type): array
    {
        return collect($this->types()[$type]['locations'] ?? [])->filter(fn (array $one): bool => ($one['available'] ?? false) && empty($one['deprecation']))->mapWithKeys(fn (array $one): array => [$one['name'] => $one['name']])->all();
    }

    public function fields(array $values): array
    {
        $sign = $this->remember('pricing', fn (): array => ['sign' => $this->send('get', '/pricing')['pricing']['currency'] ?? ''])['sign'];
        $types = collect($this->types())->filter(fn (array $one): bool => (bool) $this->places($one['name']))->map(fn (array $one): string => "{$one['name']}: {$one['cores']} cores, {$one['memory']} GB memory, {$one['disk']} GB disk, ".($one['architecture'] ?? '').', from '.self::euro(collect($one['prices'] ?? [])->min(fn (array $price): float => (float) $price['price_monthly']['net']), $sign).' a month')->all();

        return [
            self::kind('Kind of server') + ['options' => $types, 'description' => 'The prices are what you pay Hetzner, without tax. A server that is off costs the same until it is deleted.'],
            ['name' => 'place', 'type' => 'select', 'label' => 'Place', 'required' => true, 'options' => $this->places((string) ($values['type'] ?? ''))],
            ['name' => 'systems', 'type' => 'select', 'label' => 'Systems', 'required' => true, 'multiple' => true, 'database_type' => 'array', 'options' => $this->images((string) ($values['type'] ?? '')), 'description' => 'Your own snapshots of the project can be offered, too.'],
            ['name' => 'snapshots', 'type' => 'number', 'label' => 'Snapshots per machine', 'default' => 0, 'min_value' => 0, 'max_value' => 20, 'required' => true, 'description' => 'Hetzner bills each by its size. 0 turns them off.'],
            ['name' => 'copies', 'type' => 'number', 'label' => 'Daily copies', 'default' => 0, 'min_value' => 0, 'max_value' => 7, 'required' => true, 'description' => 'Hetzner keeps the last seven for 20 % more. 0 turns them off, any other number turns them on.'],
        ];
    }

    /** @return array<string, string> */
    private function images(string $type): array
    {
        $kind = $this->types()[$type]['architecture'] ?? 'x86';

        return $this->remember("images:$kind", function () use ($kind): array {
            $own = collect($this->all('/images', 'images', ['type' => 'snapshot', 'architecture' => $kind, 'status' => 'available']))->reject(fn (array $one): bool => isset($one['labels'][self::LABEL]));

            return collect($this->all('/images', 'images', ['type' => 'system', 'architecture' => $kind, 'status' => 'available']))->reject(fn (array $one): bool => ! empty($one['deprecation']))->concat($own)->mapWithKeys(fn (array $one): array => [(string) $one['id'] => (string) ($one['description'] ?: ($one['name'] ?? $one['id']))])->all();
        });
    }

    public function systems(array $product): array
    {
        $all = $this->images((string) ($product['type'] ?? ''));

        return collect((array) ($product['systems'] ?? []))->filter(fn ($id): bool => isset($all[$id]))->mapWithKeys(fn ($id): array => [(string) $id => $all[$id]])->all();
    }

    private static function path(Machine $machine, string $action = ''): string
    {
        return "/servers/{$machine->far_id}".($action ? "/actions/$action" : '');
    }

    private function there(Machine $machine): ?array
    {
        $is = $this->send('get', '/servers', ['name' => $machine->mark()])['servers'][0] ?? null;
        if ($is && ($is['labels'][self::LABEL] ?? '') !== $machine->mark()) {
            throw new Refused('foreign', "There is a server named {$machine->mark()} in the project that is not ours.");
        }

        return $is;
    }

    private function ours(Machine $machine): array
    {
        $is = $this->send('get', self::path($machine))['server'] ?? [];
        if (($is['labels'][self::LABEL] ?? '') !== $machine->mark()) {
            throw new Refused('foreign', "Server {$machine->far_id} does not carry our label {$machine->mark()}.");
        }

        return $is;
    }

    private function mine(Machine $machine, array $is): void
    {
        $net = $is['public_net'] ?? [];
        $six = $net['ipv6']['ip'] ?? null;
        $machine->update(['far_id' => (string) $is['id'], 'node' => $is['location']['name'] ?? $machine->want('place'), 'places' => array_values(array_filter([$net['ipv4']['ip'] ?? null, $six ? preg_replace('#::/64$#', '::1', $six) : null]))]);
    }

    private static function jobs(array $said): ?string
    {
        return implode(',', array_filter(array_map(fn (array $one): string => (string) ($one['id'] ?? ''), [$said['action'] ?? [], ...($said['next_actions'] ?? [])]))) ?: null;
    }

    private function act(Machine $machine, string $action, array $data = []): array
    {
        return $this->send('post', self::path($machine, $action), $data);
    }

    public function done(Machine $machine, string $job): ?string
    {
        foreach (explode(',', $job) as $one) {
            $is = $this->send('get', "/actions/$one")['action'] ?? [];
            if (($is['status'] ?? '') === 'error') {
                return (string) ($is['error']['message'] ?? 'It failed.');
            }
            if (($is['status'] ?? '') !== 'success') {
                return null;
            }
        }

        return '';
    }

    public function make(Machine $machine): bool
    {
        switch ($machine->at()) {
            case '':
            case 'create':
                if ($is = $this->there($machine)) {
                    // Made, but nobody told us. Its password was only in the answer that got lost.
                    $this->mine($machine, $is);
                    $machine->to('settle');

                    return false;
                }
                $machine->to('create');
                $machine->sent();
                try {
                    $said = $this->send('post', '/servers', ['name' => $machine->mark(), 'server_type' => $machine->want('type'), 'image' => $machine->want('system'), 'location' => $machine->want('place'), 'labels' => [self::LABEL => $machine->mark()], 'user_data' => $this->first($machine, false), 'start_after_create' => true]);
                } catch (Refused $e) {
                    if ($e->reason === 'exists') {
                        return false;
                    }
                    throw $e;
                }
                $machine->update(['word' => $said['root_password'] ?? null]);
                $this->mine($machine, $said['server']);
                $machine->to('settle', ['job' => self::jobs($said)]);

                return false;
            case 'settle':
                if (! $this->waited($machine, 'create')) {
                    return false;
                }
                $is = $this->ours($machine);
                if (($is['locked'] ?? false) || in_array($is['status'] ?? '', ['initializing', 'starting'], true)) {
                    return false;
                }
                $machine->to('copies', ['job' => (int) $machine->want('copies', 0) > 0 && ! ($is['backup_window'] ?? null) ? self::jobs($this->act($machine, 'enable_backup')) : null]);

                return false;
            case 'copies':
                if (! $this->waited($machine, 'settle')) {
                    return false;
                }
                if ($machine->word) {
                    return true;
                }
                [$word, $job] = $this->password($machine);
                $machine->update(['word' => $word]);
                $machine->to('last', ['job' => $job]);

                return false;
            case 'last':
                return $this->waited($machine, 'copies');

            case 'size':
                $is = $this->ours($machine);
                if (($is['server_type']['name'] ?? '') === $machine->want('type')) {
                    $machine->to('sized');
                } elseif ($this->rests($machine)) {
                    $more = ($this->types()[$machine->want('type')]['disk'] ?? 0) > ($is['primary_disk_size'] ?? 0);
                    $machine->to('sized', ['job' => self::jobs($this->act($machine, 'change_type', ['server_type' => $machine->want('type'), 'upgrade_disk' => $more]))]);
                }

                return false;
            case 'sized':
                if (! $this->waited($machine, 'size')) {
                    return false;
                }
                $on = $this->look($machine)['on'] ?? false;
                $machine->to('settle', ['job' => $on || $machine->held ? null : $this->power($machine, 'start')]);

                return false;

            case 'anew':
            case 'back':
                $this->ours($machine);
                $image = $machine->at() === 'back' ? $machine->want('copy') : $machine->want('system');
                $said = $this->act($machine, 'rebuild', ['image' => $image, 'user_data' => $this->first($machine, false)]);
                $machine->update(['word' => $said['root_password'] ?? null]);
                $machine->to('settle', ['job' => self::jobs($said)]);

                return false;
        }
        throw new Refused('no', "Nobody knows the step {$machine->at()}.");
    }

    public function wipe(Machine $machine): bool
    {
        switch ($machine->at()) {
            case '':
                $is = $this->there($machine);
                if (! $is) {
                    $sent = $machine->memo['was']['sent'] ?? null;
                    if ($sent && $sent > now()->timestamp - self::SILENCE) {
                        return false;
                    }
                    $machine->to('rest');

                    return false;
                }
                $machine->update(['far_id' => (string) $is['id']]);
                $this->ours($machine);
                $net = $is['public_net'] ?? [];
                // Written down first: addresses that stay behind go on costing money.
                $machine->update(['memo' => ['ips' => array_values(array_filter([$net['ipv4']['id'] ?? null, $net['ipv6']['id'] ?? null]))] + ($machine->memo ?? [])]);
                $said = $this->send('delete', self::path($machine));
                $machine->to('rest', ['job' => self::jobs($said)]);

                return false;
            case 'rest':
                if (! $this->waited($machine, '')) {
                    return false;
                }
                foreach ($this->all('/images', 'images', ['type' => 'snapshot', 'label_selector' => self::LABEL.'='.$machine->mark()]) as $one) {
                    $this->send('delete', "/images/{$one['id']}");
                }
                if ($wall = $this->wall($machine)) {
                    $this->send('delete', "/firewalls/{$wall['id']}");
                }
                foreach ($machine->memo['ips'] ?? [] as $id) {
                    try {
                        $ip = $this->send('get', "/primary_ips/$id")['primary_ip'] ?? [];
                        empty($ip['assignee_id']) && $this->send('delete', "/primary_ips/$id");
                    } catch (Refused $e) {
                        $e->reason === 'gone' || throw $e;
                    }
                }

                return true;
        }
        throw new Refused('no', "Nobody knows the step {$machine->at()}.");
    }

    public function look(Machine $machine): ?array
    {
        try {
            $is = $this->send('get', self::path($machine))['server'] ?? [];
        } catch (Refused $e) {
            return $e->reason === 'gone' ? null : throw $e;
        }
        $state = $is['status'] ?? 'unknown';

        return ['on' => match ($state) {
            'running' => true, 'off' => false, default => null
        }, 'busy' => ($is['locked'] ?? false) || ! in_array($state, ['running', 'off'], true), 'cpu' => null, 'memory' => null, 'memory_all' => null, 'since' => null, 'rescue' => (bool) ($is['rescue_enabled'] ?? false), 'disc' => isset($is['iso']['name']) ? (string) $is['iso']['name'] : null];
    }

    public function power(Machine $machine, string $what): ?string
    {
        $this->ours($machine);

        return self::jobs($this->act($machine, ['start' => 'poweron', 'shutdown' => 'shutdown', 'restart' => 'reboot', 'stop' => 'poweroff'][$what]));
    }

    public function password(Machine $machine): array
    {
        $this->ours($machine);
        $said = $this->act($machine, 'reset_password');

        return [(string) ($said['root_password'] ?? throw new Refused('no', 'No password came back.')), self::jobs($said)];
    }

    public function kept(Machine $machine, string $kind): array
    {
        $ask = $kind === 'snapshots' ? ['type' => 'snapshot', 'label_selector' => self::LABEL.'='.$machine->mark()] : ['type' => 'backup', 'bound_to' => $machine->far_id];

        return collect($this->all('/images', 'images', $ask))->filter(fn (array $one): bool => $kind === 'snapshots' ? ($one['labels'][self::LABEL] ?? '') === $machine->mark() : (string) ($one['bound_to'] ?? '') === $machine->far_id)
            ->map(fn (array $one): array => ['id' => (string) $one['id'], 'name' => (string) ($one['description'] ?? ''), 'at' => strtotime((string) ($one['created'] ?? '')) ?: null, 'size' => isset($one['image_size']) ? (float) $one['image_size'] * 1e9 : null])->sortByDesc('at')->values()->all();
    }

    public function keep(Machine $machine, string $kind, string $name): ?string
    {
        $this->ours($machine);

        return self::jobs($this->act($machine, 'create_image', ['type' => $kind === 'snapshots' ? 'snapshot' : 'backup', 'description' => $name ?: now()->format('Y-m-d H:i'), 'labels' => [self::LABEL => $machine->mark()]]));
    }

    public function back(Machine $machine, string $kind, string $id): ?string
    {
        throw new Refused('steps');
    }

    public function drop(Machine $machine, string $kind, string $id): ?string
    {
        $this->send('delete', "/images/$id");

        return null;
    }

    public function chart(Machine $machine, string $span): array
    {
        $back = ['hour' => 3600, 'day' => 86400, 'week' => 604800][$span];
        $said = $this->send('get', self::path($machine).'/metrics', ['type' => 'cpu,network', 'start' => gmdate('Y-m-d\TH:i:s\Z', time() - $back), 'end' => gmdate('Y-m-d\TH:i:s\Z'), 'step' => (int) ($back / 120)])['metrics']['time_series'] ?? [];
        $cores = max(1, (int) ($this->types()[$machine->want('type')]['cores'] ?? 1));
        $row = fn (string $key, float $by = 1): array => array_map(fn (array $one): array => [(int) $one[0], round((float) $one[1] / $by, 1)], $said[$key]['values'] ?? []);

        // A full core counts 100 there, so four of them 400.
        return array_filter(['cpu' => $row('cpu', $cores), 'in' => $row('network.0.bandwidth.in'), 'out' => $row('network.0.bandwidth.out')]);
    }

    private function wall(Machine $machine): ?array
    {
        $is = $this->send('get', '/firewalls', ['name' => $machine->mark()])['firewalls'][0] ?? null;

        return $is && ($is['labels'][self::LABEL] ?? '') === $machine->mark() ? $is : null;
    }

    public function rules(Machine $machine): ?string
    {
        $this->ours($machine);
        ['on' => $on, 'list' => $list] = $machine->doors();
        $all = ['0.0.0.0/0', '::/0'];
        // Open again means a wall with every door open. Taking it away would need two steps that can break in between.
        $rules = $on ? array_map(fn (array $one): array => ['direction' => 'in', 'protocol' => $one['proto'], 'source_ips' => $one['from'] ?: $all] + ($one['proto'] === 'icmp' ? [] : ['port' => $one['port']]) + ($one['note'] !== '' ? ['description' => $one['note']] : []), $list)
            : array_map(fn (string $one): array => ['direction' => 'in', 'protocol' => $one, 'source_ips' => $all] + (in_array($one, ['tcp', 'udp'], true) ? ['port' => '1-65535'] : []), ['tcp', 'udp', 'icmp', 'esp', 'gre']);
        $wall = $this->wall($machine);
        if (! $wall) {
            $said = $on ? $this->send('post', '/firewalls', ['name' => $machine->mark(), 'labels' => [self::LABEL => $machine->mark()], 'rules' => $rules, 'apply_to' => [['type' => 'server', 'server' => ['id' => (int) $machine->far_id]]]]) : [];

            return self::jobs(['next_actions' => $said['actions'] ?? []]);
        }
        $said = $this->send('post', "/firewalls/{$wall['id']}/actions/set_rules", ['rules' => $rules]);
        $there = collect($wall['applied_to'] ?? [])->contains(fn (array $one): bool => (string) ($one['server']['id'] ?? '') === $machine->far_id);
        $more = $there ? [] : $this->send('post', "/firewalls/{$wall['id']}/actions/apply_to_resources", ['apply_to' => [['type' => 'server', 'server' => ['id' => (int) $machine->far_id]]]]);

        return self::jobs(['next_actions' => [...($said['actions'] ?? []), ...($more['actions'] ?? [])]]);
    }

    public function rescue(Machine $machine, bool $on): array
    {
        $is = $this->ours($machine);
        $said = [];
        if ($on || ($is['rescue_enabled'] ?? false)) {
            $said = $this->act($machine, $on ? 'enable_rescue' : 'disable_rescue', $on ? ['type' => 'linux64'] : []);
            $this->soon($machine, self::jobs($said));
        }

        // A hard one: a system that needs repairs does not listen.
        return [$said['root_password'] ?? null, self::jobs($this->act($machine, ($is['status'] ?? '') === 'off' ? 'poweron' : 'reset'))];
    }

    public function discs(Machine $machine): array
    {
        $kind = $this->types()[$machine->want('type')]['architecture'] ?? 'x86';

        return $this->remember("isos:$kind", fn (): array => collect($this->all('/isos', 'isos', ['architecture' => $kind]))->filter(fn (array $one): bool => ($one['type'] ?? '') === 'public' && empty($one['deprecation']) && ! empty($one['name']))->mapWithKeys(fn (array $one): array => [(string) $one['name'] => (string) ($one['description'] ?: $one['name'])])->sort()->all());
    }

    public function disc(Machine $machine, ?string $id): ?string
    {
        $this->ours($machine);

        return self::jobs($id === null ? $this->act($machine, 'detach_iso') : $this->act($machine, 'attach_iso', ['iso' => $id]));
    }

    public function screen(Machine $machine): array
    {
        $this->ours($machine);
        $said = $this->act($machine, 'request_console');

        return ['url' => (string) ($said['wss_url'] ?? throw new Refused('no', 'No way to the screen came back.')), 'word' => (string) ($said['password'] ?? '')];
    }

    public function name(Machine $machine, string $address, string $name): ?string
    {
        $this->ours($machine);

        return self::jobs($this->act($machine, 'change_dns_ptr', ['ip' => $address, 'dns_ptr' => $name]));
    }
}
