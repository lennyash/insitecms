<?php
declare(strict_types=1);

namespace app\home\controller;

use app\BaseController;
use app\service\PageService;
use app\service\SettingService;
use app\service\ThemeService;

class Page extends BaseController
{
    /** 单页：/page/{slug}（关于我们、联系方式等） */
    public function view(string $slug)
    {
        if (!ThemeService::hasTemplate('page/view.html')) {
            abort(404, '当前主题不支持此页面');
        }

        $page = PageService::findBySlug($slug);
        if (!$page) {
            abort(404, '页面不存在');
        }

        return view('view', [
            'settings'  => SettingService::all(),
            'navOn'     => 'page',
            'page_slug' => $page->slug,
            'page'      => $page,
            'pageTitle' => $page->seo_title ?: $page->title,
            'pageDesc'  => $page->seo_description ?: '',
            // 双语：英文 title/描述缺省时由 layout 回退中文值
            'pageTitleEn' => $page->seo_title_en ?: ($page->title_en ?: $page->title),
            'pageDescEn'  => $page->seo_description_en ?: '',
        ]);
    }
}
