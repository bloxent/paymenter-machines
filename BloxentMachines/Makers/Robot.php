<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Makers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Paymenter\Extensions\Servers\BloxentMachines\Keeper;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
use Paymenter\Extensions\Servers\BloxentMachines\Refused;
use Paymenter\Extensions\Servers\BloxentMachines\Unsure;

/** Whole servers of Hetzner, over the web service of Robot. An order cannot be taken back, so it is never sent twice. */
class Robot extends Cloud
{
    protected const string BASE = 'https://robot-ws.your-server.de';

    /** So long an installation runs after the server has gone into it, in seconds. */
    private const int INSTALLS = 480;

    protected function means(int $status, string $code): string
    {
        return match (true) {
            $code === 'RATE_LIMIT_EXCEEDED' => 'slow',
            $status === 403 => 'setup', $status === 409 => 'busy', default => 'no',
        };
    }

    protected function send(string $method, string $path, array $data = [], array $heads = []): array
    {
        $this->is('user') !== '' && $this->is('secret') !== '' || throw new Refused('setup', 'The user of the web service and its password are missing.');
        // After three wrong passwords Hetzner locks the whole address out, so a wrong one is not tried again and again.
        $shut = 'bxmachines:robot:shut:'.hash('sha256', $this->is('user').$this->is('secret'));
        Cache::has($shut) && throw new Refused('setup', 'The user or the password of the web service is wrong. It is tried again in ten minutes.');
        try {
            $answer = Http::withBasicAuth($this->is('user'), $this->is('secret'))->asForm()->acceptJson()->withoutRedirecting()->connectTimeout(8)->timeout(60)->$method($this->base().$path, $data);
        } catch (ConnectionException) {
            throw new Unsure('Nobody answered.');
        }
        if ($answer->successful()) {
            return (array) $answer->json();
        }
        $code = (string) $answer->json('error.code');
        $said = mb_substr(trim($this->says($answer).' '.implode(', ', array_filter([...(array) $answer->json('error.missing'), ...array_keys((array) $answer->json('error.invalid'))], is_string(...)))), 0, 300);
        if ($answer->status() === 401) {
            Cache::put($shut, true, 600);
            throw new Refused('setup', 'The user or the password of the web service is wrong.');
        }
        $answer->status() >= 500 && throw new Unsure("It answered with {$answer->status()}. $said");
        throw new Refused(match (true) {
            str_ends_with($code, '_NOT_AVAILABLE') => 'cannot',
            $answer->status() === 404 => 'gone',
            default => $this->means($answer->status(), $code),
        }, $said);
    }

    public function hello(): string
    {
        return count($this->products(true)).' servers can be sold.';
    }

    public function can(string $what, Machine $machine): bool
    {
        return in_array($what, ['names', 'rescue'], true);
    }

    private function products(bool $new = false): array
    {
        $name = 'bxmachines:robot:products:'.hash('sha256', $this->is('user').$this->is('secret'));
        $new && Cache::forget($name);

        return Cache::remember($name, 1800, fn (): array => collect($this->send('get', '/order/server/product'))->pluck('product')->keyBy('id')->all());
    }

    /** What the first month costs there without tax, and how much of it comes only once. @return array{0: float, 1: float} */
    private static function costs(array $product, string $place, bool $four): array
    {
        $sum = [0.0, 0.0];
        foreach ([$product, ...($four ? array_filter($product['orderable_addons'] ?? [], fn (array $one): bool => $one['id'] === 'primary_ipv4') : [])] as $one) {
            $at = collect($one['prices'] ?? [])->firstWhere('location', $place) ?? throw new Refused('full', "There is no {$product['name']} in $place.");
            $sum[0] += (float) $at['price']['net'];
            $sum[1] += (float) $at['price_setup']['net'];
        }

        return $sum;
    }

    public function fields(array $values): array
    {
        $is = $this->products()[(string) ($values['type'] ?? '')] ?? [];

        return [
            self::kind('Server') + ['options' => collect($this->products())->map(function (array $one): string {
                $place = (string) ($one['location'][0] ?? '');
                [$month, $once] = self::costs($one, $place, false);

                return "{$one['name']}: ".implode(', ', array_slice((array) $one['description'], 0, 3)).', '.self::euro($month, 'EUR').' a month'.($once > 0 ? ', '.self::euro($once, 'EUR').' once' : '');
            })->all(), 'description' => 'Ordered on your account at Hetzner. An order cannot be taken back.'],
            ['name' => 'place', 'type' => 'select', 'label' => 'Place', 'required' => true, 'options' => array_combine($all = (array) ($is['location'] ?? []), $all)],
            ['name' => 'systems', 'type' => 'select', 'label' => 'Systems', 'required' => true, 'multiple' => true, 'database_type' => 'array', 'options' => self::dists($is)],
            ['name' => 'four', 'type' => 'select', 'label' => 'IPv4 address', 'default' => '1', 'required' => true, 'options' => ['1' => 'Yes, for its own price', '0' => 'No, only IPv6']],
            ['name' => 'limit', 'type' => 'number', 'label' => 'Highest price', 'required' => false, 'min_value' => 0, 'step' => '0.01', 'description' => 'Without tax, the first month and what comes once. When an order would cost more, nothing is ordered and you are told. Empty for no limit.'],
        ];
    }

    private static function dists(array $product): array
    {
        $all = array_values(array_filter((array) ($product['dist'] ?? []), fn (string $one): bool => ! preg_match('/rescue|windows|plesk|cpanel/i', $one)));

        return array_combine($all, $all);
    }

    public function systems(array $product): array
    {
        return array_intersect_key(self::dists($this->products()[(string) ($product['type'] ?? '')] ?? []), array_flip((array) ($product['systems'] ?? [])));
    }

    private static function path(Machine $machine, string $what = 'server', string $rest = ''): string
    {
        return "/$what/".(int) $machine->far_id.$rest;
    }

    private function ours(Machine $machine): array
    {
        $is = $this->send('get', self::path($machine))['server'] ?? [];
        ($is['server_name'] ?? null) === $machine->mark() || throw new Refused('foreign', "Server {$machine->far_id} is not {$machine->mark()} any longer.");

        return $is;
    }

    public function done(Machine $machine, string $job): ?string
    {
        return '';
    }

    /** The order whose answer was lost. Only when there is no doubt. */
    private function order(Machine $machine, array $was): ?string
    {
        [$known, $waits] = $this->others($machine);
        try {
            $all = $this->send('get', '/order/server/transaction');
        } catch (Refused $e) {
            // So they say that there is none.
            $all = $e->reason === 'gone' ? [] : throw $e;
        }
        $new = collect($all)->pluck('transaction')->filter(fn (array $one): bool => strtotime((string) $one['date']) >= $was['asked_at'] - 120
            && ($one['product']['id'] ?? null) === $machine->want('type') && ($one['product']['location'] ?? null) === $machine->want('place') && ($one['product']['dist'] ?? null) === $machine->want('system')
            && ($one['status'] ?? '') !== 'cancelled' && ! in_array((string) $one['id'], $known, true) && ! in_array((string) ($one['server_number'] ?? ''), $known, true));

        return $this->only($new->pluck('id')->map(strval(...))->values()->all(), $waits);
    }

    public function make(Machine $machine): bool
    {
        switch ($machine->at()) {
            case '':
            case 'order':
                if ($asked = $machine->memo['asked_at'] ?? null) {
                    if ($id = $this->order($machine, $machine->memo)) {
                        $machine->to('ordered', ['order' => $id]);

                        return false;
                    }
                    if ($asked > now()->timestamp - self::SILENCE) {
                        return false;
                    }
                }
                [$type, $place, $four] = [(string) $machine->want('type'), (string) $machine->want('place'), (bool) (int) $machine->want('four', 1)];
                $is = $this->products(true)[$type] ?? throw new Refused('full', "Hetzner does not offer $type at the moment.");
                $costs = array_sum(self::costs($is, $place, $four));
                $limit = (float) $machine->want('limit', 0);
                $limit > 0 && $costs > $limit && throw new Refused('limit', 'The first month would cost '.number_format($costs, 2, '.', '').', and that is more than the highest price of this product. Nothing was ordered.');
                // A new one each time it is sent, so that an order nobody knew about opens to nobody.
                $machine->update(['word' => Keeper::word()]);
                $machine->to('order', ['asked_at' => now()->timestamp]);
                $machine->sent();
                try {
                    // No remark goes along: with one the order waits for a person at Hetzner.
                    $said = $this->send('post', '/order/server/transaction', ['product_id' => $type, 'location' => $place, 'dist' => (string) $machine->want('system'), 'lang' => 'en', 'password' => $machine->word] + ($four ? ['addon' => ['primary_ipv4']] : []));
                } catch (Refused $e) {
                    $machine->update(['memo' => array_diff_key($machine->memo, ['asked_at' => 1])]);
                    throw $e;
                }
                $machine->to('ordered', ['order' => (string) ($said['transaction']['id'] ?? throw new Unsure('No number of the order came back.'))]);

                return false;
            case 'ordered':
                $is = $this->send('get', '/order/server/transaction/'.rawurlencode((string) $machine->memo['order']))['transaction'] ?? [];
                ($is['status'] ?? '') === 'cancelled' && throw new Refused('no', "The order {$machine->memo['order']} was cancelled at Hetzner.");
                if (($is['status'] ?? '') !== 'ready' || empty($is['server_number'])) {
                    return false;
                }
                $machine->update(['far_id' => (string) $is['server_number']]);
                $machine->to('name');

                return false;
            case 'name':
                self::free($machine, (string) ($this->send('get', self::path($machine))['server']['server_name'] ?? ''));
                $this->send('post', self::path($machine), ['server_name' => $machine->mark()]);
                $this->mine($machine);

                return true;

            case 'anew':
                $this->ours($machine);
                // The password of the installation comes from them.
                $machine->sent();
                $said = $this->send('post', self::path($machine, 'boot', '/linux'), ['dist' => (string) $machine->want('system'), 'lang' => 'en'])['linux'] ?? [];
                $machine->update(['next_word' => (string) ($said['password'] ?? throw new Refused('no', 'No password came back.'))]);
                $machine->to('restart');

                return false;
            case 'restart':
                $this->reset($machine, ['hw', 'power_long', 'sw']);
                $machine->to('installs', ['since' => now()->timestamp]);

                return false;
            case 'installs':
                // It switches itself off as soon as the server has started into it. What comes then takes a while and says nothing.
                if (! empty($this->send('get', self::path($machine, 'boot', '/linux'))['linux']['active'])) {
                    $machine->memo['since'] < now()->timestamp - 3600 && throw new Refused('no', 'The server did not start into the installation.');

                    return false;
                }
                if (! isset($machine->memo['in'])) {
                    $machine->to('installs', ['in' => now()->timestamp]);
                }
                if ($machine->memo['in'] > now()->timestamp - self::INSTALLS) {
                    return false;
                }
                $machine->update(['word' => $machine->next_word ?? $machine->word, 'next_word' => null]);
                $this->mine($machine);

                return true;

            case 'size':
                throw new Refused('no', 'A whole server cannot grow. Sell the customer another one.');
        }
        throw new Refused('no', 'Nobody knows this step: '.$machine->at());
    }

    private function mine(Machine $machine): void
    {
        $is = $this->ours($machine);
        $machine->update(['places' => array_values(array_unique(array_filter([$is['server_ip'] ?? null, ...(array) ($is['ip'] ?? []), $is['server_ipv6_net'] ?? null]))), 'node' => (string) ($is['dc'] ?? '')]);
    }

    /** The first of these ways that this server has. */
    private function reset(Machine $machine, array $ways): void
    {
        $has = $this->send('get', self::path($machine, 'reset'))['reset']['type'] ?? [];
        $way = array_values(array_intersect($ways, $has))[0] ?? throw new Refused('cannot', 'This server cannot do that from afar.');
        $this->send('post', self::path($machine, 'reset'), ['type' => $way]);
    }

    /** Not every server can tell. */
    private function on(Machine $machine): ?bool
    {
        try {
            $is = strtolower((string) ($this->send('get', self::path($machine, 'reset'))['reset']['operating_status'] ?? ''));
        } catch (Refused $e) {
            return $e->reason === 'cannot' ? null : throw $e;
        }

        return in_array($is, ['', 'not supported', 'unknown'], true) ? null : $is === 'running';
    }

    /** Whether it can be switched off for sure: it tells, and the button can be held. */
    private function off(Machine $machine): bool
    {
        try {
            return $this->on($machine) !== null && in_array('power_long', $this->send('get', self::path($machine, 'reset'))['reset']['type'] ?? [], true);
        } catch (Refused $e) {
            return $e->reason === 'cannot' ? false : throw $e;
        }
    }

    public function look(Machine $machine): ?array
    {
        try {
            $is = $this->ours($machine);
        } catch (Refused $e) {
            return $e->reason === 'gone' ? null : throw $e;
        }

        // A paused one without that button runs, but in the system for repairs.
        return ['on' => $machine->held && ! $this->off($machine) ? null : $this->on($machine), 'busy' => ($is['status'] ?? 'ready') !== 'ready', 'cpu' => null, 'memory' => null, 'memory_all' => null, 'since' => null];
    }

    public function power(Machine $machine, string $what): ?string
    {
        $this->ours($machine);
        if ($what === 'restart') {
            $this->reset($machine, ['hw', 'sw']);

            return null;
        }
        // The button does both, so nobody presses it without knowing what it will do.
        $on = $this->on($machine) ?? throw new Refused('cannot', 'This server does not tell whether it is on.');
        if ($on !== ($what === 'start')) {
            $this->reset($machine, $what === 'stop' ? ['power_long'] : ['power']);
        }

        return null;
    }

    /** One that cannot be switched off from afar waits in the small system for repairs instead. */
    public function hold(Machine $machine, bool $on): void
    {
        $this->ours($machine);
        $this->off($machine) || $this->rescue($machine, $on);
    }

    public function rescue(Machine $machine, bool $on): array
    {
        $this->ours($machine);
        $is = $this->send('get', self::path($machine, 'boot', '/rescue'))['rescue'] ?? [];
        $word = null;
        if (! empty($is['active'])) {
            $this->send('delete', self::path($machine, 'boot', '/rescue'));
        }
        if ($on) {
            $word = (string) ($this->send('post', self::path($machine, 'boot', '/rescue'), ['os' => 'linux'])['rescue']['password'] ?? '');
            $word !== '' || throw new Refused('no', 'No password came back.');
        }
        $this->reset($machine, ['hw', 'sw']);

        return [$word, null];
    }

    public function name(Machine $machine, string $address, string $name): ?string
    {
        $this->ours($machine);
        $this->send('post', '/rdns/'.rawurlencode($address), ['ptr' => $name]);

        return null;
    }

    /** Cancelled for the first day that is possible. Until then nobody gets in. */
    public function wipe(Machine $machine): bool
    {
        if (! $machine->far_id) {
            $was = ($machine->memo ?? []) + ($machine->memo['was'] ?? []);
            if (empty($was['asked_at'])) {
                return true;
            }
            $order = $was['order'] ?? $this->order($machine, $was);
            if (! $order) {
                return $was['asked_at'] < now()->timestamp - self::SILENCE;
            }
            $is = $this->send('get', '/order/server/transaction/'.rawurlencode((string) $order))['transaction'] ?? [];
            if (($is['status'] ?? '') === 'cancelled') {
                return true;
            }
            if (($is['status'] ?? '') === 'ready' && ! empty($is['server_number'])) {
                self::free($machine, (string) ($this->send('get', '/server/'.(int) $is['server_number'])['server']['server_name'] ?? ''));
                $this->send('post', '/server/'.(int) $is['server_number'], ['server_name' => $machine->mark()]);
                $machine->update(['far_id' => (string) $is['server_number']]);
            }

            return false;
        }
        try {
            $this->ours($machine);
            $is = $this->send('get', self::path($machine, 'server', '/cancellation'))['cancellation'] ?? [];
            if (empty($is['cancelled'])) {
                $day = (string) ($is['earliest_cancellation_date'] ?? '');
                $this->send('post', self::path($machine, 'server', '/cancellation'), ['cancellation_date' => $day === '' || $day <= now()->toDateString() ? 'now' : $day] + (empty($is['reservation_possible']) ? [] : ['reserve_location' => 'false']));

                return false;
            }
            if (empty($machine->memo['shut'])) {
                if ($this->off($machine)) {
                    if ($this->on($machine)) {
                        // Looked at again before this counts as done.
                        $this->reset($machine, ['power_long']);

                        return false;
                    }
                } else {
                    $this->rescue($machine, true);
                }
                $machine->update(['memo' => ['shut' => true] + ($machine->memo ?? [])]);
            }
        } catch (Refused $e) {
            return $e->reason === 'gone' ?: throw $e;
        }

        return true;
    }
}
