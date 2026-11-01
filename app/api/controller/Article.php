<?php
declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\service\ArticleService;

/** 对外 API（预留）。统一返回 {code, msg, data} */
class Article extends BaseController
{
    public function list()
    {
        $page  = max(1, (int)$this->request->get('page', 1));
        $limit = min(50, max(1, (int)$this->request->get('limit', 10)));
        $cat   = $this->request->get('category');
        $data  = ArticleService::publishedList($page, $limit, $cat !== null ? (int)$cat : null);
        return json(['code' => 0, 'msg' => 'ok', 'data' => $data]);
    }

    public function detail(string $slug)
    {
        $article = ArticleService::publishedDetail($slug);
        if (!$article) {
            return json(['code' => 404, 'msg' => '文章不存在', 'data' => null]);
        }
        return json(['code' => 0, 'msg' => 'ok', 'data' => $article]);
    }
}
