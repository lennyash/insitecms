<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\BackupService;
use app\service\CacheService;
use app\service\MediaService;

/**
 * 数据库备份 / 恢复
 *
 * 【为什么每个动作都自己 try/catch】
 *   备份失败的原因几乎都是环境问题（目录不可写、空间不足、库连不上），
 *   这些信息必须原样透出给用户——「备份失败」四个字对排查没有任何帮助，
 *   「runtime/backups/ 目录不可写」才是能动手的信息。异常 message 在
 *   BackupService 里都是面向用户写的中文，直接回显不泄露内部路径细节。
 *
 * 【为什么写操作前 set_time_limit(0)】
 *   恢复要把整个 .sql 逐条执行，大库（几十 MB）在虚拟主机上轻松超过
 *   30s 默认限制。被掐断的请求 = 执行了一半的恢复，比失败更危险。
 *   create() 内部已设，这里补的是 delete 之外的三个恢复入口。
 */
class Database extends BaseController
{
    /** 备份列表页：列表 + 看板数据一次下发，省一次请求 */
    public function index()
    {
        $list = BackupService::list();
        foreach ($list as &$row) {
            $row['size_text'] = MediaService::formatBytes((int)$row['size']);
        }
        unset($row);

        $stats = BackupService::stats();
        // 展示字符串在控制器侧拼好：模板里调带命名空间的静态方法又长又丑，
        // 而且 null（查不到）与 0（真的为 0）要在同一处统一口径
        $stats['db_text']     = $stats['db_bytes'] ? MediaService::formatBytes((int)$stats['db_bytes']) : '未知';
        $stats['free_text']   = $stats['free_bytes'] !== null ? MediaService::formatBytes((int)$stats['free_bytes']) : '未知';
        $stats['upload_text'] = $stats['upload_limit'] > 0 ? MediaService::formatBytes((int)$stats['upload_limit']) : '过低';

        return view('database/database', [
            'title' => '数据库备份',
            'list'  => $list,
            'stats' => $stats,
        ]);
    }

    /** 清除运行缓存（模板编译产物 + 设置/配置缓存） */
    public function clearCache()
    {
        try {
            $r = CacheService::clearRuntime();
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => '清理失败：' . $e->getMessage()]);
        }

        // 部分条目删不掉（权限不足）不算失败——能清多少清多少，
        // 但要把失败原因如实回显，否则用户只会看到「没反应」
        $msg = '缓存已清除（清理了 ' . $r['files'] . ' 个文件）';
        if (!$r['ok']) {
            $msg = '部分缓存未能清除：' . implode('；', array_slice($r['errors'], 0, 3))
                 . '，请检查 runtime 目录写入权限';
        }
        return json(['code' => 0, 'msg' => $msg]);
    }

    /** 立即备份（整库导出） */
    public function create()    {
        try {
            $r = BackupService::create();
            return json(['code' => 0, 'msg' => '备份成功：' . $r['filename'], 'data' => $r]);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
    }

    /**
     * 删除一个备份文件
     *
     * name 带默认值：路由 pattern 挡掉带 / 的名字，但挡不住的奇形怪状
     * （如纯数字段、点开头）会回落到 TP 默认解析，参数绑定此时会抛
     * InvalidArgumentException 变成 500。给默认值让任何输入都进到
     * BackupService 的白名单校验，统一回 404 JSON。
     */
    public function delete(string $name = '')
    {
        try {
            BackupService::delete($name);
            return json(['code' => 0, 'msg' => '已删除']);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
    }

    /** 从列表里的备份恢复 */
    public function restore(string $name = '')
    {
        @set_time_limit(0);
        try {
            $r = BackupService::restore($name);
            return json([
                'code' => 0,
                'msg'  => '恢复完成。恢复前的自动备份：' . $r['safety'],
                'data' => $r,
            ]);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
    }

    /** 上传 .sql 文件恢复 */
    public function restoreUpload()
    {
        @set_time_limit(0);
        try {
            $r = BackupService::restoreUploaded($this->request->file('file'));
            return json([
                'code' => 0,
                'msg'  => '恢复完成。恢复前的自动备份：' . $r['safety'],
                'data' => $r,
            ]);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
    }

    /**
     * 下载备份文件
     *
     * 文件名经过 resolvePath 白名单校验（db-YYYYmmdd-HHMM.sql），
     * 拼路径前已无 ../ 穿越的可能；仍用 download() 而不是 readfile：
     * Response\File 自带 Range/缓存头，几 MB 的 .sql 走浏览器下载
     * 语义而不是裸输出（裸输出遇上 BOM 或压缩代理会静默损坏文件）。
     *
     * name 带默认值的原因同 delete()：让非法名走白名单校验而不是
     * 参数绑定异常。
     */
    public function download(string $name = '')
    {
        $path = BackupService::resolvePath($name);
        if (!$path) {
            // 404 而不是跳列表：下载是 GET，被伪造时用户该看到明确的
            // 「文件不存在」，而不是被重定向后困惑
            return json(['code' => 1, 'msg' => '备份文件不存在'], 404);
        }
        return download($path, $name);
    }
}
