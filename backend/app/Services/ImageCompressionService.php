<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Layanan kompresi & penyimpanan evidence pengajuan cuti (PDF & Image).
 *
 * Untuk gambar (JPG/PNG/WebP), menerapkan kompresi gaya TinyIMG / TinyPNG:
 * 1. Jika `services.tinify.key` (`TINIFY_API_KEY`) terkonfigurasi, mencoba kompresi via
 *    TinyPNG / TinyIMG REST API terlebih dahulu dan fallback otomatis ke engine lokal bila gagal.
 * 2. Engine lokal (`gd_tinyimg`) melakukan EXIF auto-orient, smart resize sisi terpanjang
 *    maks 1800px agar dokumen/surat tetap tajam & mudah dibaca, progressive JPEG (q=82),
 *    WebP (q=82), serta smart palette quantization pada PNG opaque + zlib level 9.
 *    Jika hasil kompresi lebih besar dari ukuran asli (dan tidak di-resize), file asli dipertahankan.
 */
class ImageCompressionService
{
    private const MAX_LONG_EDGE = 1800;
    private const JPEG_QUALITY = 82;
    private const WEBP_QUALITY = 82;
    private const PNG_COMPRESSION_LEVEL = 9;

    /**
     * Simpan file evidence (PDF atau Image) ke disk `public`.
     *
     * @return array{
     *     path: string,
     *     original_name: string,
     *     mime_type: string,
     *     size: int,
     *     original_size: int,
     *     engine: string
     * }
     */
    public function storeEvidence(UploadedFile $file, string $directory = 'cuti-evidence'): array
    {
        $originalName = $file->getClientOriginalName() ?: 'evidence';
        $originalExt = strtolower($file->getClientOriginalExtension() ?: pathinfo($originalName, PATHINFO_EXTENSION));
        $mimeType = strtolower((string)($file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream'));

        $rawBytes = file_get_contents($file->getRealPath());
        if ($rawBytes === false) {
            throw new \RuntimeException('Gagal membaca file evidence yang diunggah.');
        }

        $originalSize = strlen($rawBytes);
        $cleanDir = trim($directory, '/');

        // PDF disimpan utuh tanpa mengubah struktur halaman/teks dokumen
        if ($mimeType === 'application/pdf' || $originalExt === 'pdf') {
            $storedPath = $cleanDir . '/' . Str::uuid()->toString() . '.pdf';
            Storage::disk('public')->put($storedPath, $rawBytes);

            return [
                'path'          => $storedPath,
                'original_name' => $originalName,
                'mime_type'     => 'application/pdf',
                'size'          => $originalSize,
                'original_size' => $originalSize,
                'engine'        => 'pdf_raw',
            ];
        }

        $compressed = $this->compressImageBytes($rawBytes, $mimeType, $originalExt);
        $storedExt = $compressed['ext'];
        $storedPath = $cleanDir . '/' . Str::uuid()->toString() . '.' . $storedExt;
        Storage::disk('public')->put($storedPath, $compressed['bytes']);

        return [
            'path'          => $storedPath,
            'original_name' => $originalName,
            'mime_type'     => $compressed['mime'],
            'size'          => strlen($compressed['bytes']),
            'original_size' => $originalSize,
            'engine'        => $compressed['engine'],
        ];
    }

    /**
     * Kompres buffer gambar dengan TinyIMG strategy (Tinify API opsional + GD Perceptual fallback).
     *
     * @return array{bytes: string, mime: string, ext: string, engine: string}
     */
    public function compressImageBytes(string $rawBytes, string $mimeType, string $fallbackExt = 'jpg'): array
    {
        $normalized = $this->normalizeImageFormat($mimeType, $fallbackExt);

        $tinifyKey = trim((string)config('services.tinify.key', ''));
        if ($tinifyKey !== '') {
            $tinified = $this->compressViaTinifyApi($rawBytes, $normalized['mime'], $normalized['ext'], $tinifyKey);
            if ($tinified !== null) {
                return $tinified;
            }
        }

        return $this->compressViaGdTinyImg($rawBytes, $normalized['mime'], $normalized['ext']);
    }

    /**
     * Panggil TinyPNG / TinyIMG REST API (`https://api.tinify.com/shrink`).
     *
     * @return array{bytes: string, mime: string, ext: string, engine: string}|null
     */
    private function compressViaTinifyApi(string $rawBytes, string $mimeType, string $ext, string $apiKey): ?array
    {
        try {
            $shrinkRes = Http::withBasicAuth('api', $apiKey)
                ->timeout(20)
                ->withBody($rawBytes, $mimeType)
                ->post('https://api.tinify.com/shrink');

            if (!$shrinkRes->successful()) {
                return null;
            }

            $outputUrl = data_get($shrinkRes->json(), 'output.url');
            if (!$outputUrl) {
                return null;
            }

            $downloadRes = Http::withBasicAuth('api', $apiKey)
                ->timeout(20)
                ->get($outputUrl);

            if (!$downloadRes->successful()) {
                return null;
            }

            $compressedBytes = $downloadRes->body();
            if ($compressedBytes === '' || strlen($compressedBytes) > strlen($rawBytes)) {
                return null;
            }

            $outMime = strtolower((string)(data_get($shrinkRes->json(), 'output.type') ?: $mimeType));
            $fmt = $this->normalizeImageFormat($outMime, $ext);

            return [
                'bytes'  => $compressedBytes,
                'mime'   => $fmt['mime'],
                'ext'    => $fmt['ext'],
                'engine' => 'tinify',
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Engine kompresi gambar lokal bergaya TinyIMG berbasis PHP GD:
     * - Menjaga detail teks/dokumen tetap tajam (max 1800px long edge, progressive JPEG/WebP q=82, PNG 256-color quantization).
     * - Auto-orient EXIF pada foto kamera ponsel.
     *
     * @return array{bytes: string, mime: string, ext: string, engine: string}
     */
    private function compressViaGdTinyImg(string $rawBytes, string $mimeType, string $ext): array
    {
        if (!extension_loaded('gd') || !function_exists('imagecreatefromstring')) {
            return [
                'bytes'  => $rawBytes,
                'mime'   => $mimeType,
                'ext'    => $ext,
                'engine' => 'raw',
            ];
        }

        $src = @imagecreatefromstring($rawBytes);
        if (!$src) {
            return [
                'bytes'  => $rawBytes,
                'mime'   => $mimeType,
                'ext'    => $ext,
                'engine' => 'raw',
            ];
        }

        $wasResized = false;
        $dst = null;

        try {
            if ($ext === 'jpg') {
                $oriented = $this->applyJpegExifOrientation($src, $rawBytes);
                if ($oriented !== $src) {
                    imagedestroy($src);
                    $src = $oriented;
                }
            }

            $srcW = imagesx($src);
            $srcH = imagesy($src);
            if ($srcW <= 0 || $srcH <= 0) {
                return [
                    'bytes'  => $rawBytes,
                    'mime'   => $mimeType,
                    'ext'    => $ext,
                    'engine' => 'raw',
                ];
            }

            $longEdge = max($srcW, $srcH);
            if ($longEdge > self::MAX_LONG_EDGE) {
                $ratio = self::MAX_LONG_EDGE / $longEdge;
                $dstW = max(1, (int)round($srcW * $ratio));
                $dstH = max(1, (int)round($srcH * $ratio));
                $dst = imagecreatetruecolor($dstW, $dstH);
                if (in_array($ext, ['png', 'webp'], true)) {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
                    imagefilledrectangle($dst, 0, 0, $dstW, $dstH, $transparent);
                }
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
                $wasResized = true;
            } else {
                $dst = $src;
            }

            $encoded = $this->encodeGdImage($dst, $ext);
            if ($encoded === null) {
                return [
                    'bytes'  => $rawBytes,
                    'mime'   => $mimeType,
                    'ext'    => $ext,
                    'engine' => 'raw',
                ];
            }

            // Bila tidak di-resize dan hasil encode justru lebih besar dari asli, pertahankan buffer asli
            if (!$wasResized && strlen($encoded['bytes']) >= strlen($rawBytes)) {
                return [
                    'bytes'  => $rawBytes,
                    'mime'   => $mimeType,
                    'ext'    => $ext,
                    'engine' => 'gd_tinyimg',
                ];
            }

            return [
                'bytes'  => $encoded['bytes'],
                'mime'   => $encoded['mime'],
                'ext'    => $encoded['ext'],
                'engine' => 'gd_tinyimg',
            ];
        } finally {
            if ($dst && $dst !== $src) {
                imagedestroy($dst);
            }
            if ($src) {
                imagedestroy($src);
            }
        }
    }

    /**
     * Encode resource GD ke JPEG/PNG/WebP dengan strategi kompresi tinggi namun jernih.
     *
     * @return array{bytes: string, mime: string, ext: string}|null
     */
    private function encodeGdImage($image, string $ext): ?array
    {
        if ($ext === 'webp' && function_exists('imagewebp')) {
            imagealphablending($image, true);
            imagesavealpha($image, true);
            ob_start();
            $ok = imagewebp($image, null, self::WEBP_QUALITY);
            $bytes = ob_get_clean();
            if ($ok && is_string($bytes) && $bytes !== '') {
                return ['bytes' => $bytes, 'mime' => 'image/webp', 'ext' => 'webp'];
            }
        }

        if ($ext === 'png') {
            $candidates = [];

            // Kandidat 1: Quantized palette 256 warna ala TinyIMG/TinyPNG bila gambar tidak memiliki semi-transparansi alpha
            if (function_exists('imagetruecolortopalette') && !$this->hasTranslucentAlpha($image)) {
                $w = imagesx($image);
                $h = imagesy($image);
                $qCopy = imagecreatetruecolor($w, $h);
                imagealphablending($qCopy, false);
                imagesavealpha($qCopy, true);
                imagecopy($qCopy, $image, 0, 0, 0, 0, $w, $h);
                @imagetruecolortopalette($qCopy, false, 256);
                ob_start();
                $qOk = imagepng($qCopy, null, self::PNG_COMPRESSION_LEVEL);
                $qBytes = ob_get_clean();
                imagedestroy($qCopy);
                if ($qOk && is_string($qBytes) && $qBytes !== '') {
                    $candidates[] = $qBytes;
                }
            }

            // Kandidat 2: Truecolor PNG zlib compression level 9
            imagealphablending($image, false);
            imagesavealpha($image, true);
            ob_start();
            $ok = imagepng($image, null, self::PNG_COMPRESSION_LEVEL);
            $rawPngBytes = ob_get_clean();
            if ($ok && is_string($rawPngBytes) && $rawPngBytes !== '') {
                $candidates[] = $rawPngBytes;
            }

            if (!empty($candidates)) {
                usort($candidates, fn (string $a, string $b) => strlen($a) <=> strlen($b));
                return ['bytes' => $candidates[0], 'mime' => 'image/png', 'ext' => 'png'];
            }
        }

        // Default / JPG: progressive JPEG q=82
        imageinterlace($image, 1);
        ob_start();
        $ok = imagejpeg($image, null, self::JPEG_QUALITY);
        $bytes = ob_get_clean();
        if ($ok && is_string($bytes) && $bytes !== '') {
            return ['bytes' => $bytes, 'mime' => 'image/jpeg', 'ext' => 'jpg'];
        }

        return null;
    }

    private function hasTranslucentAlpha($image): bool
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $stepX = max(1, (int)floor($w / 40));
        $stepY = max(1, (int)floor($h / 40));

        for ($y = 0; $y < $h; $y += $stepY) {
            for ($x = 0; $x < $w; $x += $stepX) {
                $rgba = imagecolorat($image, $x, $y);
                $alpha = ($rgba & 0x7F000000) >> 24;
                if ($alpha > 0) {
                    return true;
                }
            }
        }
        return false;
    }

    private function applyJpegExifOrientation($image, string $rawBytes)
    {
        if (!function_exists('exif_read_data') || !function_exists('imagerotate')) {
            return $image;
        }

        $stream = @fopen('php://memory', 'r+');
        if (!$stream) {
            return $image;
        }

        fwrite($stream, $rawBytes);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        $orientation = (int)($exif['Orientation'] ?? 1);
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = @imagerotate($image, $angle, 0);
        return $rotated ?: $image;
    }

    /**
     * @return array{mime: string, ext: string}
     */
    private function normalizeImageFormat(string $mimeType, string $fallbackExt): array
    {
        $mime = strtolower(trim($mimeType));
        $ext = strtolower(trim($fallbackExt));

        if ($mime === 'image/png' || $ext === 'png') {
            return ['mime' => 'image/png', 'ext' => 'png'];
        }
        if ($mime === 'image/webp' || $ext === 'webp') {
            return ['mime' => 'image/webp', 'ext' => 'webp'];
        }

        return ['mime' => 'image/jpeg', 'ext' => 'jpg'];
    }
}
