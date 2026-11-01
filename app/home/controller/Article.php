<?php
declare(strict_types=1);

namespace app\home\controller;

use app\model\Category;
use app\service\ArticleService;
use app\service\CategoryService;
use app\service\SettingService;
use app\service\TagService;
use app\BaseController;

class Article extends BaseController
{
    /** 列表页：/article 或 /category/{slug} */
    public function list(int $page = 1, ?string $cat = null)
    {
        $categoryId = null;
        $currentCat = null;
        if ($cat !== null) {
            $currentCat = CategoryService::findBySlug($cat);
            if (!$currentCat) {
                abort(404, $this->slugDiagnose('分类', $cat, Category::field('id,name,slug')->select()->toArray()));
            }
            $categoryId = (int)$currentCat->id;
        }
        $data  = ArticleService::publishedList($page, 10, $categoryId);
        $title = $currentCat ? ($currentCat->seo_title ?: $currentCat->name) : '文章';
        $desc  = $currentCat ? ($currentCat->seo_description ?: '') : '';
        // 双语：英文 title/描述缺 '' 时由 layout 回退中文值
        $titleEn = $currentCat
            ? ($currentCat->seo_title_en ?: ($currentCat->name_en ?: $currentCat->name))
            : 'News';
        return view('list', [
            'settings'   => SettingService::all(),
            'nav'        => CategoryService::nav(),
            'navOn'      => 'article',
            'list'       => $data['list'],
            'total'      => $data['total'],
            'page'       => $data['page'],
            'limit'      => $data['limit'],
            'currentCat' => $currentCat,
            // 列表卡片也要显示标签。批量取一次而不是行内逐篇查：
            // 一页 10 篇，逐篇查就是 1+10 次 SQL
            'tagsMap'    => TagService::forArticles(array_map(fn($a) => (int)$a->id, $data['list'])),
            // 侧栏热门榜：与详情页同一套组件，取浏览量最高的 5 篇
            'hot'        => ArticleService::hot(5),
            'pageTitle'  => $title,
            'pageDesc'   => $desc,
            'pageTitleEn' => $titleEn,
            'pageDescEn'  => $currentCat ? ($currentCat->seo_description_en ?: '') : '',
        ]);
    }

    /** 详情页：/article/{slug} */
    public function detail(string $slug)
    {
        $article = ArticleService::publishedDetail($slug);
        if (!$article) {
            abort(404, $this->slugDiagnose('文章', $slug, \app\model\Article::field('id,title,slug')->select()->toArray()));
        }

        // og:image / JSON-LD image：封面图补全为绝对地址
        $pageImage = '';
        if (!empty($article->cover)) {
            $cover     = (string)$article->cover;
            $siteUrl   = rtrim(SettingService::get('site_url', $this->request->domain()), '/');
            $pageImage = str_starts_with($cover, 'http') ? $cover : $siteUrl . '/' . ltrim($cover, '/');
        }

        $neighbors = ArticleService::neighbors($article);
        return view('detail', [
            'settings'   => SettingService::all(),
            'nav'        => CategoryService::nav(),
            'navOn'      => 'article',
            'article'    => $article,
            'prev'       => $neighbors['prev'],
            'next'       => $neighbors['next'],
            // 参考稿相关推荐固定 2 张、2 列正好排满；同分类优先已由 related() 保证
            'related'    => ArticleService::related($article, 2),
            // 侧栏热门榜：排除当前文章，否则第一条永远是读者正在看的这篇
            'hot'        => ArticleService::hot(5, (int)$article->id),
            'tags'       => TagService::forArticle((int)$article->id),
            'readMin'    => (int)ceil(mb_strlen(strip_tags((string)$article->content)) / 400) ?: 1,
            'pageTitle'  => $article->seo_title ?: $article->title,
            'pageDesc'   => $article->seo_description ?: $article->summary,
            // 双语：英文 title/描述缺省时由 layout 回退中文值
            'pageTitleEn' => $article->seo_title_en ?: ($article->title_en ?: $article->title),
            'pageDescEn'  => $article->seo_description_en ?: ($article->summary_en ?: ''),
            'page_image' => $pageImage,
        ]);
    }

    /**
     * 404 诊断信息。
     * 生产环境只给一句「XX不存在」；debug 模式把 URL 里的 slug 与库中现有 slug
     * （附 HEX 编码）摆在一起——大小写差异、首尾空格等不可见字符一眼可见。
     */
    private function slugDiagnose(string $label, string $visited, array $rows): string
    {
        if (!$this->app->isDebug()) {
            return $label . '不存在';
        }
        $existing = [];
        foreach ($rows as $r) {
            $existing[] = sprintf('%s(id=%s, HEX=%s)', var_export((string)$r['slug'], true), $r['id'], strtoupper(bin2hex((string)$r['slug'])));
        }
        return sprintf(
            '%s不存在：URL 参数为 %s；库中现有 slug：%s',
            $label,
            var_export($visited, true),
            $existing ? implode('、', $existing) : '（空）'
        );
    }
}
