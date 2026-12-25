<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Material;
use App\Models\Level;
use App\Services\OfficeToPdfConverter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class AdminMaterialController extends Controller
{
    public function index(Request $request)
    {
        $query = Material::with(['department', 'subDepartment', 'level', 'createdBy']);

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('title', 'like', '%' . $request->search . '%')
                  ->orWhere('description', 'like', '%' . $request->search . '%');
            });
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->department_id);
        }

        if ($request->filled('sub_department_id')) {
            $query->where('sub_department_id', $request->sub_department_id);
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        if ($request->filled('level')) {
            $query->where('level', $request->level);
        }

        if ($request->filled('level_id')) {
            $query->where('level_id', $request->level_id);
        }

        if ($request->filled('difficulty')) {
            $query->where('difficulty', $request->difficulty);
        }

        if ($request->has('is_published')) {
            $query->where('is_published', filter_var($request->is_published, FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('created_by')) {
            $query->where('created_by', $request->created_by);
        }

        $sort  = $request->get('sort', 'created_at');
        $order = $request->get('order', 'desc');
        $query->orderBy($sort, $order);

        $perPage = $request->get('per_page', 20);
        $materials = $query->paginate($perPage);

        return response()->json($materials);
    }

    public function store(Request $request)
    {
        $rules = [
            'department_id'     => 'required|integer|exists:departments,id',
            'sub_department_id' => 'nullable|integer|exists:sub_departments,id',
            'title'             => 'required|string|max:255',
            'description'       => 'nullable|string',
            'type'              => 'required|string|in:video,document,youtube',
            'level'             => 'nullable|integer|between:1,4',
            'level_id'          => 'nullable|integer|exists:levels,id',
            'difficulty'        => 'nullable|string|in:easy,medium,hard,beginner,intermediate,advanced',
            'tags'              => 'nullable',
            'pages'             => 'nullable|integer|min:1',
            'author'            => 'nullable|string|max:255',
            'is_published'      => 'nullable',
        ];

        if ($request->type === 'youtube') {
            $rules['youtube_url']   = 'required|string|url|max:500';
            $rules['thumbnail_url'] = 'nullable|string|max:500';
            $rules['duration']      = 'nullable|integer|min:1';
        } else {
            $rules['file']      = 'nullable|file';
            $rules['file_path'] = 'required_without:file|string|max:1000';
            $rules['file_name'] = 'nullable|string|max:255';
            $rules['file_size'] = 'nullable|integer|min:0';
            $rules['thumbnail'] = 'nullable|string|max:1000';
            $rules['duration']  = 'nullable|integer|min:0';

            if ($request->type === 'video') {
                $rules['file'] = 'nullable|file|mimes:mp4,avi,mov,wmv,flv|max:512000';
            } else {
                // accept more document types so .doc/.ppt/.xls don't get rejected at upload
                $rules['file'] = 'nullable|file|mimes:pdf,doc,docx,ppt,pptx,xls,xlsx,txt,zip|max:51200';
            }
        }

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Resolve numeric `level` (1-4)
        $level = $request->input('level');
        if (empty($level) && $request->filled('level_id')) {
            $lv = Level::find($request->input('level_id'));
            $level = $lv ? ($lv->level_number ?? $lv->order ?? $lv->level ?? 1) : 1;
        }
        if (empty($level) && $request->filled('difficulty')) {
            $map = [
                'beginner' => 1, 'easy' => 1,
                'intermediate' => 2, 'medium' => 2,
                'advanced' => 3, 'hard' => 3,
                'expert' => 4,
            ];
            $level = $map[$request->input('difficulty')] ?? 1;
        }
        if (empty($level)) $level = 1;

        $data = [
            'department_id'     => $request->department_id,
            'sub_department_id' => $request->sub_department_id,
            'created_by'        => auth()->id(),
            'title'             => $request->title,
            'description'       => $request->description,
            'type'              => $request->type,
            'level'             => (int) $level,
            'level_id'          => $request->level_id,
            'difficulty'        => $request->difficulty,
            'tags'              => $this->normalizeJson($request->tags),
            'pages'             => $request->pages,
            'author'            => $request->author,
            'is_published'      => $this->parseBool($request->is_published, false),
        ];

        if ($request->type === 'youtube') {
            $youtubeId = Material::extractYoutubeId($request->youtube_url);
            if (!$youtubeId) {
                return response()->json(['errors' => ['youtube_url' => ['Invalid YouTube URL']]], 422);
            }

            $data['youtube_id']    = $youtubeId;
            $data['youtube_url']   = $request->youtube_url;
            $data['thumbnail_url'] = $request->thumbnail_url ?: "https://img.youtube.com/vi/{$youtubeId}/maxresdefault.jpg";
            $data['duration']      = $request->duration;
            $data['file_path']     = null;
            $data['file_name']     = null;
            $data['file_size']     = null;
        } else {
            // Prefer raw file upload; else move pre-uploaded temp file into permanent storage
            if ($request->hasFile('file')) {
                $file = $request->file('file');
                $path = $file->storeAs('materials', $this->safeName($file->getClientOriginalName(), $file->hashName()), 'public');
                $data['file_path'] = $path;
                $data['file_name'] = $file->getClientOriginalName();
                $data['file_size'] = $file->getSize();
            } else {
                $tempPath = $request->input('file_path');

                if (Storage::disk('public')->exists($tempPath)) {
                    $permanentPath = 'materials/' . $this->safeName($request->input('file_name') ?: $tempPath, basename($tempPath));
                    Storage::disk('public')->move($tempPath, $permanentPath);

                    $data['file_path'] = $permanentPath;
                    $data['file_name'] = $request->input('file_name') ?: basename($permanentPath);
                    $data['file_size'] = (int) $request->input('file_size', Storage::disk('public')->size($permanentPath));
                } else {
                    $data['file_path'] = $tempPath;
                    $data['file_name'] = $request->input('file_name') ?: basename($tempPath);
                    $data['file_size'] = (int) $request->input('file_size', 0);
                }
            }

            $data['duration']      = $request->input('duration', $request->type === 'video' ? 0 : null);
            $data['youtube_id']    = null;
            $data['youtube_url']   = null;
            $data['thumbnail_url'] = $request->input('thumbnail');
        }

        $material = Material::create($data);

        // ✨ Convert Office documents to a PDF preview (best-effort).
        $this->generatePreview($material);

        return response()->json([
            'message'  => 'Material created successfully',
            'material' => $material->fresh()->load(['department', 'subDepartment', 'level', 'createdBy']),
        ], 201);
    }

    public function publish(Material $material, Request $request)
    {
        if ($request->has('is_published')) {
            $publish = $this->parseBool($request->input('is_published'), true);
        } else {
            $publish = $this->parseBool($request->input('publish'), true);
        }

        $material->update(['is_published' => $publish]);

        return response()->json([
            'message'  => $publish ? 'Material published' : 'Material unpublished',
            'material' => $material->fresh()->load(['department', 'subDepartment', 'level', 'createdBy']),
        ]);
    }

    public function update(Request $request, Material $material)
    {
        $rules = [
            'title'             => 'sometimes|required|string|max:255',
            'description'       => 'nullable|string',
            'type'              => 'sometimes|required|string|in:video,document,youtube',
            'level'             => 'sometimes|nullable|integer|between:1,4',
            'level_id'          => 'sometimes|nullable|integer|exists:levels,id',
            'sub_department_id' => 'sometimes|nullable|integer|exists:sub_departments,id',
            'department_id'     => 'sometimes|integer|exists:departments,id',
            'difficulty'        => 'nullable|string|in:easy,medium,hard,beginner,intermediate,advanced',
            'tags'              => 'nullable',
            'pages'             => 'nullable|integer|min:1',
            'author'            => 'nullable|string|max:255',
            'is_published'      => 'nullable',
        ];

        $effectiveType = $request->input('type', $material->type);

        if ($effectiveType === 'youtube') {
            $rules['youtube_url']   = 'sometimes|required|string|url|max:500';
            $rules['thumbnail_url'] = 'nullable|string|max:500';
            $rules['duration']      = 'nullable|integer|min:1';
        } else {
            $rules['file']      = 'sometimes|nullable|file';
            $rules['file_path'] = 'sometimes|nullable|string|max:1000';
            $rules['file_name'] = 'nullable|string|max:255';
            $rules['file_size'] = 'nullable|integer|min:0';
            $rules['thumbnail'] = 'nullable|string|max:1000';
            $rules['duration']  = 'nullable|integer|min:0';

            if ($effectiveType === 'video') {
                $rules['file'] = 'sometimes|nullable|file|mimes:mp4,avi,mov,wmv,flv|max:512000';
            } else {
                $rules['file'] = 'sometimes|nullable|file|mimes:pdf,doc,docx,ppt,pptx,xls,xlsx,txt,zip|max:51200';
            }
        }

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $level = $request->input('level', $material->level);
        if (empty($level) && $request->filled('level_id')) {
            $lv = Level::find($request->input('level_id'));
            $level = $lv ? ($lv->level_number ?? $lv->order ?? $lv->level ?? 1) : ($material->level ?? 1);
        }
        if (empty($level) && $request->filled('difficulty')) {
            $map = [
                'beginner' => 1, 'easy' => 1,
                'intermediate' => 2, 'medium' => 2,
                'advanced' => 3, 'hard' => 3,
                'expert' => 4,
            ];
            $level = $map[$request->input('difficulty')] ?? ($material->level ?? 1);
        }
        if (empty($level)) $level = $material->level ?? 1;

        $data = [
            'title'             => $request->input('title', $material->title),
            'description'       => $request->input('description', $material->description),
            'department_id'     => $request->input('department_id', $material->department_id),
            'sub_department_id' => $request->input('sub_department_id', $material->sub_department_id),
            'type'              => $effectiveType,
            'level'             => (int) $level,
            'level_id'          => $request->input('level_id', $material->level_id),
            'difficulty'        => $request->input('difficulty', $material->difficulty),
            'tags'              => $this->normalizeJson($request->input('tags', $material->tags)),
            'pages'             => $request->input('pages', $material->pages),
            'author'            => $request->input('author', $material->author),
            'is_published'      => $this->parseBool($request->input('is_published', $material->is_published), false),
        ];

        $fileReplaced = false;

        if ($effectiveType === 'youtube') {
            if ($material->file_path && Storage::disk('public')->exists($material->file_path)) {
                Storage::disk('public')->delete($material->file_path);
            }
            OfficeToPdfConverter::deletePreview($material->preview_path);

            $youtubeUrl = $request->input('youtube_url', $material->youtube_url);
            $youtubeId  = Material::extractYoutubeId($youtubeUrl);
            if (!$youtubeId) {
                return response()->json(['errors' => ['youtube_url' => ['Invalid YouTube URL']]], 422);
            }

            $data['youtube_id']    = $youtubeId;
            $data['youtube_url']   = $youtubeUrl;
            $data['thumbnail_url'] = $request->input('thumbnail_url')
                ?: "https://img.youtube.com/vi/{$youtubeId}/maxresdefault.jpg";
            $data['file_path']     = null;
            $data['file_name']     = null;
            $data['file_size']     = null;
            $data['preview_path']  = null;
            $data['duration']      = $request->input('duration', $material->duration);
        } else {
            $data['youtube_id']    = null;
            $data['youtube_url']   = null;
            $data['thumbnail_url'] = $request->input('thumbnail', $material->thumbnail_url);

            if ($request->hasFile('file')) {
                // Old file + old preview go away
                if ($material->file_path && Storage::disk('public')->exists($material->file_path)) {
                    Storage::disk('public')->delete($material->file_path);
                }
                OfficeToPdfConverter::deletePreview($material->preview_path);

                $file = $request->file('file');
                $data['file_path']    = $file->storeAs('materials', $this->safeName($file->getClientOriginalName(), $file->hashName()), 'public');
                $data['file_name']    = $file->getClientOriginalName();
                $data['file_size']    = $file->getSize();
                $data['preview_path'] = null; // will be regenerated
                $fileReplaced = true;
            } elseif ($request->filled('file_path')) {
                $tempPath = $request->input('file_path');
                if (Storage::disk('public')->exists($tempPath)) {
                    OfficeToPdfConverter::deletePreview($material->preview_path);

                    $permanentPath = 'materials/' . $this->safeName($request->input('file_name') ?: $tempPath, basename($tempPath));
                    Storage::disk('public')->move($tempPath, $permanentPath);

                    $data['file_path']    = $permanentPath;
                    $data['file_name']    = $request->input('file_name') ?: basename($permanentPath);
                    $data['file_size']    = (int) $request->input('file_size', Storage::disk('public')->size($permanentPath));
                    $data['preview_path'] = null;
                    $fileReplaced = true;
                } else {
                    $data['file_path'] = $tempPath;
                    $data['file_name'] = $request->input('file_name') ?: basename($tempPath);
                    $data['file_size'] = (int) $request->input('file_size', 0);
                }
            }

            if ($request->has('duration')) {
                $data['duration'] = $request->input('duration');
            }
        }

        $material->update($data);

        // ✨ Regenerate the preview if the underlying file was replaced.
        if ($fileReplaced && $material->type !== 'youtube') {
            $this->generatePreview($material);
        }

        return response()->json([
            'message'  => 'Material updated successfully',
            'material' => $material->fresh()->load(['department', 'subDepartment', 'level', 'createdBy']),
        ]);
    }

    public function destroy(Material $material)
    {
        if ($material->type !== 'youtube' && $material->file_path) {
            if (Storage::disk('public')->exists($material->file_path)) {
                Storage::disk('public')->delete($material->file_path);
            } elseif (Storage::exists($material->file_path)) {
                Storage::delete($material->file_path);
            }
        }

        OfficeToPdfConverter::deletePreview($material->preview_path);

        $material->delete();

        return response()->json(['message' => 'Material deleted successfully']);
    }

    public function incrementViews(Material $material)
    {
        $material->safeIncrement('views_count');
        return response()->json([
            'message'     => 'View count incremented',
            'views_count' => $material->fresh()->views_count,
        ]);
    }

    public function incrementDownloads(Material $material)
    {
        $material->safeIncrement('download_count');
        return response()->json([
            'message'        => 'Download count incremented',
            'download_count' => $material->fresh()->download_count,
        ]);
    }

    public function statistics()
    {
        $stats = [
            'total'             => Material::count(),
            'youtube'           => Material::where('type', 'youtube')->count(),
            'video'             => Material::where('type', 'video')->count(),
            'document'          => Material::where('type', 'document')->count(),
            'published'         => Material::where('is_published', true)->count(),
            'total_views'       => Material::sum('views_count'),
            'total_downloads'   => Material::sum('download_count'),
            'by_level'          => Material::groupBy('level')->selectRaw('level, count(*) as count')->get(),
            'by_department'     => Material::with('department')
                ->groupBy('department_id')
                ->selectRaw('department_id, count(*) as count')->get(),
            'by_sub_department' => Material::with('subDepartment')
                ->whereNotNull('sub_department_id')
                ->groupBy('sub_department_id')
                ->selectRaw('sub_department_id, count(*) as count')->get(),
        ];

        return response()->json($stats);
    }

    /* ── Helpers ── */

    /**
     * Keep the uploaded file's real extension (only from an allowed list).
     */
    private function safeName(string $originalName, string $storedName): string
    {
        $allowed = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'txt', 'zip', 'mp4', 'avi', 'mov', 'wmv', 'flv'];
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if (!in_array($ext, $allowed, true)) return $storedName;

        return pathinfo($storedName, PATHINFO_FILENAME) . '.' . $ext;
    }

    /**
     * Best-effort: generate a PDF preview for Office documents.
     * Leaves preview_path untouched on failure so the original still works.
     */
    private function generatePreview(Material $material): void
    {
        try {
            if ($material->type === 'youtube') return;
            if (!$material->file_path || !$material->file_name) return;
            if (!OfficeToPdfConverter::isConvertible($material->file_name)) return;

            // Already have a valid preview? Reuse it.
            if ($material->preview_path && Storage::disk('public')->exists($material->preview_path)) {
                return;
            }

            $previewPath = OfficeToPdfConverter::convertToPreview(
                $material->file_path,
                $material->file_name
            );

            if ($previewPath) {
                $material->forceFill(['preview_path' => $previewPath])->save();
            }
        } catch (\Throwable $e) {
            \Log::error('Preview generation failed', [
                'material_id' => $material->id,
                'message'     => $e->getMessage(),
            ]);
            // swallow — upload should still succeed even if conversion fails
        }
    }

    private function parseBool($value, bool $default = false): bool
    {
        if ($value === null || $value === '') return $default;
        if (is_bool($value)) return $value;
        if (is_numeric($value)) return (int) $value === 1;
        if (is_string($value)) {
            return in_array(strtolower($value), ['true', '1', 'yes', 'on'], true);
        }
        return $default;
    }

    private function normalizeJson($value)
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return $decoded ?? $value;
        }
        return $value;
    }
}