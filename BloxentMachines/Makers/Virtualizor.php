<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Makers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Paymenter\Extensions\Servers\BloxentMachines\Keeper;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
use Paymenter\Extensions\Servers\BloxentMachines\Refused;
use Paymenter\Extensions\Servers\BloxentMachines\Unsure;

/**
 * Own nodes under Virtualizor. Written after the description of its admin API.
 * Every machine gets an account of its own there. That is how it is found again, and how it is known to be ours.
 */
class Virtualizor extends Cloud
{
    /** It sets these to nothing when a change does not name them, so they always go along. */
    private const array STAYS = ['acpi', 'apic', 'pae', 'pv_on_hvm', 'vnc', 'bios', 'tuntap', 'ppp', 'min_ram', 'freeze_fs_on_backup', 'load_balancer'];

    /** Their screens speak VNC. */
    private const array SCREENS = ['kvm', 'proxk', 'vzk', 'xen', 'xcp'];

    protected function means(int $status, string $code): string
    {
        return 'no';
    }

    /** One call. It always answers with 200: what went wrong stands in the answer. */
    private function ask(string $act, array $ask = [], array $post = []): array
    {
        $url = rtrim($this->is('url'), '/');
        preg_match('~^https://[^/\s?#]+$~i', $url) || throw new Refused('setup', 'Fill in the address of Virtualizor with its port for admins, like https://vz.example.com:4085');
        [$key, $pass] = [$this->is('user'), $this->is('secret')];
        $key !== '' && $pass !== '' || throw new Refused('setup', 'The API key and the API password are missing.');
        $salt = strtolower(Str::random(8));
        $ways = http_build_query(['act' => $act] + $ask + ['adminapikey' => $key, 'adminapipass' => $pass, 'api' => 'json', 'apikey' => $salt.md5($pass.$salt)]);
        try {
            $http = Http::asForm()->withOptions(['verify' => $this->trust()])->withoutRedirecting()->connectTimeout(8)->timeout(60);
            $answer = $post ? $http->post("$url/index.php?$ways", $post) : $http->get("$url/index.php?$ways");
        } catch (ConnectionException) {
            // Their address carries the password, so nothing of this error is passed on.
            throw new Unsure('Nobody answered.');
        }
        $said = $answer->json();
        if ($answer->status() >= 500) {
            throw new Unsure("It answered with {$answer->status()}.");
        }
        if (in_array($answer->status(), [401, 403], true) || $answer->redirect() || ($answer->successful() && ! is_array($said))) {
            throw new Refused('setup', 'Virtualizor does not let us in. Check the key, the password and from which addresses the key may be used.');
        }
        $answer->successful() && is_array($said) || throw new Refused($answer->status() === 429 ? 'slow' : 'no', "It answered with {$answer->status()}.");
        if (! empty($said['error'])) {
            $why = mb_substr(strip_tags(implode(' ', array_filter(Arr::flatten((array) $said['error']), is_string(...)))), 0, 300);
            throw new Refused(match (true) {
                (bool) preg_match('/api (key|pass)|log ?in|not allowed|permission/i', $why) => 'setup',
                (bool) preg_match('/locked|in progress|already running|another task/i', $why) => 'busy',
                (bool) preg_match('/not enough|insufficient|no (free|available|suitable)|no server|space left/i', $why) => 'full',
                default => 'no',
            }, $why ?: 'It said no.');
        }

        return $said;
    }

    public function hello(): string
    {
        return count($this->plans(true)).' plans can be sold.';
    }

    public function can(string $what, Machine $machine): bool
    {
        $kind = $this->plans()[(int) $machine->want('type')]['virt'] ?? '';

        return match ($what) {
            'password', 'drop' => true,
            'snapshots' => (int) $machine->want('snapshots', 0) > 0,
            'copies' => (int) $machine->want('copies', 0) > 0,
            'rescue' => in_array($kind, self::SCREENS, true),
            'discs' => $kind === 'kvm',
            'screen' => (int) $machine->want('screen', 0) > 0 && in_array($kind, self::SCREENS, true),
            default => false,
        };
    }

    public function most(Machine $machine, string $kind): int
    {
        return $kind === 'copies' ? ($this->can('copies', $machine) ? 99 : 0) : parent::most($machine, $kind);
    }

    private function remember(string $what, callable $do, bool $new = false): array
    {
        $name = "bxmachines:vz:$what:".hash('sha256', $this->is('url').$this->is('secret'));
        $new && Cache::forget($name);

        return Cache::remember($name, 300, $do);
    }

    /** All pages of a list. */
    private function pages(string $act, string $key, array $ask = [], int $from = 1): array
    {
        $out = [];
        for ($page = $from; $page < 100; $page++) {
            $more = (array) ($this->ask($act, $ask + ['page' => $page, 'reslen' => 200])[$key] ?? []);
            $new = array_diff_key($more, $out);
            $out += $more;
            if (count($more) < 200 || ! $new) {
                break;
            }
        }

        return $out;
    }

    private function plans(bool $new = false): array
    {
        return $this->remember('plans', fn (): array => collect($this->pages('plans', 'plans', from: 0))->keyBy(fn (array $one): int => (int) $one['plid'])->all(), $new);
    }

    /** The systems that fit to a plan. @return array<int, string> */
    private function templates(int $plan): array
    {
        $virt = $this->plans()[$plan]['virt'] ?? null;

        return $virt === null ? [] : collect($this->remember('systems', fn (): array => (array) ($this->ask('ostemplates')['ostemplates'] ?? [])))
            ->filter(fn (array $one): bool => in_array($virt, preg_split('/[\s,]+/', trim(($one['Nvirt'] ?? '').' '.($one['type'] ?? ''))), true))
            ->mapWithKeys(fn (array $one): array => [(int) $one['osid'] => ucfirst(trim(preg_replace(['/-(x86_64|x86|amd64|arm64)\b.*$/', '/-/'], ['', ' '], (string) $one['name'])))])->sort()->all();
    }

    public function fields(array $values): array
    {
        return [
            self::kind('Plan') + ['options' => collect($this->plans())->map(fn (array $one): string => "{$one['plan_name']} ({$one['virt']}): {$one['cores']} cores, ".round($one['ram'] / 1024, 1)." GB memory, {$one['space']} GB disk")->all(), 'description' => 'Plans are made in Virtualizor. Size, speed and traffic come from there.'],
            ['name' => 'place', 'type' => 'select', 'label' => 'Group of nodes', 'required' => true, 'options' => collect($this->remember('groups', fn (): array => $this->pages('servergroups', 'servergroups')))->mapWithKeys(fn (array $one): array => [(int) $one['sgid'] => $one['sg_name']])->all()],
            ['name' => 'systems', 'type' => 'select', 'label' => 'Systems', 'required' => true, 'multiple' => true, 'database_type' => 'array', 'options' => $this->templates((int) ($values['type'] ?? 0)), 'description' => 'They belong to the plan, so choose that first.'],
            ['name' => 'four', 'type' => 'number', 'label' => 'IPv4 addresses', 'default' => 1, 'min_value' => 0, 'max_value' => 32, 'required' => true],
            ['name' => 'six', 'type' => 'number', 'label' => 'IPv6 addresses', 'default' => 0, 'min_value' => 0, 'max_value' => 32, 'required' => true],
            ['name' => 'snapshots', 'type' => 'number', 'label' => 'Snapshots per machine', 'default' => 0, 'min_value' => 0, 'max_value' => 50, 'required' => true, 'description' => 'The plan in Virtualizor has to allow as many. 0 turns them off.'],
            ['name' => 'copies', 'type' => 'select', 'label' => 'Copies', 'default' => '0', 'required' => true, 'options' => ['0' => 'Off', '1' => 'On'], 'description' => 'The customer makes them and puts them back. The plan in Virtualizor needs a backup plan, and that decides how long they are kept.'],
            ['name' => 'screen', 'type' => 'select', 'label' => 'Screen', 'default' => '0', 'required' => true, 'options' => ['0' => 'Off', '1' => 'On'], 'description' => 'The line from this shop to your nodes is not encrypted there. Turn it on only when both are in one private network.'],
        ];
    }

    public function systems(array $product): array
    {
        return array_intersect_key($this->templates((int) ($product['type'] ?? 0)), array_flip(array_map(intval(...), (array) ($product['systems'] ?? []))));
    }

    // ---- Whose it is

    private static function tie(Machine $machine): string
    {
        return $machine->mark().'@shop.invalid';
    }

    /** The account of this machine there, when there is one. */
    private function person(Machine $machine): ?int
    {
        $id = Cache::get($name = "bxmachines:vz:{$machine->server_id}:person:{$machine->id}");
        if (! $id && $id = collect($this->ask('users', ['email' => self::tie($machine)])['users'] ?? [])->first(fn (array $one): bool => strtolower((string) ($one['email'] ?? '')) === self::tie($machine))['uid'] ?? null) {
            Cache::put($name, (int) $id, 86400);
        }

        return $id ? (int) $id : null;
    }

    /** The machine that belongs to this account, whatever happened to the answer. */
    private function lost(Machine $machine): ?int
    {
        $person = $this->person($machine);
        $is = $person ? collect($this->pages('vs', 'vs'))->first(fn (array $one): bool => (int) ($one['uid'] ?? 0) === $person) : null;

        return $is ? (int) $is['vpsid'] : null;
    }

    private function ours(Machine $machine): array
    {
        try {
            $is = $this->ask('managevps', ['vpsid' => (int) $machine->far_id])['vps'] ?? [];
        } catch (Refused $e) {
            // "No" has no number there. Whether it is gone is seen in the list of all machines.
            throw $e->reason === 'no' && ! $this->lost($machine) ? new Refused('gone', $e->getMessage()) : $e;
        }
        if (! is_array($is) || (int) ($is['vpsid'] ?? 0) !== (int) $machine->far_id) {
            throw $this->lost($machine) ? new Unsure('It did not say anything about this machine.') : new Refused('gone', 'It is not there any longer.');
        }
        (int) ($is['uid'] ?? 0) === $this->person($machine) || throw new Refused('foreign', "Number {$machine->far_id} is not {$machine->mark()} any longer.");

        return $is;
    }

    // ---- What runs there

    /** @return list<array<string, mixed>> the newest first */
    private function tasks(Machine $machine): array
    {
        return collect($this->ask('tasks', ['vpsid' => (int) $machine->far_id, 'reslen' => 20])['tasks'] ?? [])->filter(fn (mixed $one): bool => is_array($one) && (int) ($one['vpsid'] ?? 0) === (int) $machine->far_id)->sortByDesc(fn (array $one): int => (int) $one['actid'])->values()->all();
    }

    /** Null while it runs, nothing when it went well, else the reason. */
    private static function end(array $task): ?string
    {
        return match (true) {
            (int) ($task['status'] ?? 0) < 0 || ! empty($task['terminated']) => mb_substr(strip_tags((string) ($task['status_txt'] ?? '')), 0, 200) ?: 'It did not work there.',
            (int) ($task['progress'] ?? 0) >= 100 => '',
            // One that has not said anything for long will not any more.
            ! empty($task['not_updated']) => 'It stopped there in the middle.',
            default => null,
        };
    }

    private function busy(Machine $machine): bool
    {
        return (bool) array_filter($this->tasks($machine), fn (array $one): bool => self::end($one) === null);
    }

    /** Some changes name their job, others only leave it in the list. */
    private static function job(array $said): string
    {
        return ! empty($said['actid']) ? 'task:'.(int) $said['actid'] : 'since:'.(now()->timestamp - 5);
    }

    public function done(Machine $machine, string $job): ?string
    {
        [$kind, $id] = explode(':', $job, 2) + ['', ''];
        $all = array_filter($this->tasks($machine), fn (array $one): bool => $kind === 'task' ? (int) $one['actid'] === (int) $id : (int) ($one['time'] ?? 0) >= (int) $id);
        foreach ($all as $one) {
            if (($end = self::end($one)) !== '') {
                return $end;
            }
        }

        return '';
    }

    private function change(Machine $machine, array $is, array $what): array
    {
        return $this->ask('managevps', ['vpsid' => (int) $machine->far_id], ['editvps' => 1, 'vpsid' => (int) $machine->far_id] + $what + array_filter(Arr::only($is, self::STAYS), is_scalar(...)));
    }

    // ---- Making

    public function make(Machine $machine): bool
    {
        switch ($machine->at()) {
            case '':
                $machine->to('person');

                return false;
            case 'person':
                $this->person($machine) || $this->ask('adduser', [], ['adduser' => 1, 'newemail' => self::tie($machine), 'newpass' => Keeper::word().Keeper::word(), 'priority' => 0, 'fname' => 'Shop', 'lname' => $machine->mark()]);
                $this->person($machine) || throw new Refused('no', 'No account came back.');
                $machine->word || $machine->update(['word' => Keeper::word()]);
                $machine->to('create');

                return false;
            case 'create':
                $id = $this->lost($machine);
                $sent = $machine->memo['asked_at'] ?? null;
                if (! $id && $sent && $sent > now()->timestamp - self::SILENCE) {
                    // Nobody said whether it was made, and it may still turn up. A second one would belong to nobody.
                    return false;
                }
                if (! $id) {
                    $plan = $this->plans()[(int) $machine->want('type')] ?? throw new Refused('setup', 'This plan is not there any longer.');
                    $machine->to('create', ['asked_at' => now()->timestamp]);
                    $machine->sent();
                    try {
                        $said = $this->ask('addvs', [], ['addvps' => 1, 'node_select' => 1, 'server_group' => (int) $machine->want('place'), 'virt' => $plan['virt'], 'uid' => $this->person($machine), 'plid' => (int) $plan['plid'], 'osid' => (int) $machine->want('system'),
                            'hostname' => $this->host($machine), 'rootpass' => $machine->word, 'num_ips' => (int) $machine->want('four', 1), 'num_ips6' => (int) $machine->want('six', 0), 'noemail' => 1, 'vnc' => (int) in_array($plan['virt'], self::SCREENS, true)] + $this->key($machine, true));
                    } catch (Refused $e) {
                        $machine->update(['memo' => array_diff_key($machine->memo, ['asked_at' => 1])]);
                        throw $e;
                    }
                    $id = (int) ($said['vs_info']['vpsid'] ?? $said['newvs']['vpsid'] ?? 0) ?: $this->lost($machine);
                }
                if (! $id) {
                    return false;
                }
                $machine->update(['far_id' => (string) $id]);
                $machine->to('made', ['since' => now()->timestamp]);

                return false;
            case 'made':
                $is = $this->ours($machine);
                $end = collect($this->tasks($machine))->first(fn (array $one): bool => in_array($one['action'] ?? '', ['addvs', 'rebuildvs'], true));
                $end = $end ? self::end($end) : null;
                if ($end === null && ($this->busy($machine) || ($machine->memo['since'] ?? 0) > now()->timestamp - 60)) {
                    return false;
                }
                if ($end) {
                    // Half a machine is there. The system goes on it once more.
                    $machine->to('anew');
                    throw new Refused(preg_match('/space|not enough/i', $end) ? 'full' : 'no', $end);
                }
                $this->mine($machine, $is);
                $machine->to('settle');

                return false;

            case 'anew':
                $is = $this->ours($machine);
                if ($this->busy($machine)) {
                    return false;
                }
                $machine->next_word || $machine->update(['next_word' => Keeper::word()]);
                $machine->sent();
                $said = $this->ask('rebuild', [], ['reos' => 1, 'vpsid' => (int) $machine->far_id, 'osid' => (int) $machine->want('system'), 'newpass' => $machine->next_word, 'conf' => $machine->next_word, 'remove_old_ssh_keys' => 1, 'eu_send_rebuild_email' => 0] + $this->key($machine, false));
                $machine->to('renewed', ['job' => self::job($said)]);

                return false;
            case 'renewed':
                if ($this->waited($machine, 'anew')) {
                    $machine->update(['word' => $machine->next_word ?? $machine->word, 'next_word' => null]);
                    $this->mine($machine, $this->ours($machine));
                    $machine->to('settle');
                }

                return false;

            case 'size':
                // Memory and cores count from the next start, and a disk grows best at rest.
                if ($this->rests($machine)) {
                    $machine->to('sized', ['job' => self::job($this->change($machine, $this->ours($machine), ['plid' => (int) $machine->want('type'), 'apply_plan' => 1]))]);
                }

                return false;
            case 'sized':
                $this->waited($machine, 'size') && $machine->to('settle');

                return false;

            case 'back':
                $this->ours($machine);
                $id = (string) $machine->want('copy');
                collect($this->copies($machine))->contains('id', $id) || throw new Refused('gone', 'This copy is not there any more.');
                $new = str_starts_with($id, 'b');
                $said = $this->ask('vpsrestore', $new ? ['use_backuply' => 1] : [], ($new ? ['use_backuply' => 1, 'backuply_restore' => 1] : ['restore' => 1]) + ['bkid' => (int) substr($id, 1)]);
                $machine->to('been', ['job' => self::job(['actid' => $said['restore_actid'] ?? null])]);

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

    /** It wants a whole name with a dot. */
    private function host(Machine $machine): string
    {
        $host = (string) $machine->want('host');

        return str_contains($host, '.') ? $host : "$host.local";
    }

    /** It takes one key, the first. */
    private function key(Machine $machine, bool $new): array
    {
        $key = ((array) $machine->want('keys'))[0] ?? null;

        return $key === null ? [] : ['sshkey' => $key] + ($new ? ['ssh_options' => 'add_ssh_keys'] : []);
    }

    private function mine(Machine $machine, array $is): void
    {
        $all = array_filter(Arr::flatten([$is['ips'] ?? [], $is['ipv6'] ?? [], $is['ips6'] ?? []]), fn (mixed $one): bool => is_string($one) && filter_var($one, FILTER_VALIDATE_IP) !== false);
        $machine->update(['places' => array_values(array_unique($all)), 'node' => (string) ($is['serid'] ?? '')]);
    }

    public function wipe(Machine $machine): bool
    {
        if (! $machine->far_id) {
            $sent = $machine->memo['was']['asked_at'] ?? $machine->memo['asked_at'] ?? null;
            if ($id = $this->lost($machine)) {
                $machine->update(['far_id' => (string) $id]);

                return false;
            }
            if ($sent && $sent >= now()->timestamp - self::SILENCE) {
                return false;
            }

            return $this->forget($machine);
        }
        try {
            $this->ours($machine);
        } catch (Refused $e) {
            return $e->reason === 'gone' ? $this->forget($machine) : throw $e;
        }
        if (($machine->memo['wiped'] ?? 0) < now()->timestamp - 300) {
            $this->ask('vs', ['delete' => (int) $machine->far_id]);
            $machine->update(['memo' => ['wiped' => now()->timestamp] + ($machine->memo ?? [])]);
        }

        return false;
    }

    /** The account goes with its machine. When that does not work, an empty account is left and nothing else. */
    private function forget(Machine $machine): bool
    {
        try {
            if ($person = $this->person($machine)) {
                // Without the second word it would take every machine of the account along.
                $this->ask('users', [], ['delete' => $person, 'dont_delete_vms' => 1]);
            }
        } catch (Refused $e) {
            report($e);
        }
        Cache::forget("bxmachines:vz:{$machine->server_id}:person:{$machine->id}");

        return true;
    }

    // ---- Running

    public function look(Machine $machine): ?array
    {
        try {
            $is = $this->ours($machine);
        } catch (Refused $e) {
            return $e->reason === 'gone' ? null : throw $e;
        }
        $on = $this->ask('vs', ['vs_status' => (int) $machine->far_id])['status'][$machine->far_id] ?? null;
        // Newer ones tell more than the number.
        $on = is_array($on) ? $on['status'] ?? null : $on;

        return ['on' => $on === null ? null : (int) $on === 1, 'busy' => $this->busy($machine), 'cpu' => null, 'memory' => null, 'memory_all' => (int) ($is['ram'] ?? 0) * 1048576 ?: null, 'since' => null];
    }

    public function power(Machine $machine, string $what): ?string
    {
        // One that is paused there is off already.
        if (! empty($this->ours($machine)['suspended']) && in_array($what, ['shutdown', 'stop'], true)) {
            return null;
        }
        $do = ['start' => 'start', 'shutdown' => 'stop', 'restart' => 'restart', 'stop' => 'poweroff'][$what];

        return self::job($this->ask('vs', ['action' => $do, 'serid' => 0, 'vpsid' => (int) $machine->far_id]));
    }

    public function password(Machine $machine): array
    {
        $word = Keeper::word();

        return [$word, self::job($this->change($machine, $this->ours($machine), ['rootpass' => $word]))];
    }

    public function hold(Machine $machine, bool $on): void
    {
        if (empty($this->ours($machine)['suspended']) === $on) {
            $this->ask('vs', [$on ? 'suspend' : 'unsuspend' => (int) $machine->far_id]);
        }
    }

    // ---- Snapshots and copies

    /** @return list<array{id: string, name: string, at: ?int, size: ?float}> old and new kind together, the newest first */
    private function copies(Machine $machine): array
    {
        $out = [];
        foreach (['a' => [], 'b' => ['use_backuply' => 1]] as $kind => $more) {
            try {
                $all = $this->ask('vpsrestore', ['page' => 1], ['op' => 'get_backups', 'vpsid' => (int) $machine->far_id, 'reslen' => 99] + $more)['backup_list'] ?? [];
            } catch (Refused $e) {
                // Only one of the two kinds is set up on most nodes.
                if ($kind === 'b') {
                    continue;
                }
                throw $e;
            }
            foreach ((array) $all as $day => $some) {
                foreach ((array) $some as $one) {
                    if (is_array($one) && ! empty($one['bkid']) && (int) ($one['vpsid'] ?? 0) === (int) $machine->far_id) {
                        $out[] = ['id' => $kind.(int) $one['bkid'], 'name' => (string) ($one['note'] ?? ''), 'at' => (int) ($one['date'] ?? $day) ?: null, 'size' => is_numeric($one['size'] ?? null) ? (float) $one['size'] : null];
                    }
                }
            }
        }

        return collect($out)->sortByDesc('at')->values()->all();
    }

    private function shots(Machine $machine): array
    {
        return array_filter((array) ($this->ask('vps_snapshots', ['vpsid' => (int) $machine->far_id])['snapshots'] ?? []), fn (mixed $one): bool => is_array($one) && (int) $one['vpsid'] === (int) $machine->far_id);
    }

    public function kept(Machine $machine, string $kind): array
    {
        $this->ours($machine);

        return $kind === 'copies' ? $this->copies($machine) : collect($this->shots($machine))->where('status', '>=', 0)->sortByDesc('created')->map(fn (array $one): array => ['id' => (string) $one['ssid'], 'name' => (string) $one['name'], 'at' => (int) $one['created'] ?: null, 'size' => isset($one['size']) ? $one['size'] * 1073741824.0 : null])->values()->all();
    }

    public function keep(Machine $machine, string $kind, string $name): ?string
    {
        $this->ours($machine);

        return self::job($kind === 'copies'
            ? $this->ask('managevps', [], ['cbackup' => 1, 'vpsid' => (int) $machine->far_id, 'note' => $name])
            : $this->ask('vps_snapshots', ['vpsid' => (int) $machine->far_id], ['create_snapshot' => 1, 'name' => mb_substr($name ?: gmdate('Y-m-d H:i'), 0, 64)]));
    }

    public function back(Machine $machine, string $kind, string $id): ?string
    {
        $kind === 'snapshots' || throw new Refused('steps');
        $this->ours($machine);

        return self::job($this->ask('vps_snapshots', ['vpsid' => (int) $machine->far_id], ['rollback_snapshot' => $this->shot($machine, $id)]));
    }

    public function drop(Machine $machine, string $kind, string $id): ?string
    {
        $this->ours($machine);
        if ($kind === 'copies') {
            collect($this->copies($machine))->contains('id', $id) || throw new Refused('gone', 'This copy is not there any more.');
            $this->ask('vpsrestore', str_starts_with($id, 'b') ? ['use_backuply' => 1] : [], (str_starts_with($id, 'b') ? ['use_backuply' => 1, 'backuply_delete' => 1] : ['delete' => 1]) + ['bkid' => (int) substr($id, 1)]);

            return null;
        }

        return self::job($this->ask('vps_snapshots', ['vpsid' => (int) $machine->far_id], ['delete_snapshot' => $this->shot($machine, $id)]));
    }

    private function shot(Machine $machine, string $id): int
    {
        return collect($this->shots($machine))->contains(fn (array $one): bool => (string) $one['ssid'] === $id) ? (int) $id : throw new Refused('gone', 'This snapshot is not there any more.');
    }

    // ---- Repair

    public function rescue(Machine $machine, bool $on): array
    {
        $this->ours($machine);
        $word = $on ? Keeper::word() : null;

        return [$word, self::job($this->ask('managevps', ['vpsid' => (int) $machine->far_id], $on ? ['enable_rescue' => 1, 'rescue_pass' => $word, 'conf_rescue_pass' => $word] : ['disable_rescue' => 1]))];
    }

    public function discs(Machine $machine): array
    {
        // Those that customers brought belong to them.
        return $this->remember('discs', fn (): array => collect($this->ask('iso')['isos'] ?? [])->filter(fn (array $one): bool => empty($one['isuseriso']))->mapWithKeys(fn (array $one): array => [(string) $one['uuid'] => preg_replace('/\.iso$/i', '', (string) $one['name'])])->sort()->all());
    }

    public function disc(Machine $machine, ?string $id): ?string
    {
        $is = $this->ours($machine);
        $id === null || isset($this->discs($machine)[$id]) || throw new Refused('gone', 'This disc is not there.');

        return self::job($this->change($machine, $is, $id === null ? ['iso' => 0] : ['iso' => $id, 'bootord' => 'cdrom1,disk0']));
    }

    public function screen(Machine $machine): array
    {
        $this->ours($machine);
        $at = (array) ($this->ask('vnc', ['novnc' => (int) $machine->far_id])['info'] ?? []);
        $host = (string) ($at['vnc_hostname'] ?? '');
        $port = (int) ($at['port'] ?? 0);
        preg_match('/^[a-z0-9.:-]{1,253}$/i', $host) && $port >= 5900 && $port < 65536 || throw new Refused('no', 'No way to the screen came back.');

        return ['url' => '', 'word' => (string) ($at['password'] ?? ''), 'door' => ['host' => str_contains($host, ':') ? "[$host]" : $host, 'port' => $port, 'path' => '', 'heads' => [], 'ca' => true]];
    }
}
