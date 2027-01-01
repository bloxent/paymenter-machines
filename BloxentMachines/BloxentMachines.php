<?php

namespace Paymenter\Extensions\Servers\BloxentMachines;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Server;
use App\Helpers\ExtensionHelper;
use App\Models\Product;
use App\Models\Service;
use Exception;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\BloxentMachines\Livewire\Panel;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Address;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;

#[ExtensionMeta(
    name: 'Machines',
    description: 'Sell whole servers: on your own Proxmox, VirtFusion or Virtualizor, at Hetzner, OVHcloud, DigitalOcean or Linode.',
    version: '0.11.1',
    author: 'Bloxent by Zrzur',
    url: 'https://github.com/bloxent/paymenter-machines',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMjggMTI4IiBmaWxsPSJub25lIj48cmVjdCB4PSIxMiIgeT0iMTIiIHdpZHRoPSIxMDQiIGhlaWdodD0iMzAiIHJ4PSIxMCIgZmlsbD0iIzhFODdFMCIvPjxyZWN0IHg9IjEyIiB5PSI0OSIgd2lkdGg9IjEwNCIgaGVpZ2h0PSIzMCIgcng9IjEwIiBmaWxsPSIjNTc1MTk5Ii8+PHJlY3QgeD0iMTIiIHk9Ijg2IiB3aWR0aD0iMTA0IiBoZWlnaHQ9IjMwIiByeD0iMTAiIGZpbGw9IiM4RTg3RTAiLz48Y2lyY2xlIGN4PSIyOCIgY3k9IjI3IiByPSI1LjUiIGZpbGw9IiNGMkFCNjIiLz48Y2lyY2xlIGN4PSIyOCIgY3k9IjY0IiByPSI1LjUiIGZpbGw9IiNGMkFCNjIiLz48Y2lyY2xlIGN4PSIyOCIgY3k9IjEwMSIgcj0iNS41IiBmaWxsPSIjRjJBQjYyIi8+PHJlY3QgeD0iNjYiIHk9IjIzLjUiIHdpZHRoPSIzNiIgaGVpZ2h0PSI3IiByeD0iMy41IiBmaWxsPSIjRUFFNkZDIi8+PHJlY3QgeD0iNjYiIHk9IjYwLjUiIHdpZHRoPSIzNiIgaGVpZ2h0PSI3IiByeD0iMy41IiBmaWxsPSIjRUFFNkZDIi8+PHJlY3QgeD0iNjYiIHk9Ijk3LjUiIHdpZHRoPSIzNiIgaGVpZ2h0PSI3IiByeD0iMy41IiBmaWxsPSIjRUFFNkZDIi8+PC9zdmc+',
)]
class BloxentMachines extends Server
{
    private const string PATH = 'extensions/Servers/BloxentMachines/database/migrations';

    public function getConfig($values = []): array
    {
        return [
            ['name' => 'kind', 'type' => 'select', 'label' => 'Where the machines are made', 'options' => array_map(fn (array $one): string => $one[0], Maker::KINDS), 'required' => true, 'description' => 'Add one server here for every cluster or account.'],
            ['name' => 'secret', 'type' => 'password', 'label' => 'Token', 'required' => true, 'encrypted' => true, 'description' => 'Proxmox: the secret of the API token. Virtualizor: the API password. OVHcloud: the application secret. Hetzner Robot: the password of the web service. The others: an API token that may read and write. It can make and delete machines: give it to nobody.'],
            ['name' => 'url', 'type' => 'text', 'label' => 'Address', 'required' => false, 'placeholder' => 'https://pve.example.com:8006', 'description' => 'Only for your own nodes: where Proxmox, VirtFusion or Virtualizor answers. Virtualizor: with its port for admins, like https://vz.example.com:4085'],
            ['name' => 'user', 'type' => 'text', 'label' => 'Name of the token or key', 'required' => false, 'placeholder' => 'shop@pve!bloxent', 'description' => 'Proxmox: a user and a token of their own, with rights only on what is sold. Virtualizor: the API key. OVHcloud: the application key. Hetzner Robot: the user of the web service.'],
            ['name' => 'consumer', 'type' => 'password', 'label' => 'Consumer key', 'required' => false, 'encrypted' => true, 'description' => 'Only OVHcloud. Made together with the other two at api.ovh.com/createToken. It needs GET, POST and PUT on /vps, /vps/* and /order/*, DELETE on /vps/*, and GET on /me and /me/order*.'],
            ['name' => 'region', 'type' => 'select', 'label' => 'Your OVHcloud account is in', 'default' => 'eu', 'required' => false, 'options' => ['eu' => 'Europe', 'ca' => 'Canada, Asia, Australia', 'us' => 'United States'], 'description' => 'Only OVHcloud.'],
            ['name' => 'ca', 'type' => 'textarea', 'label' => 'Certificate of your nodes', 'required' => false, 'description' => 'Only for your own nodes, and only when the browser warns about their address. Proxmox: the content of /etc/pve/pve-root-ca.pem. Never a key.'],
            ['name' => 'login', 'type' => 'text', 'label' => 'First user on a machine', 'default' => 'root', 'required' => false, 'validation' => 'nullable|regex:/^[a-z][a-z0-9_-]{0,30}$/', 'description' => 'Only virtual machines on Proxmox.'],
            ['name' => 'guard', 'type' => 'checkbox', 'label' => 'A machine may only use its own addresses', 'default' => true, 'required' => false, 'description' => 'Only Proxmox. It works when the firewall of the data center is on.'],
            ['name' => 'last', 'type' => 'checkbox', 'label' => 'A last copy before a machine is deleted', 'default' => true, 'required' => false, 'description' => 'Only Proxmox, for products with a storage for copies.'],
            ['name' => 'days', 'type' => 'number', 'label' => 'Days before a machine is deleted', 'default' => 7, 'min_value' => 0, 'max_value' => 60, 'required' => false, 'description' => 'When a service ends, its machine is switched off and the customer gets a letter. After these days it is deleted. Rented ones cost you until then.'],
            ['name' => 'screens', 'type' => 'number', 'label' => 'Screens at once', 'default' => 3, 'min_value' => 1, 'max_value' => 50, 'required' => false, 'description' => 'Only Proxmox. The shop carries the picture, and each open screen keeps one process of your web server busy.'],
            ['name' => 'by', 'type' => 'placeholder', 'label' => new HtmlString('Bloxent by Zrzur. What was tried and what not stands in the <a class="text-primary-600" href="https://github.com/bloxent/paymenter-machines" target="_blank" rel="noopener">description</a>.')],
        ];
    }

    public function testConfig(): bool|string
    {
        try {
            $this->maker()->hello();

            return true;
        } catch (Refused|Unsure $e) {
            return $e->getMessage();
        }
    }

    private function maker(): Maker
    {
        return Maker::of(null, (array) $this->config);
    }

    public function boot(): void
    {
        View::addNamespace('bxmachines', __DIR__.'/resources/views');
        Lang::addNamespace('bxmachines', __DIR__.'/lang');
        Livewire::component('bxmachines.panel', Panel::class);
        Route::middleware('web')->group(function (): void {
            Route::get('/machines/screen.js', [Relay::class, 'script'])->name('bxmachines.script');
            Route::middleware('auth')->group(function (): void {
                Route::post('/machines/{service}/screen', [Relay::class, 'open'])->name('bxmachines.screen');
                Route::get('/machines/{service}/screen/{key}', [Relay::class, 'hear'])->where('key', '[A-Za-z0-9]{40}');
                Route::post('/machines/{service}/screen/{key}/{at}', [Relay::class, 'say'])->where(['key' => '[A-Za-z0-9]{40}', 'at' => '\d{1,9}']);
            });
        });
        Gate::policy(Machine::class, Policy::class);
        Gate::policy(Address::class, Policy::class);
        if (app()->runningInConsole()) {
            Schedule::call(fn () => Keeper::sweep())->name('bxmachines-keeper')->everyMinute()->withoutOverlapping(10)->onOneServer();
        }
    }

    public function installed(): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function upgraded($old = null): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function getProductConfig($values = []): array
    {
        try {
            return $this->maker()->fields($values);
        } catch (Refused|Unsure $e) {
            throw new Exception($e->getMessage(), previous: $e);
        }
    }

    public function getCheckoutConfig(Product $product, $values = [], $settings = []): array
    {
        try {
            $systems = $this->maker()->systems($settings);
        } catch (Refused|Unsure $e) {
            report($e);
            $systems = [];
        }

        return [
            ['name' => 'system', 'type' => 'select', 'label' => __('bxmachines::t.system'), 'required' => true, 'options' => $systems],
            ['name' => 'host', 'type' => 'text', 'label' => __('bxmachines::t.host'), 'required' => false, 'placeholder' => 'game.example.com', 'validation' => ['nullable', function (string $field, mixed $value, callable $fail): void {
                Keeper::host(is_string($value) ? $value : null) ?? $fail(__('bxmachines::t.host_wrong'));
            }]],
            ['name' => 'keys', 'type' => 'text', 'label' => __('bxmachines::t.key'), 'required' => false, 'placeholder' => 'ssh-ed25519 AAAA…', 'description' => __('bxmachines::t.key_help'), 'validation' => ['nullable', 'max:3000', function (string $field, mixed $value, callable $fail): void {
                Keeper::keys(is_string($value) ? $value : null) ?? $fail(__('bxmachines::t.key_wrong'));
            }]],
        ];
    }

    public function createServer(Service $service, $settings, $properties): array
    {
        Keeper::order($service, $settings, $properties);

        return [];
    }

    public function suspendServer(Service $service, $settings, $properties): bool
    {
        Keeper::hold($this->machine($service));

        return true;
    }

    public function unsuspendServer(Service $service, $settings, $properties): bool
    {
        Keeper::free($this->machine($service));

        return true;
    }

    public function terminateServer(Service $service, $settings, $properties): bool
    {
        $machine = Machine::of($service);
        $machine && Keeper::finish($machine);

        return true;
    }

    /** Another product or other options. Only what can change on a machine that is there. */
    public function upgradeServer(Service $service, $settings, $properties): bool
    {
        $machine = $this->machine($service);
        $what = array_intersect_key(Keeper::what($machine->maker(), $settings, $properties, $service, false), array_flip(['cores', 'memory', 'disk', 'rate', 'snapshots', 'copies', 'copystore', 'type']));
        if (isset($what['disk'])) {
            // A disk never gets smaller.
            $what['disk'] = max((int) $what['disk'], (int) $machine->want('disk'));
        }
        $new = array_filter($what, fn ($one, string $key): bool => $one != $machine->want($key), ARRAY_FILTER_USE_BOTH);
        $new && Keeper::resize($machine, $new);

        return true;
    }

    public function getActions(Service $service, $settings = [], $properties = []): array
    {
        $machine = Machine::of($service);

        return $machine ? array_map(fn (string $one): array => ['type' => 'view', 'name' => $one, 'label' => __('bxmachines::t.'.(['machine' => 'server', 'copies' => 'keeping'][$one] ?? $one))], ['machine', ...Panel::parts($machine)]) : [];
    }

    public function getView(Service $service, $settings, $properties, $view)
    {
        return view('bxmachines::view', ['service' => $service, 'part' => in_array($view, Panel::PARTS, true) ? $view : 'machine']);
    }

    private function machine(Service $service): Machine
    {
        return Machine::of($service) ?? throw new Exception('This service has no machine yet.');
    }
}
