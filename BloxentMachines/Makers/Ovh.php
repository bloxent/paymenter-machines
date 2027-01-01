<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Makers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Paymenter\Extensions\Servers\BloxentMachines\Keeper;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
use Paymenter\Extensions\Servers\BloxentMachines\Refused;
use Paymenter\Extensions\Servers\BloxentMachines\Unsure;

/**
 * VPS of OVHcloud. They are ordered and paid by the month, so an order is the one thing that must never happen twice:
 * everything goes into one cart, the cart is written down before it is paid, and a cart can only be paid once.
 */
class Ovh extends Cloud
{
    private const array AT = ['eu' => 'https://eu.api.ovh.com/v1', 'ca' => 'https://ca.api.ovh.com/v1', 'us' => 'https://api.us.ovhcloud.com/v1'];

    protected function base(): string
    {
        return self::AT[$this->is('region')] ?? self::AT['eu'];
    }

    protected function means(int $status, string $code): string
    {
        return match (true) {
            $status === 403 => 'setup', $status === 409 => 'busy', default => 'no',
        };
    }

    protected function says(Response $answer): string
    {
        return mb_substr(trim((string) ($answer->json('message') ?? $answer->reason())), 0, 300);
    }

    /** What everybody may ask. */
    private function open(string $path, array $ask = []): string
    {
        try {
            $answer = Http::acceptJson()->withoutRedirecting()->connectTimeout(8)->timeout(60)->get($this->base().$path, $ask);
        } catch (ConnectionException) {
            throw new Unsure('Nobody answered.');
        }

        return $answer->successful() ? $answer->body() : throw new Unsure("It answered with {$answer->status()}.");
    }

    protected function send(string $method, string $path, array $data = [], array $heads = []): array
    {
        return (array) $this->sign($method, $path, $data);
    }

    /** Every question is signed with the secret, which itself never leaves. */
    private function sign(string $method, string $path, array $data = []): mixed
    {
        [$key, $secret, $consumer] = [$this->is('user'), $this->is('secret'), $this->is('consumer')];
        $key !== '' && $secret !== '' && $consumer !== '' || throw new Refused('setup', 'OVHcloud needs three keys: the application key, its secret and the consumer key.');
        $url = $this->base().$path;
        $body = '';
        if ($method === 'get') {
            $url .= $data ? '?'.http_build_query($data) : '';
        } elseif ($data) {
            $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        // Their clock counts, not ours.
        $time = now()->timestamp + Cache::remember('bxmachines:ovh:clock:'.$this->is('region'), 3600, fn (): int => (int) $this->open('/auth/time') - now()->timestamp);
        $sign = '$1$'.sha1(implode('+', [$secret, $consumer, strtoupper($method), $url, $body, $time]));
        try {
            $http = Http::withHeaders(['X-Ovh-Application' => $key, 'X-Ovh-Consumer' => $consumer, 'X-Ovh-Timestamp' => (string) $time, 'X-Ovh-Signature' => $sign])->acceptJson()->withoutRedirecting()->connectTimeout(8)->timeout(60);
            $answer = ($body === '' ? $http : $http->withBody($body, 'application/json'))->send(strtoupper($method), $url);
        } catch (ConnectionException) {
            throw new Unsure('Nobody answered.');
        }
        if ($answer->successful()) {
            return $answer->json();
        }
        $said = $this->says($answer);
        $answer->status() >= 500 && throw new Unsure("It answered with {$answer->status()}. $said");
        throw new Refused(match ($answer->status()) {
            401 => 'setup', 404 => 'gone', 429 => 'slow', default => $this->means($answer->status(), ''),
        }, $said);
    }

    public function hello(): string
    {
        $this->sign('get', '/vps');

        return count($this->plans()).' models can be sold.';
    }

    public function can(string $what, Machine $machine): bool
    {
        return match ($what) {
            'names', 'drop' => true,
            'snapshots' => (int) $machine->want('snapshots', 0) > 0,
            default => false,
        };
    }

    /** There is room for exactly one. */
    public function most(Machine $machine, string $kind): int
    {
        return $kind === 'snapshots' && $this->can('snapshots', $machine) ? 1 : 0;
    }

    private function remember(string $what, callable $do, int $seconds = 3600): array
    {
        return Cache::remember("bxmachines:ovh:$what:".hash('sha256', $this->is('region').$this->is('user').$this->is('consumer')), $seconds, $do);
    }

    /** The country of the account: prices and carts belong to it. */
    private function country(): string
    {
        return $this->remember('country', fn (): array => [(string) ($this->send('get', '/me')['ovhSubsidiary'] ?? throw new Refused('setup', 'The account has no country.'))], 86400)[0];
    }

    private function plans(): array
    {
        return $this->remember('plans', fn (): array => collect(json_decode($this->open('/order/catalog/formatted/vpsPlans', ['ovhSubsidiary' => $this->country(), 'count' => 500]), true)['plans'] ?? [])
            // The others are old contracts and steps between two models.
            ->filter(fn (array $one): bool => (bool) preg_match('/^vps-\d{4}-model\d+$/', (string) $one['planCode']))->sortBy('planCode')
            ->mapWithKeys(fn (array $one): array => [$one['planCode'] => [
                'name' => $one['invoiceName'], 'cores' => $one['technical']['cpu']['cores'] ?? 0, 'memory' => $one['technical']['memory']['size'] ?? 0, 'disk' => $one['technical']['storage']['disks'][0]['capacity'] ?? 0,
                'price' => (collect($one['prices'] ?? [])->first(fn (array $one): bool => $one['mode'] === 'default' && ! $one['commitment'])['monthly'] ?? $one['monthly']) / 1e8, 'sign' => $one['currency'],
            ]])->all());
    }

    /** What their list says about one model. The list has many megabytes, so it is searched and not taken apart. */
    private function systemsOf(string $plan): array
    {
        return ! isset($this->plans()[$plan]) ? [] : $this->remember("systems-$plan", function () use ($plan): array {
            $all = $this->open('/order/catalog/public/vps', ['ovhSubsidiary' => $this->country()]);
            $at = strpos($all, '"planCode":"'.$plan.'"');
            $at !== false && preg_match('/"name":"vps_os"[^\[\]]*"values":(\[[^\]]*\])/', substr($all, $at, 40000), $is) || throw new Refused('no', 'The systems of this model are not in the list.');

            // Those that cost more, and those that do not know our way of setting a password.
            return array_values(array_filter(json_decode($is[1], true) ?: [], fn (string $one): bool => ! preg_match('/windows|cpanel|plesk|cloudlinux|bsd|rtm/i', $one)));
        }, 86400);
    }

    private function places(string $plan): array
    {
        return isset($this->plans()[$plan]) ? $this->remember("places-$plan", fn (): array => json_decode($this->open('/vps/order/rule/datacenter', ['ovhSubsidiary' => $this->country(), 'planCode' => $plan]), true)['datacenters'] ?? [], 300) : [];
    }

    public function fields(array $values): array
    {
        $plan = (string) ($values['type'] ?? '');

        return [
            self::kind('Model') + ['options' => array_map(fn (array $one): string => "{$one['name']}: {$one['cores']} cores, {$one['memory']} GB memory, {$one['disk']} GB disk, ".self::euro($one['price'], $one['sign']).' a month', $this->plans()), 'description' => 'Ordered with the preferred way to pay of your OVHcloud account, each month anew, without a minimum term. The right of withdrawal is waived, otherwise it is delivered late.'],
            ['name' => 'place', 'type' => 'select', 'label' => 'Place', 'required' => true, 'options' => collect($this->places($plan))->mapWithKeys(fn (array $one): array => [$one['datacenter'] => $one['datacenter'].(($one['linuxStatus'] ?? '') === 'available' ? '' : ', sold out now')])->all()],
            ['name' => 'systems', 'type' => 'select', 'label' => 'Systems', 'required' => true, 'multiple' => true, 'database_type' => 'array', 'options' => $plan === '' ? [] : array_combine($all = $this->systemsOf($plan), $all)],
            ['name' => 'snapshots', 'type' => 'select', 'label' => 'Snapshot', 'default' => '0', 'required' => true, 'options' => ['0' => 'Off', '1' => 'On'], 'description' => 'One per machine. OVHcloud may ask for more money for it.'],
            ['name' => 'limit', 'type' => 'number', 'label' => 'Highest price', 'required' => false, 'min_value' => 0, 'step' => '0.01', 'description' => 'Without tax, for the first month. When an order would cost more, nothing is ordered and you are told. Empty for no limit.'],
        ];
    }

    public function systems(array $product): array
    {
        $all = array_intersect($this->systemsOf((string) ($product['type'] ?? '')), (array) ($product['systems'] ?? []));

        return array_combine($all, $all);
    }

    private static function path(Machine $machine, string $rest = ''): string
    {
        return '/vps/'.rawurlencode((string) $machine->far_id).$rest;
    }

    private function ours(Machine $machine): array
    {
        $is = $this->send('get', self::path($machine));
        ($is['displayName'] ?? null) === $machine->mark() || throw new Refused('foreign', "{$machine->far_id} is not {$machine->mark()} any longer.");

        return $is;
    }

    private static function job(array $said): ?string
    {
        return isset($said['id']) ? (string) $said['id'] : null;
    }

    public function done(Machine $machine, string $job): ?string
    {
        try {
            $is = $this->send('get', self::path($machine, '/tasks/'.(int) $job))['state'] ?? '';
        } catch (Refused $e) {
            // Finished jobs are cleared away after a while.
            return $e->reason === 'gone' ? '' : throw $e;
        }

        return match ($is) {
            'done' => '', 'error', 'cancelled', 'blocked' => "The job ended with: $is.", default => null,
        };
    }

    // ---- Ordering

    /** One cart with everything in it, not paid yet. */
    private function cart(Machine $machine): string
    {
        $plan = (string) $machine->want('type');
        $place = (string) $machine->want('place');
        Cache::forget("bxmachines:ovh:places-$plan:".hash('sha256', $this->is('region').$this->is('user').$this->is('consumer')));
        (collect($this->places($plan))->firstWhere('datacenter', $place)['linuxStatus'] ?? '') === 'available' || throw new Refused('full', "This model is sold out in $place.");
        $cart = (string) ($this->send('post', '/order/cart', ['ovhSubsidiary' => $this->country(), 'description' => $machine->mark(), 'expire' => now()->addHours(6)->toIso8601String()])['cartId'] ?? throw new Refused('no', 'No cart came back.'));
        $this->send('post', "/order/cart/$cart/assign");
        $how = ['duration' => 'P1M', 'pricingMode' => 'default', 'quantity' => 1];
        $item = (int) ($this->send('post', "/order/cart/$cart/vps", ['planCode' => $plan] + $how)['itemId'] ?? throw new Refused('no', 'The model did not go into the cart.'));
        foreach (['vps_datacenter' => $place, 'vps_os' => (string) $machine->want('system')] as $label => $value) {
            $this->send('post', "/order/cart/$cart/item/$item/configuration", ['label' => $label, 'value' => $value]);
        }
        // Each part that has to be there, in its cheapest kind.
        foreach (collect($this->send('get', "/order/cart/$cart/vps/options", ['planCode' => $plan]))->groupBy('family') as $family => $all) {
            if (! $all->contains('mandatory', true) && ! ($family === 'snapshot' && $this->can('snapshots', $machine))) {
                continue;
            }
            $price = fn (array $one): int => (int) collect($one['prices'])->filter(fn (array $one): bool => $one['pricingMode'] === 'default' && in_array('renew', $one['capacities'], true))->min('priceInUcents');
            $best = ($family === 'os' ? $all->filter(fn (array $one): bool => str_contains($one['planCode'], 'linux')) : $all)->sortBy($price)->first();
            $best && $this->send('post', "/order/cart/$cart/vps/options", ['itemId' => $item, 'planCode' => $best['planCode']] + $how);
        }

        return $cart;
    }

    /** The order that came out of a cart whose answer was lost. Only when there is no doubt. */
    private function order(Machine $machine, int $since): ?int
    {
        $known = Machine::where('server_id', $machine->server_id)->whereKeyNot($machine->id)->get()->map(fn (Machine $one): int => (int) ($one->memo['order'] ?? $one->memo['was']['order'] ?? 0))->all();
        $new = [];
        foreach (array_diff((array) $this->sign('get', '/me/order', ['date.from' => now()->setTimestamp($since - 120)->toIso8601String()]), $known) as $id) {
            $names = $this->names((int) $id);
            // One that is delivered already belongs to a machine we know, or it is the one.
            if (collect($names)->contains(fn (string $one): bool => str_starts_with($one, 'vps') || $one === '*001') && Machine::where('server_id', $machine->server_id)->whereIn('far_id', $names)->doesntExist()) {
                $new[] = (int) $id;
            }
        }
        count($new) > 1 && throw new Refused('no', 'Several orders came in at once and nobody knows which one this is: '.implode(', ', $new).'. Nothing more was ordered. Look at them at OVHcloud.');

        return $new[0] ?? null;
    }

    /** @return list<string> */
    private function names(int $order): array
    {
        return collect((array) $this->sign('get', "/me/order/$order/details"))->map(fn (mixed $one): string => (string) ($this->send('get', "/me/order/$order/details/".(int) $one)['domain'] ?? ''))->filter()->unique()->values()->all();
    }

    /** The name of the machine, as soon as it has one. */
    private function named(int $order): ?string
    {
        return collect($this->names($order))->first(fn (string $one): bool => (bool) preg_match('/^vps[a-z0-9-]*\.[a-z0-9.-]+$/i', $one));
    }

    public function make(Machine $machine): bool
    {
        switch ($machine->at()) {
            case '':
            case 'cart':
                $machine->to('cart');
                $machine->to('pay', ['cart' => $this->cart($machine)]);

                return false;
            case 'pay':
                $cart = (string) $machine->memo['cart'];
                $asked = $machine->memo['asked_at'] ?? null;
                if ($asked) {
                    // It was sent, and nobody knows. A paid cart is closed, and that tells.
                    $order = $this->order($machine, $asked);
                    if ($order) {
                        $machine->to('paid', ['order' => $order]);

                        return false;
                    }
                    if ($asked > now()->timestamp - self::SILENCE) {
                        return false;
                    }
                    try {
                        $closed = (bool) ($this->send('get', "/order/cart/$cart")['readOnly'] ?? false);
                    } catch (Refused $e) {
                        $closed = $e->reason === 'gone' ?: throw $e;
                    }
                    $closed && throw new Refused('no', 'The order was sent, but it is not in the list of your orders. Nothing more was ordered. Look at it at OVHcloud.');
                }
                $costs = (float) ($this->send('get', "/order/cart/$cart/checkout")['prices']['withoutTax']['value'] ?? throw new Refused('no', 'No price came back.'));
                $limit = (float) $machine->want('limit', 0);
                if ($limit > 0 && $costs > $limit) {
                    $machine->to('cart');
                    throw new Refused('limit', 'The first month would cost '.number_format($costs, 2, '.', '').', and that is more than the highest price of this product. Nothing was ordered.');
                }
                $machine->to('pay', ['asked_at' => now()->timestamp]);
                $machine->sent();
                // When this says no, the next try looks first whether an earlier one went through.
                $said = $this->send('post', "/order/cart/$cart/checkout", ['autoPayWithPreferredPaymentMethod' => true, 'waiveRetractationPeriod' => true]);
                $machine->to('paid', ['order' => (int) ($said['orderId'] ?? throw new Unsure('No number of the order came back.'))]);

                return false;
            case 'paid':
                $order = (int) $machine->memo['order'];
                $is = (string) $this->sign('get', "/me/order/$order/status");
                in_array($is, ['cancelled', 'cancelling'], true) && throw new Refused('no', "The order $order was cancelled at OVHcloud.");
                if (in_array($is, ['notPaid', 'documentsRequested'], true) && ($machine->memo['asked_at'] ?? 0) < now()->timestamp - 900) {
                    throw new Refused('limit', "The order $order waits at OVHcloud for ".($is === 'notPaid' ? 'its payment.' : 'papers of yours.'));
                }
                $name = $is === 'delivered' || $is === 'delivering' ? $this->named($order) : null;
                if (! $name) {
                    return false;
                }
                $machine->update(['far_id' => $name]);
                $machine->to('name');

                return false;
            case 'name':
                try {
                    $this->send('put', self::path($machine), ['displayName' => $machine->mark()]);
                } catch (Refused $e) {
                    // Ordered, but not put up yet.
                    return $e->reason === 'gone' ? false : throw $e;
                }
                $machine->to('install');

                return false;

            case 'install':
            case 'anew':
                $is = $this->ours($machine);
                if (self::works($is)) {
                    return false;
                }
                $system = (string) $machine->want('system');
                $image = collect((array) $this->sign('get', self::path($machine, '/images/available')))->first(fn (mixed $id): bool => strcasecmp((string) ($this->send('get', self::path($machine, '/images/available/'.rawurlencode((string) $id)))['name'] ?? ''), $system) === 0) ?? throw new Refused('no', "This machine does not know the system $system.");
                $machine->next_word || $machine->update(['next_word' => Keeper::word()]);
                $machine->sent();
                $key = ((array) $machine->want('keys'))[0] ?? null;
                $said = $this->send('post', self::path($machine, '/rebuild'), ['imageId' => (string) $image, 'postInstallScript' => $this->script($machine)] + ($key ? ['publicSshKey' => $key, 'doNotSendPassword' => true] : []));
                $machine->to('installed', ['job' => self::job($said)]);

                return false;
            case 'installed':
                if (! $this->waited($machine, 'anew')) {
                    return false;
                }
                $machine->update(['word' => $machine->next_word ?? $machine->word, 'next_word' => null, 'places' => array_values(array_filter((array) $this->sign('get', self::path($machine, '/ips')), fn (mixed $one): bool => is_string($one) && filter_var($one, FILTER_VALIDATE_IP) !== false)), 'node' => (string) ($this->ours($machine)['zone'] ?? '')]);
                $machine->to('settle');

                return false;

            case 'size':
                $this->ours($machine);
                $to = (string) $machine->want('type');
                $asked = $machine->memo['asked_at'] ?? null;
                $plan = $this->plans()[$to] ?? throw new Refused('setup', 'This model is not there any longer.');
                if ($asked && $asked > now()->timestamp - self::SILENCE) {
                    // Sent, and nobody knows. When it went through, the machine grows.
                    $this->grown($machine, $plan) && $machine->to('settle');

                    return false;
                }
                collect((array) $this->sign('get', '/order/upgrade/vps/'.rawurlencode((string) $machine->far_id)))->contains('planCode', $to) || throw new Refused('no', "OVHcloud does not change this machine to {$plan['name']}. It can only grow.");
                $machine->to('size', ['asked_at' => now()->timestamp]);
                $machine->sent();
                $this->send('post', '/order/upgrade/vps/'.rawurlencode((string) $machine->far_id)."/$to", ['quantity' => 1, 'autoPayWithPreferredPaymentMethod' => true]);
                $machine->to('sized');

                return false;
            case 'sized':
                if (! self::works($this->ours($machine)) && $this->grown($machine, $plan = $this->plans()[(string) $machine->want('type')] ?? [])) {
                    $machine->to('settle');
                }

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

    private function grown(Machine $machine, array $plan): bool
    {
        $is = $this->ours($machine);

        return $plan && (int) ($is['vcore'] ?? 0) === (int) $plan['cores'] && (int) round(($is['memoryLimit'] ?? 0) / 1024) === (int) $plan['memory'];
    }

    /** Runs once on the first start. Programs on the machine could read it, so the password is in it as a hash only. */
    private function script(Machine $machine): string
    {
        $hash = escapeshellarg(crypt((string) $machine->next_word, '$6$'.bin2hex(random_bytes(8)).'$'));
        $all = ['#!/bin/bash', "usermod -p $hash root", 'first=$(getent passwd 1000 | cut -d: -f1); [ -n "$first" ] && usermod -p "!" "$first"', 'mkdir -p -m 700 /root/.ssh'];
        foreach ((array) $machine->want('keys') as $key) {
            $all[] = 'echo '.escapeshellarg($key).' >> /root/.ssh/authorized_keys';
        }

        return implode("\n", [...$all, 'chmod 600 /root/.ssh/authorized_keys 2>/dev/null', 'hostnamectl set-hostname '.escapeshellarg((string) $machine->want('host')),
            'mkdir -p /etc/ssh/sshd_config.d', "printf 'PermitRootLogin yes\\nPasswordAuthentication yes\\n' > /etc/ssh/sshd_config.d/00-shop.conf", 'systemctl restart ssh 2>/dev/null || systemctl restart sshd', ''])."exit 0\n";
    }

    // ---- The end

    /** It ends with the month that is paid. Until then it is off. */
    public function wipe(Machine $machine): bool
    {
        if (! $machine->far_id) {
            $was = ($machine->memo ?? []) + ($machine->memo['was'] ?? []);
            $order = $was['order'] ?? null;
            if (! $order && empty($was['asked_at'])) {
                return true;
            }
            $order ??= $this->order($machine, $was['asked_at']);
            if (! $order) {
                return $was['asked_at'] < now()->timestamp - self::SILENCE;
            }
            if (in_array($this->sign('get', "/me/order/$order/status"), ['cancelled', 'cancelling'], true)) {
                return true;
            }
            if ($name = $this->named((int) $order)) {
                $machine->far_id = $name;
                try {
                    $this->send('put', self::path($machine), ['displayName' => $machine->mark()]);
                    $machine->save();
                } catch (Refused $e) {
                    // Not put up yet: the next look tries again.
                    $machine->far_id = null;
                    $e->reason === 'gone' || throw $e;
                }
            }

            return false;
        }
        try {
            $is = $this->ours($machine);
            $renew = $this->send('get', self::path($machine, '/serviceInfos'))['renew'] ?? [];
            if (empty($renew['deleteAtExpiration'])) {
                $this->send('put', self::path($machine, '/serviceInfos'), ['renew' => ['automatic' => false, 'deleteAtExpiration' => true, 'forced' => false]]);

                return false;
            }
            if (($is['state'] ?? '') !== 'stopped') {
                self::works($is) || $this->send('post', self::path($machine, '/stop'));

                return false;
            }
        } catch (Refused $e) {
            return $e->reason === 'gone' ?: throw $e;
        }

        return true;
    }

    // ---- Running

    private static function works(array $is): bool
    {
        return in_array($is['state'] ?? '', ['backuping', 'installing', 'maintenance', 'rebooting', 'stopping', 'upgrading'], true);
    }

    public function look(Machine $machine): ?array
    {
        try {
            $is = $this->ours($machine);
        } catch (Refused $e) {
            return $e->reason === 'gone' ? null : throw $e;
        }

        return ['on' => in_array($is['state'] ?? '', ['running', 'rescued', 'backuping'], true), 'busy' => self::works($is), 'cpu' => null, 'memory' => null, 'memory_all' => (int) ($is['memoryLimit'] ?? 0) * 1048576 ?: null, 'since' => null];
    }

    public function power(Machine $machine, string $what): ?string
    {
        $is = $this->ours($machine);
        if (($is['state'] ?? '') === ($what === 'start' ? 'running' : 'stopped') && $what !== 'restart') {
            return null;
        }

        return self::job($this->send('post', self::path($machine, ['start' => '/start', 'shutdown' => '/stop', 'restart' => '/reboot', 'stop' => '/stop'][$what])));
    }

    public function name(Machine $machine, string $address, string $name): ?string
    {
        $this->ours($machine);
        $this->send('put', self::path($machine, '/ips/'.rawurlencode($address)), ['reverse' => $name]);

        return null;
    }

    // ---- The one snapshot

    public function kept(Machine $machine, string $kind): array
    {
        $this->ours($machine);
        try {
            $is = $this->send('get', self::path($machine, '/snapshot'));
        } catch (Refused $e) {
            return $e->reason === 'gone' ? [] : throw $e;
        }

        return empty($is['creationDate']) ? [] : [['id' => (string) (strtotime((string) $is['creationDate']) ?: 1), 'name' => (string) ($is['description'] ?? ''), 'at' => strtotime((string) $is['creationDate']) ?: null, 'size' => null]];
    }

    private function same(Machine $machine, string $kind, string $id): void
    {
        $kind === 'snapshots' || throw new Refused('cannot');
        // Another one may have taken its place since the page was opened.
        ($this->kept($machine, $kind)[0]['id'] ?? null) === $id || throw new Refused('gone', 'This snapshot is not there any more.');
    }

    public function keep(Machine $machine, string $kind, string $name): ?string
    {
        $kind === 'snapshots' || throw new Refused('cannot');
        $this->ours($machine);

        return self::job($this->send('post', self::path($machine, '/createSnapshot'), ['description' => $name]));
    }

    public function back(Machine $machine, string $kind, string $id): ?string
    {
        $this->same($machine, $kind, $id);

        return self::job($this->send('post', self::path($machine, '/snapshot/revert')));
    }

    public function drop(Machine $machine, string $kind, string $id): ?string
    {
        $this->same($machine, $kind, $id);

        return self::job($this->send('delete', self::path($machine, '/snapshot')));
    }
}
