<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Makers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Paymenter\Extensions\Servers\BloxentMachines\Keeper;
use Paymenter\Extensions\Servers\BloxentMachines\Maker;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Address;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
use Paymenter\Extensions\Servers\BloxentMachines\Refused;
use Paymenter\Extensions\Servers\BloxentMachines\Unsure;

/** Your own nodes. pve.proxmox.com/pve-docs/api-viewer, versions 8 and 9 */
class Proxmox extends Maker
{
    /** So long a clone that nobody answered to may still turn up. */
    private const int SILENCE = 300;

    private ?array $guests = null;

    private function send(string $method, string $path, array $data = []): mixed
    {
        $base = rtrim($this->is('url'), '/');
        if (! preg_match('#^https://[a-z0-9.\[\]:-]+$#i', $base)) {
            throw new Refused('setup', 'The address has to begin with https://, like https://pve.example.com:8006.');
        }
        try {
            $answer = Http::asForm()->acceptJson()->withHeaders(['Authorization' => "PVEAPIToken={$this->is('user')}={$this->is('secret')}"])->withOptions(['verify' => $this->trust()])->withoutRedirecting()->connectTimeout(8)->timeout(40)->$method("$base/api2/json$path", $data);
        } catch (ConnectionException $e) {
            throw str_contains($e->getMessage(), 'cURL error 60') ? new Refused('setup', 'The certificate of the node is not known. Paste the file pve-root-ca.pem of your cluster into the settings.') : new Unsure('The node did not answer.');
        }
        if ($answer->successful()) {
            return $answer->json('data');
        }
        $errors = collect((array) $answer->json('errors'))->map(fn ($text, $field) => is_string($field) ? "$field: ".trim((string) $text) : trim((string) $text))->implode(', ');
        $said = trim((string) ($errors ?: ($answer->json('message') ?: $answer->reason())));
        throw match (true) {
            $answer->status() === 401 => new Refused('setup', 'The node does not accept the token.'),
            $answer->status() === 403 => new Refused('setup', "The token may not do this: $said"),
            $answer->status() > 500 || ($answer->status() === 500 && in_array($said, ['', 'Internal Server Error'], true)) => new Unsure("The node answered with {$answer->status()}. $said"),
            (bool) preg_match('/already (in use|exists)|config file already/i', $said) => new Refused('exists', $said),
            (bool) preg_match('/does not exist|no such (vm|ct|container)/i', $said) => new Refused('gone', $said),
            (bool) preg_match("/is locked|can't lock|got (lock )?(request )?timeout/i", $said) => new Refused('slow', $said),
            (bool) preg_match('/agent is not (running|configured)|no qemu guest agent/i', $said) => new Refused('agent', $said),
            (bool) preg_match('/not enough|no space|out of space/i', $said) => new Refused('full', $said),
            default => new Refused('no', $said),
        };
    }

    /** The certificates of a cluster are signed by the cluster itself. Looking away is not an option here. */
    private function trust(): string|bool
    {
        $ca = $this->is('ca');
        if ($ca === '') {
            return true;
        }
        if (! str_contains($ca, 'BEGIN CERTIFICATE') || str_contains($ca, 'PRIVATE KEY') || ! openssl_x509_read($ca)) {
            throw new Refused('setup', 'This is not a certificate. Paste the file /etc/pve/pve-root-ca.pem, never a key.');
        }
        $file = storage_path('framework/cache/bxmachines-'.hash('sha256', $ca).'.pem');
        if (! is_file($file)) {
            file_put_contents("$file.new", $ca."\n");
            rename("$file.new", $file);
        }

        return $file;
    }

    public function hello(): string
    {
        $version = $this->send('get', '/version')['version'] ?? '?';
        if ((int) $version < 8) {
            throw new Refused('setup', "This is Proxmox $version. Version 8 or newer is needed.");
        }
        count((array) $this->send('get', '/access/permissions')) || throw new Refused('setup', 'The token opens, but it has no rights yet. With "privilege separation" the token needs them itself, not only its user.');

        return "Proxmox $version lets us in.";
    }

    public function can(string $what, Machine $machine): bool
    {
        return match ($what) {
            'password' => $machine->want('virtual', 'vm') === 'vm',
            'snapshots' => (int) $machine->want('snapshots', 0) > 0,
            'copies' => (int) $machine->want('copies', 0) > 0 && $machine->want('copystore') !== null,
            'chart', 'rules', 'screen', 'drop' => true,
            'discs' => $machine->want('virtual', 'vm') === 'vm' && $machine->want('discstore') !== null,
            'rescue' => $machine->want('virtual', 'vm') === 'vm' && $machine->want('repair') !== null,
            default => false,
        };
    }

    private function guests(): array
    {
        return $this->guests ??= (array) $this->send('get', '/cluster/resources', ['type' => 'vm']);
    }

    /** @return array<string, int> nodes that are there, and how much memory is left on them */
    private function nodes(): array
    {
        return collect((array) $this->send('get', '/nodes'))->where('status', 'online')->mapWithKeys(fn (array $one): array => [$one['node'] => (int) ($one['maxmem'] ?? 0) - (int) ($one['mem'] ?? 0)])->sortDesc()->all();
    }

    /** @return array<string, array<string, string>> systems, and on which node each lies as what */
    private function all_systems(string $virtual): array
    {
        return Cache::remember("bxmachines:pve:{$this->account}:$virtual:".hash('sha256', $this->is('url').$this->is('user')), 120, function () use ($virtual): array {
            $out = [];
            if ($virtual === 'vm') {
                foreach ($this->guests() as $one) {
                    if (($one['type'] ?? '') === 'qemu' && ($one['template'] ?? 0)) {
                        $out[(string) ($one['name'] ?? $one['vmid'])][$one['node']] = (string) $one['vmid'];
                    }
                }

                return $out;
            }
            foreach (array_keys($this->nodes()) as $node) {
                foreach ((array) $this->send('get', "/nodes/$node/storage", ['content' => 'vztmpl', 'enabled' => 1]) as $store) {
                    foreach (($store['active'] ?? 1) ? (array) $this->send('get', "/nodes/$node/storage/{$store['storage']}/content", ['content' => 'vztmpl']) : [] as $file) {
                        $out[basename((string) $file['volid'])][$node] ??= (string) $file['volid'];
                    }
                }
            }

            return $out;
        });
    }

    public static function pretty(string $name): string
    {
        $name = preg_replace('/(-(standard|default|cloud))?(_.*)?\.tar\.\w+$|[-_](template|tpl)$/i', '', $name);

        return ucwords(trim(preg_replace('/[-_]+/', ' ', $name)));
    }

    public function fields(array $values): array
    {
        $virtual = ($values['virtual'] ?? 'vm') === 'ct' ? 'ct' : 'vm';
        $stores = [];
        $bridges = [];
        $copies = [];
        $discs = [];
        foreach (array_slice(array_keys($this->nodes()), 0, 8) as $node) {
            foreach ((array) $this->send('get', "/nodes/$node/storage", ['enabled' => 1]) as $one) {
                $holds = explode(',', (string) ($one['content'] ?? ''));
                in_array($virtual === 'vm' ? 'images' : 'rootdir', $holds, true) && $stores[$one['storage']] = $one['storage'];
                in_array('backup', $holds, true) && $copies[$one['storage']] = $one['storage'];
                $virtual === 'vm' && in_array('iso', $holds, true) && $discs[$one['storage']] = $one['storage'];
            }
            foreach ((array) rescue(fn () => $this->send('get', "/nodes/$node/network", ['type' => 'any_bridge']), [], false) as $one) {
                $bridges[$one['iface']] = $one['iface'];
            }
        }
        $systems = array_map(self::pretty(...), array_combine($keys = array_map(strval(...), array_keys($this->all_systems($virtual))), $keys));
        $number = fn (string $name, string $label, int $default, int $min, int $max, string $help = ''): array => ['name' => $name, 'type' => 'number', 'label' => $label, 'default' => $default, 'min_value' => $min, 'max_value' => $max, 'required' => true, 'description' => $help];

        return [
            ['name' => 'virtual', 'type' => 'select', 'label' => 'What you sell', 'default' => 'vm', 'required' => true, 'live' => true, 'options' => ['vm' => 'Virtual machine (KVM)', 'ct' => 'Container (LXC)']],
            ['name' => 'systems', 'type' => 'select', 'label' => 'Systems', 'required' => true, 'multiple' => true, 'database_type' => 'array', 'options' => $systems, 'description' => $virtual === 'vm' ? 'Your templates with a cloud-init drive. The same name on several nodes counts as one system: then the node with the most free memory is taken.' : 'The templates for containers on your storages. The node with the most free memory that has it is taken.'],
            $number('cores', 'Cores', 2, 1, 512), $number('memory', 'Memory in MB', 2048, 128, 4194304), $number('disk', 'Disk in GB', 20, 1, 131072, 'Never smaller than the disk of the template.'),
            $number('rate', 'Network in Mbit/s', 0, 0, 100000, '0 is without a limit.'),
            ['name' => 'store', 'type' => 'select', 'label' => 'Storage', 'required' => true, 'options' => $stores],
            ['name' => 'bridge', 'type' => $bridges ? 'select' : 'text', 'label' => 'Bridge', 'required' => true, 'default' => 'vmbr0', 'options' => $bridges],
            ['name' => 'vlan', 'type' => 'number', 'label' => 'VLAN', 'required' => false, 'min_value' => 1, 'max_value' => 4094],
            ['name' => 'pool', 'type' => 'text', 'label' => 'Pool', 'required' => false, 'description' => 'With a pool the token needs rights only there.'],
            ['name' => 'nameserver', 'type' => 'text', 'label' => 'Name servers', 'required' => false, 'placeholder' => '9.9.9.9 2620:fe::fe'],
            $number('snapshots', 'Snapshots per machine', 2, 0, 50, 'The storage has to be able to do it. 0 turns them off.'),
            $number('copies', 'Copies per machine', 0, 0, 50, '0 turns them off.'),
            ...($virtual === 'vm' ? [
                ['name' => 'discstore', 'type' => 'select', 'label' => 'Storage with discs (ISO)', 'required' => false, 'options' => $discs, 'description' => 'What lies there can be put in by customers. Best a storage of its own, on every node. Empty: no discs.'],
                ['name' => 'repair', 'type' => 'text', 'label' => 'Disc for repairs', 'required' => false, 'placeholder' => 'local:iso/systemrescue-11.iso', 'validation' => 'nullable|regex:#^[\w.-]+:iso/[\w.+() -]+$#', 'description' => 'A small system for repairs, as storage:iso/file. The button "Repair" puts it in and restarts the machine from it.'],
            ] : []),
            ['name' => 'copystore', 'type' => 'select', 'label' => 'Storage for copies', 'required' => false, 'options' => $copies, 'description' => 'The last copy before a machine is deleted goes here, too.'],
        ];
    }

    public function systems(array $product): array
    {
        $virtual = ($product['virtual'] ?? 'vm') === 'ct' ? 'ct' : 'vm';
        $all = $this->all_systems($virtual);

        return collect((array) ($product['systems'] ?? []))->filter(fn ($one): bool => isset($all[$one]))->mapWithKeys(fn ($one): array => [$one => self::pretty($one)])->all();
    }

    private static function ct(Machine $machine): bool
    {
        return $machine->want('virtual', 'vm') === 'ct';
    }

    private static function path(Machine $machine, string $rest = ''): string
    {
        return "/nodes/{$machine->node}/".(self::ct($machine) ? 'lxc' : 'qemu')."/{$machine->far_id}$rest";
    }

    private function found(Machine $machine): ?array
    {
        $this->guests = null;

        return collect($this->guests())->first(fn (array $one): bool => (string) $one['vmid'] === (string) $machine->far_id);
    }

    /** Numbers are used again. Before anything is changed or deleted, the machine has to carry our mark. */
    private function ours(Machine $machine): array
    {
        $its = (array) $this->send('get', self::path($machine, '/config'));
        if (! preg_match('/(^|\s)'.preg_quote($machine->mark(), '/').'(\s|$)/', rawurldecode((string) ($its['description'] ?? '')))) {
            throw new Refused('foreign', "Machine {$machine->far_id} on {$machine->node} is not ours: its notes do not say {$machine->mark()}.");
        }

        return $its;
    }

    public function done(Machine $machine, string $job): ?string
    {
        $node = explode(':', $job)[1] ?? '';
        $is = (array) $this->send('get', "/nodes/$node/tasks/".rawurlencode($job).'/status');
        if (($is['status'] ?? '') !== 'stopped') {
            return null;
        }
        $end = (string) ($is['exitstatus'] ?? 'unknown');

        return $end === 'OK' || preg_match('/^WARNINGS: \d+$/', $end) ? '' : mb_substr($end, 0, 250);
    }

    public function make(Machine $machine): bool
    {
        switch ($machine->at()) {
            case '':
                $addresses = Address::take($machine);
                $machine->update(['word' => $machine->word ?? Keeper::word(), 'places' => array_map(fn (Address $one): string => $one->address, $addresses)]);
                $this->choose($machine);
                $machine->to('id');

                return false;
            case 'id':
                $this->number($machine);
                $machine->to('clone');

                return false;
            case 'clone':
                return $this->born($machine);
            case 'cloned':
                if ($this->waited($machine, 'id')) {
                    $this->configure($machine);
                }

                return false;
            case 'disk':
                if ($this->waited($machine, 'cloned')) {
                    $machine->to('wall', ['job' => $this->grow($machine)]);
                }

                return false;
            case 'wall':
                if ($this->waited($machine, 'disk')) {
                    (bool) ($this->set['guard'] ?? true) && $this->wall($machine);
                    $machine->to('start');
                }

                return false;
            case 'start':
                if (! ($this->look($machine)['on'] ?? false)) {
                    $machine->to('started', ['job' => $this->send('post', self::path($machine, '/status/start'))]);

                    return false;
                }

                return true;
            case 'started':
                return $this->waited($machine, 'start');

                // Another size.
            case 'size':
                $its = $this->ours($machine);
                $job = self::ct($machine) ? $this->send('put', self::path($machine, '/config'), $this->size($machine) + ['net0' => $this->net($machine, $its)]) : $this->send('post', self::path($machine, '/config'), $this->size($machine) + ['net0' => $this->net($machine, $its)]);
                $machine->to('sized', ['job' => $job]);

                return false;
            case 'sized':
                if ($this->waited($machine, 'size')) {
                    $machine->to('grown', ['job' => $this->grow($machine)]);
                }

                return false;
            case 'grown':
                if (! $this->waited($machine, 'sized')) {
                    return false;
                }
                if (self::ct($machine) || $machine->held || ! ($this->look($machine)['on'] ?? false)) {
                    return true;
                }
                // More cores and memory only count after it was off for a moment.
                $machine->to('start-off', ['job' => $this->send('post', self::path($machine, '/status/shutdown'), ['timeout' => 90, 'forceStop' => 1])]);

                return false;
            case 'start-off':
                $this->waited($machine, 'grown') && $machine->to('start');

                return false;

                // Everything new.
            case 'anew':
                $this->ours($machine);
                $machine->update(['word' => Keeper::word()]);
                $machine->to('anew-off', ['job' => $this->off($machine)]);

                return false;
            case 'anew-off':
                if ($this->waited($machine, 'anew')) {
                    $this->ours($machine);
                    $machine->to('anew-gone', ['job' => $this->send('delete', self::path($machine).'?purge=1')]);
                }

                return false;
            case 'anew-gone':
                if ($this->waited($machine, 'anew-off')) {
                    $this->choose($machine);
                    $machine->to('clone');
                }

                return false;

                // Back to a copy.
            case 'back':
                $this->ours($machine);
                $machine->to('back-off', ['job' => $this->off($machine)]);

                return false;
            case 'back-off':
                if ($this->waited($machine, 'back')) {
                    $this->ours($machine);
                    $copy = (string) $machine->want('copy');
                    collect($this->kept($machine, 'copies'))->contains('id', $copy) || throw new Refused('gone', 'This copy is not there any longer.');
                    $job = self::ct($machine)
                        ? $this->send('post', "/nodes/{$machine->node}/lxc", ['vmid' => $machine->far_id, 'ostemplate' => $copy, 'restore' => 1, 'force' => 1, 'storage' => $machine->want('store')])
                        : $this->send('post', "/nodes/{$machine->node}/qemu", ['vmid' => $machine->far_id, 'archive' => $copy, 'force' => 1, 'storage' => $machine->want('store')]);
                    $machine->to('cloned', ['job' => $job]);
                }

                return false;
        }
        throw new Refused('no', "Nobody knows the step {$machine->at()}.");
    }

    /** The node with the most free memory that has this system. */
    private function choose(Machine $machine): void
    {
        $where = $this->all_systems(self::ct($machine) ? 'ct' : 'vm')[$machine->want('system')] ?? throw new Refused('system', "The template “{$machine->want('system')}” is on no node.");
        $need = (int) $machine->want('memory') * 1048576;
        $nodes = array_filter(array_intersect_key($this->nodes(), $where), fn (int $left): bool => $left >= $need);
        $node = array_key_first($nodes) ?? throw new Refused('full', 'No node with this system has enough free memory.');
        $machine->update(['node' => $node, 'memo' => ['from' => $where[$node]] + ($machine->memo ?? [])]);
    }

    /** Asking for the next number reserves nothing there. So it is written down here, one after the other. */
    private function number(Machine $machine): void
    {
        $lock = Cache::lock("bxmachines:ids:{$this->account}", 60);
        $lock->get() || throw new Refused('slow', 'Another machine is just getting its number.');
        try {
            $busy = Machine::where('server_id', $machine->server_id)->whereKeyNot($machine->id)->whereNotIn('state', [Machine::ENDED])->whereNotNull('far_id')->pluck('far_id')->flip();
            $at = (int) $this->send('get', '/cluster/nextid');
            for ($n = 0; $n < 200; $n++, $at++) {
                if (isset($busy[(string) $at])) {
                    continue;
                }
                try {
                    $n === 0 || $this->send('get', '/cluster/nextid', ['vmid' => $at]);
                } catch (Refused $e) {
                    if ($e->reason === 'setup') {
                        throw $e;
                    }

                    continue;
                }
                $machine->update(['far_id' => (string) $at]);

                return;
            }
        } finally {
            $lock->release();
        }
        throw new Refused('full', 'No number is left.');
    }

    /** The one step that makes something new. */
    private function born(Machine $machine): bool
    {
        $sent = $machine->memo['sent'] ?? null;
        if ($is = $this->found($machine)) {
            if (! $sent) {
                $machine->to('id');

                return false;
            }
            $its = (array) $this->send('get', "/nodes/{$is['node']}/{$is['type']}/{$is['vmid']}/config");
            if (isset($its['lock'])) {
                return false;
            }
            // Sent, no answer, and there it is.
            $machine->to(str_contains(rawurldecode((string) ($its['description'] ?? '')), $machine->mark()) ? 'cloned' : 'id');

            return false;
        }
        if ($sent && $sent > now()->timestamp - self::SILENCE) {
            return false;
        }
        $machine->sent();
        $from = $machine->memo['from'];
        $pool = $machine->want('pool') ? ['pool' => $machine->want('pool')] : [];
        try {
            $job = self::ct($machine)
                ? $this->send('post', "/nodes/{$machine->node}/lxc", $pool + ['vmid' => $machine->far_id, 'ostemplate' => $from, 'hostname' => $machine->want('host'), 'description' => $machine->mark(), 'rootfs' => $machine->want('store').':'.(int) $machine->want('disk'), 'unprivileged' => 1, 'features' => 'nesting=1', 'password' => $machine->word, 'net0' => $this->net($machine, [])] + $this->size($machine) + (($keys = (array) $machine->want('keys')) ? ['ssh-public-keys' => implode("\n", $keys)] : []) + ($machine->want('nameserver') ? ['nameserver' => $machine->want('nameserver')] : []))
                : $this->send('post', "/nodes/{$machine->node}/qemu/$from/clone", $pool + ['newid' => $machine->far_id, 'name' => $machine->want('host'), 'description' => $machine->mark(), 'full' => 1, 'storage' => $machine->want('store')]);
        } catch (Refused $e) {
            // Somebody else took the number in between.
            $machine->to($e->reason === 'exists' ? 'id' : 'clone');
            if ($e->reason === 'exists') {
                return false;
            }
            throw $e;
        }
        $machine->to('cloned', ['job' => $job]);

        return false;
    }

    private function size(Machine $machine): array
    {
        $memory = (int) $machine->want('memory');

        return ['cores' => (int) $machine->want('cores'), 'memory' => $memory] + (self::ct($machine) ? ['swap' => min(1024, $memory)] : ['sockets' => 1, 'balloon' => $memory]);
    }

    /** @return array<string, string> of a line like "virtio=AA:BB,bridge=vmbr0" */
    private static function line(string $line): array
    {
        $out = [];
        foreach (array_filter(explode(',', $line)) as $one) {
            [$key, $value] = explode('=', $one, 2) + [1 => ''];
            $out[$key] = $value;
        }

        return $out;
    }

    /** The whole line at once, with the hardware address it has already. The rate counts in megabytes. */
    private function net(Machine $machine, array $its): string
    {
        $had = self::line((string) ($its['net0'] ?? ''));
        $rate = (float) $machine->want('rate', 0);
        $line = ['bridge' => (string) $machine->want('bridge', 'vmbr0'), 'firewall' => '1'] + ($machine->want('vlan') ? ['tag' => (string) (int) $machine->want('vlan')] : []) + ($rate > 0 ? ['rate' => rtrim(rtrim(number_format($rate / 8, 3, '.', ''), '0'), '.')] : []);
        if (self::ct($machine)) {
            $line = ['name' => 'eth0'] + $line + ($had['hwaddr'] ?? null ? ['hwaddr' => $had['hwaddr']] : []) + $this->ip($machine);
        } else {
            $model = array_key_first(array_intersect_key($had, array_flip(['virtio', 'e1000', 'e1000e', 'vmxnet3', 'rtl8139']))) ?? 'virtio';
            $line = [$model => $had[$model] ?? ''] + $line;
        }

        return implode(',', array_map(fn (string $key, string $value): string => $value === '' ? $key : "$key=$value", array_keys($line), $line));
    }

    private function ip(Machine $machine): array
    {
        $out = [];
        foreach ($machine->addresses()->get() as $one) {
            $six = $one->six() ? '6' : '';
            $out["ip$six"] = "{$one->address}/{$one->prefix}";
            $one->gateway && $out["gw$six"] = $one->gateway;
        }

        return $out ?: ['ip' => 'dhcp'];
    }

    private function configure(Machine $machine): void
    {
        $its = $this->ours($machine);
        if (self::ct($machine)) {
            $this->send('put', self::path($machine, '/config'), $this->size($machine) + ['net0' => $this->net($machine, $its), 'onboot' => 1]);
            $machine->to('disk');

            return;
        }
        $keys = (array) $machine->want('keys');
        $ip = implode(',', array_map(fn (string $key, string $value): string => "$key=$value", array_keys($this->ip($machine)), $this->ip($machine)));
        $job = $this->send('post', self::path($machine, '/config'), $this->size($machine) + [
            'name' => $machine->want('host'), 'onboot' => 1, 'agent' => 'enabled=1', 'ciuser' => $this->user(), 'cipassword' => $machine->word, 'ipconfig0' => $ip, 'net0' => $this->net($machine, $its),
            // Encoded once here, and once more by the form.
        ] + ($keys ? ['sshkeys' => rawurlencode(implode("\n", $keys))] : (isset($its['sshkeys']) ? ['delete' => 'sshkeys'] : [])) + ($machine->want('nameserver') ? ['nameserver' => $machine->want('nameserver')] : []));
        $machine->to('disk', ['job' => $job]);
    }

    private function user(): string
    {
        return $this->is('login') ?: 'root';
    }

    /** Only ever larger. Smaller is not possible, so the customer keeps what is there. */
    private function grow(Machine $machine): ?string
    {
        $its = $this->ours($machine);
        $disk = self::ct($machine) ? 'rootfs' : null;
        if (! $disk) {
            $order = preg_match('/order=([^,]+)/', (string) ($its['boot'] ?? ''), $is) ? explode(';', $is[1]) : [];
            $disk = collect([...$order, 'scsi0', 'virtio0', 'sata0', 'ide0'])->first(fn (string $one): bool => preg_match('/^(scsi|virtio|sata|ide)\d+$/', $one) && isset($its[$one]) && ! str_contains($its[$one], 'media=cdrom')) ?? throw new Refused('system', 'The template has no disk to start from.');
        }
        $has = preg_match('/(?:^|,)size=(\d+(?:\.\d+)?)([KMGT])/', (string) $its[$disk], $is) ? (float) $is[1] * ['K' => 1 / 1048576, 'M' => 1 / 1024, 'G' => 1, 'T' => 1024][$is[2]] : 0;
        $want = (int) $machine->want('disk');

        return $want > $has ? $this->send('put', self::path($machine, '/resize'), ['disk' => $disk, 'size' => "{$want}G"]) : null;
    }

    /** It may only speak from its own addresses. The list first: without it the switch blocks everything. */
    private function wall(Machine $machine): void
    {
        $own = $machine->addresses()->pluck('address')->all();
        $sets = array_column((array) $this->send('get', self::path($machine, '/firewall/ipset')), 'name');
        if ($own) {
            in_array('ipfilter-net0', $sets, true) || $this->send('post', self::path($machine, '/firewall/ipset'), ['name' => 'ipfilter-net0']);
            $has = array_map(fn (string $one): string => preg_replace('#/(32|128)$#', '', $one), array_column((array) $this->send('get', self::path($machine, '/firewall/ipset/ipfilter-net0')), 'cidr'));
            foreach (array_diff($own, $has) as $one) {
                $this->send('post', self::path($machine, '/firewall/ipset/ipfilter-net0'), ['cidr' => $one]);
            }
        }
        $this->send('put', self::path($machine, '/firewall/options'), ['enable' => 1, 'macfilter' => 1, 'ipfilter' => $own ? 1 : 0, 'dhcp' => $own ? 0 : 1, 'policy_in' => $machine->doors()['on'] ? 'DROP' : 'ACCEPT', 'policy_out' => 'ACCEPT']);
        $machine->doors()['on'] && $this->rules($machine);
    }

    /** Addresses of 4 and of 6 may not stand in one line there, and a ping has a name for each. */
    private static function lines(array $one): array
    {
        $line = ['type' => 'in', 'action' => 'ACCEPT', 'enable' => 1, 'proto' => $one['proto'], 'comment' => trim('bloxent '.$one['note'])] + ($one['port'] ? ['dport' => str_replace('-', ':', $one['port'])] : []);
        $six = array_values(array_filter($one['from'], fn (string $ip): bool => str_contains($ip, ':')));
        $four = array_values(array_diff($one['from'], $six));
        $ping = $one['proto'] === 'icmp';
        if (! $one['from']) {
            return $ping ? [$line, ['proto' => 'ipv6-icmp'] + $line] : [$line];
        }

        return [...($four ? [$line + ['source' => implode(',', $four)]] : []), ...($six ? [($ping ? ['proto' => 'ipv6-icmp'] : []) + $line + ['source' => implode(',', $six)]] : [])];
    }

    /** The new doors first, then away with the old ones, and only then the wall is closed: nobody is locked out in between. */
    public function rules(Machine $machine): ?string
    {
        $this->ours($machine);
        ['on' => $on, 'list' => $list] = $machine->doors();
        $path = self::path($machine, '/firewall/rules');
        $old = array_values(array_filter((array) $this->send('get', $path), fn (array $one): bool => str_starts_with((string) ($one['comment'] ?? ''), 'bloxent')));
        // A new one goes to the top and pushes the others down.
        $new = $on ? array_merge(...array_map(self::lines(...), $list)) : [];
        foreach (array_reverse($new) as $one) {
            $this->send('post', $path, $one);
        }
        $by = count($new);
        foreach (array_reverse($old) as $one) {
            $this->send('delete', "$path/".((int) $one['pos'] + $by));
        }
        $this->send('put', self::path($machine, '/firewall/options'), ['enable' => 1, 'policy_in' => $on ? 'DROP' : 'ACCEPT', 'dhcp' => $machine->addresses()->exists() ? 0 : 1, 'ndp' => 1]);

        return null;
    }

    /** @return ?string the drive our disc is in. Never the one with the first settings of the system. */
    private static function drive(array $its): ?string
    {
        return collect($its)->filter(fn ($line, string $key): bool => preg_match('/^(ide|sata|scsi)\d+$/', $key) && str_contains((string) $line, 'media=cdrom') && ! str_contains((string) $line, 'cloudinit'))->keys()->first();
    }

    public function discs(Machine $machine): array
    {
        $where = $machine->want('discstore');

        return collect((array) $this->send('get', "/nodes/{$machine->node}/storage/$where/content", ['content' => 'iso']))->mapWithKeys(fn (array $one): array => [(string) $one['volid'] => preg_replace('/\.(iso|img)$/i', '', basename((string) $one['volid']))])->sort()->all();
    }

    public function disc(Machine $machine, ?string $id): ?string
    {
        $its = $this->ours($machine);
        $drive = self::drive($its);
        $order = preg_match('/order=([^,]+)/', (string) ($its['boot'] ?? ''), $is) ? explode(';', $is[1]) : [];
        if ($id === null) {
            return $drive ? $this->send('post', self::path($machine, '/config'), [$drive => 'none,media=cdrom'] + ($order ? ['boot' => 'order='.implode(';', array_diff($order, [$drive]))] : [])) : null;
        }
        $drive ??= collect(['ide2', 'ide0', 'ide1', 'ide3'])->first(fn (string $one): bool => ! isset($its[$one])) ?? throw new Refused('system', 'The machine has no free drive for a disc.');
        $order = $order ?: [collect(['scsi0', 'virtio0', 'sata0', 'ide0'])->first(fn (string $one): bool => isset($its[$one])) ?? 'scsi0'];

        return $this->send('post', self::path($machine, '/config'), [$drive => "$id,media=cdrom", 'boot' => 'order='.implode(';', [$drive, ...array_diff($order, [$drive])])]);
    }

    public function rescue(Machine $machine, bool $on): array
    {
        $this->soon($machine, $this->disc($machine, $on ? (string) $machine->want('repair') : null));
        // Off and on again: a changed drive only counts for a machine that starts anew.
        $this->soon($machine, $this->off($machine), 20);

        return [null, $this->send('post', self::path($machine, '/status/start'))];
    }

    /** The node only talks to who has the token, and that never leaves the shop. So the shop carries the picture. */
    public function screen(Machine $machine): array
    {
        $this->ours($machine);
        $said = (array) $this->send('post', self::path($machine, '/vncproxy'), ['websocket' => 1]);
        $at = parse_url($this->is('url'));

        return ['url' => '', 'word' => (string) $said['ticket'], 'door' => [
            'host' => (string) $at['host'], 'port' => (int) ($at['port'] ?? 443), 'path' => '/api2/json'.self::path($machine, '/vncwebsocket').'?port='.(int) $said['port'].'&vncticket='.rawurlencode((string) $said['ticket']),
            'heads' => ['Authorization' => "PVEAPIToken={$this->is('user')}={$this->is('secret')}"], 'ca' => $this->trust(),
        ]];
    }

    private function off(Machine $machine): ?string
    {
        return ($this->look($machine)['on'] ?? false) ? $this->send('post', self::path($machine, '/status/stop'), self::ct($machine) ? [] : ['overrule-shutdown' => 1]) : null;
    }

    public function wipe(Machine $machine): bool
    {
        if (! $machine->far_id) {
            return true;
        }
        switch ($machine->at()) {
            case '':
                $is = $this->found($machine);
                if (! $is) {
                    // Half made and not to be seen yet: wait until it cannot turn up any more.
                    $sent = $machine->memo['was']['sent'] ?? null;

                    return ! $sent || $sent < now()->timestamp - self::SILENCE;
                }
                $machine->update(['node' => $is['node']]);
                $this->ours($machine);
                $machine->to('copy', ['job' => $this->off($machine)]);

                return false;
            case 'copy':
                if ($this->waited($machine, '')) {
                    $this->ours($machine);
                    $where = $machine->want('copystore');
                    $last = $where && $machine->made_at && (bool) ($this->set['last'] ?? true);
                    $machine->to('delete', ['job' => $last ? $this->send('post', "/nodes/{$machine->node}/vzdump", ['vmid' => $machine->far_id, 'storage' => $where, 'mode' => 'stop', 'compress' => 'zstd', 'remove' => 0, 'notes-template' => "{$machine->mark()} last"]) : null]);
                }

                return false;
            case 'delete':
                if ($this->waited($machine, 'copy')) {
                    $this->ours($machine);
                    $machine->to('deleted', ['job' => $this->send('delete', self::path($machine).'?purge=1')]);
                }

                return false;
            case 'deleted':
                return $this->waited($machine, 'delete');
        }
        throw new Refused('no', "Nobody knows the step {$machine->at()}.");
    }

    public function look(Machine $machine): ?array
    {
        try {
            $is = (array) $this->send('get', self::path($machine, '/status/current'));
        } catch (Refused $e) {
            if (! in_array($e->reason, ['gone', 'no'], true)) {
                throw $e;
            }
            // It may have moved to another node.
            $there = $this->found($machine);
            if (! $there) {
                return null;
            }
            if ($there['node'] === $machine->node) {
                throw $e;
            }
            $machine->update(['node' => $there['node']]);
            $is = (array) $this->send('get', self::path($machine, '/status/current'));
        }

        return ['on' => ($is['status'] ?? '') === 'running', 'busy' => isset($is['lock']), 'cpu' => isset($is['cpu']) ? round((float) $is['cpu'] * 100, 1) : null, 'memory' => isset($is['mem']) ? (int) $is['mem'] : null, 'memory_all' => isset($is['maxmem']) ? (int) $is['maxmem'] : null, 'since' => ($is['uptime'] ?? 0) ? time() - (int) $is['uptime'] : null] + $this->inside($machine);
    }

    /** @return array{disc?: string, rescue?: bool} */
    private function inside(Machine $machine): array
    {
        if (! $this->can('discs', $machine) && ! $this->can('rescue', $machine)) {
            return [];
        }
        $its = (array) $this->send('get', self::path($machine, '/config'));
        $in = ($drive = self::drive($its)) ? strtok((string) $its[$drive], ',') : 'none';

        return ['disc' => $in === 'none' ? null : $in, 'rescue' => $in === $machine->want('repair')];
    }

    public function power(Machine $machine, string $what): ?string
    {
        $this->ours($machine);

        return $this->send('post', self::path($machine, '/status/'.['start' => 'start', 'shutdown' => 'shutdown', 'restart' => 'reboot', 'stop' => 'stop'][$what]));
    }

    public function password(Machine $machine): array
    {
        $this->ours($machine);
        $word = Keeper::word();
        $this->send('post', self::path($machine, '/agent/set-user-password'), ['username' => $this->user(), 'password' => $word]);

        return [$word, null];
    }

    public function kept(Machine $machine, string $kind): array
    {
        if ($kind === 'snapshots') {
            return collect((array) $this->send('get', self::path($machine, '/snapshot')))->reject(fn (array $one): bool => $one['name'] === 'current')->map(fn (array $one): array => ['id' => (string) $one['name'], 'name' => trim((string) ($one['description'] ?? '')) ?: (string) $one['name'], 'at' => isset($one['snaptime']) ? (int) $one['snaptime'] : null, 'size' => null])->sortByDesc('at')->values()->all();
        }
        $where = $machine->want('copystore');

        // A number may have belonged to somebody else before: nothing older than this machine is shown.
        return collect((array) $this->send('get', "/nodes/{$machine->node}/storage/$where/content", ['content' => 'backup', 'vmid' => $machine->far_id]))
            ->filter(fn (array $one): bool => (string) ($one['vmid'] ?? '') === (string) $machine->far_id && (int) ($one['ctime'] ?? 0) >= ($machine->made_at?->timestamp ?? PHP_INT_MAX))
            ->map(fn (array $one): array => ['id' => (string) $one['volid'], 'name' => trim(str_replace($machine->mark(), '', (string) ($one['notes'] ?? ''))), 'at' => (int) $one['ctime'], 'size' => isset($one['size']) ? (float) $one['size'] : null])->sortByDesc('at')->values()->all();
    }

    public function keep(Machine $machine, string $kind, string $name): ?string
    {
        $this->ours($machine);

        return $kind === 'snapshots'
            ? $this->send('post', self::path($machine, '/snapshot'), ['snapname' => 'bx'.now()->format('YmdHis'), 'description' => $name])
            : $this->send('post', "/nodes/{$machine->node}/vzdump", ['vmid' => $machine->far_id, 'storage' => $machine->want('copystore'), 'mode' => 'snapshot', 'compress' => 'zstd', 'remove' => 0, 'notes-template' => trim($machine->mark().' '.str_replace(['{', '}', '\\', "\n"], '', $name))]);
    }

    public function back(Machine $machine, string $kind, string $id): ?string
    {
        $this->ours($machine);

        return $kind === 'snapshots' ? $this->send('post', self::path($machine, '/snapshot/'.rawurlencode($id).'/rollback'), ['start' => 1]) : throw new Refused('steps');
    }

    public function drop(Machine $machine, string $kind, string $id): ?string
    {
        $this->ours($machine);

        return $this->send('delete', $kind === 'snapshots' ? self::path($machine, '/snapshot/'.rawurlencode($id)) : "/nodes/{$machine->node}/storage/".strtok($id, ':').'/content/'.rawurlencode($id));
    }

    /** What the papers do not promise is taken when it is there. */
    public function chart(Machine $machine, string $span): array
    {
        $out = ['cpu' => [], 'memory' => [], 'in' => [], 'out' => []];
        foreach ((array) $this->send('get', self::path($machine, '/rrddata'), ['timeframe' => $span, 'cf' => 'AVERAGE']) as $one) {
            $at = (int) ($one['time'] ?? 0);
            isset($one['cpu']) && $out['cpu'][] = [$at, round((float) $one['cpu'] * 100, 1)];
            isset($one['mem'], $one['maxmem']) && $one['maxmem'] > 0 && $out['memory'][] = [$at, round($one['mem'] / $one['maxmem'] * 100, 1)];
            isset($one['netin']) && $out['in'][] = [$at, round((float) $one['netin'])];
            isset($one['netout']) && $out['out'][] = [$at, round((float) $one['netout'])];
        }

        return array_filter($out);
    }

    public function hold(Machine $machine, bool $on): void
    {
        $this->ours($machine);
        $this->send('put', self::path($machine, '/config'), ['onboot' => $on ? 0 : 1]);
    }
}
