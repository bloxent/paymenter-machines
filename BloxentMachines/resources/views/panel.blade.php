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

    @if ($open)
        <section class="bx-box bx-stack">
            <h2 class="bx-head">{{ $t('access') }}</h2>
            <dl class="bx-facts" style="--bx-min: 12rem">
                <div><dt>{{ $t('user') }}</dt><dd><bdi class="select-all">{{ $row->want('virtual') === 'vm' ? ($row->setting('login') ?? 'root') : 'root' }}</bdi></dd></div>
                <div>
                    <dt>{{ $t('password') }}</dt>
                    @if ($word !== null)<dd><bdi dir="ltr" class="select-all">{{ $word !== '' ? $word : $t('none') }}</bdi></dd>@endif
                    <div class="bx-row">
                        <button type="button" class="bx-link" wire:click="reveal">{{ $t($word === null ? 'show' : 'hide') }}</button>
                        @if ($this->may('password'))<button type="button" class="bx-link" wire:click="renew" wire:confirm="{{ $t('password_ask') }}">{{ $t('password_new') }}</button>@endif
                    </div>
                </div>
            </dl>
            @if ($row->places)
                <ul class="bx-list">
                    @foreach ($row->places as $one)
                        @php $key = $this::key($one); @endphp
                        <li wire:key="ip-{{ $key }}" x-data="{ open: false }">
                            <div class="bx-row is-apart">
                                <div style="min-width: 0"><span class="bx-quiet">{{ $t(str_contains($one, ':') ? 'address6' : 'address') }}</span><p style="overflow-wrap: anywhere"><strong><bdi dir="ltr" class="select-all">{{ $one }}</bdi></strong></p></div>
                                @if ($this->may('names'))<button type="button" class="bx-link" x-on:click="open = ! open" x-bind:aria-expanded="open">{{ $t('name') }}</button>@endif
                            </div>
                            @if ($this->may('names'))
                                <form class="bx-row" style="align-items: end; margin-top: .75rem" x-show="open" x-cloak wire:submit="name('{{ $one }}')">
                                    <div style="flex: 1 1 16rem"><x-form.input name="names.{{ $key }}" :label="$t('name_help')" placeholder="mail.example.com" wire:model="names.{{ $key }}" dir="ltr" /></div>
                                    <div><x-button.secondary type="submit">{{ $t('save') }}</x-button.secondary></div>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        @if ($this->may('chart'))
            <section class="bx-box bx-stack">
                <div class="bx-row is-apart">
                    <h2 class="bx-head">{{ $t('charts') }}</h2>
                    @if ($charts)
                        <div style="min-width: 10rem"><x-form.select name="span" wire:model.live="span" :aria-label="$t('charts')">
                            @foreach (['hour', 'day', 'week'] as $one)<option value="{{ $one }}">{{ $t("last_$one") }}</option>@endforeach
                        </x-form.select></div>
                    @else
                        <div><x-button.secondary wire:click="$set('charts', true)">{{ $t('charts_show') }}</x-button.secondary></div>
                    @endif
                </div>
                @if ($charts)
                    <div class="bx-grid" style="--bx-min: 20rem">
                        @forelse (array_filter($this->lines, fn (array $points): bool => count($points) > 1) as $name => $points)
                            @include('bxmachines::chart', ['title' => $t("chart_$name"), 'points' => $points, 'unit' => in_array($name, ['cpu', 'memory'], true) ? 'percent' : 'bytes', 'span' => $span])
                        @empty
                            <p class="bx-quiet">{{ $t('charts_none') }}</p>
                        @endforelse
                    </div>
                @endif
            </section>
        @endif

        @foreach (['snapshots', 'copies'] as $kind)
            @if ($this->may($kind))
                @php $all = $this->kept($kind); @endphp
                <section class="bx-box bx-stack" wire:key="{{ $kind }}">
                    <div class="bx-row is-apart">
                        <div><h2 class="bx-head">{{ $t($kind) }}</h2><p class="bx-quiet">{{ $t($kind.'_help') }}</p></div>
                        <bdi dir="ltr" class="bx-quiet">{{ count($all) }} / {{ $row->want($kind) }}</bdi>
                    </div>
                    @if ($all)
                        <ul class="bx-list">
                            @foreach ($all as $one)
                                <li class="bx-row is-apart" wire:key="{{ $kind }}-{{ md5($one['id']) }}">
                                    <div style="min-width: 0"><strong style="overflow-wrap: anywhere"><bdi>{{ $one['name'] ?: $t($kind) }}</bdi></strong><p class="bx-quiet">{{ $one['at'] ? \Illuminate\Support\Carbon::createFromTimestamp($one['at'], config('app.timezone'))->isoFormat('LL LT') : '' }} @if ($one['size'])<bdi dir="ltr">{{ Number::fileSize($one['size'], 1) }}</bdi>@endif</p></div>
                                    <div class="bx-row">
                                        <button type="button" class="bx-link" wire:click="back({{ \Illuminate\Support\Js::from($kind) }}, {{ \Illuminate\Support\Js::from($one['id']) }})" wire:confirm="{{ $t('back_ask') }}">{{ $t('back') }}</button>
                                        <button type="button" class="bx-link" style="--bx-go: var(--color-error)" wire:click="drop({{ \Illuminate\Support\Js::from($kind) }}, {{ \Illuminate\Support\Js::from($one['id']) }})" wire:confirm="{{ $t('drop_ask') }}">{{ $t('drop') }}</button>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if (count($all) < (int) $row->want($kind))
                        <form class="bx-row" style="align-items: end" wire:submit="keep('{{ $kind }}')">
                            <div style="flex: 1 1 14rem"><x-form.input name="label" :id="'label-'.$kind" :label="$t('label')" maxlength="60" wire:model="label" /></div>
                            <div><x-button.secondary type="submit" :disabled="$busy">{{ $t($kind.'_new') }}</x-button.secondary></div>
                        </form>
                    @endif
                </section>
            @endif
        @endforeach

        @if ($this->systems)
            <section class="bx-box bx-stack" x-data="{ open: false }">
                <div class="bx-row is-apart">
                    <div><h2 class="bx-head">{{ $t('anew') }}</h2><p class="bx-quiet">{{ $t('anew_help') }}</p></div>
                    <button type="button" class="bx-link" x-on:click="open = ! open" x-bind:aria-expanded="open">{{ $t('choose_short') }}</button>
                </div>
                <form class="bx-stack" x-show="open" x-cloak wire:submit="again">
                    <x-form.select name="system" :label="$t('system')" wire:model="system">
                        <option value="">{{ $t('pick') }}</option>
                        @foreach ($this->systems as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </x-form.select>
                    <x-form.input name="keys" :label="$t('key')" placeholder="ssh-ed25519 AAAA…" wire:model="keys" dir="ltr" />
                    <x-form.checkbox name="sure" :label="$t('sure')" wire:model="sure" />
                    <div class="bx-fit"><x-button.danger type="submit" :disabled="$busy">{{ $t('anew') }}</x-button.danger></div>
                </form>
            </section>
        @endif
    @endif
</div>
