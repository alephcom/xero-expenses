<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Settings an admin changes in the app. Without a row, the value from config applies. */
class AppSetting extends Model
{
    private const OPEN_SIGNUP = 'open_signup';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'value'];

    public static function openSignup(): bool
    {
        $value = static::query()->find(self::OPEN_SIGNUP)?->value;

        return $value === null ? (bool) config('services.xero.allow_open_signup') : $value === '1';
    }

    public static function setOpenSignup(bool $open): void
    {
        static::query()->updateOrCreate(['key' => self::OPEN_SIGNUP], ['value' => $open ? '1' : '0']);
    }
}
