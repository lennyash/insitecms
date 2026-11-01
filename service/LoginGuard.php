<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Cache;

/**
 * 后台登录防爆破
 *
 * 【为什么按「用户名 + IP」而不是只按其中一个】
 *   只按 IP：攻击者盯住 admin 一个账号慢慢试，阈值永远撞在同一个 IP 上，
 *            换个出口 IP 就绕开——而他要打的本就是这一个账号。
 *   只按用户名：随便找个账号名就能把计数刷满，把真正的主人关在门外
 *            （拿锁定机制当 DoS 用）。
 *   两者拼成 key，攻击者既绕不开、也连坐不了别人。
 *
 * 【为什么存缓存而不是数据库】
 *   失败是高频写、且读远多于写；落库要扛并发还得操心清理。
 *   缓存自带过期，锁定期满自动解开，不需要额外的清理任务。
 *   文件缓存驱动下 key 会被 md5，所以这里的 key 可以随意拼。
 *
 * 【锁定期从首次失败算起，不从本次失败算起】
 *   如果每次失败都续期 TTL，攻击方只要不停试就能把合法用户无限期关在门外。
 *   记录里带 since（首次失败时间），TTL 按剩余寿命设，窗口一过整体作废。
 *
 * 【前置条件：request->ip() 必须拿到真实客户端 IP】
 *   站点挂在反代后面又没有配 trusted proxy 的话，所有请求看到的是同一个
 *   出口 IP——那时本服务会退化成「全站共用一个计数器」，攻击者失败几次
 *   就能把所有用户锁死。部署时若用 CDN/反代，务必在 .env 配好
 *   TRUSTED_PROXY（或相应代理头白名单），详见 docs/部署指南.md。
 */
class LoginGuard
{
    /** 窗口期内允许的失败次数 */
    private const MAX_TRIES = 5;

    /** 计数保留时长（秒），同时就是锁定时长 */
    private const WINDOW = 900; // 15 分钟

    public static function key(string $account, string $ip): string
    {
        return 'login_fail_' . md5(strtolower(trim($account)) . '|' . $ip);
    }

    /** 读取计数状态；没有记录返回 null */
    private static function state(string $key): ?array
    {
        $st = Cache::get($key);
        return is_array($st) && isset($st['tries'], $st['since']) ? $st : null;
    }

    /** 是否处于锁定中；返回剩余秒数，未锁定返回 0 */
    public static function lockedSeconds(string $account, string $ip): int
    {
        $st = self::state(self::key($account, $ip));
        if (!$st || (int)$st['tries'] < self::MAX_TRIES) {
            return 0;
        }
        $left = self::WINDOW - (time() - (int)$st['since']);
        return $left > 0 ? $left : 0;
    }

    /** 距离被锁还剩几次机会（已锁或未知返回 0） */
    public static function remainingTries(string $account, string $ip): int
    {
        $st = self::state(self::key($account, $ip));
        if (!$st) {
            return self::MAX_TRIES;
        }
        return max(0, self::MAX_TRIES - (int)$st['tries']);
    }

    /** 记一次失败 */
    public static function fail(string $account, string $ip): void
    {
        $key = self::key($account, $ip);
        $st  = self::state($key) ?? ['tries' => 0, 'since' => time()];
        $st['tries']++;

        // TTL 按「距首次失败过去了多久」倒扣，窗口一过整条记录自然消失
        $ttl = self::WINDOW - (time() - (int)$st['since']);
        Cache::set($key, $st, $ttl > 0 ? $ttl : 1);
    }

    /** 登录成功，计数作废（否则主人下次输错一次就直接被锁） */
    public static function clear(string $account, string $ip): void
    {
        Cache::delete(self::key($account, $ip));
    }
}
