<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ParsesFilters;
use App\Http\Resources\DowntimeEventResource;
use App\Http\Resources\MasterProductionResource;
use App\Http\Resources\ProductionRecordResource;
use App\Http\Resources\ShiftAssignmentResource;
use App\Models\DowntimeEvent;
use App\Models\Machine;
use App\Models\ProductionRecord;
use App\Models\ShiftAssignment;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    use ParsesFilters;

    public function index(Request $request, DashboardService $service): JsonResponse
    {
        $f = $this->filters($request);

        return response()->json([
            'data' => $service->build(
                $f['date'] ?? now()->toDateString(),
                $f['shift'],
                $f['machine'],
                $f['partNumber'],
            ),
        ]);
    }

    public function bundle(Request $request): JsonResponse
    {
        $f = $this->filters($request);
        $date = $f['date'] ?? now()->toDateString();

        $productionRecords = ProductionRecord::with('machine.masterProduction')
            ->filter(['date' => $date])
            ->orderByDesc('date')
            ->orderByDesc('start_time')
            ->get();

        $downtimeEvents = DowntimeEvent::with(['machine', 'category'])
            ->filter(['date' => $date])
            ->orderByDesc('start_at')
            ->get();

        $masters = Machine::with('masterProduction')->orderBy('name')->get();

        $shiftAssignments = ShiftAssignment::with('machine')
            ->filter(['date' => $date])
            ->orderBy('shift')
            ->get();

        return response()->json([
            'data' => [
                'productionRecords' => ProductionRecordResource::collection($productionRecords)->resolve($request),
                'downtimeEvents' => DowntimeEventResource::collection($downtimeEvents)->resolve($request),
                'masters' => MasterProductionResource::collection($masters)->resolve($request),
                'shiftAssignments' => ShiftAssignmentResource::collection($shiftAssignments)->resolve($request),
            ],
        ]);
    }
}