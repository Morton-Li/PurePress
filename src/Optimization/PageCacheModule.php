<?php
/**
 * 提供前台页面缓存。
 *
 * Copyright (C) 2026 Morton Li
 *
 * This file is part of PurePress and is licensed under GPL-3.0-only.
 *
 * @package PurePress
 */

declare(strict_types=1);

namespace PurePress\Optimization;

use PurePress\Configuration\OptionRepository;
use PurePress\Contracts\ModuleInterface;
use PurePress\Support\HookRegistry;

final class PageCacheModule implements ModuleInterface
{
    public const string MODULE_ID = 'optimization.page_cache';
    public const string CLEANUP_HOOK = 'purepress_cleanup_expired_page_cache';

    private const string DATA_ROOT = 'purepress';
    private const string CACHE_DIRECTORY = 'cache';
    private const string PAGE_DIRECTORY = 'page';

    /**
     * 模块配置。
     *
     * @var array<string,mixed>
     */
    private array $settings = [];

    /**
     * 当前请求将要写入的缓存文件。
     */
    private string $pendingCacheFile = '';

    /**
     * 当前请求是否正在等待写入缓存。
     */
    private bool $pendingStore = false;

    /**
     * 获取模块唯一 ID。
     */
    public function id(): string
    {
        return self::MODULE_ID;
    }

    /**
     * 注册页面缓存 Hook。
     *
     * @param HookRegistry $hooks WordPress Hook 注册器。
     */
    public function register(HookRegistry $hooks): void
    {
        $this->settings = (new OptionRepository())->moduleSettings(self::MODULE_ID);

        self::syncCleanupSchedule();

        $hooks->action('template_redirect', [$this, 'serveCachedPage'], -1000, 0);
        $hooks->action('template_redirect', [$this, 'startOutputBuffer'], 1000, 0);
        $hooks->action(self::CLEANUP_HOOK, [self::class, 'cleanupExpiredStatic'], 10, 0);
        $hooks->action('save_post', [self::class, 'clear'], 10, 0);
        $hooks->action('deleted_post', [self::class, 'clear'], 10, 0);
        $hooks->action('transition_comment_status', [self::class, 'clear'], 10, 0);
        $hooks->action('wp_insert_comment', [self::class, 'clear'], 10, 0);
        $hooks->action('edit_comment', [self::class, 'clear'], 10, 0);
        $hooks->action('deleted_comment', [self::class, 'clear'], 10, 0);
        $hooks->action('wp_update_nav_menu', [self::class, 'clear'], 10, 0);
        $hooks->action('created_term', [self::class, 'clear'], 10, 0);
        $hooks->action('edited_term', [self::class, 'clear'], 10, 0);
        $hooks->action('delete_term', [self::class, 'clear'], 10, 0);
        $hooks->action('switch_theme', [self::class, 'clear'], 10, 0);
    }

    /**
     * 如果当前请求命中缓存，直接输出缓存页面。
     */
    public function serveCachedPage(): void
    {
        if (! $this->isCacheableRequest()) {
            return;
        }

        $cacheFile = $this->cacheFilePath();

        if ($cacheFile === '' || is_link($cacheFile) || ! is_readable($cacheFile) || $this->isExpired($cacheFile)) {
            return;
        }

        $html = file_get_contents($cacheFile);

        if (! is_string($html) || ! $this->looksLikeHtmlDocument($html)) {
            return;
        }

        if (! headers_sent()) {
            status_header(200);
            header('Content-Type: text/html; charset=' . $this->blogCharset());
            header('X-Page-Cache: HIT');
        }

        echo $this->injectConsoleLog($html, (int) filemtime($cacheFile));
        exit;
    }

    /**
     * 在可缓存请求上开启输出缓冲，用于生成缓存文件。
     */
    public function startOutputBuffer(): void
    {
        if (! $this->isCacheableRequest()) {
            return;
        }

        $cacheFile = $this->cacheFilePath();

        if ($cacheFile === '') {
            return;
        }

        $this->pendingCacheFile = $cacheFile;
        $this->pendingStore = true;

        if (! headers_sent()) {
            header('X-Page-Cache: MISS');
        }

        ob_start([$this, 'storeOutput']);
    }

    /**
     * 将可缓存的 HTML 输出写入页面缓存。
     *
     * @param string $html 页面 HTML。
     */
    public function storeOutput(string $html): string
    {
        if (! $this->pendingStore || $this->pendingCacheFile === '') {
            return $html;
        }

        $this->pendingStore = false;

        if (! $this->isCacheableResponse($html)) {
            return $html;
        }

        $directory = dirname($this->pendingCacheFile);

        if (! self::ensureDirectory($directory)) {
            return $html;
        }

        $temporaryFile = $this->pendingCacheFile . '.' . bin2hex(random_bytes(6)) . '.tmp';

        $cachedHtml = $this->injectConsoleLog($html, time());

        if (false === @file_put_contents($temporaryFile, $cachedHtml, LOCK_EX)) {
            @unlink($temporaryFile);
            return $html;
        }

        @chmod($temporaryFile, 0644);

        if (! @rename($temporaryFile, $this->pendingCacheFile)) {
            @unlink($temporaryFile);
        }

        return $html;
    }

    /**
     * 清空页面缓存。
     */
    public static function clear(): void
    {
        $path = self::cacheRootPath();

        if ($path === '' || (! is_dir($path) && ! is_link($path))) {
            return;
        }

        self::deleteDirectory($path);
    }

    /**
     * 同步过期缓存清理计划。
     */
    public static function syncCleanupSchedule(): void
    {
        $settings = (new OptionRepository())->moduleSettings(self::MODULE_ID);

        if ((bool) ($settings['enabled'] ?? false) && (bool) ($settings['scheduled_cleanup'] ?? true)) {
            self::scheduleCleanup();
            return;
        }

        self::unscheduleCleanup();
    }

    /**
     * 安排过期页面缓存定时清理。
     */
    public static function scheduleCleanup(): void
    {
        if (! function_exists('wp_next_scheduled') || ! function_exists('wp_schedule_event')) {
            return;
        }

        if (false === wp_next_scheduled(self::CLEANUP_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK);
        }
    }

    /**
     * 取消过期页面缓存定时清理。
     */
    public static function unscheduleCleanup(): void
    {
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::CLEANUP_HOOK);
        }
    }

    /**
     * WP-Cron 入口：删除过期页面缓存。
     */
    public static function cleanupExpiredStatic(): void
    {
        $settings = (new OptionRepository())->moduleSettings(self::MODULE_ID);

        if (! (bool) ($settings['enabled'] ?? false) || ! (bool) ($settings['scheduled_cleanup'] ?? true)) {
            return;
        }

        self::cleanupExpired(self::ttlSecondsFromSettings($settings));
    }

    /**
     * 删除过期页面缓存文件。
     *
     * @param int|null $ttlSeconds 缓存有效期秒数；为空时读取当前配置。
     */
    public static function cleanupExpired(?int $ttlSeconds = null): void
    {
        $path = self::cacheRootPath();

        if ($path === '' || ! is_dir($path)) {
            return;
        }

        if (null === $ttlSeconds) {
            $ttlSeconds = self::ttlSecondsFromSettings((new OptionRepository())->moduleSettings(self::MODULE_ID));
        }

        self::deleteExpiredFiles($path, max(60, $ttlSeconds));
    }

    /**
     * 获取页面缓存状态。
     *
     * @return array{path: string, files: int, size: int}
     */
    public static function status(): array
    {
        $path = self::cacheRootPath();

        if ($path === '' || ! is_dir($path)) {
            return [
                'path' => $path,
                'files' => 0,
                'size' => 0,
            ];
        }

        $stats = self::directoryStats($path);

        return [
            'path' => $path,
            'files' => $stats['files'],
            'size' => $stats['size'],
        ];
    }

    /**
     * 删除指定 URL 对应的页面缓存文件。
     *
     * @param string $url 页面 URL。
     */
    public static function clearUrl(string $url): void
    {
        $cacheFile = self::cacheFilePathForUrl($url);

        if ($cacheFile === '' || ! is_file($cacheFile)) {
            return;
        }

        @unlink($cacheFile);
        self::removeEmptyParentDirectories(dirname($cacheFile), self::cacheRootPath());
    }

    /**
     * 判断指定 URL 是否已经生成页面缓存文件。
     *
     * @param string $url 页面 URL。
     */
    public static function hasCachedUrl(string $url): bool
    {
        $cacheFile = self::cacheFilePathForUrl($url);

        return $cacheFile !== '' && is_readable($cacheFile);
    }

    /**
     * 判断当前请求是否允许读取或写入页面缓存。
     */
    private function isCacheableRequest(): bool
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            return false;
        }

        if ((defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) || (defined('WP_CLI') && WP_CLI)) {
            return false;
        }

        if (function_exists('is_admin') && is_admin()) {
            return false;
        }

        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            return false;
        }

        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            return false;
        }

        if ((defined('REST_REQUEST') && REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) {
            return false;
        }

        if (function_exists('is_user_logged_in') && is_user_logged_in()) {
            return false;
        }

        if (
            $this->hasQueryString()
            || $this->hasBypassRequestHeader()
            || $this->hasAuthorizationCredentials()
            || $this->hasKnownVisitorCookie()
        ) {
            return false;
        }

        if ($this->isExcludedPath($this->requestPath())) {
            return false;
        }

        return ! $this->isNonCacheableWordPressView();
    }

    /**
     * 判断当前响应是否可以写入页面缓存。
     *
     * @param string $html 页面 HTML。
     */
    private function isCacheableResponse(string $html): bool
    {
        if ($html === '' || ! $this->looksLikeHtmlDocument($html)) {
            return false;
        }

        if ((defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) || http_response_code() !== 200) {
            return false;
        }

        foreach (headers_list() as $header) {
            $header = strtolower($header);

            if (str_starts_with($header, 'set-cookie:')) {
                return false;
            }

            if (str_starts_with($header, 'content-type:') && ! str_contains($header, 'text/html')) {
                return false;
            }

            if (
                str_starts_with($header, 'cache-control:')
                && (
                    str_contains($header, 'no-store')
                    || str_contains($header, 'no-cache')
                    || str_contains($header, 'private')
                    || preg_match('/(?:s-maxage|max-age)\s*=\s*0(?:\D|$)/', $header) === 1
                )
            ) {
                return false;
            }

            if (str_starts_with($header, 'vary:') && ! $this->isSupportedVaryHeader($header)) {
                return false;
            }

            if ($this->isSecuritySensitiveResponseHeader($header)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 获取当前请求对应的缓存文件路径。
     */
    private function cacheFilePath(): string
    {
        $cacheRoot = self::cacheRootPath();
        $scheme = $this->requestScheme();
        $host = $this->requestHost();
        $path = $this->requestPath();

        if ($cacheRoot === '' || $scheme === '' || $host === '' || $path === '') {
            return '';
        }

        $relativePath = self::cacheRelativePath($path);

        if ($relativePath === '') {
            return '';
        }

        return $cacheRoot . '/' . $scheme . '/' . self::safeHost($host) . '/' . $relativePath . '/index.html';
    }

    /**
     * 将 URL 转换为对应的缓存文件路径。
     *
     * @param string $url 页面 URL。
     */
    private static function cacheFilePathForUrl(string $url): string
    {
        $cacheRoot = self::cacheRootPath();

        if ($cacheRoot === '') {
            return '';
        }

        $parts = function_exists('wp_parse_url') ? wp_parse_url($url) : parse_url($url);

        if (! is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '/');

        if ($scheme === '' || $host === '') {
            return '';
        }

        $relativePath = self::cacheRelativePath($path);

        if ($relativePath === '') {
            return '';
        }

        return $cacheRoot . '/' . $scheme . '/' . self::safeHost($host) . '/' . $relativePath . '/index.html';
    }

    /**
     * 判断缓存文件是否已经过期。
     *
     * @param string $cacheFile 缓存文件路径。
     */
    private function isExpired(string $cacheFile): bool
    {
        $cachedAt = (int) filemtime($cacheFile);

        return $cachedAt <= 0 || $cachedAt + $this->ttlSeconds() < time();
    }

    /**
     * 判断输出内容是否像完整 HTML 文档。
     *
     * @param string $html 页面 HTML。
     */
    private function looksLikeHtmlDocument(string $html): bool
    {
        return stripos($html, '<html') !== false && stripos($html, '</html>') !== false;
    }

    /**
     * 在缓存命中页面中注入浏览器控制台提示。
     *
     * @param string $html     页面 HTML。
     * @param int    $cachedAt 缓存生成时间戳。
     */
    private function injectConsoleLog(string $html, int $cachedAt): string
    {
        if (! (bool) ($this->settings['console_log'] ?? true)) {
            return $html;
        }

        if (str_contains($html, 'data-page-cache-hit="1"')) {
            return $html;
        }

        $message = sprintf(
            'Page cache hit. Generated at: %s',
            function_exists('wp_date') ? wp_date('Y-m-d H:i:s', $cachedAt) : date('Y-m-d H:i:s', $cachedAt)
        );
        $encodedMessage = function_exists('wp_json_encode') ? wp_json_encode($message) : json_encode($message);

        if (! is_string($encodedMessage)) {
            return $html;
        }

        $script = "\n<script data-page-cache-hit=\"1\">console.info({$encodedMessage});</script>\n";

        $bodyEnd = strripos($html, '</body>');

        if ($bodyEnd !== false) {
            return substr($html, 0, $bodyEnd) . $script . substr($html, $bodyEnd);
        }

        return $html . $script;
    }

    /**
     * 判断当前 WordPress 视图是否不适合缓存。
     */
    private function isNonCacheableWordPressView(): bool
    {
        foreach (['is_404', 'is_search', 'is_preview', 'is_feed', 'is_trackback', 'is_robots', 'is_embed'] as $functionName) {
            if (function_exists($functionName) && $functionName()) {
                return true;
            }
        }

        if (function_exists('is_customize_preview') && is_customize_preview()) {
            return true;
        }

        return false;
    }

    /**
     * 判断请求是否带查询参数。
     */
    private function hasQueryString(): bool
    {
        $queryString = $_SERVER['QUERY_STRING'] ?? '';

        return is_string($queryString) && trim($queryString) !== '';
    }

    /**
     * 判断请求是否显式要求绕过缓存。
     */
    private function hasBypassRequestHeader(): bool
    {
        foreach (['HTTP_CACHE_CONTROL', 'HTTP_PRAGMA'] as $serverKey) {
            $value = $_SERVER[$serverKey] ?? '';

            if (! is_string($value)) {
                continue;
            }

            $value = strtolower($value);

            if (
                str_contains($value, 'no-cache')
                || str_contains($value, 'no-store')
                || preg_match('/max-age\s*=\s*0(?:\D|$)/', $value) === 1
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * 判断请求是否携带 HTTP 认证凭据。
     *
     * WordPress 或其他插件可能在普通前台页面上使用 Basic/Bearer 认证。即使没有
     * WordPress 登录 Cookie，也绝不能把此类响应写入匿名共享缓存。
     */
    private function hasAuthorizationCredentials(): bool
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER', 'PHP_AUTH_PW'] as $serverKey) {
            $value = $_SERVER[$serverKey] ?? '';

            if (is_scalar($value) && trim((string) $value) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * 判断响应的 Vary 维度是否可由当前缓存键安全表达。
     *
     * 压缩通常由 Web 服务器在读取缓存文件后处理，因此只允许
     * `Vary: Accept-Encoding`；语言、Cookie、User-Agent 等差异均需要绕过缓存。
     *
     * @param string $header 小写后的完整 Vary 响应头。
     */
    private function isSupportedVaryHeader(string $header): bool
    {
        $value = trim(substr($header, strlen('vary:')));

        if ($value === '') {
            return true;
        }

        $tokens = array_values(
            array_filter(
                array_map('trim', explode(',', $value)),
                static fn (string $token): bool => $token !== ''
            )
        );

        return $tokens !== []
            && count(array_diff($tokens, ['accept-encoding'])) === 0;
    }

    /**
     * 判断响应头是否必须由动态响应原样保留。
     *
     * 当前缓存文件只保存 HTML；若缓存带有 CSP、反嵌入、跨域或搜索引擎策略的
     * 响应，后续 PHP/Nginx 静态命中会丢失这些策略，因此此类响应直接绕过缓存。
     *
     * @param string $header 小写后的完整响应头。
     */
    private function isSecuritySensitiveResponseHeader(string $header): bool
    {
        foreach (
            [
                'access-control-',
                'clear-site-data:',
                'content-security-policy:',
                'content-security-policy-report-only:',
                'cross-origin-',
                'nel:',
                'permissions-policy:',
                'referrer-policy:',
                'report-to:',
                'reporting-endpoints:',
                'strict-transport-security:',
                'x-content-type-options:',
                'x-frame-options:',
                'x-robots-tag:',
            ] as $prefix
        ) {
            if (str_starts_with($header, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 判断当前访客是否携带 Cookie。
     *
     * 无法可靠判断第三方插件或主题是否会使用自定义 Cookie 个性化页面；对任何
     * Cookie 请求都绕过匿名共享缓存，避免未知 Cookie 内容被缓存后提供给其他访客。
     */
    private function hasKnownVisitorCookie(): bool
    {
        $cookieHeader = $_SERVER['HTTP_COOKIE'] ?? '';

        return is_scalar($cookieHeader) && trim((string) $cookieHeader) !== '';
    }

    /**
     * 判断请求路径是否在排除列表中。
     *
     * @param string $path 当前请求路径。
     */
    private function isExcludedPath(string $path): bool
    {
        if ($path === '') {
            return true;
        }

        foreach ($this->excludedPaths() as $excludedPath) {
            if ($excludedPath === '') {
                continue;
            }

            if (str_ends_with($excludedPath, '*')) {
                $prefix = rtrim(substr($excludedPath, 0, -1), '/');

                if ($prefix !== '' && str_starts_with($path, $prefix)) {
                    return true;
                }

                continue;
            }

            $prefix = rtrim($excludedPath, '/');

            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * 获取排除路径列表。
     *
     * @return list<string>
     */
    private function excludedPaths(): array
    {
        $paths = $this->settings['excluded_paths'] ?? [];

        if (! is_array($paths)) {
            return [];
        }

        $normalized = [];

        foreach ($paths as $path) {
            if (! is_scalar($path)) {
                continue;
            }

            $path = trim((string) $path);

            if ($path === '') {
                continue;
            }

            $normalized[] = '/' . ltrim($path, '/');
        }

        return array_values(array_unique($normalized));
    }

    /**
     * 读取当前请求路径。
     */
    private function requestPath(): string
    {
        $requestUri = $_SERVER['REQUEST_URI'] ?? '/';

        if (! is_string($requestUri) || $requestUri === '') {
            return '/';
        }

        $path = parse_url($requestUri, PHP_URL_PATH);

        if (! is_string($path) || $path === '') {
            return '/';
        }

        $path = '/' . ltrim(rawurldecode($path), '/');
        $path = preg_replace('#/+#', '/', $path);

        return is_string($path) && $path !== '' ? $path : '/';
    }

    /**
     * 读取当前请求协议。
     */
    private function requestScheme(): string
    {
        return function_exists('is_ssl') && is_ssl() ? 'https' : 'http';
    }

    /**
     * 读取当前请求主机名。
     */
    private function requestHost(): string
    {
        $homeUrl = function_exists('home_url') ? home_url('/') : '';
        $expectedHost = is_string($homeUrl) ? parse_url($homeUrl, PHP_URL_HOST) : '';
        $expectedHost = is_string($expectedHost) ? strtolower(rtrim(trim($expectedHost), '.')) : '';
        $hostHeader = $_SERVER['HTTP_HOST'] ?? '';

        if (! is_string($hostHeader) || trim($hostHeader) === '') {
            return $expectedHost;
        }

        $hostHeader = trim($hostHeader);

        if (preg_match('/[\\s\\\\\/?#@]/', $hostHeader) === 1) {
            return '';
        }

        $parsedHost = parse_url('http://' . $hostHeader, PHP_URL_HOST);
        $host = is_string($parsedHost) ? strtolower(rtrim(trim($parsedHost), '.')) : '';

        if ($host === '' || ($expectedHost !== '' && ! hash_equals($expectedHost, $host))) {
            return '';
        }

        return $expectedHost !== '' ? $expectedHost : $host;
    }

    /**
     * 读取缓存有效期秒数。
     */
    private function ttlSeconds(): int
    {
        return self::ttlSecondsFromSettings($this->settings);
    }

    /**
     * 从配置读取缓存有效期秒数。
     *
     * @param array<string,mixed> $settings 模块配置。
     */
    private static function ttlSecondsFromSettings(array $settings): int
    {
        $minutes = is_numeric($settings['ttl_minutes'] ?? null) ? (int) $settings['ttl_minutes'] : 30;
        $minutes = max(1, min(1440, $minutes));

        return $minutes * 60;
    }

    /**
     * 获取站点字符集。
     */
    private function blogCharset(): string
    {
        $charset = function_exists('get_option') ? (string) get_option('blog_charset') : 'UTF-8';
        $charset = trim($charset);

        return $charset !== '' ? $charset : 'UTF-8';
    }

    /**
     * 将主机名限制为安全目录名。
     *
     * @param string $host 原始主机名。
     */
    private static function safeHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = preg_replace('/[^a-z0-9.-]+/', '-', $host);

        return is_string($host) && $host !== '' ? trim($host, '.-') : 'site';
    }

    /**
     * 将请求路径转换为可被 Nginx 直接映射的缓存相对路径。
     *
     * @param string $path 请求路径。
     */
    private static function cacheRelativePath(string $path): string
    {
        $path = trim($path);

        if ($path === '' || str_contains($path, "\0") || str_contains($path, '..')) {
            return '';
        }

        $path = trim((string) preg_replace('#/+#', '/', str_replace('\\', '/', $path)), '/');

        if ($path === '') {
            return '.';
        }

        $segments = [];

        foreach (explode('/', $path) as $segment) {
            $segment = trim($segment);

            if ($segment === '' || $segment === '.' || $segment === '..') {
                return '';
            }

            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /**
     * 获取页面缓存根目录。
     */
    private static function cacheRootPath(): string
    {
        if (! defined('WP_CONTENT_DIR')) {
            return '';
        }

        return rtrim((string) WP_CONTENT_DIR, '/\\') . '/' . self::DATA_ROOT . '/' . self::CACHE_DIRECTORY . '/' . self::PAGE_DIRECTORY;
    }

    /**
     * 确保目录存在且可写。
     *
     * @param string $directory 目录路径。
     */
    private static function ensureDirectory(string $directory): bool
    {
        if ($directory === '' || is_link($directory)) {
            return false;
        }

        $contentDirectory = defined('WP_CONTENT_DIR') ? rtrim((string) WP_CONTENT_DIR, '/\\') : '';

        if ($contentDirectory === '' || ! str_starts_with($directory, $contentDirectory . '/')) {
            return false;
        }

        $relativeDirectory = substr($directory, strlen($contentDirectory) + 1);
        $currentDirectory = $contentDirectory;

        foreach (explode('/', str_replace('\\', '/', $relativeDirectory)) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }

            $currentDirectory .= '/' . $segment;

            if (is_link($currentDirectory)) {
                return false;
            }
        }

        if (is_dir($directory)) {
            return is_writable($directory);
        }

        if (function_exists('wp_mkdir_p')) {
            return wp_mkdir_p($directory);
        }

        return @mkdir($directory, 0755, true);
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

    /**
     * 递归删除过期缓存文件，并移除清理后为空的子目录。
     *
     * @param string $path       目录路径。
     * @param int    $ttlSeconds 缓存有效期秒数。
     */
    private static function deleteExpiredFiles(string $path, int $ttlSeconds): void
    {
        if (is_link($path)) {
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
                self::deleteExpiredFiles($itemPath, $ttlSeconds);
                self::removeDirectoryIfEmpty($itemPath);
                continue;
            }

            if (is_file($itemPath) && self::isExpiredFile($itemPath, $ttlSeconds)) {
                @unlink($itemPath);
            }
        }

        self::removeDirectoryIfEmpty($path);
    }

    /**
     * 判断缓存文件是否过期。
     *
     * @param string $path       文件路径。
     * @param int    $ttlSeconds 缓存有效期秒数。
     */
    private static function isExpiredFile(string $path, int $ttlSeconds): bool
    {
        $modifiedAt = (int) filemtime($path);

        return $modifiedAt <= 0 || $modifiedAt + $ttlSeconds < time();
    }

    /**
     * 如果目录为空则删除。
     *
     * @param string $path 目录路径。
     */
    private static function removeDirectoryIfEmpty(string $path): void
    {
        if (! is_dir($path) || is_link($path)) {
            return;
        }

        $items = scandir($path);

        if (is_array($items) && count(array_diff($items, ['.', '..'])) === 0) {
            @rmdir($path);
        }
    }

    /**
     * 从指定目录开始向上删除空目录，直到缓存根目录为止。
     *
     * @param string $path     起始目录。
     * @param string $stopPath 缓存根目录。
     */
    private static function removeEmptyParentDirectories(string $path, string $stopPath): void
    {
        if ($path === '' || $stopPath === '') {
            return;
        }

        $path = rtrim($path, '/\\');
        $stopPath = rtrim($stopPath, '/\\');

        while ($path !== '' && $path !== $stopPath && str_starts_with($path, $stopPath)) {
            self::removeDirectoryIfEmpty($path);

            $parent = dirname($path);

            if ($parent === $path) {
                break;
            }

            $path = $parent;
        }
    }

    /**
     * 统计目录内缓存文件数量和大小。
     *
     * @param string $path 目录路径。
     *
     * @return array{files: int, size: int}
     */
    private static function directoryStats(string $path): array
    {
        $files = 0;
        $size = 0;

        if (is_link($path)) {
            return [
                'files' => 0,
                'size' => 0,
            ];
        }

        $items = scandir($path);

        if (! is_array($items)) {
            return [
                'files' => 0,
                'size' => 0,
            ];
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $itemPath = $path . '/' . $item;

            if (is_dir($itemPath) && ! is_link($itemPath)) {
                $childStats = self::directoryStats($itemPath);
                $files += $childStats['files'];
                $size += $childStats['size'];
                continue;
            }

            if (is_file($itemPath)) {
                $files++;
                $size += (int) filesize($itemPath);
            }
        }

        return [
            'files' => $files,
            'size' => $size,
        ];
    }
}
