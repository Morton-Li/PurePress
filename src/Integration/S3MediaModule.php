<?php
/**
 * 使用 S3 兼容对象存储接管 WordPress 媒体文件。
 *
 * Copyright (C) 2026 Morton Li
 *
 * This file is part of PurePress and is licensed under GPL-3.0-only.
 *
 * @package PurePress
 */

declare(strict_types=1);

namespace PurePress\Integration;

use Aws\S3\S3Client;
use PurePress\Configuration\OptionRepository;
use PurePress\Contracts\ModuleInterface;
use PurePress\Support\HookRegistry;
use Throwable;

final class S3MediaModule implements ModuleInterface
{
    public const string MODULE_ID = 'integration.s3_media';
    private const string REMOTE_META_KEY = '_purepress_s3_media';
    private const string ERROR_META_KEY = '_purepress_s3_media_error';

    /**
     * 本次请求中已上传到远端的本地文件映射。
     *
     * @var array<string, string>
     */
    private array $uploadedFiles = [];

    /**
     * 本次请求中为图片编辑临时拉回的本地文件。
     *
     * @var list<string>
     */
    private array $downloadedEditFiles = [];

    /**
     * 等待 WordPress 元数据最终写入成功后再删除的本地文件。
     *
     * @var array<int,array{metadata: array<string,mixed>, files: list<string>, base_dir: string}>
     */
    private array $pendingLocalCleanup = [];

    /**
     * 缓存后的模块配置。
     *
     * @var array<string, mixed>|null
     */
    private ?array $settings = null;

    /**
     * 缓存后的 S3 客户端。
     */
    private ?S3Client $client = null;

    /**
     * S3 客户端初始化失败原因。
     */
    private string $clientError = '';

    /**
     * 媒体目录路径服务。
     */
    private ?S3MediaPathService $pathService = null;

    /**
     * 获取模块唯一 ID。
     */
    public function id(): string
    {
        return self::MODULE_ID;
    }

    /**
     * 注册 S3 媒体接管相关 Hook。
     *
     * @param HookRegistry $hooks WordPress Hook 注册器。
     */
    public function register(HookRegistry $hooks): void
    {
        $hooks->filter('wp_generate_attachment_metadata', [$this, 'uploadAttachmentFiles'], 20, 3);
        $this->registerManagedAttachmentHooks($hooks);
    }

    /**
     * 注册已接管附件所需的兼容 Hook。
     *
     * 即使管理员关闭新的 S3 上传，历史附件仍只存在于远端；它们的 URL、编辑、
     * 目录移动和删除能力不能随模块开关一起消失。
     *
     * @param HookRegistry $hooks WordPress Hook 注册器。
     */
    public function registerManagedAttachmentHooks(HookRegistry $hooks): void
    {
        $hooks->filter('wp_update_attachment_metadata', [$this, 'syncUpdatedAttachmentMetadata'], 20, 2);
        $hooks->filter('wp_get_attachment_url', [$this, 'remoteAttachmentUrl'], 20, 2);
        $hooks->filter('attachment_link', [$this, 'remoteAttachmentLink'], 20, 2);
        $hooks->filter('image_downsize', [$this, 'remoteImageDownsize'], 20, 3);
        $hooks->filter('wp_calculate_image_srcset', [$this, 'remoteImageSrcset'], 20, 5);
        $hooks->filter('wp_prepare_attachment_for_js', [$this, 'prepareAttachmentForJs'], 20, 3);
        $hooks->filter('load_image_to_edit_path', [$this, 'loadRemoteImageForEdit'], 20, 3);
        $hooks->filter('purepress_move_attachment_to_media_folder', [$this, 'moveAttachmentToMediaFolder'], 20, 3);
        $hooks->action('delete_attachment', [$this, 'deleteRemoteObjects'], 10, 2);
        $hooks->action('shutdown', [$this, 'cleanupDownloadedEditFiles'], 20, 0);
    }

    /**
     * 上传附件原图、缩略图和派生尺寸到远端，并清理本地工作文件。
     *
     * @param mixed $data         附件元数据。
     * @param int   $attachmentId 附件 ID。
     * @param string $context     元数据生成上下文。
     *
     * @return mixed
     */
    public function uploadAttachmentFiles(mixed $data, int $attachmentId, string $context = ''): mixed
    {
        if ($context !== 'create' || ! is_array($data) || ! $this->isConfigured()) {
            return $data;
        }

        $originalData = $data;

        $uploadDir = $this->uploadDir();

        if ([] === $uploadDir) {
            return $data;
        }

        $sourceMainRelativePath = ! empty($data['file']) && is_string($data['file'])
            ? $this->sanitizeRelativePath((string) $data['file'])
            : $this->attachmentRelativePath($attachmentId);
        $targetMainRelativePath = $this->pathService()->targetRelativePathForAttachment($attachmentId, $sourceMainRelativePath);

        $remote = [
            'bucket' => (string) $this->settings()['bucket'],
            'path_prefix' => $this->pathPrefix(),
            'public_base_url' => (string) ($this->settings()['public_base_url'] ?? ''),
            'files' => [],
        ];

        if ($sourceMainRelativePath === '' || $targetMainRelativePath === '') {
            return $data;
        }

        $localFiles = [];
        $mainPath = $this->absolutePath($sourceMainRelativePath, $uploadDir);
        $mainUpload = $this->ensureRemoteFile(
            $mainPath,
            $targetMainRelativePath,
            (string) get_post_mime_type($attachmentId),
            $remote
        );

        if (! $mainUpload['success']) {
            update_post_meta($attachmentId, self::ERROR_META_KEY, $mainUpload['message']);
            return $data;
        }

        $remote['files']['original'] = $mainUpload['key'];
        $localFiles[] = $mainPath;

        if (isset($data['sizes']) && is_array($data['sizes'])) {
            foreach ($data['sizes'] as $sizeName => $sizeData) {
                if (! is_array($sizeData) || empty($sizeData['file']) || ! is_string($sizeData['file'])) {
                    continue;
                }

                $targetSizeFile = $this->targetSiblingFile($sourceMainRelativePath, $targetMainRelativePath, $sizeData['file']);
                $sourceSizeRelativePath = $this->relativeSiblingPath($sourceMainRelativePath, $sizeData['file']);
                $targetSizeRelativePath = $this->relativeSiblingPath($targetMainRelativePath, $targetSizeFile);
                $sizePath = $this->absolutePath($sourceSizeRelativePath, $uploadDir);
                $sizeUpload = $this->ensureRemoteFile(
                    $sizePath,
                    $targetSizeRelativePath,
                    (string) ($sizeData['mime-type'] ?? get_post_mime_type($attachmentId)),
                    $remote
                );

                if (! $sizeUpload['success']) {
                    $this->cleanupFailedOffload($attachmentId, $remote, $sizeUpload['message']);
                    return $originalData;
                }

                $remote['files']['sizes'][(string) $sizeName] = $sizeUpload['key'];
                $data['sizes'][$sizeName]['file'] = $targetSizeFile;
                $localFiles[] = $sizePath;
            }
        }

        if (! empty($data['original_image']) && is_string($data['original_image'])) {
            $targetOriginalFile = $this->targetSiblingFile($sourceMainRelativePath, $targetMainRelativePath, $data['original_image'], '-original');
            $sourceOriginalRelativePath = $this->relativeSiblingPath($sourceMainRelativePath, $data['original_image']);
            $targetOriginalRelativePath = $this->relativeSiblingPath($targetMainRelativePath, $targetOriginalFile);
            $originalPath = $this->absolutePath($sourceOriginalRelativePath, $uploadDir);
            $originalUpload = $this->ensureRemoteFile(
                $originalPath,
                $targetOriginalRelativePath,
                (string) get_post_mime_type($attachmentId),
                $remote
            );

            if (! $originalUpload['success']) {
                $this->cleanupFailedOffload($attachmentId, $remote, $originalUpload['message']);
                return $originalData;
            }

            $remote['files']['original_image'] = $originalUpload['key'];
            $data['original_image'] = $targetOriginalFile;
            $localFiles[] = $originalPath;
        }

        if (! empty($data['filesize']) || ! is_readable($mainPath)) {
            $data['filesize'] = isset($data['filesize']) ? (int) $data['filesize'] : 0;
        } else {
            $data['filesize'] = (int) filesize($mainPath);
        }

        $data['file'] = $targetMainRelativePath;
        $previousAttachedFile = get_post_meta($attachmentId, '_wp_attached_file', true);
        $previousRemote = get_post_meta($attachmentId, self::REMOTE_META_KEY, true);
        $hadRemote = metadata_exists('post', $attachmentId, self::REMOTE_META_KEY);
        $attachedStored = $this->storePostMeta($attachmentId, '_wp_attached_file', $targetMainRelativePath);
        $remoteStored = $attachedStored && $this->storePostMeta($attachmentId, self::REMOTE_META_KEY, $remote);

        if (! $attachedStored || ! $remoteStored) {
            update_post_meta($attachmentId, '_wp_attached_file', $previousAttachedFile);

            if ($hadRemote) {
                update_post_meta($attachmentId, self::REMOTE_META_KEY, $previousRemote);
            } else {
                delete_post_meta($attachmentId, self::REMOTE_META_KEY);
            }

            $this->cleanupFailedOffload($attachmentId, $remote, 'PurePress 无法保存远端媒体状态，本地文件已保留。');
            return $originalData;
        }

        delete_post_meta($attachmentId, self::ERROR_META_KEY);
        $this->scheduleLocalCleanup($attachmentId, $data, $localFiles, (string) $uploadDir['basedir']);

        return $data;
    }

    /**
     * 同步图片编辑、重新生成缩略图等更新后的附件元数据到远端。
     *
     * @param mixed $data         附件元数据。
     * @param int   $attachmentId 附件 ID。
     *
     * @return mixed
     */
    public function syncUpdatedAttachmentMetadata(mixed $data, int $attachmentId): mixed
    {
        $existingRemote = $this->remoteMetadata($attachmentId);

        if (! is_array($data) || $existingRemote === [] || ! $this->hasClientConfiguration()) {
            return $data;
        }

        $uploadDir = $this->uploadDir();

        if ([] === $uploadDir) {
            return $data;
        }

        $mainRelativePath = ! empty($data['file']) && is_string($data['file'])
            ? $this->sanitizeRelativePath((string) $data['file'])
            : $this->attachmentRelativePath($attachmentId);

        if ($mainRelativePath === '') {
            return $data;
        }

        $existingFiles = $existingRemote['files'];
        $remoteFiles = $existingFiles;
        $previousKeys = isset($remoteFiles['previous']) && is_array($remoteFiles['previous'])
            ? $this->flattenKeys($remoteFiles['previous'])
            : [];
        unset($remoteFiles['previous']);
        $localFiles = [];
        $uploadErrors = [];
        $stateChanged = false;
        $mainPath = $this->absolutePath($mainRelativePath, $uploadDir);

        if (is_readable($mainPath)) {
            $mainUpload = $this->ensureRemoteFile(
                $mainPath,
                $mainRelativePath,
                (string) get_post_mime_type($attachmentId),
                $existingRemote
            );

            if (! $mainUpload['success']) {
                $oldKey = $remoteFiles['original'] ?? '';

                if (is_string($oldKey) && $oldKey !== '') {
                    $previousKeys[] = $oldKey;
                }

                unset($remoteFiles['original']);
                $uploadErrors[] = $mainUpload['message'];
                $stateChanged = true;
            } else {
                $oldKey = $remoteFiles['original'] ?? '';

                if (is_string($oldKey) && $oldKey !== '' && $oldKey !== $mainUpload['key']) {
                    $previousKeys[] = $oldKey;
                }

                $remoteFiles['original'] = $mainUpload['key'];
                $localFiles[] = $mainPath;
                $stateChanged = true;
            }
        }

        if (isset($data['sizes']) && is_array($data['sizes'])) {
            if (! isset($remoteFiles['sizes']) || ! is_array($remoteFiles['sizes'])) {
                $remoteFiles['sizes'] = [];
            }

            foreach ($data['sizes'] as $sizeName => $sizeData) {
                if (! is_array($sizeData) || empty($sizeData['file']) || ! is_string($sizeData['file'])) {
                    continue;
                }

                $sizeRelativePath = $this->relativeSiblingPath($mainRelativePath, $sizeData['file']);
                $sizePath = $this->absolutePath($sizeRelativePath, $uploadDir);

                if (! is_readable($sizePath)) {
                    continue;
                }

                $sizeUpload = $this->ensureRemoteFile(
                    $sizePath,
                    $sizeRelativePath,
                    (string) ($sizeData['mime-type'] ?? get_post_mime_type($attachmentId)),
                    $existingRemote
                );

                if (! $sizeUpload['success']) {
                    $oldKey = $remoteFiles['sizes'][(string) $sizeName] ?? '';

                    if (is_string($oldKey) && $oldKey !== '') {
                        $previousKeys[] = $oldKey;
                    }

                    unset($remoteFiles['sizes'][(string) $sizeName]);
                    $uploadErrors[] = $sizeUpload['message'];
                    $stateChanged = true;
                    continue;
                }

                $oldKey = $remoteFiles['sizes'][(string) $sizeName] ?? '';

                if (is_string($oldKey) && $oldKey !== '' && $oldKey !== $sizeUpload['key']) {
                    $previousKeys[] = $oldKey;
                }

                $remoteFiles['sizes'][(string) $sizeName] = $sizeUpload['key'];
                $localFiles[] = $sizePath;
                $stateChanged = true;
            }
        }

        if (! empty($data['original_image']) && is_string($data['original_image'])) {
            $originalRelativePath = $this->relativeSiblingPath($mainRelativePath, $data['original_image']);
            $originalPath = $this->absolutePath($originalRelativePath, $uploadDir);

            if (is_readable($originalPath)) {
                $originalUpload = $this->ensureRemoteFile(
                    $originalPath,
                    $originalRelativePath,
                    (string) get_post_mime_type($attachmentId),
                    $existingRemote
                );

                if (! $originalUpload['success']) {
                    $oldKey = $remoteFiles['original_image'] ?? '';

                    if (is_string($oldKey) && $oldKey !== '') {
                        $previousKeys[] = $oldKey;
                    }

                    unset($remoteFiles['original_image']);
                    $uploadErrors[] = $originalUpload['message'];
                    $stateChanged = true;
                } else {
                    $oldKey = $remoteFiles['original_image'] ?? '';

                    if (is_string($oldKey) && $oldKey !== '' && $oldKey !== $originalUpload['key']) {
                        $previousKeys[] = $oldKey;
                    }

                    $remoteFiles['original_image'] = $originalUpload['key'];
                    $localFiles[] = $originalPath;
                    $stateChanged = true;
                }
            }
        }

        if (! $stateChanged) {
            return $data;
        }

        if (isset($remoteFiles['sizes']) && is_array($remoteFiles['sizes']) && $remoteFiles['sizes'] === []) {
            unset($remoteFiles['sizes']);
        }

        $previousKeys = array_values(
            array_unique(
                array_diff($previousKeys, $this->flattenKeys($remoteFiles))
            )
        );

        if ($previousKeys !== []) {
            $remoteFiles['previous'] = $previousKeys;
        }

        $updatedRemote = $existingRemote;
        $updatedRemote['files'] = $remoteFiles;

        if (! $this->storePostMeta($attachmentId, self::REMOTE_META_KEY, $updatedRemote)) {
            update_post_meta($attachmentId, self::ERROR_META_KEY, 'PurePress 无法保存更新后的远端媒体状态，本地工作文件已保留。');
            return $data;
        }

        if ($uploadErrors === []) {
            delete_post_meta($attachmentId, self::ERROR_META_KEY);
        } else {
            update_post_meta(
                $attachmentId,
                self::ERROR_META_KEY,
                implode(' ', array_values(array_unique(array_filter($uploadErrors))))
            );
        }

        $this->scheduleLocalCleanup(
            $attachmentId,
            $data,
            array_merge($localFiles, $this->downloadedEditFiles),
            (string) $uploadDir['basedir']
        );
        $this->downloadedEditFiles = [];

        return $data;
    }

    /**
     * 将附件 URL 替换为远端公开 URL。
     *
     * @param string|false $url          WordPress 原始 URL。
     * @param int          $attachmentId 附件 ID。
     */
    public function remoteAttachmentUrl(string|false $url, int $attachmentId): string|false
    {
        $remote = $this->remoteMetadata($attachmentId);

        if ($remote === []) {
            return $url;
        }

        $originalKey = $remote['files']['original'] ?? '';
        $remoteUrl = is_string($originalKey) ? $this->publicUrlForObjectKey($originalKey, $remote) : '';

        return $remoteUrl !== '' ? $remoteUrl : $url;
    }

    /**
     * 将附件固定链接替换为远端文件公开 URL。
     *
     * WordPress 会为媒体文件创建 attachment post，并通过 get_attachment_link()
     * 输出附件页面固定链接；S3 接管后附件页面不再是实际文件位置。
     *
     * @param string $link         WordPress 原始附件固定链接。
     * @param int    $attachmentId 附件 ID。
     */
    public function remoteAttachmentLink(string $link, int $attachmentId): string
    {
        $remoteUrl = $this->remoteAttachmentUrl($link, $attachmentId);

        if (! is_string($remoteUrl) || $remoteUrl === '') {
            return $link;
        }

        return $remoteUrl;
    }

    /**
     * 将图片尺寸 URL 替换为远端公开 URL。
     *
     * @param mixed        $downsize     现有图片尺寸结果。
     * @param int          $attachmentId 附件 ID。
     * @param string|int[] $size         请求的图片尺寸。
     *
     * @return mixed
     */
    public function remoteImageDownsize(mixed $downsize, int $attachmentId, string|array $size): mixed
    {
        $remote = $this->remoteMetadata($attachmentId);

        if ($downsize || $remote === []) {
            return $downsize;
        }

        $metadata = wp_get_attachment_metadata($attachmentId);

        if (! is_array($metadata) || empty($metadata['file']) || ! is_string($metadata['file'])) {
            return $downsize;
        }

        if (is_string($size) && isset($metadata['sizes'][$size]) && is_array($metadata['sizes'][$size])) {
            $sizeData = $metadata['sizes'][$size];

            if (! empty($sizeData['file']) && is_string($sizeData['file'])) {
                $sizeKey = $remote['files']['sizes'][$size] ?? '';
                $remoteUrl = is_string($sizeKey) ? $this->publicUrlForObjectKey($sizeKey, $remote) : '';

                if ($remoteUrl === '') {
                    $remoteUrl = $this->localUploadUrl(
                        $this->relativeSiblingPath((string) $metadata['file'], $sizeData['file'])
                    );
                }

                if ($remoteUrl !== '') {
                    return [
                        $remoteUrl,
                        (int) ($sizeData['width'] ?? 0),
                        (int) ($sizeData['height'] ?? 0),
                        true,
                    ];
                }
            }
        }

        if (is_array($size) && function_exists('image_get_intermediate_size')) {
            $intermediate = image_get_intermediate_size($attachmentId, $size);

            if (is_array($intermediate) && ! empty($intermediate['file']) && is_string($intermediate['file'])) {
                $sizeName = $this->metadataSizeNameForFile($metadata, $intermediate['file']);
                $sizeKey = $sizeName !== '' ? ($remote['files']['sizes'][$sizeName] ?? '') : '';
                $imageUrl = is_string($sizeKey) ? $this->publicUrlForObjectKey($sizeKey, $remote) : '';

                if ($imageUrl === '') {
                    $imageUrl = $this->localUploadUrl(
                        $this->relativeSiblingPath((string) $metadata['file'], $intermediate['file'])
                    );
                }

                if ($imageUrl !== '') {
                    return [
                        $imageUrl,
                        (int) ($intermediate['width'] ?? 0),
                        (int) ($intermediate['height'] ?? 0),
                        true,
                    ];
                }
            }
        }

        $originalKey = $remote['files']['original'] ?? '';
        $remoteUrl = is_string($originalKey) ? $this->publicUrlForObjectKey($originalKey, $remote) : '';

        if ($remoteUrl === '') {
            return $downsize;
        }

        return [
            $remoteUrl,
            (int) ($metadata['width'] ?? 0),
            (int) ($metadata['height'] ?? 0),
            false,
        ];
    }

    /**
     * 将响应式图片 srcset 中的本地上传目录 URL 替换为远端公开 URL。
     *
     * @param array<int,array<string,mixed>> $sources      srcset 候选资源。
     * @param array<int,int>                 $sizeArray    请求的图片尺寸。
     * @param string                         $imageSrc     主图片 URL。
     * @param array<string,mixed>            $imageMeta    图片元数据。
     * @param int                            $attachmentId 附件 ID。
     *
     * @return array<int,array<string,mixed>>
     */
    public function remoteImageSrcset(array $sources, array $sizeArray, string $imageSrc, array $imageMeta, int $attachmentId): array
    {
        unset($sizeArray, $imageSrc, $imageMeta);

        $remote = $attachmentId > 0 ? $this->remoteMetadata($attachmentId) : [];

        if ($remote === []) {
            return $sources;
        }

        $activeFiles = $remote['files'];
        unset($activeFiles['previous']);
        $activeKeys = $this->flattenKeys($activeFiles);

        foreach ($sources as $width => $source) {
            if (! is_array($source) || empty($source['url']) || ! is_string($source['url'])) {
                continue;
            }

            $relativePath = $this->relativePathFromUploadUrl($source['url']);

            if ($relativePath === '') {
                continue;
            }

            $objectKey = $this->objectKey($relativePath, $remote);

            if (! in_array($objectKey, $activeKeys, true)) {
                continue;
            }

            $remoteUrl = $this->publicUrlForObjectKey($objectKey, $remote);

            if ($remoteUrl === '') {
                continue;
            }

            $source['url'] = $remoteUrl;
            $sources[$width] = $source;
        }

        return $sources;
    }

    /**
     * 为媒体库 JS 数据补充远端状态，并确保主 URL 使用远端地址。
     *
     * @param array<string,mixed> $response   媒体库响应数据。
     * @param object             $attachment 附件对象。
     * @param array<string,mixed>|false $meta 附件元数据。
     *
     * @return array<string,mixed>
     */
    public function prepareAttachmentForJs(array $response, object $attachment, array|false $meta): array
    {
        unset($meta);

        if (! isset($attachment->ID) || ! $this->hasRemoteMeta((int) $attachment->ID)) {
            return $response;
        }

        $remoteUrl = $this->remoteAttachmentUrl((string) ($response['url'] ?? ''), (int) $attachment->ID);

        if (is_string($remoteUrl)) {
            $response['url'] = $remoteUrl;
            $response['link'] = $remoteUrl;
        }

        $response['purepressS3'] = [
            'enabled' => true,
        ];

        return $response;
    }

    /**
     * 图片编辑时将远端文件拉回本地工作目录。
     *
     * @param string|false $filepath     WordPress 当前解析出的本地路径或 URL。
     * @param int          $attachmentId 附件 ID。
     * @param string|int[] $size         请求的图片尺寸。
     */
    public function loadRemoteImageForEdit(string|false $filepath, int $attachmentId, string|array $size): string|false
    {
        $remote = $this->remoteMetadata($attachmentId);

        if ($remote === []) {
            return $filepath;
        }

        $uploadDir = $this->uploadDir();

        if ([] === $uploadDir) {
            return $filepath;
        }

        $relativePath = $this->imageRelativePathForSize($attachmentId, $size);

        if ($relativePath === '') {
            return $filepath;
        }

        $localPath = $this->absolutePath($relativePath, $uploadDir);

        if (is_readable($localPath)) {
            return $localPath;
        }

        if (! function_exists('wp_mkdir_p') || ! wp_mkdir_p(dirname($localPath))) {
            return $filepath;
        }

        $client = $this->client();

        if (null === $client) {
            return $filepath;
        }

        $objectKey = $this->objectKey($relativePath, $remote);
        $activeFiles = $remote['files'];
        unset($activeFiles['previous']);

        if (! in_array($objectKey, $this->flattenKeys($activeFiles), true)) {
            return $filepath;
        }

        try {
            $result = $client->getObject(
                [
                    'Bucket' => $this->storageBucket($remote),
                    'Key' => $objectKey,
                ]
            );
            $written = file_put_contents($localPath, (string) $result['Body']);
        } catch (Throwable $throwable) {
            update_post_meta($attachmentId, self::ERROR_META_KEY, $throwable->getMessage());
            return $filepath;
        }

        if (false === $written) {
            update_post_meta($attachmentId, self::ERROR_META_KEY, 'PurePress 无法写入图片编辑工作文件。');
            return $filepath;
        }

        $this->downloadedEditFiles[] = $localPath;

        return $localPath;
    }

    /**
     * 请求结束时清理图片编辑临时拉回的本地文件。
     */
    public function cleanupDownloadedEditFiles(): void
    {
        foreach ($this->pendingLocalCleanup as $attachmentId => $cleanup) {
            $storedMetadata = get_post_meta($attachmentId, '_wp_attachment_metadata', true);

            if ($storedMetadata === $cleanup['metadata'] && $this->remoteMetadata($attachmentId) !== []) {
                $this->deleteLocalFiles($cleanup['files'], $cleanup['base_dir']);
                continue;
            }

            update_post_meta(
                $attachmentId,
                self::ERROR_META_KEY,
                'PurePress 未确认附件元数据已完整写入，本地媒体文件已保留。'
            );
        }

        $this->pendingLocalCleanup = [];

        if ($this->downloadedEditFiles !== []) {
            $uploadDir = $this->uploadDir();

            if ($uploadDir !== []) {
                $this->deleteLocalFiles($this->downloadedEditFiles, (string) $uploadDir['basedir']);
            }
        }

        $this->downloadedEditFiles = [];
    }

    /**
     * 推迟本地文件删除，直到 shutdown 时确认 WordPress 已保存最终附件元数据。
     *
     * @param int                 $attachmentId 附件 ID。
     * @param array<string,mixed> $metadata     预期附件元数据。
     * @param list<string>        $files        待删除本地文件。
     * @param string              $baseDir      上传目录根路径。
     */
    private function scheduleLocalCleanup(int $attachmentId, array $metadata, array $files, string $baseDir): void
    {
        $existingFiles = $this->pendingLocalCleanup[$attachmentId]['files'] ?? [];
        $this->pendingLocalCleanup[$attachmentId] = [
            'metadata' => $metadata,
            'files' => array_values(array_unique(array_merge($existingFiles, $files))),
            'base_dir' => $baseDir,
        ];
    }

    /**
     * 移动已接管媒体到指定媒体目录，并同步远端对象 Key。
     *
     * @param mixed $result       前一个存储处理器结果。
     * @param int   $attachmentId 附件 ID。
     * @param int   $folderId     目标媒体目录 ID，0 表示移出目录。
     *
     * @return mixed
     */
    public function moveAttachmentToMediaFolder(mixed $result, int $attachmentId, int $folderId): mixed
    {
        $remote = $this->remoteMetadata($attachmentId);

        if (is_wp_error($result) || false === $result || $remote === []) {
            return $result;
        }

        if (! $this->hasClientConfiguration()) {
            return new \WP_Error('purepress_s3_not_configured', 'PurePress S3 兼容对象存储尚未完成配置。');
        }

        $client = $this->client();

        if (null === $client) {
            return new \WP_Error(
                'purepress_s3_client_unavailable',
                $this->clientError !== '' ? $this->clientError : 'PurePress 无法初始化 S3 客户端。'
            );
        }

        $currentRelativePath = $this->attachmentRelativePath($attachmentId);

        if ($currentRelativePath === '') {
            return new \WP_Error('purepress_s3_missing_attachment_path', 'PurePress 无法读取当前媒体文件路径。');
        }

        $targetRelativePath = $folderId > 0
            ? $this->pathService()->targetRelativePathForFolder($folderId, $currentRelativePath, $attachmentId)
            : $this->pathService()->uniqueRelativePath(wp_basename($currentRelativePath), $attachmentId);

        if ($targetRelativePath === '' || $targetRelativePath === $currentRelativePath) {
            return true;
        }

        $remoteFiles = $remote['files'];
        $metadata = wp_get_attachment_metadata($attachmentId);
        $metadata = is_array($metadata) ? $metadata : [];
        $updatedMetadata = $this->metadataForMovedAttachment($metadata, $currentRelativePath, $targetRelativePath);
        $filePairs = $this->remoteFilePairsForMove(
            $currentRelativePath,
            $targetRelativePath,
            $metadata,
            $updatedMetadata,
            $remoteFiles,
            $remote
        );

        if ([] === $filePairs) {
            return new \WP_Error('purepress_s3_missing_remote_files', 'PurePress 无法解析需要移动的远端媒体文件。');
        }

        $bucket = $this->storageBucket($remote);

        $copiedKeys = [];

        foreach ($filePairs as $filePair) {
            $copyError = $this->copyRemoteObject($client, $bucket, $filePair['source_key'], $filePair['target_key']);

            if ($copyError instanceof \WP_Error) {
                $this->deleteRemoteKeys($client, $bucket, $copiedKeys);
                update_post_meta($attachmentId, self::ERROR_META_KEY, $copyError->get_error_message());
                return $copyError;
            }

            if ($filePair['source_key'] !== $filePair['target_key']) {
                $copiedKeys[] = $filePair['target_key'];
            }
        }

        $updatedRemoteFiles = $this->applyMovedRemoteFileKeys($remoteFiles, $filePairs);
        $updatedRemote = $remote;
        $updatedRemote['files'] = $updatedRemoteFiles;
        $attachedStored = $this->storePostMeta($attachmentId, '_wp_attached_file', $targetRelativePath);
        $metadataStored = $attachedStored
            && $this->storePostMeta($attachmentId, '_wp_attachment_metadata', $updatedMetadata);
        $remoteStored = $metadataStored
            && $this->storePostMeta($attachmentId, self::REMOTE_META_KEY, $updatedRemote);

        if (! $attachedStored || ! $metadataStored || ! $remoteStored) {
            $attachedRestored = $this->storePostMeta($attachmentId, '_wp_attached_file', $currentRelativePath);
            $metadataRestored = $this->storePostMeta($attachmentId, '_wp_attachment_metadata', $metadata);
            $remoteRestored = $this->storePostMeta($attachmentId, self::REMOTE_META_KEY, $remote);
            $stateRestored = $attachedRestored && $metadataRestored && $remoteRestored;

            if ($stateRestored) {
                $this->deleteRemoteKeys($client, $bucket, $copiedKeys);
            }

            $stateError = new \WP_Error(
                'purepress_s3_state_persistence_failed',
                $stateRestored
                    ? 'PurePress 无法保存媒体移动状态，远端复制已回滚。'
                    : 'PurePress 无法保存或回滚媒体移动状态；源与目标对象均已保留，请立即检查该附件。'
            );
            update_post_meta($attachmentId, self::ERROR_META_KEY, $stateError->get_error_message());

            return $stateError;
        }

        delete_post_meta($attachmentId, self::ERROR_META_KEY);

        $staleKeys = [];

        foreach ($filePairs as $filePair) {
            if ($filePair['source_key'] !== $filePair['target_key']) {
                $staleKeys[] = $filePair['source_key'];
            }
        }

        $deleteError = $this->deleteRemoteKeys($client, $bucket, $staleKeys);

        if ($deleteError instanceof \WP_Error) {
            update_post_meta($attachmentId, self::ERROR_META_KEY, $deleteError->get_error_message());
        }

        return true;
    }

    /**
     * 删除附件时同步删除远端对象。
     *
     * @param int    $attachmentId 附件 ID。
     * @param object $post         附件文章对象。
     */
    public function deleteRemoteObjects(int $attachmentId, object $post): void
    {
        unset($post);

        $remote = $this->remoteMetadata($attachmentId);

        if ($remote === []) {
            return;
        }

        $keys = $this->flattenKeys($remote['files']);

        $client = $this->client();

        if ([] === $keys || null === $client) {
            return;
        }

        $deleteError = $this->deleteRemoteKeys($client, $this->storageBucket($remote), $keys);

        if ($deleteError instanceof \WP_Error) {
            update_post_meta($attachmentId, self::ERROR_META_KEY, $deleteError->get_error_message());
        }
    }

    /**
     * 判断指定附件是否已经被 PurePress 接管到远端。
     *
     * @param int $attachmentId 附件 ID。
     */
    private function hasRemoteMeta(int $attachmentId): bool
    {
        return $this->remoteMetadata($attachmentId) !== [];
    }

    /**
     * 读取并验证附件的远端存储元数据。
     *
     * @param int $attachmentId 附件 ID。
     *
     * @return array<string,mixed>
     */
    private function remoteMetadata(int $attachmentId): array
    {
        $remote = get_post_meta($attachmentId, self::REMOTE_META_KEY, true);

        if (
            ! is_array($remote)
            || ! isset($remote['files'])
            || ! is_array($remote['files'])
            || $this->flattenKeys($remote['files']) === []
        ) {
            return [];
        }

        return $remote;
    }

    /**
     * 获取媒体目录路径服务。
     */
    private function pathService(): S3MediaPathService
    {
        if (! ($this->pathService instanceof S3MediaPathService)) {
            $this->pathService = new S3MediaPathService();
        }

        return $this->pathService;
    }

    /**
     * 生成远端移动所需的源对象和目标对象映射。
     *
     * @param string              $currentRelativePath 当前主文件相对路径。
     * @param string              $targetRelativePath  目标主文件相对路径。
     * @param array<string,mixed> $sourceMetadata      当前附件元数据。
     * @param array<string,mixed> $targetMetadata      目标附件元数据。
     * @param array<string,mixed> $remoteFiles         远端文件元数据。
     * @param array<string,mixed> $storage             附件远端存储信息。
     *
     * @return list<array{kind: string, name: string, source_key: string, target_key: string}>
     */
    private function remoteFilePairsForMove(
        string $currentRelativePath,
        string $targetRelativePath,
        array $sourceMetadata,
        array $targetMetadata,
        array $remoteFiles,
        array $storage
    ): array
    {
        $mainSourceKey = $this->remoteFileKey($remoteFiles, 'original', '');

        if ($mainSourceKey === '') {
            return [];
        }

        $filePairs = [
            [
                'kind' => 'original',
                'name' => '',
                'source_key' => $mainSourceKey,
                'target_key' => $this->objectKey($targetRelativePath, $storage),
            ],
        ];

        if (isset($sourceMetadata['sizes']) && is_array($sourceMetadata['sizes'])) {
            foreach ($sourceMetadata['sizes'] as $sizeName => $sizeData) {
                if (! is_array($sizeData) || empty($sizeData['file']) || ! is_string($sizeData['file'])) {
                    continue;
                }

                $targetSizeFile = isset($targetMetadata['sizes'][$sizeName]['file']) && is_string($targetMetadata['sizes'][$sizeName]['file'])
                    ? $targetMetadata['sizes'][$sizeName]['file']
                    : $sizeData['file'];
                $sourceKey = $this->remoteFileKey($remoteFiles, 'size', (string) $sizeName);

                if ($sourceKey === '') {
                    return [];
                }

                $filePairs[] = [
                    'kind' => 'size',
                    'name' => (string) $sizeName,
                    'source_key' => $sourceKey,
                    'target_key' => $this->objectKey($this->relativeSiblingPath($targetRelativePath, $targetSizeFile), $storage),
                ];
            }
        }

        if (! empty($sourceMetadata['original_image']) && is_string($sourceMetadata['original_image'])) {
            $targetOriginalFile = ! empty($targetMetadata['original_image']) && is_string($targetMetadata['original_image'])
                ? $targetMetadata['original_image']
                : $sourceMetadata['original_image'];
            $sourceKey = $this->remoteFileKey($remoteFiles, 'original_image', '');

            if ($sourceKey === '') {
                return [];
            }

            $filePairs[] = [
                'kind' => 'original_image',
                'name' => '',
                'source_key' => $sourceKey,
                'target_key' => $this->objectKey($this->relativeSiblingPath($targetRelativePath, $targetOriginalFile), $storage),
            ];
        }

        return array_values(
            array_filter(
                $filePairs,
                static fn (array $filePair): bool => $filePair['source_key'] !== '' && $filePair['target_key'] !== ''
            )
        );
    }

    /**
     * 生成移动后附件元数据。
     *
     * @param array<string,mixed> $metadata            当前附件元数据。
     * @param string              $currentRelativePath 当前主文件相对路径。
     * @param string              $targetRelativePath  目标主文件相对路径。
     *
     * @return array<string,mixed>
     */
    private function metadataForMovedAttachment(array $metadata, string $currentRelativePath, string $targetRelativePath): array
    {
        $metadata['file'] = $targetRelativePath;

        if (isset($metadata['sizes']) && is_array($metadata['sizes'])) {
            foreach ($metadata['sizes'] as $sizeName => $sizeData) {
                if (! is_array($sizeData) || empty($sizeData['file']) || ! is_string($sizeData['file'])) {
                    continue;
                }

                $metadata['sizes'][$sizeName]['file'] = $this->targetSiblingFile($currentRelativePath, $targetRelativePath, $sizeData['file']);
            }
        }

        if (! empty($metadata['original_image']) && is_string($metadata['original_image'])) {
            $metadata['original_image'] = $this->targetSiblingFile($currentRelativePath, $targetRelativePath, $metadata['original_image'], '-original');
        }

        return $metadata;
    }

    /**
     * 根据主文件目标文件名生成派生文件目标文件名。
     *
     * @param string $sourceMainRelativePath 源主文件相对路径。
     * @param string $targetMainRelativePath 目标主文件相对路径。
     * @param string $sourceSiblingFile      源派生文件名。
     * @param string $fallbackSuffix         无法按源主文件前缀替换时使用的后缀。
     */
    private function targetSiblingFile(string $sourceMainRelativePath, string $targetMainRelativePath, string $sourceSiblingFile, string $fallbackSuffix = ''): string
    {
        $sourceFile = wp_basename($sourceSiblingFile);
        $sourceMainBase = pathinfo(wp_basename($sourceMainRelativePath), PATHINFO_FILENAME);
        $targetMainBase = pathinfo(wp_basename($targetMainRelativePath), PATHINFO_FILENAME);

        if ($sourceMainBase === '' || $targetMainBase === '' || $sourceMainBase === $targetMainBase) {
            return $sourceFile;
        }

        if (str_starts_with($sourceFile, $sourceMainBase . '-')) {
            return $targetMainBase . substr($sourceFile, strlen($sourceMainBase));
        }

        if ($fallbackSuffix === '') {
            return $sourceFile;
        }

        $extension = pathinfo($sourceFile, PATHINFO_EXTENSION);

        return $targetMainBase . $fallbackSuffix . ($extension !== '' ? '.' . $extension : '');
    }

    /**
     * 读取已经确认存在的远端文件 Key。
     *
     * @param array<string,mixed> $remoteFiles  远端文件元数据。
     * @param string              $kind         文件类型。
     * @param string              $sizeName     图片尺寸名称。
     */
    private function remoteFileKey(array $remoteFiles, string $kind, string $sizeName): string
    {
        if ($kind === 'size') {
            $key = $remoteFiles['sizes'][$sizeName] ?? '';

            return is_string($key) ? $this->sanitizeRelativePath($key) : '';
        }

        $key = $remoteFiles[$kind] ?? '';

        return is_string($key) ? $this->sanitizeRelativePath($key) : '';
    }

    /**
     * 将移动后的远端 Key 写回远端文件元数据。
     *
     * @param array<string,mixed> $remoteFiles 远端文件元数据。
     * @param list<array{kind: string, name: string, source_key: string, target_key: string}> $filePairs 移动文件映射。
     *
     * @return array<string,mixed>
     */
    private function applyMovedRemoteFileKeys(array $remoteFiles, array $filePairs): array
    {
        foreach ($filePairs as $filePair) {
            if ($filePair['kind'] === 'size') {
                if (! isset($remoteFiles['sizes']) || ! is_array($remoteFiles['sizes'])) {
                    $remoteFiles['sizes'] = [];
                }

                $remoteFiles['sizes'][$filePair['name']] = $filePair['target_key'];
                continue;
            }

            $remoteFiles[$filePair['kind']] = $filePair['target_key'];
        }

        return $remoteFiles;
    }

    /**
     * 复制远端对象。
     *
     * @param S3Client $client    S3 客户端。
     * @param string   $bucket    Bucket 名称。
     * @param string   $sourceKey 源对象 Key。
     * @param string   $targetKey 目标对象 Key。
     */
    private function copyRemoteObject(S3Client $client, string $bucket, string $sourceKey, string $targetKey): ?\WP_Error
    {
        if ($sourceKey === $targetKey) {
            return null;
        }

        try {
            $client->copyObject(
                [
                    'Bucket' => $bucket,
                    'CopySource' => $this->copySource($bucket, $sourceKey),
                    'Key' => $targetKey,
                ]
            );
        } catch (Throwable $throwable) {
            return new \WP_Error('purepress_s3_copy_failed', 'PurePress 移动远端媒体文件失败：' . $throwable->getMessage());
        }

        return null;
    }

    /**
     * 删除远端对象 Key。
     *
     * @param S3Client    $client S3 客户端。
     * @param string      $bucket Bucket 名称。
     * @param list<string> $keys  对象 Key 列表。
     */
    private function deleteRemoteKeys(S3Client $client, string $bucket, array $keys): ?\WP_Error
    {
        $keys = array_values(array_unique(array_filter($keys, static fn (string $key): bool => $key !== '')));

        if ([] === $keys) {
            return null;
        }

        foreach (array_chunk($keys, 1000) as $keyBatch) {
            try {
                $result = $client->deleteObjects(
                    [
                        'Bucket' => $bucket,
                        'Delete' => [
                            'Objects' => array_map(
                                static fn (string $key): array => ['Key' => $key],
                                $keyBatch
                            ),
                            'Quiet' => true,
                        ],
                    ]
                );
                $errors = $result['Errors'] ?? [];

                if (is_array($errors) && $errors !== []) {
                    return new \WP_Error('purepress_s3_delete_failed', 'PurePress 清理旧远端媒体文件时，对象存储返回了部分失败。');
                }
            } catch (Throwable $throwable) {
                return new \WP_Error('purepress_s3_delete_failed', 'PurePress 清理旧远端媒体文件失败：' . $throwable->getMessage());
            }
        }

        return null;
    }

    /**
     * 生成 S3 CopySource 值。
     *
     * @param string $bucket Bucket 名称。
     * @param string $key    对象 Key。
     */
    private function copySource(string $bucket, string $key): string
    {
        return str_replace('%2F', '/', rawurlencode($bucket . '/' . $key));
    }

    /**
     * 确保本地文件已经存在于远端对象存储。
     *
     * @param string $absolutePath 本地绝对路径。
     * @param string $relativePath 相对上传目录的路径。
     * @param string $contentType  文件 MIME 类型。
     * @param array<string,mixed> $storage 远端存储信息。
     *
     * @return array{success: bool, key: string, message: string}
     */
    private function ensureRemoteFile(string $absolutePath, string $relativePath, string $contentType, array $storage = []): array
    {
        $cacheKey = $this->uploadCacheKey($absolutePath, $relativePath, $storage);

        if (isset($this->uploadedFiles[$cacheKey])) {
            return [
                'success' => true,
                'key' => $this->uploadedFiles[$cacheKey],
                'message' => '',
            ];
        }

        return $this->uploadFile($absolutePath, $relativePath, $contentType, $storage);
    }

    /**
     * 上传本地文件到远端对象存储。
     *
     * @param string $absolutePath 本地绝对路径。
     * @param string $relativePath 相对上传目录的路径。
     * @param string $contentType  文件 MIME 类型。
     * @param array<string,mixed> $storage 远端存储信息。
     *
     * @return array{success: bool, key: string, message: string}
     */
    private function uploadFile(string $absolutePath, string $relativePath, string $contentType, array $storage = []): array
    {
        if (! is_readable($absolutePath)) {
            return [
                'success' => false,
                'key' => '',
                'message' => 'PurePress 无法读取待上传的媒体文件。',
            ];
        }

        $client = $this->client();

        if (null === $client) {
            return [
                'success' => false,
                'key' => '',
                'message' => $this->clientError !== '' ? $this->clientError : 'PurePress 无法初始化 S3 客户端。',
            ];
        }

        $key = $this->objectKey($relativePath, $storage);
        $parameters = [
            'Bucket' => $this->storageBucket($storage),
            'Key' => $key,
            'SourceFile' => $absolutePath,
        ];

        if ($contentType !== '') {
            $parameters['ContentType'] = $contentType;
        }

        try {
            $client->putObject($parameters);
        } catch (Throwable $throwable) {
            return [
                'success' => false,
                'key' => '',
                'message' => $throwable->getMessage(),
            ];
        }

        $this->uploadedFiles[$this->uploadCacheKey($absolutePath, $relativePath, $storage)] = $key;

        return [
            'success' => true,
            'key' => $key,
            'message' => '',
        ];
    }

    /**
     * 生成包含本地文件、Bucket 与目标 Key 的请求级上传缓存键。
     *
     * @param string              $absolutePath 本地绝对路径。
     * @param string              $relativePath 目标相对路径。
     * @param array<string,mixed> $storage      远端存储信息。
     */
    private function uploadCacheKey(string $absolutePath, string $relativePath, array $storage): string
    {
        return hash(
            'sha256',
            $this->normalizePath($absolutePath)
                . "\0"
                . $this->storageBucket($storage)
                . "\0"
                . $this->objectKey($relativePath, $storage)
        );
    }

    /**
     * 获取 S3 客户端。
     */
    private function client(): ?S3Client
    {
        if ($this->client instanceof S3Client) {
            return $this->client;
        }

        if (! class_exists(S3Client::class)) {
            $this->clientError = 'PurePress 缺少 Composer 依赖，请使用包含 vendor 目录的安装包。';
            return null;
        }

        if (! $this->hasClientConfiguration()) {
            $this->clientError = 'PurePress S3 兼容对象存储尚未完成配置。';
            return null;
        }

        $settings = $this->settings();
        $configuration = [
            'version' => 'latest',
            'region' => (string) ($settings['region'] ?: 'auto'),
            'credentials' => [
                'key' => (string) $settings['access_key'],
                'secret' => (string) $settings['secret_key'],
            ],
            'use_path_style_endpoint' => (bool) ($settings['path_style'] ?? true),
            'http' => [
                'connect_timeout' => 10,
                'timeout' => 30,
            ],
        ];

        if ((string) ($settings['endpoint'] ?? '') !== '') {
            $configuration['endpoint'] = (string) $settings['endpoint'];
        }

        try {
            $this->client = new S3Client($configuration);
        } catch (Throwable $throwable) {
            $this->clientError = 'PurePress 无法初始化 S3 客户端：' . $throwable->getMessage();
            return null;
        }

        return $this->client;
    }

    /**
     * 判断当前模块是否具备最小可用配置。
     */
    private function isConfigured(): bool
    {
        $settings = $this->settings();

        return (string) ($settings['bucket'] ?? '') !== ''
            && $this->hasClientConfiguration()
            && (string) ($settings['public_base_url'] ?? '') !== '';
    }

    /**
     * 判断是否具备访问历史远端对象所需的凭据。
     */
    private function hasClientConfiguration(): bool
    {
        $settings = $this->settings();

        return (string) ($settings['access_key'] ?? '') !== ''
            && (string) ($settings['secret_key'] ?? '') !== '';
    }

    /**
     * 获取模块配置。
     *
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        if (null === $this->settings) {
            $this->settings = (new OptionRepository())->moduleSettings(self::MODULE_ID);
        }

        return $this->settings;
    }

    /**
     * 获取当前上传目录信息。
     *
     * @return array<string,mixed>
     */
    private function uploadDir(): array
    {
        if (! function_exists('wp_get_upload_dir')) {
            return [];
        }

        $uploadDir = wp_get_upload_dir();

        return is_array($uploadDir) ? $uploadDir : [];
    }

    /**
     * 根据附件 ID 获取上传目录相对路径。
     *
     * @param int $attachmentId 附件 ID。
     */
    private function attachmentRelativePath(int $attachmentId): string
    {
        $file = get_post_meta($attachmentId, '_wp_attached_file', true);

        return is_string($file) ? $this->sanitizeRelativePath($file) : '';
    }

    /**
     * 根据附件和尺寸获取上传目录相对路径。
     *
     * @param int          $attachmentId 附件 ID。
     * @param string|int[] $size         请求的图片尺寸。
     */
    private function imageRelativePathForSize(int $attachmentId, string|array $size): string
    {
        $mainRelativePath = $this->attachmentRelativePath($attachmentId);

        if ($mainRelativePath === '') {
            return '';
        }

        if (! is_string($size) || $size === 'full') {
            return $mainRelativePath;
        }

        $metadata = wp_get_attachment_metadata($attachmentId);

        if (
            is_array($metadata)
            && isset($metadata['sizes'][$size])
            && is_array($metadata['sizes'][$size])
            && ! empty($metadata['sizes'][$size]['file'])
            && is_string($metadata['sizes'][$size]['file'])
        ) {
            return $this->relativeSiblingPath($mainRelativePath, $metadata['sizes'][$size]['file']);
        }

        return $mainRelativePath;
    }

    /**
     * 根据相对上传目录路径生成本地绝对路径。
     *
     * @param string              $relativePath 相对上传目录路径。
     * @param array<string,mixed> $uploadDir    上传目录信息。
     */
    private function absolutePath(string $relativePath, array $uploadDir): string
    {
        return rtrim($this->normalizePath((string) $uploadDir['basedir']), '/') . '/' . $this->sanitizeRelativePath($relativePath);
    }

    /**
     * 根据主文件相对路径和同级文件名生成派生文件相对路径。
     *
     * @param string $mainRelativePath 主文件相对路径。
     * @param string $siblingFile      同级派生文件名。
     */
    private function relativeSiblingPath(string $mainRelativePath, string $siblingFile): string
    {
        $directory = trim(dirname($this->sanitizeRelativePath($mainRelativePath)), '.');
        $siblingFile = wp_basename($siblingFile);

        return $this->sanitizeRelativePath(($directory !== '' ? $directory . '/' : '') . $siblingFile);
    }

    /**
     * 从上传目录 URL 中还原相对路径。
     *
     * @param string $url 上传目录下的文件 URL。
     */
    private function relativePathFromUploadUrl(string $url): string
    {
        $uploadDir = $this->uploadDir();

        if ([] === $uploadDir || empty($uploadDir['baseurl'])) {
            return '';
        }

        $urlPath = parse_url($url, PHP_URL_PATH);
        $basePath = parse_url((string) $uploadDir['baseurl'], PHP_URL_PATH);

        if (! is_string($urlPath) || ! is_string($basePath)) {
            return '';
        }

        $urlPath = '/' . ltrim($urlPath, '/');
        $basePath = rtrim('/' . ltrim($basePath, '/'), '/');

        if (! str_starts_with($urlPath, $basePath . '/')) {
            return '';
        }

        return $this->sanitizeRelativePath(substr($urlPath, strlen($basePath) + 1));
    }

    /**
     * 根据附件元数据中的文件名查找尺寸名称。
     *
     * @param array<string,mixed> $metadata 附件元数据。
     * @param string              $filename 派生文件名。
     */
    private function metadataSizeNameForFile(array $metadata, string $filename): string
    {
        $sizes = isset($metadata['sizes']) && is_array($metadata['sizes']) ? $metadata['sizes'] : [];

        foreach ($sizes as $sizeName => $sizeData) {
            if (is_array($sizeData) && isset($sizeData['file']) && $sizeData['file'] === $filename) {
                return (string) $sizeName;
            }
        }

        return '';
    }

    /**
     * 生成仍保留在本地上传目录中的文件 URL。
     *
     * @param string $relativePath 相对上传目录路径。
     */
    private function localUploadUrl(string $relativePath): string
    {
        $uploadDir = $this->uploadDir();
        $baseUrl = isset($uploadDir['baseurl']) && is_scalar($uploadDir['baseurl'])
            ? rtrim((string) $uploadDir['baseurl'], '/')
            : '';
        $relativePath = $this->sanitizeRelativePath($relativePath);

        return $baseUrl !== '' && $relativePath !== '' ? $baseUrl . '/' . $relativePath : '';
    }

    /**
     * 生成远端对象 Key。
     *
     * @param string $relativePath 相对上传目录路径。
     */
    private function objectKey(string $relativePath, array $storage = []): string
    {
        $prefix = $this->pathPrefix($storage);
        $relativePath = $this->sanitizeRelativePath($relativePath);

        return $prefix !== '' ? $prefix . '/' . $relativePath : $relativePath;
    }

    /**
     * 根据已保存的对象 Key 生成公开 URL。
     *
     * @param string              $objectKey 对象 Key。
     * @param array<string,mixed> $storage   远端存储元数据。
     */
    private function publicUrlForObjectKey(string $objectKey, array $storage = []): string
    {
        $baseUrl = $this->publicBaseUrl($storage);
        $objectKey = $this->sanitizeRelativePath($objectKey);

        if ($baseUrl === '' || $objectKey === '') {
            return '';
        }

        return $baseUrl . '/' . $objectKey;
    }

    /**
     * 获取远端对象和公开 URL 共用的路径前缀。
     */
    private function pathPrefix(array $storage = []): string
    {
        if (array_key_exists('path_prefix', $storage) && is_scalar($storage['path_prefix'])) {
            return $this->sanitizeRelativePath((string) $storage['path_prefix']);
        }

        if (array_key_exists('object_prefix', $storage) && is_scalar($storage['object_prefix'])) {
            return $this->sanitizeRelativePath((string) $storage['object_prefix']);
        }

        $settings = $this->settings();

        if (isset($settings['path_prefix']) && is_scalar($settings['path_prefix'])) {
            return $this->sanitizeRelativePath((string) $settings['path_prefix']);
        }

        if (isset($settings['object_prefix']) && is_scalar($settings['object_prefix'])) {
            return $this->sanitizeRelativePath((string) $settings['object_prefix']);
        }

        return '';
    }

    /**
     * 获取附件实际所在 Bucket；历史附件优先使用写入时保存的值。
     *
     * @param array<string,mixed> $storage 远端存储元数据。
     */
    private function storageBucket(array $storage = []): string
    {
        if (isset($storage['bucket']) && is_scalar($storage['bucket']) && trim((string) $storage['bucket']) !== '') {
            return trim((string) $storage['bucket']);
        }

        return trim((string) ($this->settings()['bucket'] ?? ''));
    }

    /**
     * 获取附件写入时使用的公开地址。
     *
     * @param array<string,mixed> $storage 远端存储元数据。
     */
    private function publicBaseUrl(array $storage = []): string
    {
        if (
            isset($storage['public_base_url'])
            && is_scalar($storage['public_base_url'])
            && trim((string) $storage['public_base_url']) !== ''
        ) {
            return rtrim(trim((string) $storage['public_base_url']), '/');
        }

        return rtrim(trim((string) ($this->settings()['public_base_url'] ?? '')), '/');
    }

    /**
     * 保存文章元数据并确认数据库中的最终值。
     *
     * `update_post_meta()` 在“值未变化”时也会返回 false，因此通过回读判断，避免
     * 把正常幂等写入误判为故障。
     *
     * @param int    $postId 文章 ID。
     * @param string $key    元数据键。
     * @param mixed  $value  待保存值。
     */
    private function storePostMeta(int $postId, string $key, mixed $value): bool
    {
        update_post_meta($postId, $key, $value);

        return get_post_meta($postId, $key, true) === $value;
    }

    /**
     * 清理一次未完成接管产生的远端对象并记录失败原因。
     *
     * @param int                 $attachmentId 附件 ID。
     * @param array<string,mixed> $remote       本次远端状态。
     * @param string              $message      原始失败原因。
     */
    private function cleanupFailedOffload(int $attachmentId, array $remote, string $message): void
    {
        $keys = isset($remote['files']) && is_array($remote['files'])
            ? $this->flattenKeys($remote['files'])
            : [];
        $client = $this->client();

        if ($client instanceof S3Client && $keys !== []) {
            $deleteError = $this->deleteRemoteKeys($client, $this->storageBucket($remote), $keys);

            if ($deleteError instanceof \WP_Error) {
                $message .= ' ' . $deleteError->get_error_message();
            }
        }

        if ($keys !== []) {
            foreach ($this->uploadedFiles as $localPath => $uploadedKey) {
                if (in_array($uploadedKey, $keys, true)) {
                    unset($this->uploadedFiles[$localPath]);
                }
            }
        }

        update_post_meta($attachmentId, self::ERROR_META_KEY, $message);
    }

    /**
     * 清理本地工作文件。
     *
     * @param list<string> $files   本地文件列表。
     * @param string       $baseDir 上传目录根路径。
     */
    private function deleteLocalFiles(array $files, string $baseDir): void
    {
        $baseDir = rtrim($this->normalizePath($baseDir), '/');

        if ($baseDir === '' || ! is_dir($baseDir)) {
            return;
        }

        $directories = [];

        foreach (array_values(array_unique($files)) as $file) {
            $file = $this->normalizePath($file);

            if (! str_starts_with($file, $baseDir . '/') || ! is_file($file)) {
                continue;
            }

            $directories[] = dirname($file);

            if (function_exists('wp_delete_file')) {
                wp_delete_file($file);
            } else {
                @unlink($file);
            }
        }

        $this->deleteEmptyLocalDirectories($directories, $baseDir);
    }

    /**
     * 清理上传目录下已经为空的工作目录。
     *
     * @param list<string> $directories 本地目录列表。
     * @param string       $baseDir     上传目录根路径。
     */
    private function deleteEmptyLocalDirectories(array $directories, string $baseDir): void
    {
        $baseDir = rtrim($this->normalizePath($baseDir), '/');
        $directories = array_values(array_unique(array_map([$this, 'normalizePath'], $directories)));
        usort(
            $directories,
            static fn (string $left, string $right): int => strlen($right) <=> strlen($left)
        );

        foreach ($directories as $directory) {
            $directory = rtrim($directory, '/');

            while (
                $directory !== ''
                && $directory !== $baseDir
                && str_starts_with($directory, $baseDir . '/')
                && is_dir($directory)
                && $this->isDirectoryEmpty($directory)
            ) {
                @rmdir($directory);
                $directory = dirname($directory);
            }
        }
    }

    /**
     * 判断本地目录是否为空。
     *
     * @param string $directory 本地目录路径。
     */
    private function isDirectoryEmpty(string $directory): bool
    {
        $items = scandir($directory);

        if (! is_array($items)) {
            return false;
        }

        return count(array_diff($items, ['.', '..'])) === 0;
    }

    /**
     * 展平远端对象 Key 列表。
     *
     * @param array<string,mixed> $files 远端文件元数据。
     *
     * @return list<string>
     */
    private function flattenKeys(array $files): array
    {
        $keys = [];

        foreach ($files as $value) {
            if (is_string($value) && $value !== '') {
                $keys[] = $value;
                continue;
            }

            if (is_array($value)) {
                $keys = array_merge($keys, $this->flattenKeys($value));
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * 清洗上传目录相对路径。
     *
     * @param string $path 原始路径。
     */
    private function sanitizeRelativePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $path = preg_replace('#/+#', '/', $path);
        $path = trim((string) $path, '/');

        return str_replace(["\0", '..'], '', $path);
    }

    /**
     * 标准化本地路径分隔符。
     *
     * @param string $path 本地路径。
     */
    private function normalizePath(string $path): string
    {
        return function_exists('wp_normalize_path') ? wp_normalize_path($path) : str_replace('\\', '/', $path);
    }
}
