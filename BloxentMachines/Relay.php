<?php

namespace Paymenter\Extensions\Servers\BloxentMachines;

use App\Models\Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The screen of a machine. Clouds give a way that opens for the browser itself. An own node only talks to who has its token, and that
 * stays here: so the shop holds the line, sends what it hears down one long answer, and takes keys and mouse in small letters.
 * No port, no second program.
 */
final class Relay
{
    /** So long one screen may stay open, in seconds. */
    private const int LONGEST = 1800;

    /** Without a sign of life from the browser the line is closed. */
    private const int QUIET = 25;

    private const int LETTER = 65536;

    /** The letter with this number says goodbye. */
    private const int BYE = 999_999_999;

    /** One that may be used now, by whoever is asking. */
    private static function machine(Service $service): Machine
    {
        Gate::authorize('view', $service);
        $machine = Machine::of($service) ?? abort(404);
        abort_unless($machine->state === Machine::READY && ! $machine->held && $service->status === Service::STATUS_ACTIVE, 403);
        try {
            abort_unless($machine->maker()->can('screen', $machine), 404);
        } catch (Refused) {
            abort(404);
        }

        return $machine;
    }

    public static function open(Request $request, Service $service): JsonResponse
    {
        $machine = self::machine($service);
        if (! \RateLimiter::attempt("bxmachines:{$machine->id}:screen", 10, fn (): bool => true, 60)) {
            return response()->json(['said' => __('bxmachines::t.slow')], 429);
        }
        try {
            $way = $machine->maker()->screen($machine);
        } catch (Refused|Unsure $e) {
            report($e);

            return response()->json(['said' => __('bxmachines::t.'.($e instanceof Unsure ? 'silent' : (in_array($e->reason, ['busy', 'slow'], true) ? 'busy' : 'sorry')))], 503);
        }
        if (! isset($way['door'])) {
            return response()->json(['url' => $way['url'], 'word' => $way['word']]);
        }
        $key = Str::random(40);
        Cache::put("bxmachines:door:$key", Crypt::encryptString(json_encode(['machine' => $machine->id, 'user' => $request->user()->id] + $way['door'])), 30);

        return response()->json(['key' => $key, 'word' => $way['word']])->header('Cache-Control', 'no-store');
    }

    /** What the machine shows. */
    public static function hear(Request $request, Service $service, string $key): StreamedResponse
    {
        $machine = self::machine($service);
        $door = Cache::pull("bxmachines:door:$key") ?? abort(410);
        $door = json_decode(Crypt::decryptString($door), true);
        abort_unless($door['machine'] === $machine->id && $door['user'] === $request->user()->id, 404);
        // Each open screen holds one process of the web server, so there are only so many.
        $seat = collect(range(1, max(1, min(50, (int) $machine->setting('screens', 3)))))->map(fn (int $n) => Cache::lock("bxmachines:seat:$n", self::LONGEST + 60))->first(fn ($lock): bool => (bool) $lock->get()) ?? abort(503, __('bxmachines::t.screens_full'));
        try {
            $line = new Socket($door['host'], $door['port'], $door['path'], $door['heads'], $door['ca']);
        } catch (Unsure $e) {
            $seat->release();
            report($e);
            abort(502, __('bxmachines::t.silent'));
        }
        Cache::put("bxmachines:ear:$key", $door['user'].':'.$machine->id, self::LONGEST);
        $machineId = $machine->id;

        return response()->stream(function () use ($line, $key, $seat, $machineId): void {
            ignore_user_abort(true);
            set_time_limit(self::LONGEST + 60);
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            try {
                self::carry($line, $key, $machineId);
            } finally {
                $line->close();
                $seat->release();
                Cache::forget("bxmachines:ear:$key");
            }
        }, 200, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'no-store, no-transform', 'X-Accel-Buffering' => 'no', 'Content-Encoding' => 'identity']);
    }

    private static function carry(Socket $line, string $key, int $machine): void
    {
        $end = microtime(true) + self::LONGEST;
        [$next, $alive, $moved, $checked, $asked] = [0, microtime(true), 0.0, microtime(true), microtime(true)];
        while (microtime(true) < $end && ! connection_aborted()) {
            // Right after something moved it looks often, at rest it takes its time.
            $said = $line->read(microtime(true) - $moved < 2 ? 0.015 : 0.06);
            if ($said === null) {
                return;
            }
            if ($said !== '') {
                echo $said;
                flush();
            }
            while (($letter = self::letter($key, $next)) !== null) {
                $next++;
                $alive = $moved = microtime(true);
                $letter = base64_decode($letter);
                $letter === '' || $line->write($letter);
            }
            if (microtime(true) - $alive > self::QUIET) {
                return;
            }
            // Nobody hears that a browser went away as long as there is nothing to send. So it says so itself.
            if (microtime(true) - $asked > 0.5) {
                $asked = microtime(true);
                if (self::letter($key, self::BYE) !== null) {
                    return;
                }
            }
            if (microtime(true) - $checked > 15) {
                // A service that is paused in the meantime loses its screen, too.
                $checked = microtime(true);
                $row = Machine::with('service')->find($machine);
                if (! $row || $row->held || $row->state !== Machine::READY || $row->service?->status !== Service::STATUS_ACTIVE) {
                    return;
                }
            }
        }
    }

    /** Not in one go with "pull": that also deletes when it found nothing, and with it a letter that comes in just then. */
    private static function letter(string $key, int $at): ?string
    {
        $is = Cache::get("bxmachines:said:$key:$at");
        $is === null || Cache::forget("bxmachines:said:$key:$at");

        return $is;
    }

    /** Keys and mouse, numbered so that they arrive in order. An empty one only says: still here. */
    public static function say(Request $request, Service $service, string $key, int $at): Response
    {
        $of = Cache::get("bxmachines:ear:$key") ?? abort(410);
        abort_unless($of === $request->user()->id.':'.(Machine::of($service)?->id ?? 0), 404);
        $body = $request->getContent();
        abort_if(strlen($body) > self::LETTER, 413);
        Cache::put("bxmachines:said:$key:$at", base64_encode($body), 60);

        return response()->noContent();
    }

    public static function script(): Response
    {
        return response(file_get_contents(__DIR__.'/resources/screen.js'), 200, ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=31536000, immutable']);
    }
}
