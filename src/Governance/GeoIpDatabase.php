<?php
/**
 * 管理 PurePress GeoIP 本地数据库。
 *
 * Copyright (C) 2026 Morton Li
 *
 * This file is part of PurePress and is licensed under GPL-3.0-only.
 *
 * @package PurePress
 */

declare(strict_types=1);

namespace PurePress\Governance;

use GeoIp2\Database\Reader;
use PurePress\Configuration\OptionKeys;
use Throwable;

final class GeoIpDatabase
{
    private const string RELEASE_API_URL = 'https://api.github.com/repos/P3TERX/GeoLite.mmdb/releases/latest';
    private const string RELEASE_DOWNLOAD_PREFIX = 'https://github.com/P3TERX/GeoLite.mmdb/releases/download/';
    private const string DATABASE_FILE = 'GeoLite2-City.mmdb';
    private const string DATA_ROOT = 'purepress';
    private const string DATA_DIRECTORY = 'data';
    private const string GEOIP_DIRECTORY = 'geoip';
    private const int MINIMUM_DATABASE_SIZE = 1024;
    private const int MAXIMUM_DATABASE_SIZE = 268435456;
    private const int MAXIMUM_RELEASE_METADATA_SIZE = 1048576;

    /**
     * 获取 GeoIP 数据库状态。
     *
     * @return array{exists: bool, path: string, updated_at: int|null, size: int}
     */
    public function status(): array
    {
        $path = self::databasePath();
        $exists = $path !== '' && is_file($path) && ! is_link($path) && is_readable($path);

        return [
            'exists' => $exists,
            'path' => $path,
            'updated_at' => $exists ? $this->lastUpdatedAt($path) : null,
            'size' => $exists ? (int) filesize($path) : 0,
        ];
    }

    /**
     * 下载并替换 GeoIP 数据库。
     *
     * @return array{success: bool, message: string}
     */
    public function update(): array
    {
        $directory = self::databaseDirectoryPath();
        $databasePath = self::databasePath();

        if ($directory === '' || $databasePath === '') {
            return [
                'success' => false,
                'message' => '无法定位 GeoIP 数据目录。',
            ];
        }

        if (! $this->ensureDatabaseDirectory($directory)) {
            return [
                'success' => false,
                'message' => '无法创建 GeoIP 数据目录。',
            ];
        }

        $releaseAsset = $this->releaseAsset();

        if ($releaseAsset === []) {
            return [
                'success' => false,
                'message' => '无法获取可信的 GeoIP 发布信息。',
            ];
        }

        $temporaryFile = $this->temporaryFile();

        if ($temporaryFile === '') {
            return [
                'success' => false,
                'message' => '无法创建 GeoIP 临时下载文件。',
            ];
        }

        if (! function_exists('wp_safe_remote_get')) {
            @unlink($temporaryFile);

            return [
                'success' => false,
                'message' => '当前环境无法使用 WordPress HTTP API。',
            ];
        }

        $response = wp_safe_remote_get(
            $releaseAsset['url'],
            [
                'timeout' => 120,
                'redirection' => 5,
                'stream' => true,
                'filename' => $temporaryFile,
                'limit_response_size' => $releaseAsset['size'] + 1,
            ]
        );

        if (function_exists('is_wp_error') && is_wp_error($response)) {
            @unlink($temporaryFile);

            return [
                'success' => false,
                'message' => 'GeoIP 数据库下载失败。',
            ];
        }

        $responseCode = function_exists('wp_remote_retrieve_response_code')
            ? (int) wp_remote_retrieve_response_code($response)
            : 0;

        clearstatcache(true, $temporaryFile);
        $downloadedSize = filesize($temporaryFile);
        $downloadedDigest = hash_file('sha256', $temporaryFile);

        if (
            $responseCode < 200
            || $responseCode >= 300
            || ! is_int($downloadedSize)
            || $downloadedSize !== $releaseAsset['size']
            || ! is_string($downloadedDigest)
            || ! hash_equals($releaseAsset['sha256'], strtolower($downloadedDigest))
            || ! $this->isValidDatabaseFile($temporaryFile)
        ) {
            @unlink($temporaryFile);

            return [
                'success' => false,
                'message' => 'GeoIP 数据库文件无效。',
            ];
        }

        try {
            $stagingFile = $databasePath . '.' . bin2hex(random_bytes(8)) . '.tmp';
        } catch (Throwable) {
            @unlink($temporaryFile);

            return [
                'success' => false,
                'message' => '无法创建 GeoIP 数据库暂存文件。',
            ];
        }

        if (! @copy($temporaryFile, $stagingFile)) {
            @unlink($temporaryFile);

            return [
                'success' => false,
                'message' => '无法写入 GeoIP 数据库。',
            ];
        }

        @unlink($temporaryFile);
        $stagingDigest = hash_file('sha256', $stagingFile);

        if (
            ! is_string($stagingDigest)
            || ! hash_equals($releaseAsset['sha256'], strtolower($stagingDigest))
            || ! $this->isValidDatabaseFile($stagingFile)
        ) {
            @unlink($stagingFile);

            return [
                'success' => false,
                'message' => 'GeoIP 数据库文件无效。',
            ];
        }

        $backupFile = '';

        if ((is_file($databasePath) || is_link($databasePath)) && strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $backupFile = $stagingFile . '.bak';

            if (! @rename($databasePath, $backupFile)) {
                @unlink($stagingFile);

                return [
                    'success' => false,
                    'message' => '无法备份现有 GeoIP 数据库。',
                ];
            }
        }

        if (! @rename($stagingFile, $databasePath)) {
            @unlink($stagingFile);

            if ($backupFile !== '') {
                @rename($backupFile, $databasePath);
            }

            return [
                'success' => false,
                'message' => '无法替换 GeoIP 数据库。',
            ];
        }

        if ($backupFile !== '') {
            @unlink($backupFile);
        }

        @chmod($databasePath, 0644);

        if (function_exists('update_option')) {
            update_option(OptionKeys::geoIpDatabaseUpdatedAt(), time(), false);
        }

        return [
            'success' => true,
            'message' => 'GeoIP 数据库已更新。',
        ];
    }

    /**
     * 根据 IP 地址查询归属地。
     *
     * @param string $ip IP 地址。
     *
     * @return array{country: string, region: string, city: string, timezone: string, display: string}
     */
    public function lookup(string $ip): array
    {
        if (
            ! class_exists(Reader::class)
            || self::databasePath() === ''
            || ! is_file(self::databasePath())
            || is_link(self::databasePath())
            || ! is_readable(self::databasePath())
            || false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
        ) {
            return $this->emptyLocation();
        }

        $reader = null;

        try {
            $reader = new Reader(self::databasePath(), ['zh-CN', 'zh-TW', 'en']);
            $record = $reader->city($ip);
            $country = $this->localizedName($record->country);
            $region = $this->localizedName($record->mostSpecificSubdivision);
            $city = $this->localizedName($record->city);
            $timezone = is_string($record->location->timeZone) ? $record->location->timeZone : '';
            $display = implode(' ', $this->compactLocationParts([$country, $region, $city]));

            return [
                'country' => $country,
                'region' => $region,
                'city' => $city,
                'timezone' => $timezone,
                'display' => $display,
            ];
        } catch (Throwable) {
            return $this->emptyLocation();
        } finally {
            if ($reader instanceof Reader) {
                $reader->close();
            }
        }
    }

    /**
     * 获取 GeoIP 数据库路径。
     */
    public static function databasePath(): string
    {
        $directory = self::databaseDirectoryPath();

        return $directory === '' ? '' : $directory . '/' . self::DATABASE_FILE;
    }

    /**
     * 删除 PurePress 运行数据目录。
     */
    public static function deleteDataRoot(): void
    {
        $path = self::dataRootPath();

        if ($path === '' || (! is_dir($path) && ! is_link($path))) {
            return;
        }

        self::deleteDirectory($path);
    }

    /**
     * 获取 GeoIP 数据库目录路径。
     */
    private static function databaseDirectoryPath(): string
    {
        $dataRoot = self::dataRootPath();

        return $dataRoot === '' ? '' : $dataRoot . '/' . self::DATA_DIRECTORY . '/' . self::GEOIP_DIRECTORY;
    }

    /**
     * 获取 PurePress 运行数据根目录。
     */
    private static function dataRootPath(): string
    {
        if (! defined('WP_CONTENT_DIR')) {
            return '';
        }

        return rtrim((string) WP_CONTENT_DIR, '/\\') . '/' . self::DATA_ROOT;
    }

    /**
     * 确保 GeoIP 数据库目录与基础防访问文件存在。
     *
     * @param string $directory GeoIP 数据库目录。
     */
    private function ensureDatabaseDirectory(string $directory): bool
    {
        $dataRoot = self::dataRootPath();

        foreach ([$dataRoot, $dataRoot . '/' . self::DATA_DIRECTORY, $directory] as $candidate) {
            if ($candidate !== '' && is_link($candidate)) {
                return false;
            }
        }

        if (! is_dir($directory)) {
            $created = function_exists('wp_mkdir_p') ? wp_mkdir_p($directory) : mkdir($directory, 0755, true);

            if (! $created && ! is_dir($directory)) {
                return false;
            }
        }

        foreach ($this->protectableDirectories($directory) as $protectableDirectory) {
            if (! $this->ensureProtectionFiles($protectableDirectory)) {
                return false;
            }
        }

        return is_writable($directory);
    }

    /**
     * 获取需要放置基础防访问文件的目录。
     *
     * @param string $geoIpDirectory GeoIP 数据库目录。
     *
     * @return list<string>
     */
    private function protectableDirectories(string $geoIpDirectory): array
    {
        $dataRoot = self::dataRootPath();

        if ($dataRoot === '') {
            return [$geoIpDirectory];
        }

        return array_values(
            array_filter(
                [
                    $dataRoot,
                    $dataRoot . '/' . self::DATA_DIRECTORY,
                    $geoIpDirectory,
                ],
                'is_dir'
            )
        );
    }

    /**
     * 写入基础防访问文件。
     *
     * @param string $directory 目录路径。
     */
    private function ensureProtectionFiles(string $directory): bool
    {
        $indexFile = $directory . '/index.php';
        $htaccessFile = $directory . '/.htaccess';

        if (is_link($indexFile) || is_link($htaccessFile)) {
            return false;
        }

        if (! is_file($indexFile)) {
            $written = @file_put_contents($indexFile, "<?php\n// Silence is golden.\n", LOCK_EX);

            if (false === $written) {
                return false;
            }
        }

        if (! is_file($htaccessFile)) {
            $written = @file_put_contents($htaccessFile, "Require all denied\nDeny from all\n", LOCK_EX);

            if (false === $written) {
                return false;
            }
        }

        return true;
    }

    /**
     * 从 GitHub Releases API 获取数据库资源及其发布摘要。
     *
     * 固定仓库、资源名称、下载路径和 SHA-256 格式，避免继续依赖不透明短链接，
     * 并让实际下载文件可与发布元数据进行完整性核对。
     *
     * @return array{url: string, sha256: string, size: int}|array{}
     */
    private function releaseAsset(): array
    {
        if (! function_exists('wp_safe_remote_get')) {
            return [];
        }

        $response = wp_safe_remote_get(
            self::RELEASE_API_URL,
            [
                'timeout' => 20,
                'redirection' => 0,
                'limit_response_size' => self::MAXIMUM_RELEASE_METADATA_SIZE,
                'headers' => [
                    'Accept' => 'application/vnd.github+json',
                    'X-GitHub-Api-Version' => '2022-11-28',
                ],
            ]
        );

        if (function_exists('is_wp_error') && is_wp_error($response)) {
            return [];
        }

        $responseCode = function_exists('wp_remote_retrieve_response_code')
            ? (int) wp_remote_retrieve_response_code($response)
            : 0;
        $body = function_exists('wp_remote_retrieve_body')
            ? wp_remote_retrieve_body($response)
            : '';

        if ($responseCode !== 200 || ! is_string($body) || strlen($body) > self::MAXIMUM_RELEASE_METADATA_SIZE) {
            return [];
        }

        $release = json_decode($body, true);

        if (! is_array($release) || ! isset($release['assets']) || ! is_array($release['assets'])) {
            return [];
        }

        foreach ($release['assets'] as $asset) {
            if (! is_array($asset) || ($asset['name'] ?? '') !== self::DATABASE_FILE) {
                continue;
            }

            $url = isset($asset['browser_download_url']) && is_string($asset['browser_download_url'])
                ? $asset['browser_download_url']
                : '';
            $digest = isset($asset['digest']) && is_string($asset['digest']) ? strtolower($asset['digest']) : '';
            $size = isset($asset['size']) && is_numeric($asset['size']) ? (int) $asset['size'] : 0;
            $urlPath = parse_url($url, PHP_URL_PATH);
            $expectedPathPrefix = '/P3TERX/GeoLite.mmdb/releases/download/';

            if (
                ($asset['state'] ?? '') !== 'uploaded'
                || ! str_starts_with($url, self::RELEASE_DOWNLOAD_PREFIX)
                || ! is_string($urlPath)
                || ! str_starts_with($urlPath, $expectedPathPrefix)
                || wp_basename($urlPath) !== self::DATABASE_FILE
                || preg_match('/^sha256:([a-f0-9]{64})$/', $digest, $matches) !== 1
                || $size < self::MINIMUM_DATABASE_SIZE
                || $size > self::MAXIMUM_DATABASE_SIZE
            ) {
                return [];
            }

            return [
                'url' => $url,
                'sha256' => $matches[1],
                'size' => $size,
            ];
        }

        return [];
    }

    /**
     * 创建下载临时文件。
     */
    private function temporaryFile(): string
    {
        if (function_exists('wp_tempnam')) {
            $temporaryFile = wp_tempnam(self::DATABASE_FILE);

            return is_string($temporaryFile) ? $temporaryFile : '';
        }

        $temporaryFile = tempnam(sys_get_temp_dir(), 'purepress-geoip-');

        return is_string($temporaryFile) ? $temporaryFile : '';
    }

    /**
     * 判断文件是否是可用的 MaxMind 数据库。
     *
     * @param string $path 文件路径。
     */
    private function isValidDatabaseFile(string $path): bool
    {
        if (! class_exists(Reader::class) || ! is_readable($path) || is_link($path)) {
            return false;
        }

        $size = filesize($path);

        if (! is_int($size) || $size < self::MINIMUM_DATABASE_SIZE || $size > self::MAXIMUM_DATABASE_SIZE) {
            return false;
        }

        $reader = null;

        try {
            $reader = new Reader($path, ['zh-CN', 'zh-TW', 'en']);
            $databaseType = $reader->metadata()->databaseType;

            return is_string($databaseType) && str_contains($databaseType, 'City');
        } catch (Throwable) {
            return false;
        } finally {
            if ($reader instanceof Reader) {
                $reader->close();
            }
        }
    }

    /**
     * 获取数据库最后更新时间。
     *
     * @param string $path 数据库路径。
     */
    private function lastUpdatedAt(string $path): ?int
    {
        $stored = function_exists('get_option') ? get_option(OptionKeys::geoIpDatabaseUpdatedAt(), null) : null;

        if (is_numeric($stored) && (int) $stored > 0) {
            return (int) $stored;
        }

        $modifiedAt = filemtime($path);

        return is_int($modifiedAt) ? $modifiedAt : null;
    }

    /**
     * 读取 GeoIP 记录的本地化名称。
     *
     * @param object $record GeoIP 记录对象。
     */
    private function localizedName(object $record): string
    {
        if (isset($record->names) && is_array($record->names)) {
            foreach (['zh-CN', 'zh-TW', 'en'] as $locale) {
                if (isset($record->names[$locale]) && is_string($record->names[$locale]) && $record->names[$locale] !== '') {
                    return $record->names[$locale];
                }
            }
        }

        return isset($record->name) && is_string($record->name) ? $record->name : '';
    }

    /**
     * 合并并去重地理位置片段。
     *
     * @param list<string> $parts 地理位置片段。
     *
     * @return list<string>
     */
    private function compactLocationParts(array $parts): array
    {
        $compacted = [];

        foreach ($parts as $part) {
            $part = trim($part);

            if ($part === '' || in_array($part, $compacted, true)) {
                continue;
            }

            $compacted[] = $part;
        }

        return $compacted;
    }

    /**
     * 获取空地理位置结果。
     *
     * @return array{country: string, region: string, city: string, timezone: string, display: string}
     */
    private function emptyLocation(): array
    {
        return [
            'country' => '',
            'region' => '',
            'city' => '',
            'timezone' => '',
            'display' => '',
        ];
    }

    /**
     * 递归删除目录。
     *
     * @param string $path 目录路径。
     */
    private static function deleteDirectory(string $path): void
    {
        if (is_link($path)) {
            @unlink($path);
            return;
        }

        $items = scandir($path);

        if (! is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $itemPath = $path . '/' . $item;

            if (is_dir($itemPath) && ! is_link($itemPath)) {
                self::deleteDirectory($itemPath);
                continue;
            }

            @unlink($itemPath);
        }

        @rmdir($path);
    }
}
