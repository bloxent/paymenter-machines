<?php

namespace Paymenter\Extensions\Servers\BloxentMachines;

use Exception;

/** A clear no: it did not happen. The reason is a word of this extension, the text is for the owner of the shop. */
class Refused extends Exception
{
    public function __construct(public readonly string $reason, string $said = '')
    {
        parent::__construct($said ?: $reason);
    }
}
