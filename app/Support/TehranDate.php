<?php

namespace App\Support;

use DateTimeZone;
use Morilog\Jalali\Jalalian;

final class TehranDate
{
    /** Display dates in Tehran without changing the stored instant or the source Carbon object. */
    public static function format(mixed $value, string $format = 'Y/m/d H:i:s'): ?string
    {
        if ($value === null || $value === '') return null;
        return Jalalian::fromDateTime($value, new DateTimeZone('Asia/Tehran'))->format($format);
    }
}
