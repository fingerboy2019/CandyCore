<?php
/***
 * 框架内置端点：统一账号服务入口（/sys/sso）
 *
 * 定位：只做「入口 + 令牌鉴权 + 钩子分发」，**不含任何登录实现**。
 *   - 访问必须带端点令牌（Guard::token），防匿名爆破；
 *   - 每次认证请求提交 app_id（GET/POST；字母数字下划线连字符，1-32 位），
 *     服务用 app_id + union_id 派生该应用的 open_id；
 *     Admin 项目 id 硬化兜底：Admin 可不传 app_id，缺省按 candy_auth_admin 处理；显式传了就必须合法；
 *   - 业务由项目实现的全局钩子函数承担：
 *       function ssoService(string $action, array $input): array|string
 *     放在 Source/Func/sso.func.php（boot 自动加载），或任何已加载的全局函数文件；
 *   - 钩子返回数组 → 框架输出 JSON；返回字符串 → 原样输出；
 *   - 项目未实现钩子 → 返回 404 JSON（降级提示，不报 500）。
 *
 * 动作（?do=）：
 *   login  —— 统一账号登录
 *   verify —— 校验凭据/ticket
 *   logout —— 注销
 *   me     —— 当前登录态（可选，随钩子实现）
 *
 * 约束：路径必须两段（sys/sso）；已列入 Url::AUTH_TOKEN_REQUIRED。
 *
 * $Author: 刘森 (fingerboy@qq.com) $
 * $Date: 2026-12-28 15:40:00 $
 *
 * @package Candy\Extend\Tools\Endpoint
 */
namespace Candy\Extend\Tools\Endpoint;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

class Sso
{
    /** 默认动作 */
    private const DEFAULT_ACTION = 'authorize';

    /** 允许的动作白名单（OAuth2 + 兼容旧钩子） */
    private const ACTIONS = ['authorize', 'token', 'verify', 'revoke', 'userinfo', 'login', 'logout', 'me'];

    /** OAuth2 协议动作：由框架内置协议层处理，不转发钩子 */
    private const OAUTH_ACTIONS = ['authorize', 'token', 'verify', 'revoke', 'userinfo'];

    /** 默认应用标识（Admin 项目 id 硬化兜底：不传 app_id 时按它处理） */
    private const DEFAULT_APP_ID = 'candy_auth_admin';

    /**
     * 入口
     *
     * @return string JSON，或钩子原样返回的字符串（HTML 等）
     */
    public static function handle(): string
    {
        // 统一账号服务必须带令牌：没令牌连钩子都不进，防匿名爆破
        Guard::token('sys/sso');

        $action = strtolower(trim((string) ($_GET['do'] ?? $_POST['do'] ?? self::DEFAULT_ACTION)));
        if (!in_array($action, self::ACTIONS, true)) {
            return self::json(['code' => 400, 'message' => '未知的 do 参数，可用：' . implode('|', self::ACTIONS)]);
        }

        // 协议动作且已初始化 SSO：交给框架内置协议层
        if (in_array($action, self::OAUTH_ACTIONS, true) && \Candy\Extend\OAuth\Server::enabled()) {
            try {
                return \Candy\Extend\OAuth\Server::handle($action);
            } catch (\Throwable $e) {
                return \Candy\Extend\OAuth\Protocol::error('server_error', $e->getMessage());
            }
        }

        // app_id：Admin 项目 id 硬化兜底（不传按 candy_auth_admin）；显式传了就必须合法
        $appId = strtolower(trim((string) ($_GET['app_id'] ?? $_POST['app_id'] ?? '')));
        if ($appId === '') {
            $appId = self::DEFAULT_APP_ID;
        }
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $appId) !== 1) {
            return self::json(['code' => 400, 'message' => 'app_id 格式不合法：只允许小写字母、数字、下划线、连字符，1-32 位']);
        }

        $hook = self::hook();
        if ($hook === null) {
            return self::json([
                'code'    => 405,
                'message' => 'SSO 服务未初始化：执行 php candy sso:init 后由框架协议层接管，'
                    . '或实现全局函数 ssoService(string $action, array $input)（建议放 Source/Func/sso.func.php）',
            ]);
        }

        try {
            $result = $hook($action, self::input($appId));
        } catch (\Throwable $e) {
            return self::json(['code' => 500, 'message' => 'SSO 钩子异常：' . $e->getMessage()]);
        }

        if (is_array($result)) {
            return self::json($result);
        }
        return is_string($result) ? $result : '';
    }

    /**
     * 取钩子函数
     *
     * 优先全局函数 ssoService；未定义时兜底加载 Source/Func/sso.func.php 一次。
     *
     * @return callable|null
     */
    private static function hook(): ?callable
    {
        if (function_exists('ssoService')) {
            return 'ssoService';
        }
        $source = function_exists('C') ? (string) C('SOURCEPATH') : '';
        if ($source === '') {
            return null;
        }
        $file = rtrim($source, '/\\') . '/Func/sso.func.php';
        if (is_file($file)) {
            require_once $file;
            if (function_exists('ssoService')) {
                return 'ssoService';
            }
        }
        return null;
    }

    /**
     * 组装输入（app_id 必带）
     *
     * @param string $appId 已校验的应用 id
     * @return array<string,mixed>
     */
    private static function input(string $appId): array
    {
        return [
            'app_id' => $appId,
            'method' => strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            'get'    => $_GET,
            'post'   => $_POST,
            'ip'     => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'ua'     => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
        ];
    }

    /**
     * 输出 JSON 字符串
     *
     * @param array<string,mixed> $data 数据
     * @return string
     */
    private static function json(array $data): string
    {
        if (function_exists('headers')) {
            headers('Content-Type: application/json; charset=utf-8');
        }
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
