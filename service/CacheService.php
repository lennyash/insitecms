<?php
declare(strict_types=1);

namespace app\service;

/**
 * 运行时缓存清理
 *
 * 【为什么需要】
 *   前台主题靠 config('theme.name') / settings.theme 在每个请求里解析，
 *   但 ThinkPHP 会把模板编译产物、配置、设置缓存写进 runtime/。
 *   切换主题后若这些缓存没同步（OPcache 常驻、runtime 目录残留、
 *   文件缓存跨请求存活），前台就会「数据库里已经换了，页面还是旧的」。
 *   这是环境相关问题，无法在代码里彻底根除，所以给一个显式的清理入口。
 *
 * 【清理范围】
 *   - runtime 各应用的 temp 目录  模板编译产物（多应用架构下每应用一个目录）
 *   - runtime/cache                设置/配置等文件缓存
 *   - runtime/temp_*               临时目录（预览、调试等）
 *   不动 runtime/log、runtime/backups、runtime/session——
 *   前两个是运维资产（备份删了就真没了），session 清了会把当前登录踢下线。
 */
class CacheService
{
    /** 允许清理的 runtime 子目录（白名单，绝不递归整个 runtime） */
    private const TARGETS = [
        'temp',      // 框架根 temp（多应用模式下的兼容项）
        'temp_dbg',
        'temp_sched',
        'temp_slugpreview',
        'cache',
    ];

    /**
     * 清理运行时缓存
     * @return array{ok:bool, files:int, dirs:int, errors:string[]}
     */
    public static function clearRuntime(): array
    {
        $root   = app()->getRuntimePath();
        $files  = 0;
        $dirs   = 0;
        $errors = [];

        foreach (self::TARGETS as $name) {
            $path = $root . $name;
            if (!is_dir($path)) {
                continue;
            }
            self::rmTree($path, $files, $dirs, $errors);
        }

        // 多应用模式下每个应用还有自己的 runtime/<app>/temp
        foreach (glob($root . '*', GLOB_ONLYDIR) ?: [] as $appDir) {
            $temp = $appDir . DIRECTORY_SEPARATOR . 'temp';
            if (is_dir($temp)) {
                self::rmTree($temp, $files, $dirs, $errors);
            }
        }

        return [
            'ok'     => $errors === [],
            'files'  => $files,
            'dirs'   => $dirs,
            'errors' => $errors,
        ];
    }

    /** 递归删除目录内容（保留目录本身，避免目录权限/属主被改后无法重建） */
    private static function rmTree(string $dir, int &$files, int &$dirs, array &$errors): void
    {
        $items = @scandir($dir);
        if ($items === false) {
            $errors[] = '无法读取目录（权限不足）：' . basename($dir);
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                self::rmTree($path, $files, $dirs, $errors);
                // 子目录删空后一并移除，减少 runtime 里空壳目录堆积
                if (@rmdir($path)) {
                    $dirs++;
                }
            } elseif (@unlink($path)) {
                $files++;
            } else {
                $errors[] = '无法删除：' . basename($path);
            }
        }
    }
}
