        <section class="bx-box bx-stack" wire:key="screen" wire:ignore x-data="bxScreen(@js(route('bxmachines.screen', $row->service_id)), @js(csrf_token()))">
            <div class="bx-row is-apart">
                <div style="flex: 1 1 16rem"><h2 class="bx-head">{{ $t('screen') }}</h2><p class="bx-quiet">{{ $t('screen_help') }}</p></div>
                <div class="bx-row">
                    <div x-show="state === 'off'"><x-button.primary type="button" x-on:click="open()">{{ $t('screen_open') }}</x-button.primary></div>
                    <template x-if="state !== 'off'"><div class="bx-row">
                        <button type="button" class="bx-link" x-on:click="typing = ! typing" x-bind:aria-expanded="typing">{{ $t('screen_type') }}</button>
                        <button type="button" class="bx-link" x-on:click="cad()"><bdi dir="ltr">Ctrl + Alt + Del</bdi></button>
                        <button type="button" class="bx-link" x-on:click="full()">{{ $t('screen_full') }}</button>
                        <button type="button" class="bx-link" x-on:click="leave()">{{ $t('screen_close') }}</button>
                    </div></template>
                </div>
            </div>
            <form class="bx-row" style="align-items: end" x-show="typing && state === 'on'" x-cloak x-on:submit.prevent="write()">
                <div style="flex: 1 1 16rem"><x-form.input name="screen-text" :label="$t('screen_text')" x-model="text" maxlength="4000" autocomplete="off" dir="ltr" /></div>
                <div><x-button.secondary type="submit">{{ $t('screen_send') }}</x-button.secondary></div>
            </form>
            <p role="status" class="bx-state is-wait" x-show="state === 'wait'" x-cloak>{{ $t('screen_wait') }}</p>
            <p role="alert" x-show="said" x-cloak x-text="({ over: @js($t('screen_over')), word: @js($t('sorry')), full: @js($t('screens_full')) })[said] ?? said"></p>
            <div class="bxm-frame" x-ref="frame" x-show="state !== 'off'" x-cloak>
                <canvas x-ref="screen" tabindex="0" width="1024" height="768" aria-label="{{ $t('screen') }}"
                    x-on:keydown="key($event, true)" x-on:keyup="key($event, false)" x-on:blur="away()" x-on:paste="paste($event)" x-on:contextmenu.prevent
                    x-on:pointerdown.prevent="mouse($event, 'down')" x-on:pointerup.prevent="mouse($event, 'up')" x-on:pointermove="mouse($event, 'move')" x-on:wheel="mouse($event, 'wheel')"></canvas>
            </div>
        </section>
        @once('bxm-screen')<style>.bxm-frame{display:grid;place-items:center;background:#000;border-radius:var(--bx-round);overflow:hidden;padding:.5rem}.bxm-frame canvas{display:block;width:min(100%,calc(75vh*var(--r,1.333)));height:auto;touch-action:none;cursor:default}.bxm-frame canvas:focus{outline:none}.bxm-frame:focus-within{outline:2px solid var(--color-primary);outline-offset:2px}.bxm-frame:fullscreen{border-radius:0;padding:0;outline:none}.bxm-frame:fullscreen canvas{width:min(100vw,calc(100vh*var(--r,1.333)))}</style>@endonce
