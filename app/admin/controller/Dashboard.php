<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\DashboardService;
use app\service\MediaService;

/**
 * 后台首页（概览）
 *
 * 此前这里只有一个 redirect 到文章列表——登录后第一眼看到的是内容表格，
 * 而不是「站点现在什么状态」。CMS 惯例是给一个概览页。
 */
class Dashboard extends BaseController
{
    public function index()
    {
        $summary = $this->safe(fn() => DashboardService::summary(), []);
        // 存储占用格式化在这里做，模板不做单位换算——
        // 后台各处都要显示字节数，口径散在模板里迟早不一致
        $size = 0;
        if (!empty($summary['storage']['bytes'])) {
            $size = MediaService::formatBytes((int)$summary['storage']['bytes']);
        }

        // 三块数据在视图里分区渲染，互不依赖；
        // 其中任何一块抛错不应该让整页白屏，所以各自兜一次：
        // 概览页是登录后第一个页面，它挂了等于整个后台进不去。
        return view('dashboard/index', [
            'title'    => '概览',
            'summary'  => $summary,
            'dash_size'=> $size,
            'todo'     => $this->safe(fn() => DashboardService::todo(), []),
            'recent'   => $this->safe(fn() => DashboardService::recent(), []),
            'trend'    => $this->safe(fn() => DashboardService::publishTrend(), []),
            'health'   => $this->safe(fn() => DashboardService::health(), []),
            // 运行环境诊断已独立成页（Env 控制器），这里不再取数。
            //留着的话每次登录都要白跑一遍 serverInfo——
            //里面有 4 次额外查询（探测、版本、库大小、时间）加两次目录写测试，
            // 而概览模板一个字段都不用，纯属白付成本。
        ]);
    }

    /**
     * 单块数据失败时降级为空，不让整页 500
     *
     * 【为什么首页要特殊对待】
     * 概览页是每个模块的公共依赖：文章表坏了，产品列表页照样能用，
     * 但首页跟着白屏的话，管理员连「文章表坏了」这个事实都看不到，
     * 只能对着一个 500 猜。这里退一步，坏的那块显示为空即可。
     */
    private function safe(callable $fn, $fallback)
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            return $fallback;
        }
    }
}
