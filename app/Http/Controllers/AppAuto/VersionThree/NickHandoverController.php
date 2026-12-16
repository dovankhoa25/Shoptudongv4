<?php

namespace App\Http\Controllers\AppAuto\VersionThree;

use App\Http\Controllers\Controller;
use App\Services\NickHandoverAutomation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class NickHandoverController extends Controller
{
    private function response(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'no-store');
    }

    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate(['instance' => 'required|uuid', 'limit' => 'sometimes|integer|min:1|max:20',
            'changeAliases' => 'sometimes|boolean', 'checkOrdinary' => 'sometimes|boolean']);
        return $this->response(NickHandoverAutomation::sync($data['instance'], $data['limit'] ?? 2, $data['changeAliases'] ?? true));
    }

    public function inventory(Request $request, int $id): JsonResponse
    {
        $rules = ['instance' => 'required|uuid', 'capturedAt' => 'required|date', 'characterId' => 'required|integer|min:1',
            'completeness' => 'required|array'];
        foreach (['bag', 'equipped', 'chest'] as $section) {
            $rules["completeness.$section"] = 'required|boolean';
            $rules[$section] = 'present|array|max:1000';
            $rules["$section.*.templateId"] = 'required|integer|min:0|max:100000';
            $rules["$section.*.itemType"] = 'sometimes|integer|min:-1|max:255';
            $rules["$section.*.type"] = 'sometimes|integer|min:-1|max:255';
            $rules["$section.*.options"] = 'present|array|max:100';
            $rules["$section.*.options.*.optionId"] = 'required|integer|min:0|max:100000';
            $rules["$section.*.options.*.param"] = 'required|integer';
        }
        return $this->response(NickHandoverAutomation::inventory($id, $request->validate($rules)));
    }

    public function start(Request $request, int $id): JsonResponse
    {
        return $this->response(NickHandoverAutomation::startChange($id, $request->validate([
            'instance' => 'required|uuid', 'changeId' => 'required|uuid',
        ])));
    }

    public function complete(Request $request, int $id): JsonResponse
    {
        return $this->response(NickHandoverAutomation::complete($id, $request->validate([
            'instance' => 'required|uuid', 'changeId' => 'sometimes|nullable|uuid',
            'outcome' => 'required|in:changed,failed,unknown,invalid',
            'message' => 'sometimes|nullable|string|max:1000',
        ])));
    }
}
