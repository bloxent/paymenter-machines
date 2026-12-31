<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Paymenter\Extensions\Servers\BloxentMachines\Keeper;
use Paymenter\Extensions\Servers\BloxentMachines\Models\Machine;

class Step implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 280;

    public function __construct(public int $id) {}

    public function handle(): void
    {
        if ($machine = Machine::find($this->id)) {
            Keeper::step($machine);
        }
    }
}
