        @if ($this->may('rescue'))
            <section class="bx-box bx-stack">
                <div class="bx-row is-apart">
                    <div style="flex: 1 1 16rem"><h2 class="bx-head">{{ $t('rescue') }}</h2><p class="bx-quiet">{{ $t('rescue_help') }}</p></div>
                    <div class="bx-row">
                        <div><x-button.secondary wire:click="mend(true)" wire:confirm="{{ $t('rescue_ask') }}" wire:loading.attr="disabled" :disabled="$busy">{{ $t('rescue_in') }}</x-button.secondary></div>
                        <div><x-button.secondary wire:click="mend(false)" wire:confirm="{{ $t('rescue_ask') }}" wire:loading.attr="disabled" :disabled="$busy">{{ $t('rescue_out') }}</x-button.secondary></div>
                    </div>
                </div>
                @if ($repair)<dl class="bx-facts"><div><dt>{{ $t('user') }}</dt><dd><bdi dir="ltr" class="select-all">root</bdi></dd></div><div><dt>{{ $t('rescue_word') }}</dt><dd><bdi dir="ltr" class="select-all">{{ $repair }}</bdi></dd></div></dl><p class="bx-quiet">{{ $t('rescue_once') }}</p>@endif
            </section>
        @endif

        @if ($this->may('discs'))
            <section class="bx-box bx-stack">
                <div><h2 class="bx-head">{{ $t('disc') }}</h2><p class="bx-quiet">{{ $t('disc_help') }}</p></div>
                @if ($now['disc'] ?? null)
                    <div class="bx-row is-apart"><strong style="overflow-wrap: anywhere"><bdi>{{ $this->discs[$now['disc']] ?? basename($now['disc']) }}</bdi></strong><button type="button" class="bx-link" wire:click="out">{{ $t('disc_out') }}</button></div>
                @endif
                @if ($this->discs)
                    <form class="bx-row" style="align-items: end" wire:submit="put">
                        <div style="flex: 1 1 16rem"><x-form.select name="disc" :label="$t('disc_pick')" wire:model="disc"><option value="">{{ $t('pick') }}</option>@foreach ($this->discs as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</x-form.select></div>
                        <div><x-button.secondary type="submit" :disabled="$busy">{{ $t('disc_in') }}</x-button.secondary></div>
                    </form>
                @else
                    <p class="bx-quiet">{{ $t('disc_none') }}</p>
                @endif
            </section>
        @endif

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
