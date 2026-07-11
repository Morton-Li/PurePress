<?php
/**
 * PurePress 更新清单。
 *
 * Copyright (C) 2026 Morton Li
 *
 * This file is part of PurePress and is licensed under GPL-3.0-only.
 *
 * @package PurePress
 */

declare(strict_types=1);

namespace PurePress\Update;

use JsonException;

final class ReleaseManifest
{
    /**
     * 正式版本号格式。
     */
    private const string VERSION_PATTERN = '/^[0-9]+\.[0-9]+\.[0-9]+$/D';

    /**
     * WordPress 与 PHP 兼容版本格式。
     */
    private const string COMPATIBILITY_VERSION_PATTERN = '/^[0-9]+(?:\.[0-9]+){1,2}$/D';

    /**
     * SHA-256 摘要格式。
     */
    private const string SHA256_PATTERN = '/^[a-f0-9]{64}$/D';

    /**
     * PurePress GitHub Release 基础地址。
     */
    private const string RELEASE_BASE_URL = 'https://github.com/Morton-Li/PurePress/releases';

    /**
     * 创建更新清单。
     *
     * @param string $version           插件版本。
     * @param string $packageUrl        安装包地址。
     * @param string $sha256            安装包 SHA-256 摘要。
     * @param string $requiresWordPress 最低 WordPress 版本。
     * @param string $testedWordPress   已测试 WordPress 版本。
     * @param string $requiresPhp       最低 PHP 版本。
     * @param string $detailsUrl        版本详情地址。
     */
    private function __construct(
        private readonly string $version,
        private readonly string $packageUrl,
        private readonly string $sha256,
        private readonly string $requiresWordPress,
        private readonly string $testedWordPress,
        private readonly string $requiresPhp,
        private readonly string $detailsUrl
    ) {
    }

    /**
     * 从 JSON 创建并验证更新清单。
     *
     * @param string $json 更新清单 JSON。
     *
     * @return self|null 有效更新清单；格式或来源无效时返回 null。
     */
    public static function fromJson(string $json): ?self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data)) {
            return null;
        }

        $version = self::stringValue($data, 'version');
        $packageUrl = self::stringValue($data, 'package');
        $sha256 = strtolower(self::stringValue($data, 'sha256'));
        $requiresWordPress = self::stringValue($data, 'requires_wordpress');
        $testedWordPress = self::stringValue($data, 'tested_wordpress');
        $requiresPhp = self::stringValue($data, 'requires_php');
        $detailsUrl = self::stringValue($data, 'details');

        if (
            preg_match(self::VERSION_PATTERN, $version) !== 1
            || preg_match(self::SHA256_PATTERN, $sha256) !== 1
            || preg_match(self::COMPATIBILITY_VERSION_PATTERN, $requiresWordPress) !== 1
            || preg_match(self::COMPATIBILITY_VERSION_PATTERN, $testedWordPress) !== 1
            || preg_match(self::COMPATIBILITY_VERSION_PATTERN, $requiresPhp) !== 1
            || $packageUrl !== self::expectedPackageUrl($version)
            || $detailsUrl !== self::expectedDetailsUrl($version)
        ) {
            return null;
        }

        return new self(
            $version,
            $packageUrl,
            $sha256,
            $requiresWordPress,
            $testedWordPress,
            $requiresPhp,
            $detailsUrl
        );
    }

    /**
     * 获取插件版本。
     *
     * @return string 插件版本。
     */
    public function version(): string
    {
        return $this->version;
    }

    /**
     * 获取安装包地址。
     *
     * @return string 安装包地址。
     */
    public function packageUrl(): string
    {
        return $this->packageUrl;
    }

    /**
     * 获取安装包 SHA-256 摘要。
     *
     * @return string SHA-256 摘要。
     */
    public function sha256(): string
    {
        return $this->sha256;
    }

    /**
     * 获取最低 WordPress 版本。
     *
     * @return string 最低 WordPress 版本。
     */
    public function requiresWordPress(): string
    {
        return $this->requiresWordPress;
    }

    /**
     * 获取已测试 WordPress 版本。
     *
     * @return string 已测试 WordPress 版本。
     */
    public function testedWordPress(): string
    {
        return $this->testedWordPress;
    }

    /**
     * 获取最低 PHP 版本。
     *
     * @return string 最低 PHP 版本。
     */
    public function requiresPhp(): string
    {
        return $this->requiresPhp;
    }

    /**
     * 获取版本详情地址。
     *
     * @return string 版本详情地址。
     */
    public function detailsUrl(): string
    {
        return $this->detailsUrl;
    }

    /**
     * 读取清单中的字符串字段。
     *
     * @param array<string,mixed> $data 清单数据。
     * @param string              $key  字段名。
     *
     * @return string 字符串字段值；字段无效时返回空字符串。
     */
    private static function stringValue(array $data, string $key): string
    {
        return isset($data[$key]) && is_string($data[$key]) ? trim($data[$key]) : '';
    }

    /**
     * 生成指定版本应使用的安装包地址。
     *
     * @param string $version 插件版本。
     *
     * @return string 安装包地址。
     */
    private static function expectedPackageUrl(string $version): string
    {
        return self::RELEASE_BASE_URL . '/download/v' . $version . '/purepress-v' . $version . '.zip';
    }

    /**
     * 生成指定版本应使用的详情地址。
     *
     * @param string $version 插件版本。
     *
     * @return string 版本详情地址。
     */
    private static function expectedDetailsUrl(string $version): string
    {
        return self::RELEASE_BASE_URL . '/tag/v' . $version;
    }
}
