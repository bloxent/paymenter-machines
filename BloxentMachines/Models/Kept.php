<?php

namespace Paymenter\Extensions\Servers\BloxentMachines\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Small things that must never change once they exist. */
class Kept extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'ext_bxmachines_kept';

    protected $primaryKey = 'name';

    protected $keyType = 'string';

    protected $guarded = [];

    /** A name of this shop, so that two shops at one place never mean the same machine. */
    public static function shop(): string
    {
        return once(function (): string {
            self::insertOrIgnore(['name' => 'shop', 'value' => strtolower(Str::random(8))]);

            return self::findOrFail('shop')->value;
        });
    }
}
