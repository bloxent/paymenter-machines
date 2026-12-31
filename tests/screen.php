<?php
// tests/screen.php on|off: a customer with a machine on the pretend node of screen.mjs, and away with both again. Only for tests.
chdir('/app'); require '/app/vendor/autoload.php'; $app = require '/app/bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\{Category, Currency, Order, Product, Server, Service, User};
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;

$mail = 'screen-test@example.com';
if ($argv[1] === 'pause' || $argv[1] === 'go') { Machine::where('far_id', '4711')->update(['held' => $argv[1] === 'pause']); exit; }
$u = User::where('email', $mail)->first();
if ($u) { foreach (Service::where('user_id', $u->id)->get() as $s) { Machine::where('service_id', $s->id)->delete(); $s->delete(); } Order::where('user_id', $u->id)->delete(); DB::table('user_sessions')->where('user_id', $u->id)->delete(); $u->delete(); }
Server::where('name', 'Screen test')->get()->each(function ($s) { Product::where('server_id', $s->id)->get()->each(function ($p) { $p->settings()->delete(); $p->plans()->delete(); $p->delete(); }); $s->settings()->delete(); $s->delete(); }); Category::where('slug', 'screen-test')->delete();
if ($argv[1] === 'off') { echo "away\n"; exit; }
$s = new Server; $s->forceFill(['name' => 'Screen test', 'extension' => 'BloxentMachines', 'type' => 'server', 'enabled' => true])->save();
foreach (['kind' => 'proxmox', 'url' => "https://host.docker.internal:{$argv[2]}", 'user' => 'shop@pve!t', 'secret' => 'made-up', 'ca' => file_get_contents('/tmp/screen-ca.pem'), 'screens' => 1] as $k => $v) { $s->settings()->create(['key' => $k, 'value' => $v]); }
$c = Category::create(['name' => 'Screen test', 'slug' => 'screen-test']); $p = Product::create(['name' => 'Root M', 'slug' => 'screen-test', 'category_id' => $c->id, 'server_id' => $s->id]); $plan = $p->plans()->create(['name' => 'M', 'type' => 'recurring', 'billing_period' => 1, 'billing_unit' => 'month']);
$u = User::withoutEvents(fn () => User::create(['first_name' => 'Yara', 'last_name' => 'Saleh', 'email' => $mail, 'password' => Hash::make(getenv('PANEL_PASSWORD'))])); $u->forceFill(['email_verified_at' => now()])->saveQuietly();
$cur = Currency::first()->code; $o = Order::withoutEvents(fn () => Order::create(['user_id' => $u->id, 'currency_code' => $cur])); $v = Service::withoutEvents(fn () => Service::create(['order_id' => $o->id, 'user_id' => $u->id, 'product_id' => $p->id, 'plan_id' => $plan->id, 'currency_code' => $cur, 'quantity' => 1, 'price' => 12, 'status' => 'active', 'expires_at' => now()->addMonth()]));
$m = Machine::create(['service_id' => $v->id, 'server_id' => $s->id, 'far_id' => '4711', 'node' => 'a', 'state' => Machine::READY, 'made_at' => now(), 'places' => ['203.0.113.10'], 'word' => 'made-up', 'what' => ['virtual' => 'vm', 'host' => 'play.example.com', 'system' => 'debian-13-template', 'cores' => 4, 'memory' => 4096, 'disk' => 80]]);
echo json_encode(['service' => $v->id, 'mark' => $m->mark(), 'mail' => $mail]), "\n";
