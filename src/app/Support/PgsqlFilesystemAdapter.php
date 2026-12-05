<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;

class PgsqlFilesystemAdapter implements FilesystemAdapter
{
    /** @var array<string, array{m: string, s: int, t: int, d: string}|null> */
    private array $memoryCache = [];

    private function cacheKey(string $path): string
    {
        $clean = ltrim(str_replace('\\', '/', trim($path)), '/');
        $key = 'fs:' . $clean;

        return strlen($key) <= 245 ? $key : 'fs:h:' . sha1($clean);
    }

    private function normalizePath(string $path): string
    {
        return ltrim(str_replace('\\', '/', trim($path)), '/');
    }

    public function getUrl(string $path): string
    {
        return url('/media/' . $this->normalizePath($path));
    }

    /**
     * @return array{m: string, s: int, t: int, d: string}|null
     */
    private function fetchEntry(string $path): ?array
    {
        $key = $this->cacheKey($path);
        if (array_key_exists($key, $this->memoryCache)) {
            return $this->memoryCache[$key];
        }

        $row = DB::table('cache')->where('key', $key)->first(['value', 'expiration']);
        if (! $row || ($row->expiration > 0 && $row->expiration < time())) {
            return $this->memoryCache[$key] = null;
        }

        $decoded = json_decode($row->value, true);
        if (! is_array($decoded) || ! isset($decoded['d'])) {
            return $this->memoryCache[$key] = null;
        }

        return $this->memoryCache[$key] = [
            'm' => (string) ($decoded['m'] ?? 'application/octet-stream'),
            's' => (int) ($decoded['s'] ?? 0),
            't' => (int) ($decoded['t'] ?? time()),
            'd' => (string) $decoded['d'],
        ];
    }

    private function detectMimeType(string $path, string $contents): string
    {
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $detected = @finfo_buffer($finfo, $contents);
                @finfo_close($finfo);
                if (is_string($detected) && $detected !== '' && ! in_array($detected, ['application/octet-stream', 'application/x-empty', 'inode/x-empty'], true)) {
                    return $detected;
                }
            }
        }

        if (str_starts_with($contents, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($contents, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if (str_starts_with($contents, 'GIF87a') || str_starts_with($contents, 'GIF89a')) {
            return 'image/gif';
        }
        if (str_starts_with($contents, 'RIFF') && substr($contents, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
            'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function maybeOptimizeImage(string $cleanPath, string $contents, string $mime): array
    {
        if (
            str_starts_with($cleanPath, 'livewire-tmp/') ||
            ! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) ||
            strlen($contents) <= 180 * 1024 ||
            ! function_exists('imagecreatefromstring') ||
            ! function_exists('imagejpeg')
        ) {
            return [$contents, $mime];
        }

        try {
            $src = @imagecreatefromstring($contents);
            if (! $src) {
                return [$contents, $mime];
            }

            $w = imagesx($src);
            $h = imagesy($src);
            $maxDim = 900;

            if ($w > $maxDim || $h > $maxDim) {
                $ratio = min($maxDim / max($w, 1), $maxDim / max($h, 1));
                $nw = max(1, (int) round($w * $ratio));
                $nh = max(1, (int) round($h * $ratio));
            } else {
                $nw = $w;
                $nh = $h;
            }

            $dst = imagecreatetruecolor($nw, $nh);
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefilledrectangle($dst, 0, 0, $nw, $nh, $white);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

            ob_start();
            imagejpeg($dst, null, 82);
            $optimized = ob_get_clean();

            imagedestroy($src);
            imagedestroy($dst);

            if (is_string($optimized) && $optimized !== '' && strlen($optimized) < strlen($contents)) {
                return [$optimized, 'image/jpeg'];
            }
        } catch (\Throwable) {
            // Fall back to original bytes
        }

        return [$contents, $mime];
    }

    public function fileExists(string $path): bool
    {
        return $this->fetchEntry($path) !== null;
    }

    public function directoryExists(string $path): bool
    {
        $prefix = 'fs:' . rtrim($this->normalizePath($path), '/') . '/';

        return DB::table('cache')->where('key', 'like', $prefix . '%')->exists();
    }

    public function write(string $path, string $contents, Config $config): void
    {
        try {
            $cleanPath = $this->normalizePath($path);
            $mime = $this->detectMimeType($cleanPath, $contents);
            [$finalBytes, $finalMime] = $this->maybeOptimizeImage($cleanPath, $contents, $mime);

            $now = time();
            $isTemp = str_starts_with($cleanPath, 'livewire-tmp/');
            $expiration = $isTemp ? ($now + 7200) : 2147483647;

            $entry = [
                'm' => $finalMime,
                's' => strlen($finalBytes),
                't' => $now,
                'd' => base64_encode($finalBytes),
            ];

            $key = $this->cacheKey($cleanPath);
            $payload = json_encode($entry, JSON_UNESCAPED_SLASHES);
            if ($payload === false) {
                throw new \RuntimeException('Failed to encode file payload.');
            }

            DB::table('cache')->upsert(
                [['key' => $key, 'value' => $payload, 'expiration' => $expiration]],
                ['key'],
                ['value', 'expiration']
            );

            $this->memoryCache[$key] = $entry;

            if ($isTemp) {
                DB::table('cache')
                    ->where('key', 'like', 'fs:livewire-tmp/%')
                    ->where('expiration', '<', $now)
                    ->delete();
            }
        } catch (\Throwable $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        if (! is_resource($contents)) {
            throw UnableToWriteFile::atLocation($path, 'Invalid stream resource provided.');
        }

        $bytes = stream_get_contents($contents);
        if ($bytes === false) {
            throw UnableToWriteFile::atLocation($path, 'Failed to read stream contents.');
        }

        $this->write($path, $bytes, $config);
    }

    public function read(string $path): string
    {
        $entry = $this->fetchEntry($path);
        if ($entry === null) {
            throw UnableToReadFile::fromLocation($path, 'File not found in database storage.');
        }

        $bytes = base64_decode($entry['d'], true);
        if ($bytes === false) {
            throw UnableToReadFile::fromLocation($path, 'Corrupted base64 payload.');
        }

        return $bytes;
    }

    public function readStream(string $path)
    {
        $bytes = $this->read($path);
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw UnableToReadFile::fromLocation($path, 'Unable to open temp stream.');
        }

        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    public function delete(string $path): void
    {
        $key = $this->cacheKey($path);
        unset($this->memoryCache[$key]);
        DB::table('cache')->where('key', $key)->delete();
    }

    public function deleteDirectory(string $path): void
    {
        $prefix = 'fs:' . rtrim($this->normalizePath($path), '/') . '/';
        $this->memoryCache = [];
        DB::table('cache')->where('key', 'like', $prefix . '%')->delete();
    }

    public function createDirectory(string $path, Config $config): void
    {
        // Virtual directories require no action.
    }

    public function setVisibility(string $path, string $visibility): void
    {
        // Visibility is handled via public /media route.
    }

    public function visibility(string $path): FileAttributes
    {
        if ($this->fetchEntry($path) === null) {
            throw UnableToRetrieveMetadata::visibility($path, 'File not found.');
        }

        return new FileAttributes($this->normalizePath($path), null, 'public');
    }

    public function mimeType(string $path): FileAttributes
    {
        $entry = $this->fetchEntry($path);
        if ($entry === null) {
            throw UnableToRetrieveMetadata::mimeType($path, 'File not found.');
        }

        return new FileAttributes($this->normalizePath($path), $entry['s'], 'public', $entry['t'], $entry['m']);
    }

    public function lastModified(string $path): FileAttributes
    {
        $entry = $this->fetchEntry($path);
        if ($entry === null) {
            throw UnableToRetrieveMetadata::lastModified($path, 'File not found.');
        }

        return new FileAttributes($this->normalizePath($path), $entry['s'], 'public', $entry['t'], $entry['m']);
    }

    public function fileSize(string $path): FileAttributes
    {
        $entry = $this->fetchEntry($path);
        if ($entry === null) {
            throw UnableToRetrieveMetadata::fileSize($path, 'File not found.');
        }

        return new FileAttributes($this->normalizePath($path), $entry['s'], 'public', $entry['t'], $entry['m']);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        $cleanDir = trim($this->normalizePath($path), '/');
        $prefix = $cleanDir === '' ? 'fs:' : 'fs:' . $cleanDir . '/';

        $rows = DB::table('cache')
            ->where('key', 'like', $prefix . '%')
            ->where('key', 'not like', 'fs:h:%')
            ->get(['key', 'value', 'expiration']);

        $now = time();
        foreach ($rows as $row) {
            if ($row->expiration > 0 && $row->expiration < $now) {
                continue;
            }
            $relPath = substr($row->key, 3);
            if (! $deep) {
                $afterDir = $cleanDir === '' ? $relPath : substr($relPath, strlen($cleanDir) + 1);
                if (str_contains($afterDir, '/')) {
                    continue;
                }
            }

            $meta = json_decode($row->value, true);
            yield new FileAttributes(
                $relPath,
                isset($meta['s']) ? (int) $meta['s'] : null,
                'public',
                isset($meta['t']) ? (int) $meta['t'] : null,
                isset($meta['m']) ? (string) $meta['m'] : null
            );
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->copy($source, $destination, $config);
            $this->delete($source);
        } catch (\Throwable $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e);
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $bytes = $this->read($source);
            $this->write($destination, $bytes, $config);
        } catch (\Throwable $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        }
    }
}
