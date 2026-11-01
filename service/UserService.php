<?php
declare(strict_types=1);

namespace app\service;

use app\model\User;

class UserService
{
    public static function login(string $username, string $password): ?User
    {
        $user = User::where('username', $username)->where('status', 1)->find();
        if ($user && password_verify($password, $user->password)) {
            return $user;
        }
        return null;
    }

    /**
     * 修改密码：校验原密码后更新哈希
     */
    public static function changePassword(User $user, string $oldPassword, string $newPassword): bool
    {
        if (!password_verify($oldPassword, $user->password)) {
            return false;
        }
        $user->password = password_hash($newPassword, PASSWORD_DEFAULT);
        $user->save();
        return true;
    }
}
