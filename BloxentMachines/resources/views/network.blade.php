        @if ($row->places)
        <section class="bx-box bx-stack">
            <div><h2 class="bx-head">{{ $t('addresses') }}</h2>@if ($this->may('names'))<p class="bx-quiet">{{ $t('addresses_help') }}</p>@endif</div>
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
        </section>
        @endif

        @if ($this->may('rules'))
            @php($doors = $row->doors())
            <section class="bx-box bx-stack">
                <div class="bx-row is-apart">
                    <div style="flex: 1 1 16rem"><h2 class="bx-head">{{ $t('doors') }}</h2><p role="status" class="bx-state {{ $doors['on'] ? 'is-good' : '' }}">{{ $t($doors['on'] ? 'doors_on' : 'doors_off') }}</p></div>
                    <div>
                        @if ($doors['on'])<x-button.secondary wire:click="wall" :disabled="$busy">{{ $t('doors_open') }}</x-button.secondary>
                        @elseif (collect($doors['list'])->contains(fn ($one) => in_array($one['port'], ['22', '3389'], true)))<x-button.primary wire:click="wall" :disabled="$busy">{{ $t('doors_close') }}</x-button.primary>
                        @else<x-button.primary wire:click="wall" wire:confirm="{{ $t('doors_ask') }}" :disabled="$busy">{{ $t('doors_close') }}</x-button.primary>@endif
                    </div>
                </div>
                @if ($doors['list'])
                    <ul class="bx-list">
                        @foreach ($doors['list'] as $at => $one)
                            <li class="bx-row is-apart" wire:key="door-{{ md5(json_encode($one)) }}">
                                <div style="min-width: 0"><strong><bdi dir="ltr">{{ strtoupper($one['proto']) }} {{ $one['port'] }}</bdi></strong> @if ($one['note'] !== '')<bdi class="bx-quiet">{{ $one['note'] }}</bdi>@endif
                                    <p class="bx-quiet" style="overflow-wrap: anywhere">@if ($one['from'])<bdi dir="ltr">{{ implode(', ', array_map(fn ($ip) => preg_replace('#(?<=\.\d|\.\d\d|\.\d\d\d)/32$|/128$#', '', $ip), $one['from'])) }}</bdi>@else{{ $t('from_all') }}@endif</p></div>
                                <button type="button" class="bx-link" style="--bx-go: var(--color-error)" wire:click="shut({{ $at }})">{{ $t('drop') }}</button>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="bx-quiet">{{ $t('doors_none') }}</p>
                @endif
                <div class="bx-stack is-close">
                    <span class="bx-quiet">{{ $t('usual') }}</span>
                    <div class="bx-row">@foreach ($this::USUAL as $key => [$name])<button type="button" class="bx-link" wire:click="usual('{{ $key }}')"><bdi>{{ $name }}</bdi></button>@endforeach</div>
                </div>
                <form class="bx-stack" wire:submit="door">
                    <div class="bx-grid" style="--bx-min: 10rem; align-items: start">
                        <x-form.select name="proto" :label="$t('proto')" wire:model.live="proto"><option value="tcp">TCP</option><option value="udp">UDP</option><option value="icmp">Ping (ICMP)</option></x-form.select>
                        @if ($proto !== 'icmp')<x-form.input name="port" :label="$t('port')" placeholder="25565, 27015-27020" wire:model="port" maxlength="13" dir="ltr" />@endif
                        <x-form.input name="note" :label="$t('label')" wire:model="note" maxlength="40" />
                    </div>
                    <div class="bx-stack is-close"><x-form.input name="from" :label="$t('from')" placeholder="203.0.113.7, 2001:db8::/48" wire:model="from" maxlength="900" dir="ltr" />
                        <p class="bx-quiet">{{ $t('from_help') }} <button type="button" class="bx-link" x-on:click="$wire.from = @js(request()->ip())">{{ $t('from_me') }}</button></p></div>
                    <div class="bx-fit"><x-button.secondary type="submit" :disabled="$busy">{{ $t('door_new') }}</x-button.secondary></div>
                </form>
            </section>
        @endif
