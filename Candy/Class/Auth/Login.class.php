<?php
/**
 * 登录认证门面（本地凭据 → open_id）
 *
 * 只做一件事：校验 username + password，通过就返回 open_id。
 *   - 凭据表：{TABPREFIX}credential（username / password / union_id）
 *   - union_id：主身份，o + 32 位十六进制（createUuidV4 去横线），生成一次永不改
 *   - open_id：按应用派生，不落库——
 *       open_id(app) = 'o' + substr(hash_hmac('sha256', app_id + "\0" + union_id, secret), 0, 32)
 *       同参数（app_id / union_id / secret）每次结果一致；不同 app 得到不同 open_id
 *   - 不关联任何业务表；应用拿 open_id 去自己的表找用户
 *
 * 会话按 app 隔离：session('auth_<app>_uid') 存 union_id（不是 open_id）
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
    public const OPEN_ID_PREFIX = 'o';

    /** 默认应用标识（Admin 项目 id 硬化兜底：不传 app 时按它派生） */
    public const DEFAULT_APP = 'candy_auth_admin';

    /** 单请求缓存：app => array|null */
    private static array $users = [];

    /**
     * 生成 union_id：o + 32 位十六进制（UUIDv4 去横线）
     *
     * 建凭据时生成一次，之后永不改变。
     *
     * @return string
     */
    public static function generateUnionId(): string
    {
        return self::OPEN_ID_PREFIX . str_replace('-', '', createUuidV4());
    }

    /**
     * 按应用派生 open_id（确定性，不落库）
     *
     * 同 app + 同 union_id + 同 secret 每次结果一致；不同 app 得到不同结果。
     *
     * @param string $app 应用标识（app_id）
     * @param string $unionId 主身份
     * @return string
     */
    public static function openIdFor(string $app, string $unionId): string
    {
        $app = self::appName($app);
        $unionId = trim($unionId);
        if ($unionId === '') {
            return '';
        }
        $secret = self::secret();
        $payload = $app . "\0" . $unionId;
        $digest = $secret !== '' ? hash_hmac('sha256', $payload, $secret) : hash('sha256', $payload);
        return self::OPEN_ID_PREFIX . substr($digest, 0, 32);
    }

    /**
     * 本地凭据校验：username + password → 该 app 的 open_id
     *
     * @param string $app 应用标识（会话隔离 + 派生参数）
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
        $unionId = trim((string) ($row['union_id'] ?? ''));
        if ($unionId === '') {
            return ['ok' => false, 'open_id' => null, 'message' => '凭据记录缺少 union_id'];
        }
        $openId = self::openIdFor($app, $unionId);
        session(self::sessionKey($app), $unionId);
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
     * open_id 按当前 app 现算，不落库。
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
        $unionId = trim((string) session(self::sessionKey($app)));
        if ($unionId === '') {
            return self::$users[$app] = null;
        }
        $row = self::findBy('union_id', $unionId);
        if ($row === null) {
            self::logout($app);
            return self::$users[$app] = null;
        }
        return self::$users[$app] = [
            'open_id' => self::openIdFor($app, $unionId),
            'username' => (string) ($row['username'] ?? ''),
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
     * 取派生密钥（Source/Inc/Auth.inc.php 的 open_id_secret；为空则用纯 sha256）
     *
     * @return string
     */
    private static function secret(): string
    {
        if (!function_exists('loadConfig')) {
            return '';
        }
        $config = loadConfig('Auth');
        return is_array($config) ? trim((string) ($config['open_id_secret'] ?? '')) : '';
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
        return $app === '' ? self::DEFAULT_APP : $app;
    }

    /**
     * 会话键（存 union_id）
     *
     * @param string $app
     * @return string
     */
    private static function sessionKey(string $app): string
    {
        return 'auth_' . $app . '_uid';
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
