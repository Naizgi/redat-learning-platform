<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Material;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MaterialController extends Controller
{
    public function index(Request $request)
    {
        try {
            $query = Material::where('is_published', true)
                ->with(['department', 'subDepartment'])
                ->withCount(['likes', 'comments'])
                ->orderByDesc('created_at');

            if ($request->filled('department_id')) {
                $query->where('department_id', $request->department_id);
            } elseif ($request->user() && $request->user()->department_id) {
                $query->where('department_id', $request->user()->department_id);
            } else {
                return response()->json([
                    'success' => true,
                    'data'    => [],
                    'message' => 'No department specified'
                ]);
            }

            if ($request->filled('sub_department_id')) {
                $query->where('sub_department_id', $request->sub_department_id);
            }

            if ($request->filled('level_id')) {
                $query->where('level_id', $request->level_id);
            } elseif ($request->filled('level')) {
                $query->where('level', $request->level);
            }

            if ($request->filled('type')) {
                $query->where('type', $request->type);
            }

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'like', "%$search%")
                      ->orWhere('description', 'like', "%$search%")
                      ->orWhere('tags', 'like', "%$search%");
                });
            }

            if ($request->filled('limit')) {
                $materials = $query->limit((int)$request->limit)->get();
            } else {
                $materials = $query->paginate($request->per_page ?? 20);
            }

            $materials->transform(function ($material) {
                $material->file_url     = $this->getFileUrl($material);
                $material->download_url = $this->getDownloadUrl($material);
                $material->preview_url  = $this->getPreviewUrl($material);
                return $material;
            });

            return response()->json([
                'success' => true,
                'data'    => $materials,
                'count'   => $materials->count()
            ]);

        } catch (\Throwable $e) {
            \Log::error('Materials index error', [
                'message' => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
                'request' => $request->all()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Server Error: ' . $e->getMessage(),
                'error'   => env('APP_DEBUG') ? $e->getTraceAsString() : null
            ], 500);
        }
    }

    public function getFeatured(Request $request)
    {
        try {
            $departments = \App\Models\Department::all();
            $featuredMaterials = collect();

            if ($departments->isEmpty()) {
                $featuredMaterials = Material::where('is_published', true)
                    ->with(['department', 'subDepartment'])
                    ->withCount(['likes', 'comments'])
                    ->orderByDesc('views_count')
                    ->orderByDesc('created_at')
                    ->limit(8)
                    ->get();
            } else {
                foreach ($departments as $department) {
                    $materials = Material::where('is_published', true)
                        ->where('department_id', $department->id)
                        ->with(['department', 'subDepartment'])
                        ->withCount(['likes', 'comments'])
                        ->orderByDesc('views_count')
                        ->orderByDesc('created_at')
                        ->limit(2)
                        ->get();

                    $featuredMaterials = $featuredMaterials->merge($materials);
                }

                if ($featuredMaterials->isEmpty()) {
                    $featuredMaterials = Material::where('is_published', true)
                        ->with(['department', 'subDepartment'])
                        ->withCount(['likes', 'comments'])
                        ->orderByDesc('views_count')
                        ->orderByDesc('created_at')
                        ->limit(8)
                        ->get();
                }
            }

            $featuredMaterials = $featuredMaterials->take(8);

            $featuredMaterials->transform(function ($material) {
                $material->file_url     = $this->getFileUrl($material);
                $material->download_url = $this->getDownloadUrl($material);
                $material->preview_url  = $this->getPreviewUrl($material);
                return $material;
            });

            return response()->json([
                'success' => true,
                'data'    => $featuredMaterials,
                'count'   => $featuredMaterials->count(),
                'message' => 'Featured materials retrieved successfully'
            ]);

        } catch (\Throwable $e) {
            \Log::error('Featured materials error', [
                'message' => $e->getMessage(),
                'trace'   => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error retrieving featured materials',
                'error'   => env('APP_DEBUG') ? $e->getMessage() : null
            ], 500);
        }
    }

    public function show(Material $material)
    {
        $this->authorizeAccess($material);

        $material->increment('views_count');

        $material->load([
            'comments.user',
            'department',
            'subDepartment',
            'level',
            'likes' => function ($query) {
                $query->where('user_id', auth()->id());
            }
        ]);

        $material->file_url     = $this->getFileUrl($material);
        $material->download_url = $this->getDownloadUrl($material);
        $material->preview_url  = $this->getPreviewUrl($material);

        return response()->json([
            'success' => true,
            'data'    => $material
        ]);
    }

    /**
     * Resolve an existing file to [disk, relativePath, absolutePath].
     */
    private function resolveMaterialFile(Material $material): ?array
    {
        $candidates = [];

        if (!empty($material->file_path)) {
            $clean = ltrim($material->file_path, '/\\');
            $candidates[] = ['public', $clean];
            $candidates[] = ['public', preg_replace('#^public/#', '', $clean)];
            $candidates[] = ['public', 'materials/' . basename($clean)];
            $candidates[] = ['local', $clean];
            $candidates[] = ['local', 'public/' . $clean];
            $candidates[] = ['local', 'public/materials/' . basename($clean)];
        }

        if (!empty($material->file_name)) {
            $candidates[] = ['public', 'materials/' . $material->file_name];
            $candidates[] = ['public', $material->file_name];
            $candidates[] = ['local', 'public/materials/' . $material->file_name];
            $candidates[] = ['local', 'materials/' . $material->file_name];
        }

        foreach ($candidates as [$disk, $path]) {
            if ($path && Storage::disk($disk)->exists($path)) {
                return [$disk, $path, Storage::disk($disk)->path($path)];
            }
        }

        // Fallback fuzzy match on public/materials
        if (!empty($material->file_name)) {
            foreach (Storage::disk('public')->files('materials') as $file) {
                if (str_contains($file, $material->file_name) || str_contains($material->file_name, basename($file))) {
                    return ['public', $file, Storage::disk('public')->path($file)];
                }
            }
        }

        return null;
    }

    /**
     * Stream a material with HTTP Range support.
     */
    public function stream(Request $request, Material $material)
    {
        try {
            if (!$material->exists || !$material->is_published) {
                return response()->json(['success' => false, 'message' => 'Material not found'], 404);
            }

            $resolved = $this->resolveMaterialFile($material);
            if (!$resolved) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found in storage system',
                ], 404);
            }

            [$disk, $storagePath, $absolutePath] = $resolved;
            $fileSize = filesize($absolutePath);

            if ($fileSize === false || $fileSize === 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Stored file is empty (0 bytes)',
                ], 422);
            }

            $mimeType = $this->getMimeTypeForFile($material->file_name ?: $storagePath);
            if (!$mimeType) {
                try {
                    $mimeType = Storage::disk($disk)->mimeType($storagePath);
                } catch (\Throwable $e) {
                    $mimeType = 'application/octet-stream';
                }
            }

            $start  = 0;
            $end    = $fileSize - 1;
            $status = 200;

            $rangeHeader = $request->header('Range');
            if ($rangeHeader && preg_match('/bytes=(\d*)-(\d*)/', $rangeHeader, $m)) {
                if ($m[1] === '' && $m[2] !== '') {
                    $suffix = max(1, (int) $m[2]);
                    $start  = max(0, $fileSize - $suffix);
                    $end    = $fileSize - 1;
                    $status = 206;
                } else {
                    $start = $m[1] !== '' ? (int) $m[1] : 0;
                    $end   = $m[2] !== '' ? (int) $m[2] : $fileSize - 1;

                    if ($start > $end || $start >= $fileSize) {
                        return response('', 416)->withHeaders([
                            'Content-Range' => "bytes */{$fileSize}",
                        ]);
                    }

                    $end    = min($end, $fileSize - 1);
                    $status = 206;
                }
            }

            if ($start === 0) {
                $material->increment('views_count');
            }

            $length = $end - $start + 1;

            $headers = [
                'Content-Type'                  => $mimeType,
                'Content-Disposition'           => 'inline',
                'Accept-Ranges'                 => 'bytes',
                'Content-Length'                => (string) $length,
                'Cache-Control'                 => 'private, max-age=3600',
                'Access-Control-Allow-Origin'   => '*',
                'Access-Control-Allow-Methods'  => 'GET, HEAD, OPTIONS',
                'Access-Control-Allow-Headers'  => 'Content-Type, Range, Authorization',
                'Access-Control-Expose-Headers' => 'Content-Length, Content-Range, Accept-Ranges',
            ];

            if ($status === 206) {
                $headers['Content-Range'] = "bytes {$start}-{$end}/{$fileSize}";
            }

            return new StreamedResponse(function () use ($absolutePath, $start, $length) {
                $handle = fopen($absolutePath, 'rb');
                if ($handle === false) return;

                if ($start > 0) {
                    fseek($handle, $start);
                }

                $remaining = $length;
                $chunkSize = 1024 * 64;

                while ($remaining > 0 && !feof($handle)) {
                    if (connection_aborted()) break;
                    $read = min($chunkSize, $remaining);
                    $buffer = fread($handle, $read);
                    if ($buffer === false || $buffer === '') break;
                    echo $buffer;
                    $remaining -= strlen($buffer);
                    @ob_flush();
                    @flush();
                }

                fclose($handle);
            }, $status, $headers);

        } catch (\Throwable $e) {
            \Log::error('STREAM ERROR: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error streaming file: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Stream the auto-generated PDF preview if available.
     */
    public function preview(Request $request, Material $material)
    {
        try {
            $this->authorizeAccess($material);

            if (empty($material->preview_path) || !Storage::disk('public')->exists($material->preview_path)) {
                return response()->json(['success' => false, 'message' => 'Preview not available'], 404);
            }

            $absolutePath = Storage::disk('public')->path($material->preview_path);
            $fileSize     = filesize($absolutePath);
            $start        = 0;
            $end          = $fileSize - 1;
            $status       = 200;

            $rangeHeader = $request->header('Range');
            if ($rangeHeader && preg_match('/bytes=(\d*)-(\d*)/', $rangeHeader, $m)) {
                if ($m[1] === '' && $m[2] !== '') {
                    $suffix = max(1, (int) $m[2]);
                    $start  = max(0, $fileSize - $suffix);
                    $end    = $fileSize - 1;
                    $status = 206;
                } else {
                    $start = $m[1] !== '' ? (int) $m[1] : 0;
                    $end   = $m[2] !== '' ? (int) $m[2] : $fileSize - 1;

                    if ($start > $end || $start >= $fileSize) {
                        return response('', 416)->withHeaders([
                            'Content-Range' => "bytes */{$fileSize}",
                        ]);
                    }

                    $end    = min($end, $fileSize - 1);
                    $status = 206;
                }
            }

            $length = $end - $start + 1;

            $headers = [
                'Content-Type'                  => 'application/pdf',
                'Accept-Ranges'                 => 'bytes',
                'Content-Length'                => (string) $length,
                'Content-Disposition'           => 'inline; filename="preview.pdf"',
                'Cache-Control'                 => 'private, max-age=3600',
                'Access-Control-Allow-Origin'   => '*',
                'Access-Control-Allow-Methods'  => 'GET, HEAD, OPTIONS',
                'Access-Control-Allow-Headers'  => 'Content-Type, Range, Authorization',
                'Access-Control-Expose-Headers' => 'Content-Length, Content-Range, Accept-Ranges',
            ];

            if ($status === 206) {
                $headers['Content-Range'] = "bytes {$start}-{$end}/{$fileSize}";
            }

            return new StreamedResponse(function () use ($absolutePath, $start, $length) {
                $handle = fopen($absolutePath, 'rb');
                if ($handle === false) return;

                if ($start > 0) {
                    fseek($handle, $start);
                }

                $remaining = $length;
                $chunkSize = 1024 * 64;

                while ($remaining > 0 && !feof($handle)) {
                    if (connection_aborted()) break;
                    $read = min($chunkSize, $remaining);
                    $buffer = fread($handle, $read);
                    if ($buffer === false || $buffer === '') break;
                    echo $buffer;
                    $remaining -= strlen($buffer);
                    @ob_flush();
                    @flush();
                }

                fclose($handle);
            }, $status, $headers);

        } catch (\Throwable $e) {
            \Log::error('PREVIEW ERROR: ' . $e->getMessage(), [
                'material_id' => $material->id ?? null,
                'file'        => $e->getFile(),
                'line'        => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error streaming preview: ' . $e->getMessage()
            ], 500);
        }
    }

    public function getComments(Material $material)
    {
        try {
            if (!$material->is_published) {
                return response()->json([
                    'success' => false,
                    'message' => 'Material not found'
                ], 404);
            }

            $comments = $material->comments()
                ->with('user')
                ->orderBy('created_at', 'desc')
                ->paginate(20);

            return response()->json([
                'success' => true,
                'data'    => $comments,
                'message' => 'Comments retrieved successfully'
            ]);

        } catch (\Exception $e) {
            \Log::error('Error fetching comments: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch comments'
            ], 500);
        }
    }

    public function download(Material $material)
    {
        $this->authorizeAccess($material);

        $resolved = $this->resolveMaterialFile($material);
        if (!$resolved) {
            abort(404, 'File not found');
        }

        [$disk, $storagePath] = $resolved;
        $material->increment('download_count');

        return Storage::disk($disk)->download($storagePath, $material->file_name);
    }

    public function like(Material $material)
    {
        $this->authorizeAccess($material);

        $user = auth()->user();
        $existingLike = $material->likes()->where('user_id', $user->id)->first();

        if ($existingLike) {
            $existingLike->delete();
            $message = 'Material unliked successfully';
            $liked = false;
        } else {
            DB::table('material_likes')->insert([
                'material_id' => $material->id,
                'user_id'     => $user->id
            ]);
            $message = 'Material liked successfully';
            $liked = true;
        }

        $material->loadCount('likes');

        return response()->json([
            'success'     => true,
            'message'     => $message,
            'likes_count' => $material->likes_count,
            'liked'       => $liked
        ]);
    }

    public function comment(Request $request, Material $material)
    {
        $this->authorizeAccess($material);

        $request->validate([
            'comment' => 'required|string|max:1000'
        ]);

        $comment = $material->comments()->create([
            'user_id' => auth()->id(),
            'comment' => $request->comment
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Comment added successfully',
            'data'    => $comment->load('user')
        ]);
    }

    public function updateProgress(Request $request, Material $material)
    {
        $this->authorizeAccess($material);

        $request->validate([
            'progress'   => 'required|numeric|min:0|max:100',
            'time_spent' => 'required|integer|min:0'
        ]);

        $progress = $material->progress()->updateOrCreate(
            ['user_id' => auth()->id()],
            [
                'progress'           => $request->progress,
                'time_spent_seconds' => $request->time_spent,
                'completed'          => $request->progress >= 100
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Progress updated successfully',
            'data'    => $progress
        ]);
    }

    public function getStats(Material $material)
    {
        $this->authorizeAccess($material);

        $userProgress = null;
        try {
            $userProgress = $material->progress()->where('user_id', auth()->id())->first();
        } catch (\Exception $e) {
            \Log::warning('Error fetching progress', ['error' => $e->getMessage()]);
        }

        $stats = [
            'total_views'     => $material->views_count ?? 0,
            'total_downloads' => $material->download_count ?? 0,
            'total_likes'     => $material->likes()->count() ?? 0,
            'total_comments'  => $material->comments()->count() ?? 0,
            'average_rating'  => $material->average_rating ?? 0,
            'user_liked'      => $material->likes()->where('user_id', auth()->id())->exists(),
            'user_progress'   => $userProgress ? [
                'progress_percentage' => $userProgress->progress ?? 0,
                'time_spent_seconds'  => $userProgress->time_spent_seconds ?? 0,
                'last_page'           => $userProgress->last_page ?? 1,
                'completed'           => $userProgress->completed ?? false
            ] : [
                'progress_percentage' => 0,
                'time_spent_seconds'  => 0,
                'last_page'           => 1,
                'completed'           => false
            ]
        ];

        return response()->json([
            'success' => true,
            'data'    => $stats
        ]);
    }

    public function getRecommended(Request $request)
    {
        $user = $request->user();

        $query = Material::where('is_published', true)
            ->where('department_id', $user->department_id)
            ->withCount(['likes', 'comments'])
            ->with(['department', 'subDepartment'])
            ->orderBy('views_count', 'desc')
            ->orderBy('download_count', 'desc')
            ->limit(10);

        if ($request->has('exclude')) {
            $query->whereNotIn('id', explode(',', $request->exclude));
        }

        $materials = $query->get();

        $materials->transform(function ($material) {
            $material->file_url     = $this->getFileUrl($material);
            $material->download_url = $this->getDownloadUrl($material);
            $material->preview_url  = $this->getPreviewUrl($material);
            return $material;
        });

        return response()->json([
            'success' => true,
            'data'    => $materials
        ]);
    }

    private function authorizeAccess(Material $material)
    {
        $user = auth()->user();

        if (!$user) {
            abort(401, 'Unauthenticated');
        }

        if (!$material->is_published) {
            abort(404, 'Material not found');
        }

        if (!$user->isAdmin() && (int)$material->department_id !== (int)$user->department_id) {
            abort(403, 'You do not have access to this material.');
        }
    }

    private function getFileUrl(Material $material): string
    {
        return route('materials.stream', ['material' => $material->id]);
    }

    private function getDownloadUrl(Material $material): string
    {
        return route('materials.download', ['material' => $material->id]);
    }

    private function getPreviewUrl(Material $material): ?string
    {
        if (empty($material->preview_path)) {
            return null;
        }
        if (!Storage::disk('public')->exists($material->preview_path)) {
            return null;
        }
        return route('materials.preview', ['material' => $material->id]);
    }

    public function getAllMaterials(Request $request)
    {
        if (!auth()->user()->isAdmin()) {
            abort(403, 'Unauthorized');
        }

        $query = Material::with(['department', 'subDepartment'])
            ->withCount(['likes', 'comments']);

        if ($request->has('department_id')) {
            $query->where('department_id', $request->department_id);
        }

        if ($request->has('sub_department_id')) {
            $query->where('sub_department_id', $request->sub_department_id);
        }

        if ($request->has('is_published')) {
            $query->where('is_published', $request->boolean('is_published'));
        }

        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', '%' . $search . '%')
                  ->orWhere('description', 'like', '%' . $search . '%');
            });
        }

        $sortBy    = $request->get('sort_by', 'created_at');
        $sortOrder = $request->get('sort_order', 'desc');
        $query->orderBy($sortBy, $sortOrder);

        $perPage = $request->get('per_page', 20);

        $materials = $query->paginate($perPage);

        $materials->transform(function ($material) {
            $material->file_url     = $this->getFileUrl($material);
            $material->download_url = $this->getDownloadUrl($material);
            $material->preview_url  = $this->getPreviewUrl($material);
            return $material;
        });

        return response()->json([
            'success' => true,
            'data'    => $materials
        ]);
    }

    private function getMimeTypeForFile($fileName)
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        $contentTypes = [
            'mp4'  => 'video/mp4',
            'webm' => 'video/webm',
            'ogg'  => 'video/ogg',
            'ogv'  => 'video/ogg',
            'mov'  => 'video/quicktime',
            'avi'  => 'video/x-msvideo',
            'mkv'  => 'video/x-matroska',
            'flv'  => 'video/x-flv',
            'wmv'  => 'video/x-ms-wmv',
            'pdf'  => 'application/pdf',
            'doc'  => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls'  => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'ppt'  => 'application/vnd.ms-powerpoint',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'txt'  => 'text/plain',
            'zip'  => 'application/zip',
        ];

        return $contentTypes[$extension] ?? null;
    }
}
