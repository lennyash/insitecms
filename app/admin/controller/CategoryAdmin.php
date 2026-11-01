<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\CategoryService;

class CategoryAdmin extends BaseController
{
    public function index()
    {
        return view('category/list', ['title' => '文章分类', 'list' => CategoryService::all()]);
    }

    public function save()
    {
        $data = $this->request->only(['name','name_en','slug','parent_id','sort','seo_title','seo_keywords','seo_description'], 'post');
        $id   = (int)$this->request->post('id', 0);
        try {
            $id = CategoryService::save($data, $id);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
        return json(['code' => 0, 'msg' => '保存成功', 'data' => ['id' => $id]]);
    }

    public function delete(int $id)
    {
        try {
            CategoryService::delete($id);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }
        return json(['code' => 0, 'msg' => '已删除']);
    }
}
