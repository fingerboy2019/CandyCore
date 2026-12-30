<?php
/***
 * SSO 持久化层（OAuth2 授权码 + PKCE）
 *
 * 业务说明：只负责建表与数据读写，不做协议校验与业务判断。
 * 表结构由 sso:init 初始化；服务端未初始化时 schemaReady() 返回 false，
 * 调用方据此返回 501 而不是抛异常。
 *
 * 表：
 *   {prefix}sso_client   客户端（client_id / secret 哈希 / 允许 scope / 回调白名单）
 *   {prefix}sso_request  授权请求（state / PKCE / 待确认登录）
 *   {prefix}sso_code     授权码（一次性，60 秒）
 *   {prefix}sso_token    访问令牌与刷新令牌（含家族轮换）
 *   {prefix}sso_session  登录会话（单点登出、踢下线）
 *
 * $Author: 刘森 (fingerboy@qq.com) $
 * $Date: 2026-12-29 $
 *
 * @package Candy\Extend\OAuth
 */
declare(strict_types=1);

namespace Candy\Extend\OAuth;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class Store
{
    /**
     * 表前缀
     *
     * @return string
     * @static
     */
    public static function prefix(): string
    {
        return (string)C('TABPREFIX', '', 'sa_');
    }

    /**
     * 完整表名
     *
     * @param string $name client|request|code|token|session
     * @return string
     * @static
     */
    public static function table(string $name): string
    {
        return self::prefix() . 'sso_' . $name;
    }

    /**
     * 是否已初始化
     *
     * @return bool
     * @static
     */
    public static function schemaReady(): bool
    {
        try {
            $table = self::table('client');
            $row = self::query("SELECT 1 AS ok FROM \"{$table}\" LIMIT 1", 'find');
            return $row === null || is_array($row);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 建表（幂等）
     *
     * @return void
     * @static
     */
    public static function migrate(): void
    {
        $p = self::prefix();

        self::exec("CREATE TABLE IF NOT EXISTS \"{$p}sso_client\" (
            id SERIAL PRIMARY KEY,
            client_id VARCHAR(64) NOT NULL,
            secret_hash CHAR(64) NOT NULL DEFAULT '',
            name VARCHAR(100) NOT NULL DEFAULT '',
            app_id VARCHAR(32) NOT NULL DEFAULT '',
            client_kind VARCHAR(20) NOT NULL DEFAULT 'confidential',
            scopes TEXT NULL,
            redirect_uris TEXT NULL,
            status SMALLINT NOT NULL DEFAULT 1,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL
        )");
        self::exec("CREATE UNIQUE INDEX IF NOT EXISTS \"uk_{$p}sso_client_id\" ON \"{$p}sso_client\" (client_id)");

        self::exec("CREATE TABLE IF NOT EXISTS \"{$p}sso_request\" (
            id SERIAL PRIMARY KEY,
            request_hash CHAR(64) NOT NULL,
            client_id VARCHAR(64) NOT NULL,
            redirect_uri VARCHAR(1000) NOT NULL DEFAULT '',
            response_type VARCHAR(20) NOT NULL DEFAULT 'code',
            scope VARCHAR(255) NOT NULL DEFAULT 'openid',
            state VARCHAR(128) NOT NULL DEFAULT '',
            code_challenge VARCHAR(128) NOT NULL DEFAULT '',
            code_challenge_method VARCHAR(10) NOT NULL DEFAULT 'S256',
            nonce VARCHAR(128) NOT NULL DEFAULT '',
            account_id BIGINT NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            expires_at INTEGER NOT NULL DEFAULT 0,
            created_at TIMESTAMP NULL
        )");
        self::exec("CREATE UNIQUE INDEX IF NOT EXISTS \"uk_{$p}sso_request_hash\" ON \"{$p}sso_request\" (request_hash)");

        self::exec("CREATE TABLE IF NOT EXISTS \"{$p}sso_code\" (
            id SERIAL PRIMARY KEY,
            code_hash CHAR(64) NOT NULL,
            client_id VARCHAR(64) NOT NULL,
            account_id BIGINT NOT NULL DEFAULT 0,
            redirect_uri VARCHAR(1000) NOT NULL DEFAULT '',
            scope VARCHAR(255) NOT NULL DEFAULT 'openid',
            code_challenge VARCHAR(128) NOT NULL DEFAULT '',
            code_challenge_method VARCHAR(10) NOT NULL DEFAULT 'S256',
            nonce VARCHAR(128) NOT NULL DEFAULT '',
            app_id VARCHAR(32) NOT NULL DEFAULT '',
            expires_at INTEGER NOT NULL DEFAULT 0,
            consumed_at INTEGER NOT NULL DEFAULT 0,
            created_at TIMESTAMP NULL
        )");
        self::exec("CREATE UNIQUE INDEX IF NOT EXISTS \"uk_{$p}sso_code_hash\" ON \"{$p}sso_code\" (code_hash)");

        self::exec("CREATE TABLE IF NOT EXISTS \"{$p}sso_token\" (
            id SERIAL PRIMARY KEY,
            token_hash CHAR(64) NOT NULL,
            token_type VARCHAR(20) NOT NULL DEFAULT 'access',
            family_id VARCHAR(64) NOT NULL DEFAULT '',
            client_id VARCHAR(64) NOT NULL DEFAULT '',
            account_id BIGINT NOT NULL DEFAULT 0,
            session_id VARCHAR(64) NOT NULL DEFAULT '',
            scope VARCHAR(255) NOT NULL DEFAULT 'openid',
            expires_at INTEGER NOT NULL DEFAULT 0,
            revoked_at INTEGER NOT NULL DEFAULT 0,
            created_at TIMESTAMP NULL
        )");
        self::exec("CREATE UNIQUE INDEX IF NOT EXISTS \"uk_{$p}sso_token_hash\" ON \"{$p}sso_token\" (token_hash)");
        self::exec("CREATE INDEX IF NOT EXISTS \"idx_{$p}sso_token_family\" ON \"{$p}sso_token\" (family_id)");
        self::exec("CREATE INDEX IF NOT EXISTS \"idx_{$p}sso_token_account\" ON \"{$p}sso_token\" (account_id)");

        self::exec("CREATE TABLE IF NOT EXISTS \"{$p}sso_session\" (
            id SERIAL PRIMARY KEY,
            session_id VARCHAR(64) NOT NULL,
            account_id BIGINT NOT NULL DEFAULT 0,
            client_id VARCHAR(64) NOT NULL DEFAULT '',
            ip VARCHAR(64) NOT NULL DEFAULT '',
            user_agent VARCHAR(255) NOT NULL DEFAULT '',
            expires_at INTEGER NOT NULL DEFAULT 0,
            revoked_at INTEGER NOT NULL DEFAULT 0,
            created_at TIMESTAMP NULL
        )");
        self::exec("CREATE UNIQUE INDEX IF NOT EXISTS \"uk_{$p}sso_session_id\" ON \"{$p}sso_session\" (session_id)");
    }

    /**
     * 默认客户端（Admin 后台自身的 SSO 客户端）
     *
     * @param string $callback 回调地址（站内相对路径）
     * @return array{client_id:string,client_secret:string,created:bool}
     * @static
     */
    public static function ensureDefaultClient(string $callback): array
    {
        $clientId = 'admin_console';
        $row = self::client($clientId);
        if ($row !== null) {
            return ['client_id' => $clientId, 'client_secret' => '', 'created' => false];
        }

        $secret = Protocol::randomToken(32);
        self::exec(
            "INSERT INTO \"" . self::table('client') . "\"
             (client_id, secret_hash, name, app_id, client_kind, scopes, redirect_uris, status, created_at, updated_at)
             VALUES (:client_id, :secret_hash, :name, :app_id, 'confidential', :scopes, :uris, 1, NOW(), NOW())",
            [
                ':client_id'   => $clientId,
                ':secret_hash' => Protocol::hash($secret),
                ':name'        => '后台管理控制台',
                ':app_id'      => 'candy_auth_admin',
                ':scopes'      => 'openid profile email',
                ':uris'        => $callback,
            ]
        );

        return ['client_id' => $clientId, 'client_secret' => $secret, 'created' => true];
    }

    /**
     * 读取客户端
     *
     * @param string $clientId
     * @return array|null
     * @static
     */
    public static function client(string $clientId): ?array
    {
        $row = self::query(
            "SELECT * FROM \"" . self::table('client') . "\" WHERE client_id = :client_id LIMIT 1",
            'find',
            [':client_id' => $clientId]
        );
        return is_array($row) ? $row : null;
    }

    /**
     * 写入授权请求
     *
     * @param array $data 请求上下文
     * @return void
     * @static
     */
    public static function saveRequest(array $data): void
    {
        // 同一组授权参数重复发起时覆盖旧记录（保留原 id，避免唯一键冲突）
        self::exec(
            "INSERT INTO \"" . self::table('request') . "\"
             (request_hash, client_id, redirect_uri, response_type, scope, state,
              code_challenge, code_challenge_method, nonce, account_id, status, expires_at, created_at)
             VALUES (:rh, :cid, :uri, :rt, :scope, :state, :cc, :ccm, :nonce, :aid, :status, :exp, NOW())
             ON CONFLICT (request_hash) DO UPDATE SET
                redirect_uri = EXCLUDED.redirect_uri,
                scope = EXCLUDED.scope,
                code_challenge = EXCLUDED.code_challenge,
                code_challenge_method = EXCLUDED.code_challenge_method,
                nonce = EXCLUDED.nonce,
                account_id = EXCLUDED.account_id,
                status = EXCLUDED.status,
                expires_at = EXCLUDED.expires_at",
            [
                ':rh'     => $data['request_hash'],
                ':cid'    => $data['client_id'],
                ':uri'    => $data['redirect_uri'],
                ':rt'     => $data['response_type'],
                ':scope'  => $data['scope'],
                ':state'  => $data['state'],
                ':cc'     => $data['code_challenge'],
                ':ccm'    => $data['code_challenge_method'],
                ':nonce'  => $data['nonce'],
                ':aid'    => (int)($data['account_id'] ?? 0),
                ':status' => $data['status'] ?? 'pending',
                ':exp'    => (int)$data['expires_at'],
            ]
        );
    }

    /**
     * 读取授权请求
     *
     * @param string $requestHash
     * @return array|null
     * @static
     */
    public static function request(string $requestHash): ?array
    {
        $row = self::query(
            "SELECT * FROM \"" . self::table('request') . "\" WHERE request_hash = :rh LIMIT 1",
            'find',
            [':rh' => $requestHash]
        );
        return is_array($row) ? $row : null;
    }

    /**
     * 更新授权请求状态
     *
     * @param string $requestHash
     * @param string $status pending|approved|denied
     * @param int $accountId 已登录账号
     * @return void
     * @static
     */
    public static function markRequest(string $requestHash, string $status, int $accountId = 0): void
    {
        self::exec(
            "UPDATE \"" . self::table('request') . "\"
             SET status = :status, account_id = :aid WHERE request_hash = :rh",
            [':status' => $status, ':aid' => $accountId, ':rh' => $requestHash]
        );
    }

    /**
     * 写入授权码
     *
     * @param array $data
     * @return void
     * @static
     */
    public static function saveCode(array $data): void
    {
        self::exec(
            "INSERT INTO \"" . self::table('code') . "\"
             (code_hash, client_id, account_id, redirect_uri, scope, code_challenge,
              code_challenge_method, nonce, app_id, expires_at, consumed_at, created_at)
             VALUES (:ch, :cid, :aid, :uri, :scope, :cc, :ccm, :nonce, :app, :exp, 0, NOW())",
            [
                ':ch'    => $data['code_hash'],
                ':cid'   => $data['client_id'],
                ':aid'   => (int)$data['account_id'],
                ':uri'   => $data['redirect_uri'],
                ':scope' => $data['scope'],
                ':cc'    => $data['code_challenge'],
                ':ccm'   => $data['code_challenge_method'],
                ':nonce' => $data['nonce'],
                ':app'   => $data['app_id'],
                ':exp'   => (int)$data['expires_at'],
            ]
        );
    }

    /**
     * 读取授权码
     *
     * @param string $codeHash
     * @return array|null
     * @static
     */
    public static function code(string $codeHash): ?array
    {
        $row = self::query(
            "SELECT * FROM \"" . self::table('code') . "\" WHERE code_hash = :ch LIMIT 1",
            'find',
            [':ch' => $codeHash]
        );
        return is_array($row) ? $row : null;
    }

    /**
     * 标记授权码已消费
     *
     * @param string $codeHash
     * @return int 受影响行数，0 表示已被消费
     * @static
     */
    public static function consumeCode(string $codeHash): int
    {
        return (int)self::query(
            "UPDATE \"" . self::table('code') . "\"
             SET consumed_at = :now WHERE code_hash = :ch AND consumed_at = 0",
            'update',
            [':now' => time(), ':ch' => $codeHash]
        );
    }

    /**
     * 写入令牌
     *
     * @param array $data
     * @return void
     * @static
     */
    public static function saveToken(array $data): void
    {
        self::exec(
            "INSERT INTO \"" . self::table('token') . "\"
             (token_hash, token_type, family_id, client_id, account_id, session_id, scope, expires_at, revoked_at, created_at)
             VALUES (:th, :type, :family, :cid, :aid, :sid, :scope, :exp, 0, NOW())",
            [
                ':th'     => $data['token_hash'],
                ':type'   => $data['token_type'],
                ':family' => $data['family_id'],
                ':cid'    => $data['client_id'],
                ':aid'    => (int)$data['account_id'],
                ':sid'    => $data['session_id'],
                ':scope'  => $data['scope'],
                ':exp'    => (int)$data['expires_at'],
            ]
        );
    }

    /**
     * 读取令牌
     *
     * @param string $tokenHash
     * @param string $type access|refresh
     * @return array|null
     * @static
     */
    public static function token(string $tokenHash, string $type): ?array
    {
        $row = self::query(
            "SELECT * FROM \"" . self::table('token') . "\"
             WHERE token_hash = :th AND token_type = :type LIMIT 1",
            'find',
            [':th' => $tokenHash, ':type' => $type]
        );
        return is_array($row) ? $row : null;
    }

    /**
     * 撤销令牌（按家族一并撤销，防重放）
     *
     * @param string $familyId
     * @return void
     * @static
     */
    public static function revokeFamily(string $familyId): void
    {
        self::exec(
            "UPDATE \"" . self::table('token') . "\" SET revoked_at = :now
             WHERE family_id = :family AND revoked_at = 0",
            [':now' => time(), ':family' => $familyId]
        );
    }

    /**
     * 撤销某账号在某客户端下的全部令牌
     *
     * @param int $accountId
     * @param string $clientId
     * @return void
     * @static
     */
    public static function revokeAccount(int $accountId, string $clientId = ''): void
    {
        $sql = "UPDATE \"" . self::table('token') . "\" SET revoked_at = :now
                WHERE account_id = :aid AND revoked_at = 0";
        $bind = [':now' => time(), ':aid' => $accountId];
        if ($clientId !== '') {
            $sql .= " AND client_id = :cid";
            $bind[':cid'] = $clientId;
        }
        self::exec($sql, $bind);
    }

    /**
     * 写入会话
     *
     * @param array $data
     * @return void
     * @static
     */
    public static function saveSession(array $data): void
    {
        self::exec(
            "INSERT INTO \"" . self::table('session') . "\"
             (session_id, account_id, client_id, ip, user_agent, expires_at, revoked_at, created_at)
             VALUES (:sid, :aid, :cid, :ip, :ua, :exp, 0, NOW())",
            [
                ':sid' => $data['session_id'],
                ':aid' => (int)$data['account_id'],
                ':cid' => $data['client_id'],
                ':ip'  => $data['ip'],
                ':ua'  => $data['user_agent'],
                ':exp' => (int)$data['expires_at'],
            ]
        );
    }

    /**
     * 撤销会话
     *
     * @param string $sessionId
     * @return void
     * @static
     */
    public static function revokeSession(string $sessionId): void
    {
        self::exec(
            "UPDATE \"" . self::table('session') . "\" SET revoked_at = :now
             WHERE session_id = :sid AND revoked_at = 0",
            [':now' => time(), ':sid' => $sessionId]
        );
    }

    /**
     * 执行写语句
     *
     * @param string $sql
     * @param array $bind
     * @return mixed
     * @static
     */
    private static function exec(string $sql, array $bind = []): mixed
    {
        return self::query($sql, 'other', $bind);
    }

    /**
     * 执行读语句
     *
     * @param string $sql
     * @param string $method find|select
     * @param array $bind
     * @return mixed
     * @static
     */
    private static function query(string $sql, string $method, array $bind = []): mixed
    {
        return self::db()->query($sql, $method, $bind);
    }

    /**
     * 取数据库驱动
     *
     * CLI（sso:init）下尚未加载数据库配置，需先按框架方式引导一次，
     * 否则 D('_dbDriver') 会因缺少 HOST 等配置报「数据库驱动不存在」。
     *
     * @return object
     * @static
     */
    private static function db(): object
    {
        if ((!function_exists('C') || C('HOST') === null || C('HOST') === '') && class_exists('\Candy\Core\Bootstrap')) {
            \Candy\Core\Bootstrap::loadDbConfig();
        }
        return D('_dbDriver')->useWrite();
    }
}
