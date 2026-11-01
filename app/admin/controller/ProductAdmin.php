<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\HtmlFilter;
use app\service\ProductCategoryService;
use app\service\ProductService;
use app\service\ModuleService;

/**
 * 产品管理（企业主题「产品中心」）
 *
 * 注意这里【不挂 ModuleSwitch 中间件】：模块关掉时数据永远要能编辑。
 * 开关只影响前台可见性（导航隐藏 + 路由 404 + sitemap 剔除），
 * 后台照常通——否则急用时得先开开关才能改数据，反而更麻烦。
 */
class ProductAdmin extends BaseController
{
    public function index()
    {
        $page   = max(1, (int)$this->request->get('page', 1));
        $keyword = trim((string)$this->request->get('keyword', ''));
        $data   = ProductService::adminList($page, 15, $keyword);

        return view('product/list', [
            'title'   => '产品管理',
            'list'    => $data['list'],
            'total'   => $data['total'],
            'page'    => $page,
            'limit'   => 15,
            'keyword' => $keyword,
            'cats'    => ProductCategoryService::all(),
            'enabled' => ModuleService::enabled('product'),
        ]);
    }

    public function create()
    {
        return view('product/edit', [
            'title'    => '新建产品',
            'product'  => null,
            'catNames' => ProductCategoryService::names(),
        ]);
    }

    public function edit(int $id)
    {
        $product = ProductService::findById($id);
        if (!$product) {
            abort(404, '产品不存在');
        }
        return view('product/edit', [
            'title'    => '编辑产品',
            'product'  => $product,
            'catNames' => ProductCategoryService::names(),
        ]);
    }

    public function save()
    {
        $data = $this->request->only([
            'name','slug','cat','summary','cover','model_no','price','specs',
            'status','is_top','sort','seo_title','seo_keywords','seo_description',
        ], 'post');
        $data['content'] = HtmlFilter::clean((string)$this->request->post('content', ''));
        $data['gallery'] = (string)$this->request->post('gallery', '');
        // 图集提交的是 JSON 数组字符串；顺手规整成 ['/storage/x.jpg', ...]
        $data['gallery'] = self::normalizeGallery($data['gallery']);
        $data['is_top']  = (int)($data['is_top'] ?? 0);
        $data['sort']    = (int)($data['sort'] ?? 0);
        $data['cat']     = trim((string)($data['cat'] ?? ''));

        $id = (int)$this->request->post('id', 0);
        try {
            $id = ProductService::save($data, $id);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
        return json(['code' => 0, 'msg' => '保存成功', 'data' => ['id' => $id, 'slug' => $data['slug']]]);
    }

    public function delete(int $id)
    {
        try {
            ProductService::delete($id);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
        return json(['code' => 0, 'msg' => '已删除']);
    }

    /**
     * 产品分类保存
     *
     * 挂在 product 组下而不是独立路由组：分类只服务于产品，
     * 挂在 /admin/product/cat/* 路径上语义更清楚。
     */
    public function catSave()
    {
        $data = $this->request->only(['name', 'slug', 'sort', 'is_show'], 'post');
        $id   = (int)$this->request->post('id', 0);
        try {
            $id = ProductCategoryService::save($data, $id);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
        return json(['code' => 0, 'msg' => '已保存', 'data' => ['id' => $id]]);
    }

    public function catDelete(int $id)
    {
        try {
            ProductCategoryService::delete($id);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
        return json(['code' => 0, 'msg' => '已删除']);
    }

    /**
     * 图集：前端传 JSON 数组字符串，这里只放行站内的相对/绝对图片路径。
     *
     * 不做严格过滤是因为图集最终要拼进模板的 src 属性，
     * 而真正的 XSS 防线在 HtmlFilter 与模板输出转义那一层。
     * 这里只防一种最常见的手滑：把整段文本粘进来存成非法JSON。
     */
    private static function normalizeGallery(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        $arr = json_decode($raw, true);
        if (!is_array($arr)) {
            return '';
        }
        $out = [];
        foreach ($arr as $item) {
            if (!is_string($item)) {
                continue;
            }
            $item = trim($item);
            if ($item !== '' && preg_match('#^(https?://|/|\./)#i', $item)) {
                $out[] = $item;
            }
        }
        $out = array_values(array_unique($out));
        return $out === [] ? '' : (string)json_encode($out, JSON_UNESCAPED_SLASHES);
    }
}