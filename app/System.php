<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class System extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'system';

    /**
     * Indicates if the model should be timestamped.
     *
     * @var bool
     */
    public $timestamps = false;

    /**
     * The attributes that aren't mass assignable.
     *
     * @var array
     */
    protected $guarded = ['id'];

    /**
     * Return the value of the property
     *
     * @param $key string
     * @return mixed
     */
    /**
     * Per-request memo of property values and the system table check.
     * Properties change rarely (module versions, superadmin settings), so
     * they are also kept in the shared cache until modified via setProperty,
     * addProperty or removeProperty.
     */
    private static array $propertyMemo = [];

    private static ?bool $systemTableExists = null;

    private static function systemTableExists(): bool
    {
        if (self::$systemTableExists === null) {
            self::$systemTableExists = Schema::hasTable('system');
        }

        return self::$systemTableExists;
    }

    private static function forgetCachedProperty($key): void
    {
        unset(self::$propertyMemo[$key]);
        \Cache::forget('system.property.'.$key);
    }

    public static function getProperty($key)
    {
        if (array_key_exists($key, self::$propertyMemo)) {
            return self::$propertyMemo[$key];
        }

        try {
            if (! self::systemTableExists()) {
                return null;
            }

            // Wrapped in an array so cached null values are also remembered.
            $wrapped = \Cache::remember('system.property.'.$key, now()->addDay(), function () use ($key) {
                $row = System::where('key', $key)->first();

                return ['v' => $row->value ?? null];
            });

            return self::$propertyMemo[$key] = $wrapped['v'] ?? null;
        } catch (\Exception $e) {
            // Log but don't crash if database is unavailable during boot
            \Log::warning('System::getProperty failed to retrieve key: ' . $key, [
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Return the value of the multiple properties
     *
     * @param $keys array
     * @return array
     */
    public static function getProperties($keys, $pluck = false)
    {
        if (! self::systemTableExists()) {
            return $pluck ? collect() : [];
        }

        if ($pluck == true) {
            return System::whereIn('key', $keys)
                ->pluck('value', 'key');
        } else {
            return System::whereIn('key', $keys)
                ->get()
                ->toArray();
        }
    }

    /**
     * Return the system default currency details
     *
     * @param void
     * @return object
     */
    public static function getCurrency()
    {
        if (! self::systemTableExists()) {
            return null;
        }

        $c_id = System::where('key', 'app_currency_id')
                ->first()
                ->value;

        $currency = Currency::find($c_id);

        return $currency;
    }

    /**
     * Set the property
     *
     * @param $key
     * @param $value
     * @return void
     */
    public static function setProperty($key, $value)
    {
        if (! self::systemTableExists()) {
            return;
        }

        System::where('key', $key)
            ->update(['value' => $value]);
        self::forgetCachedProperty($key);
    }

    /**
     * Remove the specified property
     *
     * @param $key
     * @return void
     */
    public static function removeProperty($key)
    {
        if (! self::systemTableExists()) {
            return;
        }

        System::where('key', $key)
            ->delete();
        self::forgetCachedProperty($key);
    }

    /**
     * Add a new property, if exist update the value
     *
     * @param $key
     * @param $value
     * @return void
     */
    public static function addProperty($key, $value)
    {
        if (! self::systemTableExists()) {
            return;
        }

        System::updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );
        self::forgetCachedProperty($key);
    }
}
