<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Admin\Resources\AddressResource\Pages;

use App\Helpers\ExtensionHelper;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Paymenter\Extensions\Servers\BloxentMachines\Admin\Resources\AddressResource;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Address;
use Paymenter\Extensions\Servers\BloxentMachines\Refused;

class ListAddresses extends ListRecords
{
    protected static string $resource = AddressResource::class;

    protected function getHeaderActions(): array
    {
        $own = fn (): array => Server::where('extension', 'BloxentMachines')->get()->filter(fn (Server $one): bool => (ExtensionHelper::settingsToArray($one->settings)['kind'] ?? '') === 'proxmox')->pluck('name', 'id')->all();

        return [
            Action::make('add')->label('Add addresses')->authorize('create', Address::class)->schema([
                Select::make('server_id')->label('Where')->options($own)->required()->default(fn () => array_key_first($own())),
                Textarea::make('typed')->label('Addresses')->required()->rows(4)->placeholder("203.0.113.10-203.0.113.50/24\n2001:db8:1::10-2001:db8:1::50/64")->helperText('A range or single ones, with the size of their net.'),
                TextInput::make('gateway')->label('Gateway')->ip()->helperText('One kind at once: add IPv4 and IPv6 one after the other when both have a gateway.'),
            ])->action(function (array $data, Action $action): void {
                try {
                    $all = Address::read($data['typed']);
                    $six = filled($data['gateway'] ?? null) ? (str_contains($data['gateway'], ':') ? 6 : 4) : null;
                    if ($six && collect($all)->contains(fn (array $one): bool => $one['version'] !== $six)) {
                        throw new Refused('typed', 'The gateway is of the other kind than the addresses.');
                    }
                } catch (Refused $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    $action->halt();
                }
                $new = Address::insertOrIgnore(array_map(fn (array $one): array => $one + ['server_id' => $data['server_id'], 'gateway' => $data['gateway'] ?? null], array_filter($all, fn (array $one): bool => $one['address'] !== ($data['gateway'] ?? null))));
                Notification::make()->title("$new added")->body($new < count($all) ? 'The others were there already, or are the gateway.' : null)->success()->send();
            }),
        ];
    }
}
