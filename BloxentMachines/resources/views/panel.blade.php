@php
    use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
    use Illuminate\Support\Number;
    $t = fn (string $key, array $with = []): string => __("bxmachines::t.$key", $with);
    $ready = $row->state === Machine::READY;
    $open = $ready && ! $row->held && $row->service->status === 'active';
    $moves = in_array($row->state, [Machine::MAKING, Machine::CHANGING], true) || ($row->state === Machine::STUCK && ! in_array($row->was, [Machine::READY, Machine::ENDING], true));
    $now = $open ? $this->now : null;
    $busy = ($now['busy'] ?? false) || $row->job;
    $on = $now['on'] ?? null;
    $size = array_filter(['cores' => $row->want('cores'), 'memory' => $row->want('memory') ? round($row->want('memory') / 1024, 1).' GB' : null, 'disk' => $row->want('disk') ? $row->want('disk').' GB' : null, 'kind' => $row->want('type'), 'place' => $row->want('place')]);
@endphp
<div class="bx" @if ($moves) wire:poll.5s @elseif ($open) wire:poll.10s.visible @endif>
    @include('bxmachines::kit')
    @if ($part === 'screen') @assets <script src="{{ route('bxmachines.script', ['v' => $version]) }}"></script> @endassets @endif
    @if ($part === 'machine' || ! $open)
    <section class="bx-box bx-stack">
        <div class="bx-row is-apart">
            <div>
                <h2 class="bx-head"><bdi>{{ $row->want('host') }}</bdi></h2>
                <p role="status" class="bx-state {{ $moves || $busy ? 'is-wait' : ($on ? 'is-good' : '') }}">
                    {{ match (true) {
                        $row->state === Machine::MAKING, $moves && $row->made_at === null => $t('making'),
                        $moves => $t('changing'),
                        $row->state === Machine::ENDING, $row->was === Machine::ENDING => $t('ending'),
                        in_array($row->state, [Machine::ENDED, Machine::GONE], true) => $t('ended'),
                        ! $open => $t('held'),
                        $now === null => $t('silent_short'),
                        $busy => $t('busy_short'),
                        $on === true => $t('on'),
                        $on === false => $t('off'),
                        default => $t('busy_short'),
                    } }}
                </p>
            </div>
            @if ($open && $now)
                <div class="bx-row">
                    @if ($on === false)
                        <div><x-button.primary wire:click="press('start')" wire:loading.attr="disabled" :disabled="$busy">{{ $t('start') }}</x-button.primary></div>
                    @else
                        <div><x-button.secondary wire:click="press('restart')" wire:loading.attr="disabled" :disabled="$busy">{{ $t('restart') }}</x-button.secondary></div>
                        <div><x-button.secondary wire:click="press('shutdown')" wire:loading.attr="disabled" :disabled="$busy">{{ $t('shutdown') }}</x-button.secondary></div>
                        <div><x-button.secondary wire:click="press('stop')" wire:confirm="{{ $t('stop_ask') }}" wire:loading.attr="disabled">{{ $t('stop') }}</x-button.secondary></div>
                    @endif
                </div>
            @endif
        </div>
        @if ($moves)
            <p>{{ $t($row->state === Machine::STUCK ? 'stuck' : ($row->made_at ? 'changing_help' : 'making_help')) }}</p>
        @elseif ($row->state === Machine::ENDING && $row->ends_at)
            <p>{{ $t('ending_help', ['day' => $row->ends_at->isoFormat('LL')]) }}</p>
        @elseif ($open && $now === null)
            <p>{{ $t('silent_help') }}</p>
        @endif
        <dl class="bx-facts">
            <div><dt>{{ $t('system') }}</dt><dd><bdi>{{ $this->systems[$row->want('system')] ?? $row->want('system') }}</bdi></dd></div>
            @foreach ($size as $name => $value)
                <div><dt>{{ $t($name) }}</dt><dd><bdi>{{ $value }}</bdi></dd></div>
            @endforeach
        </dl>
        @if (isset($now['cpu']) && $on)
            <div class="bx-grid" style="--bx-min: 14rem">
                <div class="bx-stack is-close"><div class="bx-row is-apart"><span class="bx-quiet">{{ $t('cpu') }}</span><bdi dir="ltr">{{ $now['cpu'] }} %</bdi></div><div class="bx-bar"><i style="--part: {{ min(100, $now['cpu']) }}%"></i></div></div>
                @if ($now['memory_all'])
                    <div class="bx-stack is-close"><div class="bx-row is-apart"><span class="bx-quiet">{{ $t('memory') }}</span><bdi dir="ltr">{{ Number::fileSize($now['memory'], 1) }} / {{ Number::fileSize($now['memory_all'], 1) }}</bdi></div><div class="bx-bar"><i style="--part: {{ round($now['memory'] / $now['memory_all'] * 100, 1) }}%"></i></div></div>
                @endif
            </div>
        @endif
    </section>
    @endif

    @if ($open)
        @if ($part !== 'machine' && $busy)<p role="status" class="bx-state is-wait">{{ $t('busy_short') }}</p>@endif
        @include("bxmachines::$part")
    @endif
</div>
