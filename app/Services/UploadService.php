<?php

namespace App\Services;

use App\Support\ApiException;

class UploadService
{
    private const MAX_BYTES = 5 * 1024 * 1024;
    private const EXT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function dir(): string
    {
        return (string) config('wareed.upload_dir');
    }

    public function save(string $dataUrl): array
    {
        if (!preg_match('/^data:image\/(?:jpeg|png|webp);base64,([A-Za-z0-9+\/=\s]+)$/', trim($dataUrl), $match)) {
            throw ApiException::validation('invalid image');
        }
        $buffer = base64_decode(preg_replace('/\s+/', '', $match[1]), true);
        if ($buffer === false || strlen($buffer) === 0 || strlen($buffer) > self::MAX_BYTES) {
            throw ApiException::validation('image too large');
        }
        // Verify the actual bytes, not the declared data-URL type, and take
        // the extension from the real type.
        $info = @getimagesizefromstring($buffer);
        $mime = is_array($info) ? ($info['mime'] ?? null) : null;
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $sniffed = $finfo ? finfo_buffer($finfo, $buffer) : null;
            if ($sniffed !== null && $sniffed !== $mime) {
                throw ApiException::validation('invalid image');
            }
        }
        $ext = $mime !== null ? (self::EXT[$mime] ?? null) : null;
        if (!$ext || (int) ($info[0] ?? 0) < 1 || (int) ($info[1] ?? 0) < 1
            || (int) $info[0] > 8000 || (int) $info[1] > 8000) {
            throw ApiException::validation('invalid image');
        }
        $dir = $this->dir();
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $name = bin2hex(random_bytes(12)) . '.' . $ext;
        file_put_contents($dir . DIRECTORY_SEPARATOR . $name, $buffer);

        return ['url' => '/admin/uploads/' . $name];
    }
}
