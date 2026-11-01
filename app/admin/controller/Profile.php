<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\model\User;
use app\service\MediaService;
use app\service\UserService;

class Profile extends BaseController
{
    public function index()
    {
        $user = User::find(session('admin_uid'));
        if (!$user) {
            return redirect((string)url('/admin/login'));
        }
        return view('profile/profile', ['title' => '个人中心', 'user' => $user]);
    }

    public function save()
    {
        $uid      = (int)session('admin_uid');
        $user     = User::find($uid);
        if (!$user) {
            return json(['code' => 1, 'msg' => '登录已过期，请重新登录']);
        }

        $nickname = trim((string)$this->request->post('nickname', ''));
        if ($nickname !== '' && mb_strlen($nickname) > 50) {
            return json(['code' => 1, 'msg' => '昵称不能超过 50 个字符']);
        }

        $old = (string)$this->request->post('old_password', '');
        $new = (string)$this->request->post('new_password', '');
        $cfm = (string)$this->request->post('confirm_password', '');

        // 三个密码字段任一填写即视为「要改密码」，必须三项齐全
        $changingPwd = $old !== '' || $new !== '' || $cfm !== '';
        if ($changingPwd) {
            if ($old === '' || $new === '' || $cfm === '') {
                return json(['code' => 1, 'msg' => '修改密码需要填写原密码、新密码和确认密码']);
            }
            if ($new !== $cfm) {
                return json(['code' => 1, 'msg' => '两次输入的新密码不一致']);
            }
            if (strlen($new) < 6) {
                return json(['code' => 1, 'msg' => '新密码至少 6 位']);
            }
            if (!UserService::changePassword($user, $old, $new)) {
                return json(['code' => 1, 'msg' => '原密码不正确']);
            }
        }

        if ($nickname !== '' && $nickname !== $user->nickname) {
            $user->nickname = $nickname;
            $user->save();
            // 昵称改动同步到顶栏身份胶囊
            session('admin_name', $nickname ?: $user->username);
        }

        return json(['code' => 0, 'msg' => $changingPwd ? '密码已修改，请牢记新密码' : '保存成功']);
    }

    /**
     * 上传自定义头像
     *
     * 只接受当前登录管理员本人上传（uid 取自 session，不信任前端传的 id）。
     * 校验与落盘交给 MediaService::uploadAvatar（双重判型 + setExtension 防 WebShell），
     * 这里只负责：拿到 URL → 写 users.avatar → 同步 session 让顶栏即时刷新。
     */
    public function avatar()
    {
        $uid  = (int)session('admin_uid');
        $user = User::find($uid);
        if (!$user) {
            return json(['code' => 1, 'msg' => '登录已过期，请重新登录']);
        }

        $file = $this->request->file('file');
        try {
            $result = MediaService::uploadAvatar($file, $uid);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage()]);
        }

        $user->avatar = $result['url'];
        $user->save();

        // 同步到 session：顶栏身份胶囊与个人中心无需刷新页面即可显示新头像
        session('admin_avatar', $result['url']);
        return json(['code' => 0, 'msg' => '头像已更新', 'url' => $result['url']]);
    }
}
