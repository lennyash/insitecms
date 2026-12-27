<?php
declare(strict_types=1);

namespace app\home\controller;

use app\BaseController;
use app\model\Category;
use app\model\Page as PageModel;
use app\service\ArticleService;
use app\service\ModuleService;
use app\service\ProductService;
use app\service\SettingService;
use app\service\ThemeService;

class Sitemap extends BaseController
{
    public function index()
    {
        $site    = rtrim(SettingService::get('site_url', $this->request->domain()), '/');
        $items   = [];
        $items[] = ['loc' => $site . '/', 'priority' => '1.0'];
        // 文章分类
        // 不做模块判断：分类是文章的分组维度而非模块，永远可访问（见 ModuleService）。
        // 分类页没有独立内容，权重给 0.8 与文章列表页齐平，靠内链把权重传给文章。
        foreach (Category::order('sort asc, id asc')->column('slug') as $slug) {
            $items[] = ['loc' => $site . '/category/' . $slug, 'priority' => '0.8'];
        }
        // 文章列表页及分页页
        // 与前台可见性保持一致：定时中的文章（published_at 为未来）不进 sitemap，
        // 否则搜索引擎会爬到 404。NULL 视为已发布（兼容历史数据）
        if (ModuleService::enabled('article')) {
            $latestPub = ArticleService::visibleQuery()->order('published_at desc')->value('published_at');
            $items[]   = ['loc' => $site . '/article', 'lastmod' => $latestPub ? date('Y-m-d', strtotime($latestPub)) : null, 'priority' => '0.8'];
            $totalPages = max(1, (int)ceil(ArticleService::visibleQuery()->count() / 10));
            for ($p = 2; $p <= $totalPages; $p++) {
                $items[] = ['loc' => $site . '/article/page/' . $p, 'priority' => '0.5'];
            }
            // 逐字段取，不用 column('a,b')：
            // column() 多字段的返回结构随 ORM 版本变化（可能是 [a=>b] 也可能是 [[a,b]]），
            // 这里踩过坑：$pub 拿到数组导致 strtotime() 报类型错误，整页 500
            foreach (ArticleService::visibleQuery()->order('published_at desc')
                ->field('slug,published_at')->select() as $row) {
                $items[] = [
                    'loc' => $site . '/article/' . $row['slug'],
                    'lastmod' => $row['published_at'] ? date('Y-m-d', strtotime((string)$row['published_at'])) : null,
                    'priority' => '0.6',
                ];
            }
        }
        // 产品列表页、分类页、详情页（企业主题；主题未提供产品模板时不产生条目）
        // 【模块开关必须联动 sitemap】关掉的模块若还留在这里，
        // 搜索结果点进去全是 404，比不做 SEO 更糟。
        // 【主题能力同样联动】激活主题没带产品模板时（如 insite 官网主题），
        // 前台 /product 会走友好 404，这些 URL 也不该进 sitemap。
        if (ModuleService::enabled('product')
            && in_array('product', ThemeService::features(ThemeService::active()), true)) {
            foreach (ProductService::catNav() as $cat => $cnt) {
                $items[] = ['loc' => $site . '/product?cat=' . rawurlencode((string)$cat), 'priority' => '0.7'];
            }
            $items[] = ['loc' => $site . '/product', 'priority' => '0.8'];
            foreach (ProductService::visibleQuery()->order('published_at desc')
                ->field('slug,published_at')->select() as $row) {
                $items[] = [
                    'loc' => $site . '/product/' . $row['slug'],
                    'lastmod' => $row['published_at'] ? date('Y-m-d', strtotime((string)$row['published_at'])) : null,
                    'priority' => '0.6',
                ];
            }
        }
        // 单页（关于我们/联系方式等）
        if (ModuleService::enabled('page')) {
            foreach (PageModel::order('sort asc, id asc')->column('slug') as $slug) {
                $items[] = ['loc' => $site . '/page/' . $slug, 'priority' => '0.6'];
            }
        }
        // 独立英文站 /en/：每个中文 URL 派生对应英文 URL，
        // 双方用 xhtml:link 互指 hreflang，便于搜索引擎分别收录。
        $toEn = function (string $loc) use ($site): string {
            $path = substr($loc, strlen($site));
            $qPos = strpos($path, '?');
            $q = $qPos === false ? '' : substr($path, $qPos);
            $p = $qPos === false ? $path : substr($path, 0, $qPos);
            return $site . '/en' . ($p === '/' ? '/' : $p) . $q;
        };
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">';
        foreach ($items as $item) {
            $zhLoc = (string)$item['loc'];
            $enLoc = $toEn($zhLoc);
            foreach ([[$zhLoc, 'zh-CN', $enLoc], [$enLoc, 'en', $zhLoc]] as $pair) {
                $xml .= '<url><loc>' . htmlspecialchars($pair[0]) . '</loc>';
                if (!empty($item['lastmod'])) $xml .= '<lastmod>' . $item['lastmod'] . '</lastmod>';
                $xml .= '<xhtml:link rel="alternate" hreflang="zh-CN" href="' . htmlspecialchars($zhLoc) . '"/>';
                $xml .= '<xhtml:link rel="alternate" hreflang="en" href="' . htmlspecialchars($enLoc) . '"/>';
                $xml .= '<xhtml:link rel="alternate" hreflang="x-default" href="' . htmlspecialchars($zhLoc) . '"/>';
                $xml .= '<priority>' . $item['priority'] . '</priority></url>';
            }
        }
        $xml .= '</urlset>';
        return response($xml, 200, ['Content-Type' => 'application/xml;charset=utf-8']);
    }
}
