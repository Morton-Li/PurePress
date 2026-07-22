<?php
/**
 * 注册频率限制记录存储。
 *
 * Copyright (C) 2026 Morton Li
 *
 * This file is part of PurePress and is licensed under GPL-3.0-only.
 *
 * @package PurePress
 */

declare(strict_types=1);

namespace PurePress\Governance;

use PurePress\Configuration\OptionKeys;

final class RegistrationRateLimitStore
{
    private const string SCHEMA_VERSION = '2';

    /**
     * 限制范围字段允许的最大长度。
     *
     * `guest_comment_email` 等实际范围名称超过了旧表的 16 字符限制；显式保留
     * 32 字符可以避免严格 SQL 模式写入失败或非严格模式静默截断。
     */
    private const int SCOPE_MAX_LENGTH = 32;

    /**
     * 确保注册频率限制表存在。
     */
    public static function install(): void
    {
        global $wpdb;

        if (! isset($wpdb) || ! isset($wpdb->prefix) || ! method_exists($wpdb, 'get_charset_collate')) {
            return;
        }

        if (function_exists('get_option') && get_option(OptionKeys::registrationRateLimitSchemaVersion()) === self::SCHEMA_VERSION) {
            return;
        }

        if (defined('ABSPATH')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        if (! function_exists('dbDelta')) {
            return;
        }

        $tableName = self::tableName();
        $charsetCollate = $wpdb->get_charset_collate();

        dbDelta(
            "CREATE TABLE {$tableName} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                scope varchar(32) NOT NULL,
                identifier_hash char(64) NOT NULL,
                window_started_at datetime NOT NULL,
                attempts int(10) unsigned NOT NULL DEFAULT 0,
                expires_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY scope_identifier (scope,identifier_hash),
                KEY expires_at (expires_at)
            ) {$charsetCollate};"
        );

        if (function_exists('update_option') && self::schemaIsCurrent()) {
            update_option(OptionKeys::registrationRateLimitSchemaVersion(), self::SCHEMA_VERSION, false);
        }
    }

    /**
     * 原子消费一次频率额度。
     *
     * 先尝试创建新的限制窗口；已有窗口则通过带额度条件的单条 UPDATE 完成
     * “检查并递增”，避免并发请求同时通过 `wouldExceed()` 后再分别写入。
     * 数据库暂时不可用时保持向后兼容并放行请求，避免把存储故障扩大为注册或评论中断。
     *
     * @param string $scope         限制范围，例如 `email`、`ip` 或 `guest_comment_email`。
     * @param string $identifier    原始标识，例如邮箱或 IP。
     * @param int    $limit         时间窗口内允许的最大次数。
     * @param int    $windowSeconds 时间窗口秒数。
     *
     * @return bool 本次请求是否获得额度。
     */
    public function consume(string $scope, string $identifier, int $limit, int $windowSeconds): bool
    {
        global $wpdb;

        $scope = trim($scope);
        $identifier = trim($identifier);
        $limit = max(1, $limit);
        $windowSeconds = max(1, $windowSeconds);

        if (
            $scope === ''
            || strlen($scope) > self::SCOPE_MAX_LENGTH
            || $identifier === ''
            || ! isset($wpdb)
            || ! method_exists($wpdb, 'query')
            || ! method_exists($wpdb, 'prepare')
        ) {
            return true;
        }

        $now = time();
        $nowMysql = $this->mysqlTime($now);
        $expiresAt = $this->mysqlTime($now + $windowSeconds);
        $identifierHash = $this->hashIdentifier($identifier);
        $tableName = self::tableName();
        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$tableName}
                    (scope, identifier_hash, window_started_at, attempts, expires_at)
                VALUES (%s, %s, %s, 1, %s)",
                $scope,
                $identifierHash,
                $nowMysql,
                $expiresAt
            )
        );

        if ($inserted === 1) {
            return true;
        }

        if ($inserted === false) {
            return true;
        }

        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$tableName}
                SET
                    window_started_at = IF(expires_at <= %s, %s, window_started_at),
                    attempts = IF(expires_at <= %s, 1, attempts + 1),
                    expires_at = IF(expires_at <= %s, %s, expires_at)
                WHERE scope = %s
                    AND identifier_hash = %s
                    AND (expires_at <= %s OR attempts < %d)",
                $nowMysql,
                $nowMysql,
                $nowMysql,
                $nowMysql,
                $expiresAt,
                $scope,
                $identifierHash,
                $nowMysql,
                $limit
            )
        );

        return $updated === false || $updated > 0;
    }

    /**
     * 删除注册频率限制表。
     */
    public static function uninstall(): void
    {
        global $wpdb;

        if (! isset($wpdb) || ! method_exists($wpdb, 'query')) {
            return;
        }

        $wpdb->query('DROP TABLE IF EXISTS ' . self::tableName());
    }

    /**
     * 判断下一次请求是否会超过限制。
     *
     * @param string $scope      限制范围，例如 `email` 或 `ip`。
     * @param string $identifier 原始标识，例如邮箱或 IP。
     * @param int    $limit      时间窗口内允许的最大次数。
     */
    public function wouldExceed(string $scope, string $identifier, int $limit): bool
    {
        $row = $this->findRow($scope, $identifier);

        if ([] === $row || $this->isExpired($row)) {
            return false;
        }

        return (int) ($row['attempts'] ?? 0) >= $limit;
    }

    /**
     * 记录一次通过校验的注册请求。
     *
     * @param string $scope         限制范围，例如 `email` 或 `ip`。
     * @param string $identifier    原始标识，例如邮箱或 IP。
     * @param int    $windowSeconds 时间窗口秒数。
     */
    public function record(string $scope, string $identifier, int $windowSeconds): void
    {
        $this->consume($scope, $identifier, PHP_INT_MAX, $windowSeconds);
    }

    /**
     * 清理已过期的频率窗口。
     */
    public function deleteExpired(): void
    {
        global $wpdb;

        if (! isset($wpdb) || ! method_exists($wpdb, 'query') || ! method_exists($wpdb, 'prepare')) {
            return;
        }

        $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM ' . self::tableName() . ' WHERE expires_at <= %s',
                $this->mysqlTime(time())
            )
        );
    }

    /**
     * 查询指定范围与标识的频率记录。
     *
     * @param string $scope      限制范围。
     * @param string $identifier 原始标识。
     *
     * @return array<string,mixed>
     */
    private function findRow(string $scope, string $identifier): array
    {
        global $wpdb;

        if (! isset($wpdb) || ! method_exists($wpdb, 'get_row') || ! method_exists($wpdb, 'prepare')) {
            return [];
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . self::tableName() . ' WHERE scope = %s AND identifier_hash = %s LIMIT 1',
                $scope,
                $this->hashIdentifier($identifier)
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : [];
    }

    /**
     * 判断频率窗口是否已经过期。
     *
     * @param array<string,mixed> $row 数据库记录。
     */
    private function isExpired(array $row): bool
    {
        $expiresAt = isset($row['expires_at']) && is_scalar($row['expires_at']) ? (string) $row['expires_at'] : '';

        return $expiresAt === '' || strtotime($expiresAt . ' UTC') <= time();
    }

    /**
     * 将时间戳转换为 UTC MySQL 时间。
     *
     * @param int $timestamp Unix 时间戳。
     */
    private function mysqlTime(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    /**
     * 哈希邮箱或 IP 标识，避免在频率表中保存明文。
     *
     * @param string $identifier 原始标识。
     */
    private function hashIdentifier(string $identifier): string
    {
        $salt = function_exists('wp_salt') ? wp_salt('auth') : 'purepress';

        return hash_hmac('sha256', $identifier, $salt);
    }

    /**
     * 获取注册频率限制表名。
     */
    private static function tableName(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'purepress_registration_rate_limits';
    }

    /**
     * 确认数据库已经真正应用当前 scope 字段宽度。
     *
     * dbDelta 失败时不能提前写入 schema 版本，否则后续请求会永久跳过迁移。
     */
    private static function schemaIsCurrent(): bool
    {
        global $wpdb;

        if (! isset($wpdb) || ! method_exists($wpdb, 'get_row') || ! method_exists($wpdb, 'get_results')) {
            return false;
        }

        $column = $wpdb->get_row(
            'SHOW COLUMNS FROM ' . self::tableName() . " WHERE Field = 'scope'",
            ARRAY_A
        );
        $type = is_array($column) && isset($column['Type']) && is_scalar($column['Type'])
            ? strtolower((string) $column['Type'])
            : '';

        if (
            preg_match('/^varchar\(([0-9]+)\)/', $type, $matches) !== 1
            || (int) $matches[1] < self::SCOPE_MAX_LENGTH
        ) {
            return false;
        }

        $indexes = $wpdb->get_results('SHOW INDEX FROM ' . self::tableName(), ARRAY_A);
        $scopeIdentifierColumns = [];

        if (! is_array($indexes)) {
            return false;
        }

        foreach ($indexes as $index) {
            if (
                ! is_array($index)
                || ($index['Key_name'] ?? '') !== 'scope_identifier'
                || (int) ($index['Non_unique'] ?? 1) !== 0
                || ! isset($index['Column_name'], $index['Seq_in_index'])
            ) {
                continue;
            }

            $scopeIdentifierColumns[(int) $index['Seq_in_index']] = (string) $index['Column_name'];
        }

        ksort($scopeIdentifierColumns);

        return array_values($scopeIdentifierColumns) === ['scope', 'identifier_hash'];
    }
}
