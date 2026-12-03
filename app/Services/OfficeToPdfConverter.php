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

        // Use a dedicated per-conversion profile so parallel uploads don't clash.
        $profile = $tmpDir . DIRECTORY_SEPARATOR . 'lo-' . bin2hex(random_bytes(6));

        $cmd = sprintf(
            'soffice --headless --norestore -env:UserInstallation=file://%s '
            . '--convert-to pdf --outdir %s %s 2>&1',
            escapeshellarg($profile),
            escapeshellarg($outDir),
            escapeshellarg($absoluteIn)
        );

        exec($cmd, $output, $code);

        // LibreOffice writes <basename>.pdf into --outdir
        $base   = pathinfo($originalFileName, PATHINFO_FILENAME);
        $pdfAbs = $outDir . DIRECTORY_SEPARATOR . $base . '.pdf';

        if ($code !== 0 || !is_file($pdfAbs)) {
            Log::error('OfficeToPdf: conversion failed', [
                'code'   => $code,
                'output' => $output,
                'input'  => $absoluteIn,
                'expect' => $pdfAbs,
            ]);
            @unlink($pdfAbs);
            return null;
        }

        // Collision-safe preview name
        $previewName = preg_replace('/[^A-Za-z0-9_\-]/', '_', $base)
            . '-' . substr(md5($storagePath . microtime(true)), 0, 8) . '.pdf';
        $previewRel  = 'previews/' . $previewName;

        Storage::disk('public')->put($previewRel, file_get_contents($pdfAbs));
        @unlink($pdfAbs);

        return $previewRel;
    }

    public static function deletePreview(?string $previewPath): void
    {
        if ($previewPath && Storage::disk('public')->exists($previewPath)) {
            Storage::disk('public')->delete($previewPath);
        }
    }
}