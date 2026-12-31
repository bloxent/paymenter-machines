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
                <dl class="bx-facts" style="--bx-min: 12rem">
                    @foreach ($row->places as $one)<div><dt>{{ $t(str_contains($one, ':') ? 'address6' : 'address') }}</dt><dd style="overflow-wrap: anywhere"><bdi dir="ltr" class="select-all">{{ $one }}</bdi></dd></div>@endforeach
                </dl>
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
