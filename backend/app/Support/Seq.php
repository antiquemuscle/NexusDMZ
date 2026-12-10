<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** The next position in the Sun's change sequence (inbound requests, reports). */
final class Seq
{
    public static function next(): int
    {
        return (int) DB::selectOne("select nextval('dmz_change_seq') as v")->v;
    }
}
