<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\DashboardService;

/**
 * 运行环境诊断页
 *
 * 【为什么从概览页独立出来】
 * 概览页回答的是「我的站点现在什么状态」——内容多少、草稿几篇、
 * 存储用了多少。这些每天都在变，管理员登录后扫一眼就走。
 * 运行环境回答的是另一个问题：「系统出问题时，环境对不对」。
 * 那是低频的、排查时才需要看的东西，而且一行就是一堆技术细节。
 * 两类信息混在一页，结果是概览被撑长、而真正要查的时候反而要找。
 *
 * 更实际的理由：概览页是登录后的第一屏，必须一眼看完。
 * 15 行扩展+限额+目录塞进去，那屏就要滚动才看得完统计卡——
 * 而统计卡才是多数人唯一关心的东西。
 */
class Env extends BaseController
{
    public function index()
    {
        // 取数失败降级为空数组，模板里 {notempty} 判断后整块不渲染。
        // 不降级的话，万一 phpinfo 类调用出问题，
        // 报障页面自己先挂了，客户连错误信息都看不到。
        return view('env/index', [
            'title'  => '运行环境',
            'server' => $this->safe(fn() => DashboardService::serverInfo(), []),
        ]);
    }

    /**
     * 诊断页必须能用——所以这里自己兜一份，不复用 Dashboard 的 safe()
     *
     * 两者行为一致，但刻意各自实现：Dashboard::safe() 是私有的，
     * 而抽到 BaseController 会有「首页的降级策略被诊断页顺手改掉」的风险。
     * 这两处各三行，重复的成本远小于耦合的成本。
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