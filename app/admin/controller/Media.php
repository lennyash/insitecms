<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\model\Media as MediaModel;
use app\service\MediaService;

class Media extends BaseController
{
    /** wangEditor 及后台共用的上传接口 */
    public function upload()
    {
        try {
            $result = MediaService::uploadImage($this->request->file('file'));
            return json(['errno' => 0, 'data' => self::wangEditorPayload($result)]);
        } catch (\Throwable $e) {
            return json(['errno' => 1, 'message' => $e->getMessage()]);
        }
    }

    /**
     * 组装 wangEditor 4 要求的上传响应体
     *
     * 【踩坑】data 必须是【数组】，不能是对象。
     * wangEditor 4 源码（dist/wangEditor.js）的成功回调：
     *     var data = result.data;
     *     forEach(data, function (link) {
     *       typeof link === 'string' ? insertImg(link) : insertImg(link.url, link.alt, link.href)
     *     })
     * forEach 只能遍历数组，传对象等于什么都不做 —— 不抛异常、不弹提示、
     * 图片静默不显示（表现为「传完啥反应也没有」）。
     * 这是 wangEditor 5 文档写 data 可以是对象导致的误解，v4 不支持。
     *
     * url 必须以 / 开头（站点根绝对路径），否则编辑器会当成相对路径
     * 拼接到当前页面目录下，变成 /admin/article/storage/xxx → 404。
     */
    private static function wangEditorPayload(array $result): array
    {
        return [[
            'url'  => $result['url'],
            'alt'  => $result['filename'] ?? '',
            'href' => '',
        ]];
    }

    /** 媒体库：网格浏览全部上传图片 */
    public function index()
    {
        // 一次全站扫描算出「路径 => 引用处数」表，列表标记、筛选、看板共用同一份口径。
        // 【为什么不逐条查】每张图查三张表 = 24 条一页 72 次查询，媒体库会被拖死。
        $usageMap = MediaService::usageMap();

        // 「只看未引用」筛选：孤儿 ID 集合一次性算出，交给 whereIn 过滤，
        // 分页在数据库侧完成，不会出现「筛选后每页只有几行」的问题。
        $onlyUnused = $this->request->get('unused') === '1';
        $orphan     = MediaService::orphanIndex($usageMap);
        $orphanSet  = array_flip($orphan['ids']);

        $query = MediaModel::order('id', 'desc');
        if ($onlyUnused) {
            if ($orphan['ids']) {
                $query->whereIn('id', $orphan['ids']);
            } else {
                // 没有孤儿图时也要给一个恒假条件，
                // 否则会退化成「显示全部」——筛选器说在看未引用，页面却列出所有图。
                $query->where('id', '<', 0);
            }
        }
        // 【paginate 的参数位置】
        // 第二个参数是 $simple（int|bool，简洁模式/总数），不是配置数组；
        // 配置只能通过第一个参数以数组形式传（list_rows / query / var_page…）。
        // 传错的话 PHP 直接 TypeError，页面 500。
        $list = $query->paginate(['list_rows' => 24]);

        $list->each(function (MediaModel $m) use ($usageMap, $orphanSet) {
            $m->size_text = MediaService::formatBytes((int)$m->size);
            $path = MediaService::normalizePath((string)$m->path);
            $ref  = $usageMap[$path] ?? ['cover' => 0, 'body' => 0, 'total' => 0];
            $m->ref_cover  = (int)$ref['cover'];
            $m->ref_body   = (int)$ref['body'];
            $m->ref_total  = (int)$ref['total'];
            // 未被任何文章/单页/产品引用：标出来，方便清理回收空间
            $m->is_unused  = isset($orphanSet[(int)$m->id]);
        });

        // 容量看板数据直接随页面下发，省一次请求
        $stats = MediaService::stats($usageMap);
        return view('media/media', [
            'title'      => '媒体库',
            'list'       => $list,
            'stats'      => $stats,
            // 分页链接要带上 picker 参数，否则在浮层里点「下一页」
            // 就会掉回普通媒体库模式，选择模式和确认按钮一起消失。
            // sel 是已选列表（前端翻页时用 JS 补写），这里先原样回填，
            // 保证「打开浮层 → 翻页 → 返回」这条路径上已选不丢。
            'picker_query' => self::pickerQuery($this->request),
            // 筛选态：让模板能把「只看未引用」显示成高亮按钮，
            // 并把该参数带进分页链接（否则翻页后筛选悄悄失效）
            'only_unused'  => $onlyUnused,
            'unused_query' => $onlyUnused ? '&unused=1' : '',
            // 两个筛选按钮的 href 在控制器侧拼好。
            // 【为什么不在模板里拼】picker_query 自带 & 前缀，
            // 模板里再拼 ? 会出现「?&picker=1」这种怪 URL，
            // 虽然多数浏览器能认，但没必要给自己埋坑。
            // unused=0 显式给「全部」，避免残留旧的 unused=1。
            'href_all'     => self::filterHref($this->request, false),
            'href_unused'  => self::filterHref($this->request, true),
            // 孤儿图占用空间的可读文案（模板里不做单位换算，避免各处口径不一）
            'orphan_bytes_text' => MediaService::formatBytes((int)$stats['orphan_bytes']),
            // 配额原始 MB 值放data 属性，前端改配额时直接拿它做默认值，
            // 不必从前端格式化后的 "1.17 GB" 字符串反解（会踩单位换算的坑）
            'quota_mb'   => (int)round($stats['quota_bytes'] / 1048576),
            // 内联 JSON 在控制器侧拼好：在模板里做字符串拼接容易被标签引擎误解析
            'stats_json' => json_encode([
                'bytes'        => $stats['bytes'],
                'quota_bytes'  => $stats['quota_bytes'],
                'free_bytes'   => $stats['free_bytes'],
                'files'        => $stats['files'],
                'used_percent' => $stats['used_percent'],
                'orphan_files' => $stats['orphan_files'],
                'orphan_bytes' => $stats['orphan_bytes'],
            ], JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * 把选择器模式的查询参数原样拼成 "&a=b" 形式，供分页链接使用。
     *
     * 【为什么只放行这三个参数】
     * 这里是把用户输入拼进 href，必须白名单而不是直接 http_build_query($_GET)，
     * 否则 ?page=2&xxx=<script> 会被原样反射进页面（反射型 XSS）。
     * picker/multi/sel 三个参数只影响前端选择态，拼错的后果最多是浮层失效。
     *
     * 值统一用 rawurlencode，且过滤掉换行——href 里出现裸换行会让某些浏览器
     * 截断链接，表现是「点了下一页没反应」。
     */
    private static function pickerQuery($request): string
    {
        if ($request->get('picker') !== '1') {
            return '';
        }
        $parts = ['picker=1'];
        if ($request->get('multi') === '1') {
            $parts[] = 'multi=1';
        }
        $sel = (string)$request->get('sel', '');
        if ($sel !== '') {
            $parts[] = 'sel=' . rawurlencode(str_replace(["\r", "\n"], '', $sel));
        }
        return '&' . implode('&', $parts);
    }

    /**
     * 拼「全部图片 / 只看未引用」两个筛选按钮的 href
     *
     * picker 模式下这些参数必须一起带上：少了 picker=1，
     * 点一下筛选就会从选图浮层跳回普通媒体库页，选图模式整个丢掉。
     */
    private static function filterHref($request, bool $onlyUnused): string
    {
        $parts = [];
        if ($request->get('picker') === '1') {
            $parts[] = 'picker=1';
            if ($request->get('multi') === '1') {
                $parts[] = 'multi=1';
            }
            $sel = (string)$request->get('sel', '');
            if ($sel !== '') {
                $parts[] = 'sel=' . rawurlencode(str_replace(["\r", "\n"], '', $sel));
            }
        }
        $parts[] = $onlyUnused ? 'unused=1' : 'unused=0';
        return '?' . implode('&', $parts);
    }

    /**
     * 容量统计接口（媒体库页面异步刷新用）
     *
     * 1.2G 是虚拟主机的硬约束，传到一半被截断极难排查，
     * 所以用量必须随时可查。
     */
    public function stats()
    {
        return json(['code' => 0, 'data' => MediaService::stats()]);
    }

    /** 设置配额上限（MB） */
    public function quota()
    {
        $mb = (int)$this->request->post('quota_mb', 0);
        if ($mb <= 0) {
            return json(['code' => 1, 'msg' => '请填写大于 0 的配额（MB）']);
        }
        // 上限保护：填到 10TB 显然是把字段填错了
        if ($mb > 1024 * 1024 * 10) {
            return json(['code' => 1, 'msg' => '配额超出合理范围（上限 10TB）']);
        }
        \app\model\Setting::where('key', 'media_quota_mb')->delete();
        \app\model\Setting::create(['key' => 'media_quota_mb', 'value' => (string)$mb]);
        return json(['code' => 0, 'msg' => '已保存', 'data' => MediaService::stats()]);
    }

    /**
     * 删除前引用检查（前端先调这个拿到明细，再决定是否弹确认）
     * 返回 total=0 表示无人使用，可安全删除
     */
    public function usage(int $id)
    {
        $media = MediaModel::find($id);
        if (!$media) {
            return json(['code' => 1, 'msg' => '文件不存在或已删除']);
        }
        $stat = MediaService::usage((string)$media->path);
        return json([
            'code'    => 0,
            'total'   => $stat['total'],
            'cover'   => $stat['cover'],
            'body'    => $stat['body'],
            'details' => $stat['total'] > 0 ? MediaService::usageDetails((string)$media->path) : [],
        ]);
    }

    /** 删除媒体：被内容引用的图片拒绝删除，避免线上裂图 */
    public function delete(int $id)
    {
        $media = MediaModel::find($id);
        if (!$media) {
            return json(['code' => 1, 'msg' => '文件不存在或已删除']);
        }

        // 覆盖文章 / 单页 / 产品三处（早期只查 articles，会漏掉单页与产品正在用的图）
        $stat = MediaService::usage((string)$media->path);
        if ($stat['total'] > 0) {
            $parts = [];
            if ($stat['cover'] > 0) {
                $parts[] = $stat['cover'] . ' 处封面';
            }
            if ($stat['body'] > 0) {
                $parts[] = $stat['body'] . ' 处正文/图集';
            }
            return json([
                'code' => 1,
                'msg'  => '该图片正被 ' . $stat['total'] . ' 处内容使用（' . implode('、', $parts)
                        . '），删除后会出现裂图。请先替换后再删除。',
            ]);
        }

        // 归一化再拼绝对路径：Windows 时代入库的 path 带反斜杠，
        // 直接拼接在 Linux 上会找不到文件（删不掉，媒体表却已记录删除）
        $rel = MediaService::normalizePath((string)$media->path);
        $abs = app()->getRootPath() . 'public/storage/' . $rel;
        if (is_file($abs)) {
            @unlink($abs);
        }
        $media->delete();
        return json(['code' => 0, 'msg' => '已删除']);
    }
}
