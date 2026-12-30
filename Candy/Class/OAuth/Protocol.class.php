<?php
/***
 * OAuth2 协议工具（无数据库依赖）
 *
 * 业务说明：提供授权码 + PKCE 流程所需的纯函数：随机票据、PKCE 挑战与校验、
 * state/nonce 合法性、scope 规范化、客户端回调地址精确匹配、令牌哈希。
 *
 * 只做协议层计算，不读写数据表；持久化由 Sso\Store 负责。
 *
 * $Author: 刘森 (fingerboy@qq.com) $
 * $Date: 2026-12-29 $
 *
 * @package Candy\Extend\OAuth
 */
declare(strict_types=1);

namespace Candy\Extend\OAuth;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class Protocol
{
    /** 授权码有效期（秒） */
    public const CODE_TTL = 60;

    /** 授权请求有效期（秒） */
    public const REQUEST_TTL = 300;

    /** 默认 scope */
    public const DEFAULT_SCOPE = 'openid';

    /**
     * 生成高熵随机票据
     *
     * @param int $bytes 随机字节数
     * @return string base64url 无填充
     * @static
     */
    public static function randomToken(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes(max(16, $bytes))), '+/', '-_'), '=');
    }

    /**
     * PKCE S256 挑战
     *
     * @param string $verifier 原始 verifier
     * @return string
     * @static
     */
    public static function pkceChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * 校验 PKCE
     *
     * 支持 S256（默认）与 plain（仅限本地调试客户端）。
     *
     * @param string $verifier 客户端提交的 verifier
     * @param string $challenge 授权时保存的挑战
     * @param string $method 挑战方法
     * @return bool
     * @static
     */
    public static function verifyPkce(string $verifier, string $challenge, string $method = 'S256'): bool
    {
        if ($verifier === '' || $challenge === '') {
            return false;
        }
        if (self::validVerifier($verifier) === false) {
            return false;
        }
        $expect = strtoupper($method) === 'PLAIN' ? $verifier : self::pkceChallenge($verifier);
        return hash_equals($challenge, $expect);
    }

    /**
     * verifier 合法性（RFC 7636：43-128 位 unreserved）
     *
     * @param string $verifier
     * @return bool
     * @static
     */
    public static function validVerifier(string $verifier): bool
    {
        return preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier) === 1;
    }

    /**
     * state / nonce 合法性
     *
     * @param string $value
     * @return bool
     * @static
     */
    public static function validState(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9\-._~]{8,128}$/', $value) === 1;
    }

    /**
     * scope 规范化
     *
     * @param string $scope 空格分隔
     * @param string[] $allowed 允许的 scope 列表
     * @return string
     * @static
     */
    public static function normalizeScopes(string $scope, array $allowed = []): string
    {
        $items = preg_split('/\s+/', trim($scope)) ?: [];
        $items = array_values(array_unique(array_filter($items, static fn($i) => $i !== '')));
        if ($allowed !== []) {
            $items = array_values(array_intersect($items, $allowed));
        }
        if (in_array(self::DEFAULT_SCOPE, $items, true) === false) {
            array_unshift($items, self::DEFAULT_SCOPE);
        }
        return implode(' ', $items);
    }

    /**
     * 回调地址是否在白名单内（精确匹配，允许 query 之外的全串一致）
     *
     * @param string $redirectUri 请求的回调地址
     * @param string[] $whitelist 白名单
     * @return bool
     * @static
     */
    public static function redirectAllowed(string $redirectUri, array $whitelist): bool
    {
        if ($redirectUri === '') {
            return false;
        }
        $hash = self::hash($redirectUri);
        foreach ($whitelist as $item) {
            if (hash_equals(self::hash((string)$item), $hash)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 统一哈希（授权码、令牌、回调地址都只落哈希）
     *
     * @param string $value
     * @return string 64 位十六进制
     * @static
     */
    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    /**
     * 取请求参数（POST 优先，兼容 GET）
     *
     * @param string $key
     * @param string $default
     * @return string
     * @static
     */
    public static function input(string $key, string $default = ''): string
    {
        $value = $_POST[$key] ?? $_GET[$key] ?? null;
        if (is_array($value)) {
            return $default;
        }
        return trim((string)($value ?? $default));
    }

    /**
     * OAuth2 标准错误响应体
     *
     * @param string $error error 代码
     * @param string $description 描述
     * @return string JSON
     * @static
     */
    public static function error(string $error, string $description = ''): string
    {
        return (string)json_encode(
            ['error' => $error, 'error_description' => $description],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }
}
