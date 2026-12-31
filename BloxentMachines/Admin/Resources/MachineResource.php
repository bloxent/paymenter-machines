<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Admin\Resources;

use App\Admin\Resources\ServiceResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Paymenter\Extensions\Servers\BloxentMachines\Keeper;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;

class MachineResource extends Resource
{
    private const array STATES = [
        Machine::MAKING => 'Being made', Machine::READY => 'In use', Machine::CHANGING => 'Being changed', Machine::STUCK => 'Needs you',
        Machine::ENDING => 'Will be deleted', Machine::ENDED => 'Deleted', Machine::GONE => 'Not there any longer',
    ];

    private const array NOTES = [
        'silence' => 'Nobody answers. Before it goes on it looks what happened already.', 'setup' => 'The settings or the rights are not right.', 'full' => 'There is no room for it.', 'limit' => 'The limit of your account is reached.', 'addresses' => 'No address is left. Add more under Addresses.',
        'foreign' => 'What stands there under this number is not ours. Nothing was touched.', 'long' => 'It takes too long.', 'active' => 'The service is active again. Nothing was deleted.', 'slow' => 'It is busy there. It goes on by itself.', 'gone' => 'Somebody deleted it there, or it was moved.', 'system' => 'This system is not there any longer.',
    ];

    protected static ?string $model = Machine::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-server-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Machines';

    protected static ?string $modelLabel = 'machine';

    protected static ?string $slug = 'bloxent-machines';

    protected static ?int $navigationSort = 1;

    public static function getNavigationBadge(): ?string
    {
        return ((string) Machine::where('state', Machine::STUCK)->count()) ?: null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->emptyStateHeading('No machine was sold yet')->modifyQueryUsing(fn (Builder $query) => $query->with(['service.user', 'server']))
            ->columns([
                TextColumn::make('id')->label('Machine')->formatStateUsing(fn (Machine $record): string => (string) $record->want('host'))->description(fn (Machine $record): string => $record->service?->user?->email ?? 'The service was deleted')
                    ->url(fn (Machine $record): ?string => $record->service_id ? ServiceResource::getUrl('edit', ['record' => $record->service_id]) : null)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('what->host', 'like', "%$search%")->orWhere('far_id', $search)->orWhereJsonContains('places', $search)->orWhereHas('service.user', fn (Builder $q) => $q->where('email', 'like', "%$search%"))),
                TextColumn::make('state')->label('State')->formatStateUsing(fn (string $state, Machine $record): string => (self::STATES[$state] ?? $state).($state === Machine::READY && $record->held ? ', not paid' : ''))->color(fn (string $state): ?string => in_array($state, [Machine::STUCK, Machine::GONE], true) ? 'danger' : null)
                    ->description(fn (Machine $record): ?string => implode(' ', array_filter([$record->note ? (self::NOTES[$record->note] ?? null) : null, $record->said])) ?: null)->wrap(),
                TextColumn::make('places')->label('Addresses')->listWithLineBreaks()->copyable()->placeholder('-'),
                TextColumn::make('far_id')->label('Number there')->description(fn (Machine $record): ?string => $record->node)->placeholder('-')->toggleable(),
                TextColumn::make('ends_at')->label('Deleted on')->isoDate('ll')->sortable()->placeholder('-')->toggleable(),
                TextColumn::make('server.name')->label('Where')->placeholder('Gone')->toggleable(),
            ])
            ->filters([SelectFilter::make('state')->options(self::STATES)])
            ->recordActions([
                Action::make('look')->label('Look')->authorize('update')->visible(fn (Machine $record): bool => in_array($record->state, [Machine::READY, Machine::MAKING, Machine::CHANGING], true))->action(fn (Machine $record) => self::says($record, fn () => Keeper::step($record))),
                Action::make('again')->label('Try again')->authorize('update')->visible(fn (Machine $record): bool => in_array($record->state, [Machine::STUCK, Machine::GONE], true))->requiresConfirmation()->modalDescription('It goes on where it stopped, and looks first what happened already.')->action(fn (Machine $record) => self::says($record, fn () => Keeper::again($record))),
                Action::make('finish')->label('Give it up')->color('danger')->authorize('update')->visible(fn (Machine $record): bool => $record->state === Machine::STUCK && $record->was !== Machine::ENDING)->requiresConfirmation()->modalDescription('What was made of it is deleted. A machine that was in use keeps its days before that.')->action(fn (Machine $record) => self::says($record, fn () => Keeper::finish($record))),
                Action::make('spare')->label('Keep it')->authorize('update')->visible(fn (Machine $record): bool => $record->state === Machine::ENDING && ! isset($record->memo['at']) && $record->made_at)->requiresConfirmation()->modalDescription('It starts again and is not deleted. The service in the shop stays as it is.')->action(fn (Machine $record) => self::says($record, fn () => Keeper::spare($record))),
                Action::make('now')->label('Delete now')->color('danger')->authorize('update')->visible(fn (Machine $record): bool => $record->state === Machine::ENDING && $record->ends_at?->isFuture())->requiresConfirmation()->modalDescription('The machine and everything on it is deleted at once. There is no way back.')->action(fn (Machine $record) => self::says($record, fn () => Keeper::now($record))),
            ]);
    }

    private static function says(Machine $record, callable $do): void
    {
        try {
            $do();
        } catch (\Exception $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }
        $record->refresh();
        $fine = ! in_array($record->state, [Machine::STUCK, Machine::GONE], true);
        Notification::make()->title($record->want('host').': '.(self::STATES[$record->state] ?? $record->state))->body($record->note ? (self::NOTES[$record->note] ?? $record->said) : null)->{$fine ? 'success' : 'danger'}()->send();
    }

    public static function getPages(): array
    {
        return ['index' => MachineResource\Pages\ListMachines::route('/')];
    }
}
