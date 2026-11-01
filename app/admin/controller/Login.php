<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\LoginGuard;
use app\service\UserService;

class Login extends BaseController
{
    public function index()
    {
        if (session('admin_uid')) return redirect((string)url('/admin/article'));
        return view('login');
    }

    public function doLogin()
    {
        $username = trim((string)$this->request->post('username', ''));
        $password = (string)$this->request->post('password', '');
        $ip       = $this->request->ip();

        // 防爆破：锁定期内连密码核对都不做。
        // 消息里不含「账号不存在」「密码错误」的区别，避免被拿来枚举用户名
        $locked = LoginGuard::lockedSeconds($username, $ip);
        if ($locked > 0) {
            $min = (int)ceil($locked / 60);
            return view('login', ['error' => "失败次数过多，该账号已被暂时锁定，请 {$min} 分钟后再试"]);
        }

        $user = UserService::login($username, $password);
        if (!$user) {
            LoginGuard::fail($username, $ip);
            $left = LoginGuard::remainingTries($username, $ip);
            $msg  = $left > 0
                ? "用户名或密码错误（还可尝试 {$left} 次）"
                : '用户名或密码错误';
            return view('login', ['error' => $msg]);
        }

        // 成功必须清零：不清的话，主人之前手滑攒下的失败次数会留着，
        // 下次再输错一次就直接顶到阈值被锁
        LoginGuard::clear($username, $ip);

        session('admin_uid', $user->id);
        session('admin_name', $user->nickname ?: $user->username);
        // 自定义头像：登录即带进 session，顶栏与个人中心无需再查库即可显示
        session('admin_avatar', $user->avatar ?: '');
        return redirect((string)url('/admin/article'));
    }

    public function logout()
    {
        session(null);
        return redirect((string)url('/admin/login'));
    }
}
