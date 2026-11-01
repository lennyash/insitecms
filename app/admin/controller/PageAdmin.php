<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\HtmlFilter;
use app\service\PageService;

/**
 * 单页管理（关于我们、联系方式等固定页面）
 * 页面无发布状态：保存即前台生效（内容少、误操作成本低）
 */
class PageAdmin extends BaseController
{
    public function index()
    {
        return view('page/list', [
            'title' => '页面管理',
            'list'  => PageService::all(),
        ]);
    }

    public function create()
    {
        return view('page/edit', [
            'title' => '新建页面',
            'page'  => null,
        ]);
    }

    public function edit(int $id)
    {
        return view('page/edit', [
            'title' => '编辑页面',
            'page'  => PageService::findById($id),
        ]);
    }

    public function save()
    {
        $data = $this->request->only([
            'title','title_en','slug','sort','seo_title','seo_keywords','seo_description',
            'seo_title_en','seo_description_en'
        ], 'post');
        $data['content'] = HtmlFilter::clean((string)$this->request->post('content', ''));
        $data['content_en'] = HtmlFilter::clean((string)$this->request->post('content_en', ''));
        $data['sort']    = (int)($data['sort'] ?? 0);

        $id = (int)$this->request->post('id', 0);
        try {
            $id = PageService::save($data, $id);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
        return json(['code' => 0, 'msg' => '保存成功', 'data' => ['id' => $id, 'slug' => $data['slug']]]);
    }

    public function delete(int $id)
    {
        try {
            PageService::delete($id);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
        return json(['code' => 0, 'msg' => '已删除']);
    }
}