<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\ModuleService;

/**
 * 模块开关
 *
 * 面板上的条目全部来自 ModuleService::registry()，
 * 这里不做任何模块特有的判断——新增模块只改注册表，
 * 侧边栏、面板、前台导航、sitemap 全部自动跟随。
 */
class ModuleAdmin extends BaseController
{
    public function index()
    {
        $registry = ModuleService::registry();
        $statuses = ModuleService::statuses();

        $rows = [];
        foreach ($registry as $key => $meta) {
            $rows[] = [
                'key'      => $key,
                'label'    => $meta['label'],
                'desc'     => $meta['desc'],
                'admin'    => $meta['admin'],
                'frontend' => $meta['frontend'],
                'enabled'  => $statuses[$key] ?? true,
                // 是否可关：骨架模块（文章/单页）不在界面上给开关。
                // 判断放在注册表里，这里只负责透传，模板不做业务判断。
                'optional' => ModuleService::isOptional($key),
            ];
        }

        return view('module/list', [
            'title' => '模块开关',
            'rows'  => $rows,
        ]);
    }

    public function save()
    {
        // 逐个显式取值：TP 的 request->only() 走 filter，
        // 值为 '0' 的字段有被当空值丢掉的坑，而开关的核心场景恰好是「传0」
        $clean = [];
        foreach (array_keys(ModuleService::registry()) as $key) {
            $clean[$key] = (string)$this->request->post($key, '1');
        }
        try {
            ModuleService::saveSwitches($clean);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
        return json(['code' => 0, 'msg' => '已保存']);
    }
}