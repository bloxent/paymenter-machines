<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Makers;

use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\BloxentMachines\Keeper;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
use Paymenter\Extensions\Servers\BloxentMachines\Refused;

/** techdocs.akamai.com/linode-api, version 4. Labels are unique in an account: that is what keeps a second machine from being made. */
class Linode extends Cloud
{
    protected const string BASE = 'https://api.linode.com/v4';

    protected function means(int $status, string $code): string
    {
        return 'no';
    }

    /** What it refuses only stands in words there. */
    protected function send(string $method, string $path, array $data = [], array $heads = []): array
    {
        try {
            return parent::send($method, $path, $data, $heads);
        } catch (Refused $e) {
            $said = $e->getMessage();
            $why = match (true) {
                $e->reason !== 'no' => $e->reason,
                (bool) preg_match('/label must be unique/i', $said) => 'exists',
                (bool) preg_match('/busy|in progress|already (booted|running|powered)/i', $said) => 'slow',
                (bool) preg_match('/limit|contact support|payment|past due|balance/i', $said) => 'limit',
                (bool) preg_match('/capacity|not available in this region/i', $said) => 'full',
                (bool) preg_match('/unauthorized|scope|permission/i', $said) => 'setup',
                default => 'no',
            };
            throw $why === $e->reason ? $e : new Refused($why, $said);
        }
    }

    /** Pages are counted another way here. */
    protected function all(string $path, string $key = 'data', array $ask = [], int $most = 100): array
    {
        $out = [];
        for ($page = 1; $page <= 20; $page++) {
            $said = $this->send('get', $path, $ask + ['page' => $page, 'page_size' => $most]);
            $out = [...$out, ...array_values((array) ($said['data'] ?? []))];
            if ($page >= (int) ($said['pages'] ?? 1)) {
                break;
            }
        }

        return $out;
    }

    public function hello(): string
    {
        $this->send('get', '/linode/instances', ['page_size' => 25]);

        return count($this->types()).' sizes can be ordered.';
    }

    public function can(string $what, Machine $machine): bool
    {
        return match ($what) {
            'password', 'chart', 'names', 'rules' => true,
            'copies' => (int) $machine->want('copies', 0) > 0,
            default => false,
        };
    }

    /** It keeps three by itself, and one that the customer makes: a new one takes the place of the last. */
    public function most(Machine $machine, string $kind): int
    {
        return $kind === 'copies' && $this->can('copies', $machine) ? 99 : 0;
    }

    private function remember(string $what, callable $do): array
    {
        return Cache::remember("bxmachines:linode:$what:".hash('sha256', $this->is('secret')), 600, $do);
    }

    private function types(): array
    {
        return $this->remember('types', fn (): array => collect($this->all('/linode/types'))->reject(fn (array $one): bool => in_array($one['class'] ?? '', ['gpu', 'accelerated'], true))->keyBy('id')->all());
    }

    private function regions(): array
    {
        return $this->remember('regions', fn (): array => collect($this->all('/regions'))->filter(fn (array $one): bool => ($one['status'] ?? '') === 'ok' && ($one['site_type'] ?? 'core') === 'core' && in_array('Linodes', (array) ($one['capabilities'] ?? []), true))->keyBy('id')->all());
    }

    private function images(): array
    {
        return $this->remember('images', fn (): array => collect($this->all('/images'))->filter(fn (array $one): bool => ($one['status'] ?? '') === 'available' && empty($one['deprecated']))->keyBy('id')->all());
    }

    public function fields(array $values): array
    {
        $place = (string) ($values['place'] ?? '');
        $price = fn (array $one): float => (float) (collect($one['region_prices'] ?? [])->firstWhere('id', $place)['monthly'] ?? $one['price']['monthly'] ?? 0);

        return [
            ['name' => 'place', 'type' => 'select', 'label' => 'Place', 'required' => true, 'live' => true, 'options' => array_map(fn (array $one): string => $one['label'], $this->regions())],
            self::kind('Size') + ['options' => collect($this->types())->map(fn (array $one): string => "{$one['label']}: {$one['vcpus']} cores, ".round($one['memory'] / 1024, 1).' GB memory, '.round($one['disk'] / 1024).' GB disk, '.self::euro($price($one), 'USD').' a month')->all(), 'description' => 'The prices are what you pay Linode, some places cost more. A machine that is off costs the same until it is deleted.'],
            ['name' => 'systems', 'type' => 'select', 'label' => 'Systems', 'required' => true, 'multiple' => true, 'database_type' => 'array', 'options' => array_map(fn (array $one): string => $one['label'], $this->images()), 'description' => 'Your own images can be offered, too.'],
            ['name' => 'copies', 'type' => 'select', 'label' => 'Copies', 'default' => '0', 'required' => true, 'options' => ['0' => 'Off', '1' => 'On'], 'description' => 'Linode keeps one of every day, of last week and of the week before, and one the customer makes. It costs extra there.'],
        ];
    }

    public function systems(array $product): array
    {
        $all = $this->images();

        return collect((array) ($product['systems'] ?? []))->filter(fn ($id): bool => isset($all[$id]))->mapWithKeys(fn ($id): array => [$id => $all[$id]['label']])->all();
    }

    private static function path(Machine $machine, string $rest = ''): string
    {
        return "/linode/instances/{$machine->far_id}$rest";
    }

    private function there(Machine $machine): ?array
    {
        $is = $this->send('get', '/linode/instances', [], ['X-Filter' => json_encode(['label' => $machine->mark()])])['data'][0] ?? null;
        if (! $is || $is['label'] !== $machine->mark()) {
            return null;
        }
        in_array($machine->mark(), (array) ($is['tags'] ?? []), true) || throw new Refused('foreign', "There is a machine named {$machine->mark()} in the account that is not ours.");

        return $is;
    }

    private function ours(Machine $machine): array
    {
        $is = $this->send('get', self::path($machine));
        in_array($machine->mark(), (array) ($is['tags'] ?? []), true) || throw new Refused('foreign', "Machine {$machine->far_id} does not carry our mark {$machine->mark()}.");

        return $is;
    }

    /** No job comes back from there, only an entry in a diary. So the job is: this entry, for this machine, not older than now. */
    private function act(Machine $machine, string $rest, string $entry, array $data = []): string
    {
        $at = time();
        $this->send('post', self::path($machine, $rest), $data);

        return "$entry:{$machine->far_id}:$at";
    }

    public function done(Machine $machine, string $job): ?string
    {
        [$entry, $id, $at] = explode(':', $job) + ['', '', 0];
        $all = $this->send('get', '/account/events', ['page_size' => 50], ['X-Filter' => json_encode(['action' => $entry, '+order_by' => 'created', '+order' => 'desc'])])['data'] ?? [];
        // Their clock and ours are never quite the same.
        $is = collect($all)->first(fn (array $one): bool => (string) ($one['entity']['id'] ?? '') === $id && ($one['entity']['type'] ?? '') === 'linode' && strtotime(($one['created'] ?? '').' UTC') >= (int) $at - 20);

        return match ($is['status'] ?? '') {
            'finished', 'notification' => '',
            'failed' => (string) ($is['message'] ?? '') ?: 'It failed.',
            '' => time() - (int) $at > 600 ? 'Nothing happened there for ten minutes.' : null,
            default => null,
        };
    }

    /** Its name and keys at the first start, where place and system can do that. */
    private function told(Machine $machine): array
    {
        $can = in_array('Metadata', (array) ($this->regions()[$machine->want('place')]['capabilities'] ?? []), true) && in_array('cloud-init', (array) ($this->images()[$machine->want('system')]['capabilities'] ?? []), true);

        return $can ? ['metadata' => ['user_data' => base64_encode($this->first($machine, false))]] : [];
    }

    private function system(Machine $machine): array
    {
        return ['image' => $machine->want('system'), 'root_pass' => $machine->word, 'booted' => true] + (($keys = (array) $machine->want('keys')) ? ['authorized_keys' => $keys] : []) + $this->told($machine);
    }

    private function mine(Machine $machine, array $is): void
    {
        $six = strtok((string) ($is['ipv6'] ?? ''), '/');
        $machine->update(['far_id' => (string) $is['id'], 'node' => $is['region'] ?? $machine->want('place'), 'places' => array_values(array_filter([...collect($is['ipv4'] ?? [])->reject(fn (string $one): bool => str_starts_with($one, '192.168.'))->all(), $six ?: null]))]);
    }

    public function make(Machine $machine): bool
    {
        switch ($machine->at()) {
            case '':
                $machine->update(['word' => $machine->word ?? Keeper::word()]);
                $machine->to('create');

                return false;
            case 'create':
                if ($is = $this->there($machine)) {
                    $this->mine($machine, $is);
                    $machine->to('settle');

                    return false;
                }
                $machine->sent();
                try {
                    $is = $this->send('post', '/linode/instances', ['label' => $machine->mark(), 'tags' => [$machine->mark()], 'type' => $machine->want('type'), 'region' => $machine->want('place'), 'backups_enabled' => (int) $machine->want('copies', 0) > 0, 'interface_generation' => 'legacy_config'] + $this->system($machine));
                } catch (Refused $e) {
                    if ($e->reason === 'exists') {
                        return false;
                    }
                    throw $e;
                }
                $this->mine($machine, $is);
                $machine->to('settle');

                return false;
            case 'settle':
                if (! $this->waited($machine, 'settle')) {
                    return false;
                }
                $is = $this->ours($machine);
                if (! in_array($is['status'] ?? '', ['running', 'offline', 'stopped'], true)) {
                    return false;
                }
                $this->mine($machine, $is);
                if ((int) $machine->want('copies', 0) > 0 && ! ($is['backups']['enabled'] ?? false)) {
                    $this->send('post', self::path($machine, '/backups/enable'));
                }
                if ($is['status'] === 'running' || $machine->held) {
                    return true;
                }
                $machine->to('settle', ['job' => $this->power($machine, 'start')]);

                return false;

            case 'size':
                $is = $this->ours($machine);
                if (($is['type'] ?? '') === $machine->want('type')) {
                    $machine->to('settle');
                } elseif ($this->rests($machine)) {
                    $machine->to('sized', ['job' => $this->act($machine, '/resize', 'linode_resize', ['type' => $machine->want('type'), 'allow_auto_disk_resize' => true, 'migration_type' => 'cold'])]);
                }

                return false;
            case 'sized':
                $this->waited($machine, 'size') && $machine->to('settle');

                return false;

                // Only one that is off takes a new password.
            case 'word':
                if ($this->rests($machine)) {
                    $word = Keeper::word();
                    $machine->update(['next_word' => $word]);
                    $machine->to('worded', ['job' => $this->act($machine, '/password', 'password_reset', ['root_pass' => $word])]);
                }

                return false;
            case 'worded':
                if ($this->waited($machine, 'word')) {
                    $machine->update(['word' => $machine->next_word ?? $machine->word, 'next_word' => null]);
                    $machine->to('settle');
                }

                return false;

            case 'anew':
                $this->ours($machine);
                $machine->update(['word' => Keeper::word()]);
                $machine->to('newly', ['job' => $this->act($machine, '/rebuild', 'linode_rebuild', $this->system($machine))]);

                return false;
            case 'newly':
                $this->waited($machine, 'anew') && $machine->to('settle');

                return false;
            case 'back':
                if ($this->rests($machine)) {
                    $machine->to('been', ['job' => $this->act($machine, '/backups/'.(int) $machine->want('copy').'/restore', 'backups_restore', ['linode_id' => (int) $machine->far_id, 'overwrite' => true])]);
                }

                return false;
            case 'been':
                $this->waited($machine, 'back') && $machine->to('settle');

                return false;
        }
        throw new Refused('no', "Nobody knows the step {$machine->at()}.");
    }

    public function wipe(Machine $machine): bool
    {
        $is = $this->there($machine);
        if ($is) {
            $machine->update(['far_id' => (string) $is['id']]);
            $this->send('delete', self::path($machine));

            // The next look says whether it is really gone.
            return false;
        }
        $sent = $machine->memo['was']['sent'] ?? null;
        if ($sent && $sent > now()->timestamp - self::SILENCE) {
            return false;
        }
        if ($wall = $this->wall($machine)) {
            $this->send('delete', "/networking/firewalls/{$wall['id']}");
        }

        return true;
    }

    public function look(Machine $machine): ?array
    {
        try {
            $is = $this->send('get', self::path($machine));
        } catch (Refused $e) {
            return $e->reason === 'gone' ? null : throw $e;
        }
        $state = $is['status'] ?? '';

        return ['on' => match ($state) {
            'running' => true, 'offline', 'stopped' => false, default => null
        }, 'busy' => ! in_array($state, ['running', 'offline', 'stopped'], true), 'cpu' => null, 'memory' => null, 'memory_all' => null, 'since' => null];
    }

    /** There is no hard way there: after a while it is switched off by itself when it does not listen. */
    public function power(Machine $machine, string $what): ?string
    {
        $this->ours($machine);
        [$rest, $entry] = ['start' => ['/boot', 'linode_boot'], 'restart' => ['/reboot', 'linode_reboot']][$what] ?? ['/shutdown', 'linode_shutdown'];

        return $this->act($machine, $rest, $entry);
    }

    public function password(Machine $machine): array
    {
        throw new Refused('steps');
    }

    public function kept(Machine $machine, string $kind): array
    {
        $said = $this->send('get', self::path($machine, '/backups'));

        return collect([...($said['automatic'] ?? []), $said['snapshot']['in_progress'] ?? null, $said['snapshot']['current'] ?? null])->filter(fn ($one): bool => is_array($one) && ! empty($one['id']))->unique('id')
            ->map(fn (array $one): array => ['id' => (string) $one['id'], 'name' => (string) ($one['label'] ?? ''), 'at' => strtotime(($one['created'] ?? '').' UTC') ?: null, 'size' => collect($one['disks'] ?? [])->sum('size') * 1048576.0 ?: null])->sortByDesc('at')->values()->all();
    }

    public function keep(Machine $machine, string $kind, string $name): ?string
    {
        $this->ours($machine);

        return $this->act($machine, '/backups', 'linode_snapshot', ['label' => $name ?: now()->format('Y-m-d H:i')]);
    }

    public function back(Machine $machine, string $kind, string $id): ?string
    {
        throw new Refused('steps');
    }

    /** Only the last day is kept there. */
    public function chart(Machine $machine, string $span): array
    {
        $said = $this->send('get', self::path($machine, '/stats'))['data'] ?? [];
        $from = time() - ['hour' => 3600, 'day' => 86400, 'week' => 86400][$span];
        $row = fn (array $all, float $by = 1): array => array_values(array_filter(array_map(fn (array $one): array => [(int) ($one[0] / 1000), round((float) $one[1] / $by, 1)], $all), fn (array $one): bool => $one[0] >= $from));
        $cores = max(1, (int) ($this->types()[$machine->want('type')]['vcpus'] ?? 1));

        // A full core counts 100 there, and the network is counted in bits.
        return array_filter(['cpu' => $row($said['cpu'] ?? [], $cores), 'in' => $row($said['netv4']['in'] ?? [], 8), 'out' => $row($said['netv4']['out'] ?? [], 8)]);
    }

    private function wall(Machine $machine): ?array
    {
        $is = $this->send('get', '/networking/firewalls', [], ['X-Filter' => json_encode(['label' => $machine->mark()])])['data'][0] ?? null;

        return $is && $is['label'] === $machine->mark() ? $is : null;
    }

    public function rules(Machine $machine): ?string
    {
        $this->ours($machine);
        ['on' => $on, 'list' => $list] = $machine->doors();
        $in = [];
        foreach ($on ? $list : [] as $at => $one) {
            $from = $one['from'] ?: ['0.0.0.0/0', '::/0'];
            $six = array_values(array_filter($from, fn (string $ip): bool => str_contains($ip, ':')));
            $in[] = ['label' => 'door-'.($at + 1), 'action' => 'ACCEPT', 'protocol' => strtoupper($one['proto']), 'addresses' => array_filter(['ipv4' => array_values(array_diff($from, $six)), 'ipv6' => $six])] + ($one['proto'] === 'icmp' ? [] : ['ports' => $one['port']]);
        }
        $rules = ['inbound' => $in, 'inbound_policy' => $on ? 'DROP' : 'ACCEPT', 'outbound' => [], 'outbound_policy' => 'ACCEPT'];
        if ($wall = $this->wall($machine)) {
            $this->send('put', "/networking/firewalls/{$wall['id']}/rules", $rules);
        } elseif ($on) {
            $this->send('post', '/networking/firewalls', ['label' => $machine->mark(), 'rules' => $rules, 'devices' => ['linodes' => [(int) $machine->far_id]]]);
        }

        return null;
    }

    public function name(Machine $machine, string $address, string $name): ?string
    {
        $this->ours($machine);
        $this->send('put', "/networking/ips/$address", ['rdns' => $name]);

        return null;
    }
}
