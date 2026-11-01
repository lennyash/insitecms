<?php
namespace app;

use think\db\exception\DataNotFoundException;
use think\db\exception\ModelNotFoundException;
use think\db\exception\PDOException;
use think\exception\Handle;
use think\exception\HttpException;
use think\exception\HttpResponseException;
use think\exception\ValidateException;
use think\Response;
use Throwable;

/**
 * 应用异常处理类
 */
class ExceptionHandle extends Handle
{
    /**
     * 不需要记录信息（日志）的异常类列表
     * @var array
     */
    protected $ignoreReport = [
        HttpException::class,
        HttpResponseException::class,
        ModelNotFoundException::class,
        DataNotFoundException::class,
        ValidateException::class,
    ];

    /**
     * 记录异常信息（包括日志或者其它方式记录）
     *
     * @access public
     * @param  Throwable $exception
     * @return void
     */
    public function report(Throwable $exception): void
    {
        // 使用内置的方式记录异常日志
        parent::report($exception);
    }

    /**
     * Render an exception into an HTTP response.
     *
     * @access public
     * @param \think\Request   $request
     * @param Throwable $e
     * @return Response
     */
    public function render($request, Throwable $e): Response
    {
        // 前台：渲染友好的 404 页面（不依赖数据库，避免级联失败）
        if ($e instanceof HttpException && $e->getStatusCode() == 404) {
            try {
                if ($this->app->http->getName() === 'home') {
                    $html = view('error/404')->getContent();
                    return response($html, 404);
                }
            } catch (\Throwable $t) {
                // 视图渲染失败则回落到系统默认处理
            }
        }

        // 数据库连接失败（缺 .env / 账号密码错误 / MySQL 未启动）：渲染配置指引页，避免裸栈
        if ($e instanceof PDOException && $this->isConnectError($e)) {
            try {
                // 显式用 home 应用的视图目录渲染：故障可能发生在任意应用（前台/后台），此页不依赖数据库
                $cachePath = $this->app->getRuntimePath() . 'temp/';
                if (!is_dir($cachePath)) {
                    @mkdir($cachePath, 0755, true);
                }
                $tpl = new \think\Template([
                    'view_path'  => $this->app->getRootPath() . 'app/home/view/',
                    'cache_path' => $cachePath,
                ]);
                ob_start();
                $tpl->fetch('error/db', ['db_error' => $this->debugDetail($e)]);
                $html = ob_get_clean();
                return response($html, 500);
            } catch (\Throwable $t) {
                // 视图渲染失败则回落到系统默认处理
            }
        }

        // 其他错误交给系统处理
        return parent::render($request, $e);
    }

    /**
     * 判断是否为「连接类」数据库错误（而非 SQL 语法等运行期错误）
     * 1045/1044 拒绝访问 · 1049 库不存在 · 2002/2003 连不上 · 1130 主机不允许
     */
    private function isConnectError(PDOException $e): bool
    {
        foreach (['1045', '1044', '1049', '2002', '2003', '1130', '1042'] as $code) {
            if (str_contains($e->getMessage(), '[' . $code . ']')) {
                return true;
            }
        }
        return false;
    }

    /** 调试模式下输出原始错误信息，生产模式只给通用说明 */
    private function debugDetail(Throwable $e): string
    {
        $msg = htmlentities((string)$e->getMessage());
        if ($this->app->isDebug()) {
            return $msg . "\n" . htmlentities((string)$e->getFile()) . ':' . $e->getLine();
        }
        return '生产模式已隐藏详细错误信息（APP_DEBUG = false）。';
    }
}
