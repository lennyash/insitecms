<?php
declare(strict_types=1);

namespace app\service;

use app\model\Setting;
use think\facade\Cache;

class SettingService
{
    /** 取全部设置（缓存 1 小时） */
    public static function all(): array
    {
        return Cache::remember('settings_all', function () {
            return Setting::column('value', 'key');
        }, 3600);
    }

    public static function get(string $key, string $default = ''): string
    {
        return self::all()[$key] ?? $default;
    }

    public static function save(array $kv): void
    {
        foreach ($kv as $key => $value) {
            $exists = Setting::where('key', $key)->value('id');
            if ($exists) {
                Setting::where('key', $key)->update(['value' => $value]);
            } else {
                Setting::create(['key' => $key, 'value' => $value]);
            }
        }
        Cache::delete('settings_all');
    }
}
