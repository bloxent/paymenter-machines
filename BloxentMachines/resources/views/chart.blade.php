{{-- One line, one measure. $title, $points [[time, value]], $unit: percent or bytes, $span --}}
@php
    $max = $unit === 'percent' ? 100 : max(1024, max(array_column($points, 1)) * 1.1);
    [$from, $to] = [$points[0][0], max(end($points)[0], $points[0][0] + 1)];
    $say = fn (float $value): string => $unit === 'percent' ? round($value, 1).' %' : \Illuminate\Support\Number::fileSize($value, 1).'/s';
    $when = fn (int $at): string => \Illuminate\Support\Carbon::createFromTimestamp($at, config('app.timezone'))->isoFormat($span === 'week' ? 'ddd LT' : 'LT');
    $dots = array_map(fn (array $one): array => ['x' => round(($one[0] - $from) / ($to - $from) * 600, 1), 'y' => round(116 - min($one[1], $max) / $max * 112, 1), 'say' => $say((float) $one[1]), 'at' => $when((int) $one[0])], $points);
    $last = end($dots);
@endphp
<figure class="bx-in bx-stack is-close" wire:key="chart-{{ $title }}-{{ $span }}-{{ $to }}" x-data="{ all: {{ \Illuminate\Support\Js::from($dots) }}, on: null, find(e) { const box = this.$refs.plot.getBoundingClientRect(); const x = (e.clientX - box.left) / box.width * 600; this.on = this.all.reduce((a, b) => Math.abs(b.x - x) < Math.abs(a.x - x) ? b : a) } }">
    <figcaption class="bx-row is-apart"><span class="bx-quiet">{{ $title }}</span><strong><bdi dir="ltr" x-text="on ? on.say : {{ \Illuminate\Support\Js::from($last['say']) }}">{{ $last['say'] }}</bdi></strong></figcaption>
    <svg x-ref="plot" viewBox="0 0 600 120" preserveAspectRatio="none" role="img" aria-label="{{ $title }}: {{ $last['say'] }}" style="width: 100%; height: 7rem; direction: ltr; touch-action: pan-y" x-on:pointermove="find($event)" x-on:pointerleave="on = null">
        @foreach ([4, 60, 116] as $y)<line x1="0" x2="600" y1="{{ $y }}" y2="{{ $y }}" stroke="var(--color-neutral)" stroke-width="1" vector-effect="non-scaling-stroke" />@endforeach
        <polyline points="{{ implode(' ', array_map(fn (array $one): string => "{$one['x']},{$one['y']}", $dots)) }}" fill="none" stroke="var(--color-primary)" stroke-width="2" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
        <line x-show="on" x-cloak x-bind:x1="on?.x ?? 0" x-bind:x2="on?.x ?? 0" y1="0" y2="120" stroke="var(--color-base)" stroke-width="1" vector-effect="non-scaling-stroke" />
    </svg>
    <div class="bx-row is-apart bx-quiet" style="direction: ltr"><bdi>{{ $dots[0]['at'] }}</bdi><bdi x-text="on ? on.at : {{ \Illuminate\Support\Js::from($last['at']) }}">{{ $last['at'] }}</bdi></div>
</figure>
