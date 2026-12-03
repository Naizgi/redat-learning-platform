<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class OfficeToPdfConverter
{
    /** Extensions LibreOffice can convert to PDF reliably. */
    private const CONVERTIBLE = [
        'doc', 'docx', 'odt', 'rtf',
        'ppt', 'pptx', 'odp',
        'xls', 'xlsx', 'ods', 'csv',
    ];

    public static function isConvertible(?string $fileName): bool
    {
        if (!$fileName) return false;
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        return in_array($ext, self::CONVERTIBLE, true);
    }

    /**
     * Find LibreOffice binary if installed on the server.
     */
    private static function findBinary(): ?string
    {
        foreach (['soffice', 'libreoffice', '/usr/bin/soffice', '/usr/bin/libreoffice', '/usr/local/bin/soffice'] as $bin) {
            $check = @shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null');
            if (!empty(trim((string) $check))) {
                return trim((string) $check);
            }
        }
        return null;
    }

    /**
     * Convert the stored file at $storagePath (relative to the 'public' disk)
     * into a PDF under storage/app/public/previews/.
     *
     * Returns the storage path of the PDF (e.g. "previews/M03-xxxx.pdf"), or null.
     */
    public static function convertToPreview(string $storagePath, string $originalFileName): ?string
    {
        if (!self::isConvertible($originalFileName)) {
            return null;
        }

        $binary = self::findBinary();
        if (!$binary) {
            // LibreOffice is not installed on this server (e.g. shared hosting);
            // the frontend renders .doc/.docx/.xlsx/.pptx directly in-browser.
            return null;
        }

        if (!Storage::disk('public')->exists($storagePath)) {
            Log::warning('OfficeToPdf: source missing on public disk', ['path' => $storagePath]);
            return null;
        }

        $absoluteIn = Storage::disk('public')->path($storagePath);
        $outDir     = storage_path('app/public/previews');
        $tmpDir     = storage_path('app/office-tmp');

        foreach ([$outDir, $tmpDir] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                Log::error('OfficeToPdf: could not create dir', ['dir' => $dir]);
                return null;
            }
        }

        $profile = $tmpDir . DIRECTORY_SEPARATOR . 'lo-' . bin2hex(random_bytes(6));

        $cmd = sprintf(
            '%s --headless --norestore -env:UserInstallation=file://%s '
            . '--convert-to pdf --outdir %s %s 2>&1',
            escapeshellarg($binary),
            escapeshellarg($profile),
            escapeshellarg($outDir),
            escapeshellarg($absoluteIn)
        );

        exec($cmd, $output, $code);

        // LibreOffice names the output PDF after the INPUT file's stem, not $originalFileName
        $inputStem = pathinfo($absoluteIn, PATHINFO_FILENAME);
        $pdfAbs    = $outDir . DIRECTORY_SEPARATOR . $inputStem . '.pdf';

        // Clean up temporary profile directory
        self::removeDir($profile);

        if ($code !== 0 || !is_file($pdfAbs) || filesize($pdfAbs) === 0) {
            Log::error('OfficeToPdf: conversion failed', [
                'code'   => $code,
                'output' => $output,
                'input'  => $absoluteIn,
                'expect' => $pdfAbs,
            ]);
            @unlink($pdfAbs);
            return null;
        }

        $pdfBytes = file_get_contents($pdfAbs);
        @unlink($pdfAbs);

        if ($pdfBytes === false || strncmp($pdfBytes, '%PDF-', 5) !== 0) {
            Log::error('OfficeToPdf: generated output was not a valid PDF', ['input' => $absoluteIn]);
            return null;
        }

        $origBase    = pathinfo($originalFileName, PATHINFO_FILENAME);
        $previewName = preg_replace('/[^A-Za-z0-9_\-]/', '_', $origBase)
            . '-' . substr(md5($storagePath . microtime(true)), 0, 8) . '.pdf';
        $previewRel  = 'previews/' . $previewName;

        Storage::disk('public')->put($previewRel, $pdfBytes);

        return $previewRel;
    }

    public static function deletePreview(?string $previewPath): void
    {
        if ($previewPath && Storage::disk('public')->exists($previewPath)) {
            Storage::disk('public')->delete($previewPath);
        }
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) return;
        $items = @scandir($dir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') continue;
                $path = $dir . DIRECTORY_SEPARATOR . $item;
                is_dir($path) ? self::removeDir($path) : @unlink($path);
            }
        }
        @rmdir($dir);
    }
}