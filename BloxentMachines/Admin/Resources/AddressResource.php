<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Admin\Resources;

use Filament\Actions\DeleteAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Address;

class AddressResource extends Resource
{
    protected static ?string $model = Address::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-map-pin-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Machines';

    protected static ?string $modelLabel = 'address';

    protected static ?string $slug = 'bloxent-machine-addresses';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id')->emptyStateHeading('No addresses yet')->emptyStateDescription('Machines on your own nodes get one from here. Without any they ask your network for one (DHCP).')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['machine', 'server']))
            ->columns([
                TextColumn::make('address')->label('Address')->formatStateUsing(fn (Address $record): string => "{$record->address}/{$record->prefix}")->searchable()->sortable()->copyable(),
                TextColumn::make('gateway')->label('Gateway')->placeholder('-'),
                TextColumn::make('machine_id')->label('Used by')->formatStateUsing(fn (Address $record): string => (string) $record->machine?->want('host'))->placeholder(fn (Address $record): string => $record->rests_until?->isFuture() ? 'Rests until '.$record->rests_until->isoFormat('LL') : 'Nobody'),
                TextColumn::make('server.name')->label('Where'),
                ToggleColumn::make('is_on')->label('May be given out')->disabled(fn (): bool => ! auth()->user()->can('create', Address::class)),
            ])
            ->filters([Filter::make('left')->label('Not used')->query(fn (Builder $query) => $query->whereNull('machine_id')), SelectFilter::make('version')->options([4 => 'IPv4', 6 => 'IPv6'])])
            ->recordActions([DeleteAction::make()->visible(fn (Address $record): bool => $record->machine_id === null)]);
    }

    public static function getPages(): array
    {
        return ['index' => AddressResource\Pages\ListAddresses::route('/')];
    }
}
