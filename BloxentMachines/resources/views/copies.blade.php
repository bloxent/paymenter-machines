        @foreach (['snapshots', 'copies'] as $kind)
            @if ($this->may($kind))
                @php [$all, $most] = [$this->kept($kind), $row->maker()->most($row, $kind)]; @endphp
                <section class="bx-box bx-stack" wire:key="{{ $kind }}">
                    <div class="bx-row is-apart">
                        <div><h2 class="bx-head">{{ $t($kind) }}</h2><p class="bx-quiet">{{ $t($kind.'_help') }}</p></div>
                        <bdi dir="ltr" class="bx-quiet">{{ count($all) }}@if ($most < 99) / {{ $most }}@endif</bdi>
                    </div>
                    @if ($all)
                        <ul class="bx-list">
                            @foreach ($all as $one)
                                <li class="bx-row is-apart" wire:key="{{ $kind }}-{{ md5($one['id']) }}">
                                    <div style="min-width: 0"><strong style="overflow-wrap: anywhere"><bdi>{{ $one['name'] ?: $t($kind) }}</bdi></strong><p class="bx-quiet">{{ $one['at'] ? \Illuminate\Support\Carbon::createFromTimestamp($one['at'], config('app.timezone'))->isoFormat('LL LT') : '' }} @if ($one['size'])<bdi dir="ltr">{{ Number::fileSize($one['size'], 1) }}</bdi>@endif</p></div>
                                    <div class="bx-row">
                                        <button type="button" class="bx-link" wire:click="back({{ \Illuminate\Support\Js::from($kind) }}, {{ \Illuminate\Support\Js::from($one['id']) }})" wire:confirm="{{ $t('back_ask') }}">{{ $t('back') }}</button>
                                        @if ($this->may('drop'))<button type="button" class="bx-link" style="--bx-go: var(--color-error)" wire:click="drop({{ \Illuminate\Support\Js::from($kind) }}, {{ \Illuminate\Support\Js::from($one['id']) }})" wire:confirm="{{ $t('drop_ask') }}">{{ $t('drop') }}</button>@endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if (count($all) < $most)
                        <form class="bx-row" style="align-items: end" wire:submit="keep('{{ $kind }}')">
                            <div style="flex: 1 1 14rem"><x-form.input name="label" :id="'label-'.$kind" :label="$t('label')" maxlength="60" wire:model="label" /></div>
                            <div><x-button.secondary type="submit" :disabled="$busy">{{ $t($kind.'_new') }}</x-button.secondary></div>
                        </form>
                    @endif
                </section>
            @endif
        @endforeach

