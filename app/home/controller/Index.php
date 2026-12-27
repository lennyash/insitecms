<?php
declare(strict_types=1);

namespace app\home\controller;

use app\service\ArticleService;
use app\service\CategoryService;
use app\service\ModuleService;
use app\service\PageService;
use app\service\ProductService;
use app\service\SeoService;
use app\service\SettingService;
use app\BaseController;

class Index extends BaseController
{
    public function index()
    {
        $settings = SettingService::all();
        $nav = CategoryService::nav();
        // 产品模块关闭时不查产品数据：省掉 2 条 SQL，
        // 主题里的「产品矩阵」区块也会被 $showProduct 隐掉
        $showProduct = ModuleService::enabled('product');

        return view('index', array_merge([
            'settings'     => $settings,
            'nav'          => $nav,
            'navOn'        => 'index',
            'latest'       => ModuleService::enabled('article') ? ArticleService::publishedList(1, 6)['list'] : [],
            'articleCount' => ModuleService::enabled('article') ? ArticleService::publishedCount() : 0,
            'catCount'     => count($nav),
            // 企业主题首页「产品矩阵」「新闻」用
            'products'     => $showProduct ? ProductService::publishedList(1, 4)['list'] : [],
            'productCount' => $showProduct ? ProductService::publishedCount() : 0,
            // 固定页面导航可见性（页面未创建时企业主题自动隐藏对应菜单项）
            'hasAbout'     => PageService::exists('about'),
            'hasContact'   => PageService::exists('contact'),
        ], SeoService::vars(
            (string)($settings['seo_title'] ?? ''),
            (string)($settings['seo_description'] ?? ''),
            (string)($settings['seo_keywords'] ?? ''),
            (string)($settings['seo_title_en'] ?? ''),
            (string)($settings['seo_description_en'] ?? ''),
            SeoService::DEFAULT_KEYWORDS_EN
        )));
    }
}
