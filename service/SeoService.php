<?php
declare(strict_types=1);

namespace app\service;

/**
 * 前台 SEO 模板变量统一收口
 *
 * 两套主题历史命名不一致：
 *   - enterprise（默认模板）读 $page_title / $page_desc / $page_keywords（下划线）
 *   - insite（官网主题）读 $pageTitle / $pageTitleEn / $pageDesc / $pageDescEn（驼峰）
 * 此前控制器只传驼峰，默认模板拿不到页面级标题/描述/关键词，
 * 于是每个页面的 <title> 都只剩站点名，description / keywords 全站雷同。
 *
 * 这里把一份 SEO 数据同时展开成两套命名，两个主题都能正确取用；
 * 以后新增前台控制器也只需调用本方法一次，不必记得补两套键。
 */
class SeoService
{
    /** settings 表没有 seo_keywords_en，英文站关键词统一用此兜底 */
    public const DEFAULT_KEYWORDS_EN = 'CMS,content management,ThinkPHP 8,corporate website,lightweight CMS,shared hosting';

    /** 站点名缺省时的首页标题兜底 */
    public const DEFAULT_HOME_TITLE_ZH = '轻量级可扩展建站系统 | ThinkPHP 8';
    public const DEFAULT_HOME_TITLE_EN = 'Lightweight Content Management System | ThinkPHP 8';

    /**
     * 生成同时兼容两套主题命名的 SEO 模板变量
     */
    public static function vars(
        string $title = '',
        string $desc = '',
        string $keywords = '',
        string $titleEn = '',
        string $descEn = '',
        string $keywordsEn = '',
        string $image = ''
    ): array {
        return [
            'pageTitle'        => $title,
            'page_title'       => $title,
            'pageTitleEn'      => $titleEn,
            'page_title_en'    => $titleEn,
            'pageDesc'         => $desc,
            'page_desc'        => $desc,
            'pageDescEn'       => $descEn,
            'page_desc_en'     => $descEn,
            'pageKeywords'     => $keywords,
            'page_keywords'    => $keywords,
            'pageKeywordsEn'   => $keywordsEn,
            'page_keywords_en' => $keywordsEn,
            'page_image'       => $image,
        ];
    }

    /**
     * 补全标题：若页面级标题尚未含站点名且没有分隔符，则追加「 | 站点名」；
     * 已经写全的 seo_title（如「系统优势 | InsiteCMS」）原样返回，不重复拼接。
     */
    public static function fullTitle(string $part, string $siteName, string $homeFallback = ''): string
    {
        $part = trim($part);
        if ($part === '') {
            return $siteName . ($homeFallback !== '' ? ' | ' . $homeFallback : '');
        }
        if ($siteName !== '' && mb_strpos($part, $siteName) !== false) {
            return $part;
        }
        if (preg_match('/\s[|–—-]\s/u', $part)) {
            return $part;
        }
        return $part . ' | ' . $siteName;
    }
}
