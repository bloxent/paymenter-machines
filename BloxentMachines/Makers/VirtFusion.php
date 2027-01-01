<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Makers;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Kept;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
use Paymenter\Extensions\Servers\BloxentMachines\Refused;

/** Your own nodes under VirtFusion. Written after its description, version 8. */
class VirtFusion extends Cloud
{
    /** Marks the rules that this shop made. Those of the owner of the panel stay as they are. */
    private const string OURS = 'shop';

    protected function base(): string
    {
        $url = rtrim($this->is('url'), '/');
        preg_match('~^https?://[^/\s]+$~i', $url) || throw new Refused('setup', 'Fill in the address of VirtFusion, like https://cp.example.com');

        return $url.'/api/v1';
    }

    protected function says(Response $answer): string
    {
        $all = $answer->json('msg') ?? $answer->json('errors') ?? $answer->json('message') ?? $answer->reason();

        return mb_substr(implode(' ', array_filter(is_array($all) ? Arr::flatten($all) : [$all], is_string(...))), 0, 300);
    }

    protected function means(int $status, string $code): string
    {
        return match ($status) {
            403 => 'setup', 409, 423 => 'busy', default => 'no',
        };
    }

    protected function send(string $method, string $path, array $data = [], array $heads = []): array
    {
        try {
            return parent::send($method, $path, $data, $heads);
        } catch (Refused $e) {
            // "Server not found" is an answer. Anything else with this number means that the panel does not know the question.
            if ($e->reason === 'gone' && ! preg_match('/^[\w ]{2,40} not found$/i', $e->getMessage())) {
                throw new Refused('cannot', 'This VirtFusion does not know that. Version 8 is needed.');
            }
            if ($e->reason === 'no' && preg_match('/no (suitable |available )?hypervisor|not enough|no (free|available) ip|capacity|insufficient/i', $e->getMessage())) {
                throw new Refused('full', $e->getMessage());
            }
            throw $e;
        }
    }

    public function hello(): string
    {
        $this->send('get', '/connect');

        return count($this->packages()).' packages can be sold.';
    }

    public function can(string $what, Machine $machine): bool
    {
        return match ($what) {
            'password', 'names', 'rules', 'rescue', 'discs', 'screen' => true,
            'copies' => (int) $machine->want('copies', 0) > 0,
            default => false,
        };
    }

    public function most(Machine $machine, string $kind): int
    {
        return $kind === 'copies' && $this->can('copies', $machine) ? 99 : 0;
    }

    private function remember(string $what, callable $do): array
    {
        return Cache::remember("bxmachines:vf:$what:".hash('sha256', $this->is('url').$this->is('secret')), 300, $do);
    }

    /** All pages of a list. */
    private function pages(string $path, array $ask = []): array
    {
        $out = [];
        for ($page = 1; $page <= 50; $page++) {
            $said = $this->send('get', $path, $ask + ['results' => 200, 'page' => $page]);
            $out = [...$out, ...array_values((array) ($said['data'] ?? []))];
            if (empty($said['next_page_url'])) {
                break;
            }
        }

        return $out;
    }

    private function packages(): array
    {
        return $this->remember('packages', fn (): array => collect($this->send('get', '/packages')['data'] ?? [])->filter(fn (array $one): bool => (bool) ($one['enabled'] ?? false))->keyBy('id')->all());
    }

    /** @return array<int, string> */
    private function templates(int $package): array
    {
        return $package < 1 ? [] : $this->remember("templates-$package", fn (): array => collect($this->send('get', "/media/templates/fromServerPackageSpec/$package")['data'] ?? [])->flatMap(fn (array $group): array => $group['templates'] ?? [])->reject(fn (array $one): bool => (bool) ($one['eol'] ?? false))
            ->mapWithKeys(fn (array $one): array => [(int) $one['id'] => trim(implode(' ', array_filter([$one['name'] ?? '', $one['version'] ?? '', ($one['variant'] ?? '') === 'Minimal' ? '' : $one['variant'] ?? ''])))])->all());
    }

    public function fields(array $values): array
    {
        return [
            self::kind('Package') + ['options' => collect($this->packages())->map(fn (array $one): string => "{$one['name']}: {$one['cpuCores']} cores, ".round($one['memory'] / 1024, 1)." GB memory, {$one['primaryStorage']} GB disk")->all(), 'description' => 'Packages are made in VirtFusion. Size, speed and traffic come from there.'],
            ['name' => 'place', 'type' => 'select', 'label' => 'Group of nodes', 'required' => true, 'options' => collect($this->remember('groups', fn (): array => $this->pages('/compute/hypervisors/groups')))->filter(fn (array $one): bool => (bool) ($one['enabled'] ?? true))->pluck('name', 'id')->all()],
            ['name' => 'systems', 'type' => 'select', 'label' => 'Systems', 'required' => true, 'multiple' => true, 'database_type' => 'array', 'options' => $this->templates((int) ($values['type'] ?? 0)), 'description' => 'They belong to the package, so choose that first.'],
            ['name' => 'four', 'type' => 'number', 'label' => 'IPv4 addresses', 'default' => 1, 'min_value' => 0, 'max_value' => 32, 'required' => true],
            ['name' => 'copies', 'type' => 'select', 'label' => 'Copies', 'default' => '0', 'required' => true, 'options' => ['0' => 'Off', '1' => 'On'], 'description' => 'The customer makes them and puts them back. It works when the Backup Manager of VirtFusion is set up for these nodes, and that decides how long they are kept.'],
        ];
    }

    public function systems(array $product): array
    {
        return array_intersect_key($this->templates((int) ($product['type'] ?? 0)), array_flip(array_map(intval(...), (array) ($product['systems'] ?? []))));
    }

    private static function path(Machine $machine, string $rest = ''): string
    {
        return '/servers/'.(int) $machine->far_id.$rest;
    }

    /** The account of the customer there. Made once, without a letter: they run their machine in the shop. */
    private function person(Machine $machine): int
    {
        $user = $machine->service->user;
        $tie = 'bx-'.Kept::shop()."-{$user->id}";
        $is = $this->send('get', '/users', ['relationStr' => $tie])['data'] ?? [];
        // An old version does not know this question and answers with everybody.
        $mine = collect($is)->first(fn (array $one): bool => in_array($tie, (array) ($one['relationStrs'] ?? [$one['relStr'] ?? null]), true));
        if ($mine) {
            return (int) $mine['id'];
        }

        // The address of the customer may belong to an account of somebody else there, or to one that has rights. So it gets one that is only ours.
        return (int) ($this->send('post', '/users', ['name' => mb_substr(trim((string) $user->name) ?: "Customer {$user->id}", 0, 100), 'email' => "$tie@shop.invalid", 'relStr' => $tie, 'sendMail' => false])['data']['id'] ?? throw new Refused('no', 'No account came back.'));
    }

    /** One that was made, but nobody said so: it belongs to this customer, is younger than our question, and no other machine of the shop knows it. */
    private function lost(Machine $machine, int $person): ?int
    {
        $sent = $machine->memo['asked_at'] ?? null;
        if (! $sent) {
            return null;
        }
        foreach (collect($this->send('get', "/servers/user/$person")['data'] ?? [])->sortByDesc('id') as $one) {
            if (Machine::where('server_id', $machine->server_id)->where('far_id', (string) $one['id'])->doesntExist() && strtotime((string) ($this->send('get', "/servers/{$one['id']}")['data']['created'] ?? '')) >= $sent - 120) {
                return (int) $one['id'];
            }
        }

        return null;
    }

    private function ours(Machine $machine): array
    {
        $is = $this->send('get', self::path($machine))['data'] ?? [];
        // Until it has its name, the number in our row is all there is.
        $name = (string) ($is['name'] ?? '');
        if (($machine->made_at || ($machine->memo['named'] ?? false)) && $name !== $machine->mark()) {
            throw new Refused('foreign', "Machine {$machine->far_id} does not carry our mark {$machine->mark()}.");
        }

        return $is;
    }

    private function mine(Machine $machine, array $is): void
    {
        $net = $is['network']['interfaces'][0] ?? [];
        $machine->update(['node' => (string) ($is['hypervisorId'] ?? ''), 'places' => array_values(array_filter([...array_column($net['ipv4'] ?? [], 'address'), ...array_map(fn (array $one): ?string => (is_array($first = $one['addresses'][0] ?? null) ? $first['address'] ?? null : $first) ?? $one['subnet'] ?? null, array_filter((array) ($net['ipv6'] ?? []), is_array(...)))]))]);
    }

    /** Jobs are numbers of its queue, or nothing when it does not say one. */
    private static function job(array $said): ?string
    {
        $id = $said['data']['queueId'] ?? $said['queueId'] ?? null;

        return $id ? (string) $id : null;
    }

    public function done(Machine $machine, string $job): ?string
    {
        if (str_starts_with($job, 'copy:')) {
            $is = $this->send('get', '/backupManager/jobs/'.substr($job, 5))['data'] ?? [];

            return match ($is['status'] ?? '') {
                'completed', 'complete', 'finished', 'success' => '', 'failed', 'error', 'cancelled' => (string) ($is['error'] ?? 'It failed.'), default => null,
            };
        }
        $is = $this->send('get', '/queue/'.(int) $job)['data'] ?? [];
        if ($is['failed'] ?? false) {
            return (string) (($is['errors']['exception']['message'] ?? null) ?: 'It failed there.');
        }

        return empty($is['finished']) ? null : '';
    }

    public function make(Machine $machine): bool
    {
        switch ($machine->at()) {
            case '':
                $machine->to('create');

                return false;
            case 'create':
                $person = $this->person($machine);
                $id = $this->lost($machine, $person);
                if (! $id) {
                    $machine->to('create', ['asked_at' => now()->timestamp]);
                    $machine->sent();
                    $four = (int) $machine->want('four', 1);
                    $id = (int) ($this->send('post', '/servers', ['packageId' => (int) $machine->want('type'), 'userId' => $person, 'hypervisorId' => (int) $machine->want('place'), 'ipv4' => $four])['data']['id'] ?? throw new Refused('no', 'No machine came back.'));
                }
                $machine->update(['far_id' => (string) $id]);
                $machine->to('name');

                return false;
            case 'name':
                $this->send('put', self::path($machine, '/modify/name'), ['name' => $machine->mark()]);
                $machine->to('build', ['named' => true]);

                return false;
            case 'build':
            case 'anew':
                $is = $this->ours($machine);
                if (! empty($is['tasks']['active'])) {
                    return false;
                }
                $keys = [];
                foreach ((array) $machine->want('keys') as $at => $key) {
                    $keys[] = (int) ($this->send('post', '/ssh_keys', ['userId' => (int) $is['ownerId'], 'name' => $machine->mark().'-'.($at + 1), 'publicKey' => $key])['data']['id'] ?? 0);
                }
                $host = (string) $machine->want('host');
                $machine->sent();
                $said = $this->send('post', self::path($machine, '/build'), ['operatingSystemId' => (int) $machine->want('system'), 'name' => $machine->mark(), 'email' => false, 'vnc' => false, 'ipv6' => true] + array_filter(['hostname' => $host, 'sshKeys' => array_filter($keys)]))['data'] ?? [];
                $word = $said['settings']['decryptedPassword'] ?? null;
                $machine->update(['word' => $word]);
                $machine->to('built', ['since' => now()->timestamp]);

                return false;
            case 'built':
                $is = $this->ours($machine);
                if (! empty($is['buildFailed']) || ($is['state'] ?? '') === 'failed') {
                    $machine->to($machine->made_at ? 'anew' : 'build');
                    throw new Refused('no', 'The system could not be set up there.');
                }
                if (($is['state'] ?? '') !== 'complete' || ! empty($is['tasks']['active'])) {
                    return false;
                }
                $this->mine($machine, $is);
                $machine->to($machine->word ? 'settle' : 'word');

                return false;

            case 'word':
                $said = $this->send('post', self::path($machine, '/resetPassword'), ['user' => $this->user($machine), 'sendMail' => false]);
                $machine->update(['next_word' => $said['data']['expectedPassword'] ?? throw new Refused('no', 'No password came back.')]);
                $machine->to('worded', ['job' => self::job($said)]);

                return false;
            case 'worded':
                if ($this->waited($machine, 'word')) {
                    $machine->update(['word' => $machine->next_word ?? $machine->word, 'next_word' => null]);
                    $machine->to('settle');
                }

                return false;

            case 'size':
                $this->ours($machine);
                $this->send('put', self::path($machine, '/package/'.(int) $machine->want('type')));
                // Memory and cores count from the next start.
                $machine->to('sized');

                return false;
            case 'sized':
                if ($this->rests($machine)) {
                    $machine->to('settle');
                }

                return false;

            case 'back':
                $this->ours($machine);
                $at = (int) $machine->want('copy');
                $disks = collect($this->copies($machine))->where('timestamp', $at)->pluck('disk')->map(strval(...))->unique()->values();
                $disks->isEmpty() && throw new Refused('gone', 'This copy is not there any more.');
                $said = $this->send('post', self::path($machine, '/backupManager/restore'), ['disks' => $disks->all(), 'diskUntils' => $disks->mapWithKeys(fn (string $one): array => [$one => $at])->all()]);
                $machine->to('been', ['job' => 'copy:'.($said['data']['jobId'] ?? 0)]);

                return false;
            case 'been':
                $this->waited($machine, 'back') && $machine->to('settle');

                return false;

            case 'settle':
                if (! $this->waited($machine, 'settle')) {
                    return false;
                }
                $is = $this->look($machine) ?? throw new Refused('gone', 'It is not there.');
                if ($is['busy']) {
                    return false;
                }
                if ($is['on'] || $machine->held) {
                    return true;
                }
                $machine->to('settle', ['job' => $this->power($machine, 'start')]);

                return false;
        }
        throw new Refused('no', 'Nobody knows this step: '.$machine->at());
    }

    private function user(Machine $machine): string
    {
        return str_contains(strtolower($this->templates((int) $machine->want('type'))[(int) $machine->want('system')] ?? ''), 'windows') ? 'Administrator' : 'root';
    }

    public function wipe(Machine $machine): bool
    {
        if (! $machine->far_id) {
            $sent = $machine->memo['was']['asked_at'] ?? $machine->memo['asked_at'] ?? null;
            if (! $sent) {
                return true;
            }
            // Nobody said whether it was made. Look for it, and look long enough.
            $machine->update(['memo' => ['asked_at' => $sent] + ($machine->memo ?? [])]);
            $id = $this->lost($machine, $this->person($machine));
            if (! $id) {
                return $sent < now()->timestamp - self::SILENCE;
            }
            $machine->update(['far_id' => (string) $id]);

            return false;
        }
        try {
            $this->ours($machine);
            // Deleting is queued: it is over when nobody knows the machine any longer.
            $asked = $machine->memo['wiped'] ?? 0;
            if ($asked < now()->timestamp - 300) {
                $this->send('delete', self::path($machine), ['delay' => 0]);
                $machine->update(['memo' => ['wiped' => now()->timestamp] + ($machine->memo ?? [])]);
            }
        } catch (Refused $e) {
            return $e->reason === 'gone' ?: throw $e;
        }

        return false;
    }

    public function look(Machine $machine): ?array
    {
        try {
            $is = $this->send('get', self::path($machine), ['remoteState' => 'true'])['data'] ?? [];
        } catch (Refused $e) {
            return $e->reason === 'gone' ? null : throw $e;
        }
        $far = $is['remoteState'] ?? null;
        // Newer ones tell more than yes or no here.
        $on = match (true) {
            is_bool($far) => $far,
            is_array($far) => isset($far['running']) ? (bool) $far['running'] : (isset($far['state']) ? $far['state'] === 'running' : null),
            is_string($far) => $far === 'running',
            default => null,
        };
        $memory = is_array($far) && is_array($far['memory'] ?? null) ? $far['memory'] : [];
        $all = (int) ($is['settings']['resources']['memory'] ?? 0) * 1048576;
        $left = (int) ($memory['unused'] ?? 0) * 1024;

        return ['on' => $on, 'busy' => ! empty($is['tasks']['active']) || in_array($is['state'] ?? '', ['queued', 'building'], true), 'cpu' => is_array($far) && is_numeric($far['cpu'] ?? null) ? (float) $far['cpu'] : null, 'memory' => $left && $all ? max(0, $all - $left) : null, 'memory_all' => $all ?: null, 'since' => null];
    }

    public function power(Machine $machine, string $what): ?string
    {
        // One that is paused there is off, or is being switched off.
        if (! empty($this->ours($machine)['suspended']) && in_array($what, ['shutdown', 'stop'], true)) {
            return null;
        }

        return self::job($this->send('post', self::path($machine, '/power/'.['start' => 'boot', 'shutdown' => 'shutdown', 'restart' => 'restart', 'stop' => 'poweroff'][$what])));
    }

    /** VirtFusion makes the password itself and says which one it will be. */
    public function password(Machine $machine): array
    {
        $this->ours($machine);
        $said = $this->send('post', self::path($machine, '/resetPassword'), ['user' => $this->user($machine), 'sendMail' => false]);

        return [(string) ($said['data']['expectedPassword'] ?? throw new Refused('no', 'No password came back.')), self::job($said)];
    }

    /** A pause locks the machine there, too: nobody starts it from the other side. */
    public function hold(Machine $machine, bool $on): void
    {
        $is = $this->ours($machine);
        if ((bool) ($is['suspended'] ?? false) !== $on) {
            $this->send('post', self::path($machine, $on ? '/suspend' : '/unsuspend'));
            // What comes next is refused while this waits in its queue.
            for ($i = 0; $i < 15 && ! $on; $i++, usleep(700_000)) {
                $is = $this->ours($machine);
                if (empty($is['suspended']) && empty($is['tasks']['active'])) {
                    break;
                }
            }
        }
    }

    private function copies(Machine $machine): array
    {
        return $this->pages('/backupManager/backups', ['serverId' => (int) $machine->far_id]);
    }

    public function kept(Machine $machine, string $kind): array
    {
        // One copy is one file for every disk, all with the same moment.
        return collect($this->copies($machine))->filter(fn (array $one): bool => (int) $one['serverId'] === (int) $machine->far_id)->groupBy('timestamp')
            ->map(fn ($all, $at): array => ['id' => (string) $at, 'name' => '', 'at' => (int) $at, 'size' => (float) $all->sum('size') ?: null])->sortByDesc('at')->values()->all();
    }

    public function keep(Machine $machine, string $kind, string $name): ?string
    {
        $this->ours($machine);

        return 'copy:'.($this->send('post', '/backupManager/backup/server/'.(int) $machine->far_id)['data']['jobId'] ?? throw new Refused('no', 'No copy was begun.'));
    }

    public function back(Machine $machine, string $kind, string $id): ?string
    {
        throw new Refused('steps');
    }

    /** First what is open, then the wall, then the word to use it: at no moment is less allowed than asked for. */
    public function rules(Machine $machine): ?string
    {
        $this->ours($machine);
        ['on' => $on, 'list' => $list] = $machine->doors();
        $wish = [];
        foreach ($on ? $list : [] as $one) {
            foreach ([4, 6] as $kind) {
                $from = array_values(array_filter($one['from'] ?: [null], fn (?string $ip): bool => $ip === null || str_contains($ip, ':') === ($kind === 6)));
                foreach ($from as $ip) {
                    $wish[] = ['protocol' => $one['proto'], 'direction' => 'in', 'action' => 'allow', 'ipType' => $kind, 'priority' => 700, 'destinationPort' => $one['proto'] === 'icmp' ? null : $one['port'], 'sourceAddress' => $ip === null ? null : $ip.(str_contains($ip, '/') ? '' : ($kind === 6 ? '/128' : '/32'))];
                }
            }
        }
        foreach ($on ? [4, 6] : [] as $kind) {
            $wish[] = ['protocol' => 'all', 'direction' => 'in', 'action' => 'deny', 'ipType' => $kind, 'priority' => 990, 'destinationPort' => null, 'sourceAddress' => null];
        }
        $root = self::path($machine, '/firewall/primary');
        $old = array_filter((array) ($this->send('get', "$root/rules")['data'] ?? []), fn (array $one): bool => ($one['note'] ?? '') === self::OURS);
        foreach ($wish as $one) {
            $this->send('post', "$root/rules", $one + ['enabled' => true, 'locked' => false, 'note' => self::OURS]);
        }
        $same = fn (array $a, array $b): bool => $a['protocol'] === $b['protocol'] && $a['action'] === $b['action'] && (int) $a['ipType'] === $b['ipType'] && (string) ($a['destinationPort'] ?? '') === (string) $b['destinationPort'] && self::net($a['sourceAddress'] ?? null) === self::net($b['sourceAddress']);
        foreach ($old as $one) {
            collect($wish)->contains(fn (array $new): bool => $same($one, $new)) || $this->send('delete', "$root/rules/{$one['id']}");
        }
        $on && $this->send('post', "$root/enable");
        $this->send('post', "$root/apply");

        return null;
    }

    /** It gives long addresses back where a short one went in. */
    private static function net(?string $one): string
    {
        [$ip, $mask] = explode('/', (string) $one) + ['', ''];

        return $ip === '' ? '' : bin2hex((string) @inet_pton($ip)).'/'.$mask;
    }

    public function rescue(Machine $machine, bool $on): array
    {
        $this->ours($machine);
        $job = self::job($this->send($on ? 'post' : 'delete', self::path($machine, '/rescue'), $on ? ['sendMail' => false] : []));
        if (! $on) {
            return [null, $job];
        }
        // The password is only there once the small system runs.
        $this->soon($machine, $job, 25);
        for ($i = 0; $i < 10; $i++, usleep(1_000_000)) {
            if ($word = $this->send('get', self::path($machine, '/rescue'))['data']['ssh']['password'] ?? null) {
                return [(string) $word, null];
            }
        }
        throw new Refused('slow', 'The repair system takes longer than usual.');
    }

    public function discs(Machine $machine): array
    {
        $this->ours($machine);

        // Discs that were given to single people are theirs: only what is there for everybody is offered.
        return collect($this->send('get', self::path($machine, '/media/iso'))['data']['available'] ?? [])->filter(fn (array $one): bool => ($one['global'] ?? false) || ($one['assignedToOwner'] ?? false))->mapWithKeys(fn (array $one): array => [(string) $one['id'] => (string) $one['name']])->all();
    }

    public function disc(Machine $machine, ?string $id): ?string
    {
        $this->ours($machine);
        if ($id !== null && ($this->send('get', self::path($machine, '/media/iso'))['data']['mounted'] ?? null)) {
            $this->soon($machine, self::job($this->send('delete', self::path($machine, '/media/iso'))));
        }

        return self::job($id === null ? $this->send('delete', self::path($machine, '/media/iso')) : $this->send('post', self::path($machine, '/media/iso'), ['isoId' => (int) $id]));
    }

    public function screen(Machine $machine): array
    {
        $this->ours($machine);
        $said = $this->send('post', self::path($machine, '/vnc'), ['action' => 'enable']);
        $this->soon($machine, self::job($said));
        $way = (string) ($said['data']['vnc']['wss']['url'] ?? '');
        $way !== '' || throw new Refused('no', 'No way to the screen came back.');

        return ['url' => str_starts_with($way, 'wss://') ? $way : preg_replace('~^http~i', 'ws', rtrim($this->is('url'), '/')).'/'.ltrim($way, '/'), 'word' => (string) ($said['data']['vnc']['password'] ?? '')];
    }

    public function name(Machine $machine, string $address, string $name): ?string
    {
        $this->ours($machine);
        $this->send('put', '/connectivity/'.(str_contains($address, ':') ? 'ipv6' : 'ipv4').'/rdns', ['address' => $address, 'ptr' => $name]);

        return null;
    }
}
