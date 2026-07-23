<?php
/**
 * PurePress GitHub Release 更新器。
 *
 * Copyright (C) 2026 Morton Li
 *
 * This file is part of PurePress and is licensed under GPL-3.0-only.
 *
 * @package PurePress
 */

declare(strict_types=1);

namespace PurePress\Update;

use PurePress\Support\HookRegistry;
use WP_Error;
use WP_Upgrader;

final class GitHubReleaseUpdater
{
    /**
     * WordPress 插件更新标识。
     */
    private const string UPDATE_URI = 'https://github.com/Morton-Li/PurePress';

    /**
     * 最新正式版本更新清单地址。
     */
    private const string MANIFEST_URL = self::UPDATE_URI . '/releases/latest/download/purepress-update.json';

    /**
     * 更新清单站点级缓存键名。
     */
    private const string RELEASE_CACHE_KEY = 'purepress_github_release_manifest';

    /**
     * 有效清单缓存时间，单位为秒。
     */
    private const int RELEASE_CACHE_TTL = 21600;

    /**
     * 请求失败缓存时间，单位为秒。
     */
    private const int FAILURE_CACHE_TTL = 600;

    /**
     * 允许读取的最大清单字节数。
     */
    private const int MANIFEST_MAX_BYTES = 65536;

    /**
     * 当前请求已读取的更新清单。
     */
    private ?ReleaseManifest $manifest = null;

    /**
     * 标记当前请求是否已经尝试读取更新清单。
     */
    private bool $manifestLoaded = false;

    /**
     * 注册插件更新相关 Hook。
     *
     * @param HookRegistry $hooks WordPress Hook 注册器。
     */
    public function register(HookRegistry $hooks): void
    {
        $hooks->filter('update_plugins_github.com', [$this, 'filterUpdate'], 10, 4);
        $hooks->filter('upgrader_pre_download', [$this, 'verifyPackageDownload'], 10, 4);
    }

    /**
     * 向 WordPress 提供 GitHub Release 更新信息。
     *
     * @param array<string,mixed>|false $update     已有更新信息。
     * @param array<string,mixed>       $pluginData 插件头部信息。
     * @param string                    $pluginFile 插件入口文件相对路径。
     * @param list<string>              $locales    WordPress 已安装语言。
     *
     * @return array<string,mixed>|false 更新信息或原始值。
     */
    public function filterUpdate(array|false $update, array $pluginData, string $pluginFile, array $locales): array|false
    {
        unset($locales);

        if (
            $update !== false
            || $pluginFile !== $this->pluginFile()
            || (string) ($pluginData['UpdateURI'] ?? '') !== self::UPDATE_URI
        ) {
            return $update;
        }

        $manifest = $this->manifest();

        if (! $manifest instanceof ReleaseManifest) {
            return false;
        }

        $installedVersion = isset($pluginData['Version']) && is_scalar($pluginData['Version'])
            ? (string) $pluginData['Version']
            : PUREPRESS_VERSION;

        if (! version_compare($manifest->version(), $installedVersion, '>')) {
            return false;
        }

        return [
            'slug' => 'purepress',
            'version' => $manifest->version(),
            'url' => $manifest->detailsUrl(),
            'package' => $manifest->packageUrl(),
            'requires' => $manifest->requiresWordPress(),
            'tested' => $manifest->testedWordPress(),
            'requires_php' => $manifest->requiresPhp(),
            'autoupdate' => false,
            'sha256' => $manifest->sha256(),
        ];
    }

    /**
     * 下载并校验 PurePress 更新包。
     *
     * @param mixed                 $reply      已有下载结果。
     * @param string                $package    安装包地址。
     * @param WP_Upgrader           $upgrader   WordPress 更新器。
     * @param array<string,mixed>   $hookExtra  更新上下文。
     *
     * @return mixed 临时文件路径、错误或原始值。
     */
    public function verifyPackageDownload(
        mixed $reply,
        string $package,
        WP_Upgrader $upgrader,
        array $hookExtra
    ): mixed {
        if (! $this->isPurePressUpdate($hookExtra) || $reply instanceof WP_Error) {
            return $reply;
        }

        if ($reply !== false && ! is_string($reply)) {
            return $reply;
        }

        $expectedDigest = $this->digestForPackage($package);

        if ($expectedDigest === null) {
            return new WP_Error('purepress_update_unverified', 'PurePress 无法验证更新包来源。');
        }

        if (is_string($reply)) {
            $actualDigest = is_readable($reply) ? hash_file('sha256', $reply) : false;

            return is_string($actualDigest) && hash_equals($expectedDigest, strtolower($actualDigest))
                ? $reply
                : new WP_Error('purepress_update_digest_mismatch', 'PurePress 更新包完整性校验失败。');
        }

        if (! function_exists('download_url')) {
            return new WP_Error('purepress_update_download_unavailable', 'WordPress 更新下载功能不可用。');
        }

        if (isset($upgrader->skin) && is_object($upgrader->skin) && method_exists($upgrader->skin, 'feedback')) {
            $upgrader->skin->feedback('downloading_package', $package);
        }

        $temporaryFile = download_url($package, 300);

        if ($temporaryFile instanceof WP_Error) {
            return $temporaryFile;
        }

        $actualDigest = is_string($temporaryFile) ? hash_file('sha256', $temporaryFile) : false;

        if (! is_string($actualDigest) || ! hash_equals($expectedDigest, strtolower($actualDigest))) {
            if (is_string($temporaryFile) && is_file($temporaryFile)) {
                @unlink($temporaryFile);
            }

            return new WP_Error('purepress_update_digest_mismatch', 'PurePress 更新包完整性校验失败。');
        }

        return $temporaryFile;
    }

    /**
     * 删除更新清单缓存。
     */
    public static function clearCache(): void
    {
        if (function_exists('delete_site_transient')) {
            delete_site_transient(self::RELEASE_CACHE_KEY);
        }
    }

    /**
     * 获取并缓存最新正式版本清单。
     *
     * @return ReleaseManifest|null 有效更新清单；不可用时返回 null。
     */
    private function manifest(): ?ReleaseManifest
    {
        if ($this->manifestLoaded) {
            return $this->manifest;
        }

        $this->manifestLoaded = true;
        $cached = function_exists('get_site_transient') ? get_site_transient(self::RELEASE_CACHE_KEY) : false;

        if (is_array($cached) && array_key_exists('body', $cached)) {
            $body = is_string($cached['body']) ? $cached['body'] : '';

            if ($body === '') {
                return null;
            }

            if (strlen($body) > self::MANIFEST_MAX_BYTES) {
                self::clearCache();
                return null;
            }

            $this->manifest = ReleaseManifest::fromJson($body);

            if ($this->manifest instanceof ReleaseManifest) {
                return $this->manifest;
            }

            self::clearCache();
        }

        if (! function_exists('wp_safe_remote_get')) {
            return null;
        }

        $response = wp_safe_remote_get(
            self::MANIFEST_URL,
            [
                'timeout' => 8,
                'redirection' => 5,
                'headers' => [
                    'Accept' => 'application/json',
                    'User-Agent' => 'PurePress/' . PUREPRESS_VERSION,
                ],
                'limit_response_size' => self::MANIFEST_MAX_BYTES,
            ]
        );

        if ($response instanceof WP_Error || wp_remote_retrieve_response_code($response) !== 200) {
            $this->cacheManifestBody('', self::FAILURE_CACHE_TTL);
            return null;
        }

        $body = wp_remote_retrieve_body($response);

        if (! is_string($body) || strlen($body) > self::MANIFEST_MAX_BYTES) {
            $this->cacheManifestBody('', self::FAILURE_CACHE_TTL);
            return null;
        }

        $this->manifest = ReleaseManifest::fromJson($body);

        if (! $this->manifest instanceof ReleaseManifest) {
            $this->cacheManifestBody('', self::FAILURE_CACHE_TTL);
            return null;
        }

        $this->cacheManifestBody($body, self::RELEASE_CACHE_TTL);

        return $this->manifest;
    }

    /**
     * 缓存更新清单正文。
     *
     * @param string $body 清单正文；空字符串表示短期失败缓存。
     * @param int    $ttl  缓存时间，单位为秒。
     */
    private function cacheManifestBody(string $body, int $ttl): void
    {
        if (function_exists('set_site_transient')) {
            set_site_transient(self::RELEASE_CACHE_KEY, ['body' => $body], $ttl);
        }
    }

    /**
     * 判断当前下载是否为 PurePress 插件更新。
     *
     * @param array<string,mixed> $hookExtra 更新上下文。
     *
     * @return bool 是否为 PurePress 插件更新。
     */
    private function isPurePressUpdate(array $hookExtra): bool
    {
        return ($hookExtra['type'] ?? '') === 'plugin'
            && ($hookExtra['action'] ?? '') === 'update'
            && ($hookExtra['plugin'] ?? '') === $this->pluginFile();
    }

    /**
     * 获取指定更新包对应的可信摘要。
     *
     * @param string $package 安装包地址。
     *
     * @return string|null 对应的 SHA-256 摘要；无法验证时返回 null。
     */
    private function digestForPackage(string $package): ?string
    {
        $manifest = $this->manifest();

        if (! $manifest instanceof ReleaseManifest || $manifest->packageUrl() !== $package) {
            return null;
        }

        return $manifest->sha256();
    }

    /**
     * 获取 PurePress 插件入口文件相对路径。
     *
     * @return string 插件入口文件相对路径。
     */
    private function pluginFile(): string
    {
        return function_exists('plugin_basename') ? plugin_basename(PUREPRESS_FILE) : 'purepress/purepress.php';
    }
}
