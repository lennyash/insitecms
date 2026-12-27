<?php
declare(strict_types=1);

namespace app\home\controller;

use app\BaseController;
use app\service\ProductService;
use app\service\SeoService;
use app\service\SettingService;
use app\service\ThemeService;

class Product extends BaseController
{
    /** 列表页：/product 或 /product?cat={分类名} */
    public function list(int $page = 1, string $cat = '')
    {
        $this->guardTheme('product/list.html');

        // cat 走查询参数（PHP 自动解码），规避中文路径段的 URL 编码陷阱
        $cat = trim((string)$this->request->get('cat', $cat));
        $settings = SettingService::all();
        $data  = ProductService::publishedList($page, 12, $cat);
        $title = $cat !== '' ? $cat : '产品中心';
        return view('list', array_merge([
            'settings'   => $settings,
            'navOn'      => 'product',
            'list'       => $data['list'],
            'total'      => $data['total'],
            'page'       => $data['page'],
            'limit'      => $data['limit'],
            'cats'       => ProductService::catNav(),
            'currentCat' => $cat,
        ], SeoService::vars(
            $title,
            (string)($settings['seo_description'] ?? ''),
            (string)($settings['seo_keywords'] ?? ''),
            $cat !== '' ? $cat : 'Products',
            (string)($settings['seo_description_en'] ?? ''),
            SeoService::DEFAULT_KEYWORDS_EN
        )));
    }

    /** 详情页：/product/{slug} */
    public function detail(string $slug)
    {
        $this->guardTheme('product/detail.html');

        $product = ProductService::publishedDetail($slug);
        if (!$product) {
            abort(404, '产品不存在');
        }

        // og:image：优先主图，没有主图就用图集第一张。
        // 后台编辑页的提示写的是「第一张同时用作社交分享图」，
        // 这里补上「主图为空时回退图集首图」——产品完全没设主图时，
        // og:image 空着会让微信/微博分享出来是个纯文字卡片。
        $pageImage = '';
        $ogSrc = trim((string)($product->cover ?? ''));
        if ($ogSrc === '') {
            $gallery = $product->gallery_list;
            $ogSrc = $gallery[0] ?? '';
        }
        if ($ogSrc !== '') {
            $siteUrl   = rtrim(SettingService::get('site_url', $this->request->domain()), '/');
            $pageImage = str_starts_with($ogSrc, 'http') ? $ogSrc : $siteUrl . '/' . ltrim($ogSrc, '/');
        }

        $neighbors = ProductService::neighbors($product);
        $gallery   = $product->gallery_list;
        return view('detail', array_merge([
            'settings'   => SettingService::all(),
            'navOn'      => 'product',
            'product'    => $product,
            // 图集数量：模板里对 gallery_list 直接 |count 不可靠
            //（访问器返回值到模板未必还是数组），显式下发最省事
            'gal_count'  => count($gallery),
            // 占位渐变序号（无主图时用 CSS 示意图，按 id 取模保证同一产品颜色稳定）
            'pi'         => ((int)$product->id % 6) + 1,
            'related'    => ProductService::related($product, 4),
            'prev'       => $neighbors['prev'],
            'next'       => $neighbors['next'],
        ], SeoService::vars(
            (string)($product->seo_title ?: $product->name),
            (string)($product->seo_description ?: $product->summary),
            (string)($product->seo_keywords ?: ''),
            (string)($product->seo_title ?: $product->name),
            (string)($product->seo_description ?: $product->summary),
            SeoService::DEFAULT_KEYWORDS_EN,
            $pageImage
        )));
    }

    /**
     * 主题缺模板保护：产品/页面路由与主题特性解耦，
     * 当前主题未提供对应模板时给友好 404，而不是模板引擎的裸异常。
     */
    private function guardTheme(string $tpl): void
    {
        if (!ThemeService::hasTemplate($tpl)) {
            abort(404, '当前主题不支持此页面');
        }
    }
}
