<?php
/**
 * 登录认证门面（本地凭据）
 *
 * 只做一件事：校验 username + password，通过就返回 open_id。
 *   - 凭据表：{TABPREFIX}credential（username / password / open_id）
 *   - open_id：o_ + 32 位十六进制（createUuidV4 去横线，仿微信 openid）
 *   - 不关联任何业务表；应用拿 open_id 去自己的表找用户
 *
 * 会话按 app 隔离：session('auth_<app>_open_id')
 *
 * @package Candy\Extend\Auth
 * @author 刘森 (fingerboy@qq.com)
 * @date 2026-12-28 16:00:00
 */

declare(strict_types=1);

namespace Candy\Extend\Auth;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class Login
{
    /** 凭据表（不带前缀，由 DB 层补 TABPREFIX） */
    private const TABLE = 'credential';

    /** open_id 公共头（仿微信 openid） */
    public const OPEN_ID_PREFIX = 'o_';

    /** 单请求缓存：app => array|null */
    private static array $users = [];

    /**
     * 生成 open_id：o_ + 32 位十六进制（UUIDv4 去横线）
     *
     * @return string
     */
    public static function generateOpenId(): string
    {
        return self::OPEN_ID_PREFIX . str_replace('-', '', createUuidV4());
    }

    /**
     * 本地凭据校验：username + password → open_id
     *
     * @param string $app 应用标识（会话隔离用）
     * @param string $username 登录名
     * @param string $password 明文
     * @return array{ok:bool,open_id:?string,message:string}
     */
    public static function attempt(string $app, string $username, string $password): array
    {
        $app = self::appName($app);
        $username = trim($username);
        if ($username === '' || $password === '') {
            return ['ok' => false, 'open_id' => null, 'message' => '用户名和密码不能为空'];
        }
        $row = self::findBy('username', $username);
        if ($row === null || !password_verify($password, (string) ($row['password'] ?? ''))) {
            return ['ok' => false, 'open_id' => null, 'message' => '用户名或密码错误'];
        }
        $openId = (string) ($row['open_id'] ?? '');
        if ($openId === '') {
            return ['ok' => false, 'open_id' => null, 'message' => '凭据记录缺少 open_id'];
        }
        session(self::sessionKey($app), $openId);
        self::$users[$app] = ['open_id' => $openId, 'username' => (string) ($row['username'] ?? $username)];
        return ['ok' => true, 'open_id' => $openId, 'message' => '登录成功'];
    }

    /**
     * 是否已登录
     *
     * @param string $app 应用标识
     * @return bool
     */
    public static function check(string $app): bool
    {
        return self::user($app) !== null;
    }

    /**
     * 当前登录的 open_id（未登录返回空串）
     *
     * @param string $app 应用标识
     * @return string
     */
    public static function id(string $app): string
    {
        $user = self::user($app);
        return $user === null ? '' : (string) $user['open_id'];
    }

    /**
     * 当前登录用户：['open_id' => ..., 'username' => ...]
     *
     * @param string $app 应用标识
     * @return array{open_id:string,username:string}|null
     */
    public static function user(string $app): ?array
    {
        $app = self::appName($app);
        if (array_key_exists($app, self::$users)) {
            return self::$users[$app];
        }
        $openId = (string) session(self::sessionKey($app));
        if ($openId === '') {
            return self::$users[$app] = null;
        }
        $row = self::findBy('open_id', $openId);
        if ($row === null) {
            self::logout($app);
            return self::$users[$app] = null;
        }
        return self::$users[$app] = [
            'open_id' => (string) $row['open_id'],
            'username' => (string) $row['username'],
        ];
    }

    /**
     * 退出登录（清本 app 的会话）
     *
     * @param string $app 应用标识
     * @return void
     */
    public static function logout(string $app): void
    {
        $app = self::appName($app);
        self::$users[$app] = null;
        session(self::sessionKey($app), null);
    }

    /**
     * 要求已登录：未登录时 JSON 请求返 401，页面请求跳转
     *
     * @param string $app 应用标识
     * @param string $redirect 未登录跳转地址（空则不跳，只终止）
     * @return void
     */
    public static function require(string $app, string $redirect = ''): void
    {
        if (self::check($app)) {
            return;
        }
        if (self::wantsJson()) {
            if (function_exists('headers')) {
                headers('Content-Type: application/json; charset=utf-8');
                headers('', 401);
            }
            if (function_exists('stop')) {
                stop((string) json_encode(['code' => 401, 'message' => '未登录', 'data' => null], JSON_UNESCAPED_UNICODE));
            }
            return;
        }
        if ($redirect !== '' && function_exists('headers')) {
            headers('Location: ' . $redirect, 302);
        }
        if (function_exists('stop')) {
            stop();
        }
    }

    /**
     * 规范化 app 名
     *
     * @param string $app
     * @return string
     */
    private static function appName(string $app): string
    {
        $app = strtolower((string) preg_replace('/[^A-Za-z0-9_]/', '', $app));
        return $app === '' ? 'app' : $app;
    }

    /**
     * 会话键
     *
     * @param string $app
     * @return string
     */
    private static function sessionKey(string $app): string
    {
        return 'auth_' . $app . '_open_id';
    }

    /**
     * 是否期望 JSON 响应（json 后缀 / Accept / XHR）
     *
     * @return bool
     */
    private static function wantsJson(): bool
    {
        $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
        if (stripos($accept, 'application/json') !== false) {
            return true;
        }
        $xrw = (string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '');
        if (strcasecmp($xrw, 'XMLHttpRequest') === 0) {
            return true;
        }
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
        return $path !== '' && str_ends_with($path, '.json');
    }

    /**
     * 凭据表查询
     *
     * @param string $field 字段名（内部常量，非用户输入）
     * @param string $value 值
     * @return array<string,mixed>|null
     */
    private static function findBy(string $field, string $value): ?array
    {
        $row = D(self::TABLE)->where([$field => $value])->find();
        return is_array($row) ? $row : null;
    }
}
