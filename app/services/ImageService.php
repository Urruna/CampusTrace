<?php

declare(strict_types=1);

final class ImageProblem extends RuntimeException
{
}

final class ImageService
{
    private $db;
    private $storageDir;
    private $moveFile;
    private $isUploadedFile;
    private $limits;

    public function __construct(
        mysqli $db,
        string $storageDir,
        ?callable $moveFile = null,
        ?callable $isUploadedFile = null,
        ?array $limits = null
    ) {
        $this->db = $db;
        $this->storageDir = rtrim($storageDir, '/\\');
        // Hardened moves a generated public file, not the original upload.
        $this->moveFile = $moveFile ?: 'rename';
        $this->isUploadedFile = $isUploadedFile ?: 'is_uploaded_file';
        $this->limits = array_merge([
            'max_bytes' => 2097152,
            'max_dimension' => 5000,
            'max_pixels' => 12000000,
            'max_files' => 10,
            'jpeg_quality' => 88,
        ], $limits ?: []);
    }

    public function normalizeUploadFiles(array $input): array
    {
        if (!isset($input['name'])) {
            return [];
        }

        if (!is_array($input['name'])) {
            return [$input];
        }

        $files = [];
        foreach (array_keys($input['name']) as $index) {
            $files[] = [
                'name' => $input['name'][$index] ?? '',
                'type' => $input['type'][$index] ?? '',
                'tmp_name' => $input['tmp_name'][$index] ?? '',
                'error' => $input['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                'size' => $input['size'][$index] ?? 0,
            ];
        }

        return $files;
    }

    public function uploadBatchForPost(int $postId, array $files, int $actorId): array
    {
        if (!$files) {
            throw new ImageProblem('请选择至少一张图片。', 400);
        }
        if (count($files) > (int) $this->limits['max_files']) {
            throw new ImageProblem(
                '一次最多上传 ' . (int) $this->limits['max_files'] . ' 张图片。',
                400
            );
        }

        $post = $this->findPost($postId);
        if ($post === null) {
            throw new ImageProblem('帖子不存在。', 404);
        }
        if ((int) $post['owner_id'] !== $actorId) {
            throw new ImageProblem('只有帖子发布者可以上传图片。', 403);
        }
        if (!is_dir($this->storageDir)) {
            throw new ImageProblem('图片存储目录不可用。', 500);
        }

        $successes = [];
        $failures = [];
        foreach ($files as $file) {
            $result = $this->storeOne($postId, $actorId, $file);
            if ($result['ok']) {
                $successes[] = $result['image'];
            } else {
                $failures[] = [
                    'name' => (string) ($file['name'] ?? '未命名文件'),
                    'message' => $result['message'],
                    'code' => $result['code'],
                ];
            }
        }

        $current = $this->findPost($postId);
        return [
            'successes' => $successes,
            'failures' => $failures,
            'cover_id' => $current !== null && $current['current_image_id'] !== null
                ? (int) $current['current_image_id']
                : null,
        ];
    }

    public function uploadForPost(int $postId, array $file, int $actorId): array
    {
        $result = $this->uploadBatchForPost($postId, [$file], $actorId);
        if ($result['successes']) {
            return $result['successes'][0];
        }

        $failure = $result['failures'][0];
        throw new ImageProblem($failure['message'], $failure['code']);
    }

    public function deleteForPost(int $postId, int $imageId, int $actorId): array
    {
        $quarantinePath = null;
        $originalPath = null;
        $this->db->begin_transaction();

        try {
            $post = $this->lockPost($postId);
            if ($post === null) {
                throw new ImageProblem('帖子不存在。', 404);
            }
            if ((int) $post['owner_id'] !== $actorId) {
                throw new ImageProblem('只有帖子发布者可以删除帖子图片。', 403);
            }

            $imageStmt = $this->db->prepare(
                'SELECT id, storage_name
                 FROM post_images
                 WHERE id = ? AND post_id = ?
                 LIMIT 1
                 FOR UPDATE'
            );
            $imageStmt->bind_param('ii', $imageId, $postId);
            $imageStmt->execute();
            $image = $imageStmt->get_result()->fetch_assoc();
            $imageStmt->close();
            if (!$image) {
                throw new ImageProblem('图片不存在或不属于该帖子。', 404);
            }

            $originalPath = $this->pathFor((string) $image['storage_name']);
            if (is_file($originalPath)) {
                $quarantinePath = $this->storageDir . DIRECTORY_SEPARATOR
                    . '.deleting-' . bin2hex(random_bytes(16));
                if (!@rename($originalPath, $quarantinePath)) {
                    throw new ImageProblem('无法安全移除图片文件。', 500);
                }
            }

            $delete = $this->db->prepare(
                'DELETE FROM post_images WHERE id = ? AND post_id = ?'
            );
            $delete->bind_param('ii', $imageId, $postId);
            $delete->execute();
            $delete->close();

            $replacementId = null;
            if ((int) $post['current_image_id'] === $imageId) {
                $replacement = $this->db->prepare(
                    'SELECT id
                     FROM post_images
                     WHERE post_id = ?
                     ORDER BY created_at ASC, id ASC
                     LIMIT 1'
                );
                $replacement->bind_param('i', $postId);
                $replacement->execute();
                $replacementRow = $replacement->get_result()->fetch_assoc();
                $replacement->close();
                $replacementId = $replacementRow ? (int) $replacementRow['id'] : null;

                if ($replacementId === null) {
                    $update = $this->db->prepare(
                        'UPDATE posts SET current_image_id = NULL WHERE id = ?'
                    );
                    $update->bind_param('i', $postId);
                } else {
                    $update = $this->db->prepare(
                        'UPDATE posts SET current_image_id = ? WHERE id = ?'
                    );
                    $update->bind_param('ii', $replacementId, $postId);
                }
                $update->execute();
                $update->close();
            }

            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            if ($quarantinePath !== null && $originalPath !== null
                && is_file($quarantinePath) && !is_file($originalPath)) {
                @rename($quarantinePath, $originalPath);
            }
            throw $error;
        }

        $fileRemoved = true;
        if ($quarantinePath !== null && is_file($quarantinePath)) {
            $fileRemoved = @unlink($quarantinePath);
            if (!$fileRemoved) {
                error_log(
                    'CampusTrace quarantined image cleanup failed: '
                    . basename($quarantinePath)
                );
            }
        }

        return [
            'deleted_image_id' => $imageId,
            'replacement_cover_id' => $replacementId,
            'file_removed' => $fileRemoved,
        ];
    }

    public function findForPublic(int $imageId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT i.id, i.post_id, i.storage_name, i.mime_type
             FROM post_images i
             JOIN posts p ON p.id = i.post_id
             WHERE i.id = ?
               AND p.status IN ("open", "resolved")
             LIMIT 1'
        );
        $stmt->bind_param('i', $imageId);
        $stmt->execute();
        $image = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $image ?: null;
    }

    public function pathFor(string $storageName): string
    {
        return $this->storageDir . DIRECTORY_SEPARATOR . basename($storageName);
    }

    private function storeOne(int $postId, int $actorId, array $file): array
    {
        $sanitizedPath = null;
        try {
            $sanitized = $this->validateAndRewrite($file);
            $sanitizedPath = $sanitized['path'];
            $storageName = bin2hex(random_bytes(16)) . '.' . $sanitized['extension'];
            $targetPath = $this->pathFor($storageName);
        } catch (ImageProblem $error) {
            return [
                'ok' => false,
                'message' => $error->getMessage(),
                'code' => $error->getCode() ?: 400,
            ];
        } catch (Throwable $error) {
            error_log((string) $error);
            return [
                'ok' => false,
                'message' => '图片处理失败，请更换图片后重试。',
                'code' => 500,
            ];
        }

        $finalFileCreated = false;
        $this->db->begin_transaction();
        try {
            $post = $this->lockPost($postId);
            if ($post === null) {
                throw new ImageProblem('帖子不存在。', 404);
            }
            if ((int) $post['owner_id'] !== $actorId) {
                throw new ImageProblem('只有帖子发布者可以上传图片。', 403);
            }

            if (!call_user_func($this->moveFile, $sanitizedPath, $targetPath)) {
                throw new ImageProblem('图片保存失败。', 500);
            }
            $finalFileCreated = true;
            $sanitizedPath = null;

            clearstatcache(true, $targetPath);
            $fileSize = filesize($targetPath);
            $imageInfo = @getimagesize($targetPath);
            if ($fileSize === false || !is_array($imageInfo)
                || (int) $imageInfo[0] !== $sanitized['width']
                || (int) $imageInfo[1] !== $sanitized['height']) {
                throw new ImageProblem('图片保存结果无效。', 500);
            }

            $insert = $this->db->prepare(
                'INSERT INTO post_images
                    (post_id, storage_name, mime_type, file_size, width, height)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $insert->bind_param(
                'issiii',
                $postId,
                $storageName,
                $sanitized['mime_type'],
                $fileSize,
                $sanitized['width'],
                $sanitized['height']
            );
            $insert->execute();
            $imageId = (int) $insert->insert_id;
            $insert->close();

            if ($post['current_image_id'] === null) {
                $update = $this->db->prepare(
                    'UPDATE posts SET current_image_id = ? WHERE id = ?'
                );
                $update->bind_param('ii', $imageId, $postId);
                $update->execute();
                $update->close();
            }

            $this->db->commit();
        } catch (ImageProblem $error) {
            $this->db->rollback();
            $this->cleanupFailedStore($sanitizedPath, $finalFileCreated ? $targetPath : null);
            return [
                'ok' => false,
                'message' => $error->getMessage(),
                'code' => $error->getCode() ?: 400,
            ];
        } catch (Throwable $error) {
            $this->db->rollback();
            $this->cleanupFailedStore($sanitizedPath, $finalFileCreated ? $targetPath : null);
            error_log((string) $error);
            return [
                'ok' => false,
                'message' => '图片保存失败，请稍后重试。',
                'code' => 500,
            ];
        }

        return [
            'ok' => true,
            'image' => [
                'id' => $imageId,
                'post_id' => $postId,
                'storage_name' => $storageName,
                'mime_type' => $sanitized['mime_type'],
                'file_size' => $fileSize,
                'width' => $sanitized['width'],
                'height' => $sanitized['height'],
            ],
        ];
    }

    private function validateAndRewrite(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new ImageProblem('文件上传未完成。', 400);
        }

        $sourcePath = (string) ($file['tmp_name'] ?? '');
        if (!call_user_func($this->isUploadedFile, $sourcePath)) {
            throw new ImageProblem('上传文件无效。', 400);
        }

        clearstatcache(true, $sourcePath);
        $byteSize = filesize($sourcePath);
        if ($byteSize === false || $byteSize <= 0) {
            throw new ImageProblem('图片文件为空。', 400);
        }
        if ($byteSize > (int) $this->limits['max_bytes']) {
            throw new ImageProblem('单张图片不能超过 2 MB。', 400);
        }

        $extension = strtolower(
            pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)
        );
        if (!in_array($extension, ['png', 'jpg', 'jpeg'], true)) {
            throw new ImageProblem('只允许 JPEG 或 PNG 图片。', 400);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($sourcePath);
        $expected = [
            'image/png' => ['extension' => 'png', 'image_type' => IMAGETYPE_PNG],
            'image/jpeg' => ['extension' => 'jpg', 'image_type' => IMAGETYPE_JPEG],
        ];
        if (!is_string($mimeType) || !isset($expected[$mimeType])) {
            throw new ImageProblem('文件内容不是有效的 JPEG 或 PNG。', 400);
        }

        $actual = $expected[$mimeType];
        $extensionMatches = $mimeType === 'image/png'
            ? $extension === 'png'
            : in_array($extension, ['jpg', 'jpeg'], true);
        if (!$extensionMatches) {
            throw new ImageProblem('文件扩展名与真实图片类型不一致。', 400);
        }

        $imageInfo = @getimagesize($sourcePath);
        if (!is_array($imageInfo) || (int) $imageInfo[2] !== $actual['image_type']
            || $imageInfo['mime'] !== $mimeType) {
            throw new ImageProblem('图片文件已损坏或不可解码。', 400);
        }

        $width = (int) $imageInfo[0];
        $height = (int) $imageInfo[1];
        $maxDimension = (int) $this->limits['max_dimension'];
        $maxPixels = (int) $this->limits['max_pixels'];
        if ($width <= 0 || $height <= 0
            || $width > $maxDimension || $height > $maxDimension
            || $width > intdiv($maxPixels, $height)) {
            throw new ImageProblem(
                '图片尺寸超过限制，单边最多 ' . $maxDimension . ' 像素。',
                400
            );
        }

        $image = $mimeType === 'image/png'
            ? @imagecreatefrompng($sourcePath)
            : @imagecreatefromjpeg($sourcePath);
        if (!$image) {
            throw new ImageProblem('图片内容无法通过安全解码。', 400);
        }
        if (imagesx($image) !== $width || imagesy($image) !== $height) {
            imagedestroy($image);
            throw new ImageProblem('图片尺寸信息不一致。', 400);
        }

        $sanitizedPath = $this->storageDir . DIRECTORY_SEPARATOR
            . '.incoming-' . bin2hex(random_bytes(16));
        $written = false;
        try {
            if ($mimeType === 'image/png') {
                imagesavealpha($image, true);
                $written = imagepng($image, $sanitizedPath, 6);
            } else {
                $written = imagejpeg(
                    $image,
                    $sanitizedPath,
                    (int) $this->limits['jpeg_quality']
                );
            }
        } finally {
            imagedestroy($image);
        }

        if (!$written || !is_file($sanitizedPath)) {
            if (is_file($sanitizedPath)) {
                @unlink($sanitizedPath);
            }
            throw new ImageProblem('生成公开图片失败。', 500);
        }

        clearstatcache(true, $sanitizedPath);
        $sanitizedSize = filesize($sanitizedPath);
        $sanitizedInfo = @getimagesize($sanitizedPath);
        $sanitizedMime = (new finfo(FILEINFO_MIME_TYPE))->file($sanitizedPath);
        if ($sanitizedSize === false || !is_array($sanitizedInfo)
            || $sanitizedMime !== $mimeType
            || (int) $sanitizedInfo[0] !== $width
            || (int) $sanitizedInfo[1] !== $height
            || $sanitizedSize > (int) $this->limits['max_bytes']) {
            @unlink($sanitizedPath);
            throw new ImageProblem('生成的公开图片校验失败。', 500);
        }

        return [
            'path' => $sanitizedPath,
            'extension' => $actual['extension'],
            'mime_type' => $mimeType,
            'width' => $width,
            'height' => $height,
            'file_size' => $sanitizedSize,
        ];
    }

    private function findPost(int $postId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, owner_id, current_image_id
             FROM posts
             WHERE id = ?
             LIMIT 1'
        );
        $stmt->bind_param('i', $postId);
        $stmt->execute();
        $post = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $post ?: null;
    }

    private function lockPost(int $postId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, owner_id, current_image_id
             FROM posts
             WHERE id = ?
             LIMIT 1
             FOR UPDATE'
        );
        $stmt->bind_param('i', $postId);
        $stmt->execute();
        $post = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $post ?: null;
    }

    private function cleanupFailedStore(?string $temporaryPath, ?string $finalPath): void
    {
        if ($temporaryPath !== null && is_file($temporaryPath)) {
            @unlink($temporaryPath);
        }
        if ($finalPath !== null && is_file($finalPath)) {
            @unlink($finalPath);
        }
    }
}
