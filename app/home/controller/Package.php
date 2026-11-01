<?php
declare(strict_types=1);

namespace app\home\controller;

use app\service\PackageService;
use app\BaseController;

/**
 * 程序包下载
 *
 * 【为什么放在前台应用而不是后台】
 *   下载是访客行为——首页「立即部署」点一下就该拿到文件，
 *   不是一个需要登录才能做的事。放后台反而多一道登录门槛。
 *
 * 【安全】
 *   1. 打包内容由 PackageService 的白名单决定，控制器不参与文件选择，
 *      也就没有「路径穿越」这一类问题可乘——用户无法指定要打哪些文件。
 *   2. 站长可在后台关闭该功能（package_download_enabled），
 *      关闭后本接口返回 404，首页按钮自动回落到部署指南页。
 */
class Package extends BaseController
{
    /**
     * 下载完整程序压缩包
     */
    public function download()
    {
        if (!PackageService::enabled()) {
            return response('Not Found', 404)->contentType('text/plain');
        }

        try {
            $path = PackageService::build();
        } catch (\Throwable $e) {
            // 打包失败不要把内部细节（绝对路径、权限）吐给访客，
            // 但也不能只回一句 500 让用户以为网络问题——给出可读原因
            return response('程序包生成失败：' . $e->getMessage(), 500)->contentType('text/plain; charset=utf-8');
        }

        if (!is_file($path)) {
            return response('程序包生成失败，请稍后重试', 500)->contentType('text/plain; charset=utf-8');
        }

        // 用框架的 download() 而不是 readfile：
        // Response\File 自带 Content-Disposition / Content-Length / Range 支持，
        // 浏览器能正确显示下载进度，大文件也能断点续传。
        // 文件名带版本号，用户存到本地一眼能看出是哪个版本。
        return download($path, PackageService::filename())
            ->expire(3600);
    }
}
