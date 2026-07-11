<?php
/**
 * PurePress 升级遗留数据清理。
 *
 * Copyright (C) 2026 Morton Li
 *
 * This file is part of PurePress and is licensed under GPL-3.0-only.
 *
 * @package PurePress
 */

declare(strict_types=1);

namespace PurePress\Lifecycle;

use PurePress\Optimization\PageCacheModule;

final class UpgradeCleaner
{
    /**
     * 已弃用的文章内容边界短代码。
     */
    private const string DEPRECATED_CONTENT_SHORTCODE = 'comment_required';

    /**
     * 评论后可见内容首次随插件发布的版本。
     */
    private const string COMMENT_REQUIRED_CONTENT_INTRODUCED_VERSION = '1.6.0';

    /**
     * 评论后可见内容被移除的版本。
     */
    private const string COMMENT_REQUIRED_CONTENT_REMOVED_VERSION = '1.7.0';

    /**
     * 已弃用的访问 Cookie 名称格式。
     */
    private const string DEPRECATED_COOKIE_PATTERN = '/^comment_access_[a-f0-9]{20}$/D';

    /**
     * 单次读取的文章记录数量。
     */
    private const int CONTENT_MIGRATION_BATCH_SIZE = 100;

    /**
     * 执行当前版本所需的升级迁移。
     *
     * @param string|null $storedVersion 已安装的 PurePress 版本。
     *
     * @return bool 迁移是否已完整执行。
     */
    public static function migrate(?string $storedVersion): bool
    {
        if (self::requiresCommentRequiredContentMigration($storedVersion)) {
            if (! self::unwrapDeprecatedContentShortcodes()) {
                return false;
            }

            PageCacheModule::clear();
        }

        return true;
    }

    /**
     * 删除当前浏览器携带的已弃用访问 Cookie。
     */
    public static function deleteDeprecatedCookies(): void
    {
        foreach (array_keys($_COOKIE) as $cookieName) {
            if (! is_string($cookieName) || preg_match(self::DEPRECATED_COOKIE_PATTERN, $cookieName) !== 1) {
                continue;
            }

            self::expireCookie($cookieName);
            unset($_COOKIE[$cookieName]);
        }
    }

    /**
     * 判断当前升级是否包含评论后可见内容迁移。
     *
     * @param string|null $storedVersion 已安装的 PurePress 版本。
     *
     * @return bool 是否需要迁移已弃用内容。
     */
    private static function requiresCommentRequiredContentMigration(?string $storedVersion): bool
    {
        if ($storedVersion === null || $storedVersion === '') {
            return false;
        }

        return version_compare($storedVersion, self::COMMENT_REQUIRED_CONTENT_INTRODUCED_VERSION, '>=')
            && version_compare($storedVersion, self::COMMENT_REQUIRED_CONTENT_REMOVED_VERSION, '<');
    }

    /**
     * 移除文章及修订版本中的已弃用内容边界，并保留边界内正文。
     *
     * @return bool 数据迁移是否成功。
     */
    private static function unwrapDeprecatedContentShortcodes(): bool
    {
        global $wpdb;

        if (
            ! isset($wpdb)
            || ! method_exists($wpdb, 'get_results')
            || ! method_exists($wpdb, 'prepare')
            || ! method_exists($wpdb, 'esc_like')
            || ! method_exists($wpdb, 'update')
            || ! isset($wpdb->posts)
            || ! is_string($wpdb->posts)
        ) {
            return false;
        }

        $lastPostId = 0;
        $openingPattern = '%' . $wpdb->esc_like('[' . self::DEPRECATED_CONTENT_SHORTCODE) . '%';
        $closingPattern = '%' . $wpdb->esc_like('[/' . self::DEPRECATED_CONTENT_SHORTCODE . ']') . '%';

        do {
            $posts = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT ID, post_content FROM {$wpdb->posts}
                    WHERE ID > %d AND (post_content LIKE %s OR post_content LIKE %s)
                    ORDER BY ID ASC
                    LIMIT %d",
                    $lastPostId,
                    $openingPattern,
                    $closingPattern,
                    self::CONTENT_MIGRATION_BATCH_SIZE
                )
            );

            if (! is_array($posts)) {
                return false;
            }

            foreach ($posts as $post) {
                $postId = isset($post->ID) ? (int) $post->ID : 0;
                $content = isset($post->post_content) && is_string($post->post_content) ? $post->post_content : '';
                $lastPostId = max($lastPostId, $postId);

                if ($postId <= 0) {
                    continue;
                }

                $unwrappedContent = self::unwrapShortcode($content);

                if ($unwrappedContent === $content) {
                    continue;
                }

                $updated = $wpdb->update(
                    $wpdb->posts,
                    ['post_content' => $unwrappedContent],
                    ['ID' => $postId],
                    ['%s'],
                    ['%d']
                );

                if ($updated === false) {
                    return false;
                }

                if (function_exists('clean_post_cache')) {
                    clean_post_cache($postId);
                }
            }
        } while (count($posts) === self::CONTENT_MIGRATION_BATCH_SIZE);

        return true;
    }

    /**
     * 移除正文中的已弃用短代码边界。
     *
     * @param string $content 文章正文。
     *
     * @return string 移除边界后的正文。
     */
    private static function unwrapShortcode(string $content): string
    {
        if (! str_contains($content, '[' . self::DEPRECATED_CONTENT_SHORTCODE)) {
            return str_replace('[/' . self::DEPRECATED_CONTENT_SHORTCODE . ']', '', $content);
        }

        if (! function_exists('get_shortcode_regex')) {
            return str_replace(
                [
                    '[' . self::DEPRECATED_CONTENT_SHORTCODE . ']',
                    '[/' . self::DEPRECATED_CONTENT_SHORTCODE . ']',
                ],
                '',
                $content
            );
        }

        $pattern = get_shortcode_regex([self::DEPRECATED_CONTENT_SHORTCODE]);
        $unwrapped = preg_replace_callback(
            '/' . $pattern . '/s',
            static function (array $matches): string {
                if (($matches[1] ?? '') === '[' && ($matches[6] ?? '') === ']') {
                    return substr((string) ($matches[0] ?? ''), 1, -1);
                }

                return (string) ($matches[5] ?? '');
            },
            $content
        );

        return is_string($unwrapped) ? $unwrapped : $content;
    }

    /**
     * 使指定 Cookie 立即过期。
     *
     * @param string $cookieName Cookie 名称。
     */
    private static function expireCookie(string $cookieName): void
    {
        if (headers_sent()) {
            return;
        }

        $cookiePath = defined('COOKIEPATH') && is_string(COOKIEPATH) && COOKIEPATH !== '' ? COOKIEPATH : '/';
        $options = [
            'expires' => time() - YEAR_IN_SECONDS,
            'path' => $cookiePath,
            'secure' => function_exists('is_ssl') && is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ];

        if (defined('COOKIE_DOMAIN') && is_string(COOKIE_DOMAIN) && COOKIE_DOMAIN !== '') {
            $options['domain'] = COOKIE_DOMAIN;
        }

        setcookie($cookieName, '', $options);
    }
}
