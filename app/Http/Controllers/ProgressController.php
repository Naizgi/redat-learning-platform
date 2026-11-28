<?php

namespace App\Http\Controllers;

use App\Models\Material;
use App\Models\Progress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProgressController extends Controller
{
    public function update(Request $request, Material $material)
    {
        $data = $request->validate([
            'progress'   => 'nullable|numeric|min:0|max:100',
            'completed'  => 'nullable|boolean',
            'time_spent' => 'nullable|integer|min:0|max:86400', // seconds since last save
            'override'   => 'nullable|boolean',                 // true only for manual "Mark Complete" toggle
        ]);

        $override = (bool) ($data['override'] ?? false);

        $record = DB::transaction(function () use ($request, $material, $data, $override) {
            $record = Progress::where('user_id', $request->user()->id)
                ->where('material_id', $material->id)
                ->lockForUpdate()
                ->first()
                ?? new Progress([
                    'user_id'     => $request->user()->id,
                    'material_id' => $material->id,
                    'progress'    => 0,
                    'completed'   => false,
                    'time_spent'  => 0,
                ]);

            $incoming = (float) ($data['progress'] ?? $record->progress);

            if ($override) {
                // user explicitly toggled completion: trust the client
                $progress  = $incoming;
                $completed = (bool) ($data['completed'] ?? $incoming >= 100);
            } else {
                // automatic tracking: never go backwards, never un-complete
                $progress  = max($incoming, (float) $record->progress);
                $completed = (bool) $record->completed
                    || (bool) ($data['completed'] ?? false)
                    || $progress >= 100;
                if ($completed) {
                    $progress = 100;
                }
            }

            $record->progress   = round($progress, 2);
            $record->completed  = $completed;
            $record->time_spent = (int) $record->time_spent + (int) ($data['time_spent'] ?? 0);
            $record->save();

            return $record;
        });

        return response()->json([
            'success' => true,
            'message' => 'Progress updated successfully',
            'data'    => $record,
        ]);
    }

    public function index(Request $request)
{
    $rows = Progress::where('user_id', $request->user()->id)
        ->with('material:id,title')
        ->orderByDesc('updated_at')
        ->get()
        ->map(fn ($p) => [
            'id'             => $p->id,
            'material_id'    => $p->material_id,
            'material_title' => $p->material->title ?? null,
            'progress'       => (float) $p->progress,
            'completed'      => (bool) $p->completed,
            'time_spent'     => (int) $p->time_spent,
            'updated_at'     => $p->updated_at,
        ]);

    return response()->json(['success' => true, 'data' => $rows]);
}


    public function show(Request $request, Material $material)
    {
        $p = Progress::where('user_id', $request->user()->id)
            ->where('material_id', $material->id)
            ->first();

        return response()->json([
            'success' => true,
            'data' => [
                'progress'            => (float) ($p->progress ?? 0),
                'progress_percentage' => (float) ($p->progress ?? 0),
                'completed'           => (bool) ($p->completed ?? false),
                'is_completed'        => (bool) ($p->completed ?? false),
                'time_spent'          => (int) ($p->time_spent ?? 0),
            ],
        ]);
    }
}