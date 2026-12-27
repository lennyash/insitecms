<?php
declare(strict_types=1);

namespace app\home\controller;

use app\BaseController;
use app\service\SettingService;

class Robots extends BaseController
{
    public function index()
    {
        // robots.txt 的 Sitemap 指令必须是完整绝对 URL（含 scheme 与域名），
        // 写相对路径 /sitemap.xml 会被 Google Search Console 判为语法错误。
        // 与 Sitemap.php 保持同一来源：优先后台「站点地址」，留空自动探测当前访问域名。
        $site = trim(SettingService::get('site_url'));
        if ($site === '') {
            $site = $this->request->domain();
        }
        $site = rtrim($site, '/');

        // 刻意不写 Disallow: /admin/：robots.txt 公开可读，写上去等于公布后台路径；
        // 后台禁收录改由 AdminNoIndex 中间件的 X-Robots-Tag 响应头实现。
        $lines = [
            'User-agent: *',
            'Allow: /',
            'Sitemap: ' . $site . '/sitemap.xml',
        ];
        return response(implode("\n", $lines) . "\n", 200, ['Content-Type' => 'text/plain;charset=utf-8']);
    }
}
