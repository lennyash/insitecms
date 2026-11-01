<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\HtmlFilter;
use app\service\ArticleService;
use app\service\CategoryService;
use app\service\TagService;

class ArticleAdmin extends BaseController
{
    public function index()
    {
        $keyword = (string)$this->request->get('keyword', '');
        $page    = max(1, (int)$this->request->get('page', 1));
        $data    = ArticleService::adminList($page, 15, $keyword);
        return view('article/list', [
            'title'    => '文章管理',
            'list'    => $data['list'],
            'total'   => $data['total'],
            'page'    => $page,
            'limit'   => 15,
            'keyword' => $keyword,
            // 列表要在标题下显示标签。一次性批量取（TagService::forArticles）
            // 而不是行内逐篇调：每页 15 篇，逐篇调就是 1+15 次查询
            'tagsMap' => TagService::forArticles(array_map(fn($a) => (int)$a->id, $data['list'])),
            'now'     => date('Y-m-d H:i:s'), // 模板判断「定时中」用
            /*
             * 分类列表下发给列表页。
             *
             * 【为什么这里要传】
             * 文章分类原本是侧栏一个独立菜单项，现在收进文章列表页当二级入口。
             * 但分类值不值得管，一看各分类下有几篇文章就知道了（热门分类要维护、
             * 空分类可能该删），所以列表页得能显示数量，光给一个跳转按钮等于
             * 把「去管理分类」这个动作推给了用户，但没给任何判断依据。
             *
             * 用 allWithCounts() 而不是 all()：后者不带文章数。
             * 也不能用 nav()：那个只数已发布的，后台看到「0 篇」会误以为分类空了。
             */
            'categories' => CategoryService::allWithCounts(),
        ]);
    }

    public function create()
    {
        return view('article/edit', [
            'title'       => '新建文章',
            'article'    => null,
            'categories' => CategoryService::all(),
            'now'        => date('Y-m-d H:i:s'),
            'tagsJson'   => self::jsonSafe([]),      // 新建没有标签
            'allTags'    => self::jsonSafe(TagService::allNames()),
        ]);
    }

    public function edit(int $id)
    {
        return view('article/edit', [
            'title'       => '编辑文章',
            'article'    => ArticleService::findById($id),
            'categories' => CategoryService::all(),
            'now'        => date('Y-m-d H:i:s'),
            'tagsJson'   => self::jsonSafe(TagService::forArticle($id)),
            'allTags'    => self::jsonSafe(TagService::allNames()),
        ]);
    }

    /**
     * 数组转 JSON 给页面上的 <script> 用。
     *
     * JSON_HEX_TAG/AMP/APOS/QUOT 把 < > & ' " 六个字符转成 \u003C 这样的转义：
     * 变量名里放进 HTML <script> 时，标签名若含 "</script>" 会提前闭合脚本块，
     * 后面的字符就变成可执行的 HTML/JS——这是模板里直接 echo JSON 最常见的注入口。
     * \u003C 在 JS 里解出来就是 <，取值不受影响。
     */
    private static function jsonSafe(array $a): string
    {
        return json_encode(
            array_values($a),
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) ?: '[]';
    }

    public function save()
    {
        $data = $this->request->only([
            'title','title_en','slug','category_id','summary','summary_en','cover','status','is_top',
            'seo_title','seo_keywords','seo_description',
            'seo_title_en','seo_description_en','published_at'
        ], 'post');
        $data['content'] = HtmlFilter::clean((string)$this->request->post('content', ''));
        $data['content_en'] = HtmlFilter::clean((string)$this->request->post('content_en', ''));
        // 标签不走 only()：它可能是 tags[] 数组也可能是逗号串，两种形态
        // only() 的处理不一致，统一交给 TagService::parseInput 去消化
        $data['tags']    = $this->request->post('tags', '');
        $data['status']  = (int)($data['status'] ?? 0);
        $data['is_top']  = (int)($data['is_top'] ?? 0);
        // published_at 的校验/规范化/兜底全部在 ArticleService::save 完成
        $id = (int)$this->request->post('id', 0);
        try {
            $id = ArticleService::save($data, $id);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
        return json(['code' => 0, 'msg' => '保存成功', 'data' => ['id' => $id]]);
    }

    public function delete(int $id)
    {
        ArticleService::delete($id);
        return json(['code' => 0, 'msg' => '已删除']);
    }
}
