<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WorkList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Startseite: die Arbeitsliste aus Fahrten und Belegen (siehe WorkList). */
class WorkListController extends Controller
{
    public function __invoke(Request $request, WorkList $list): JsonResponse
    {
        $data = $request->validate(['range' => ['nullable', Rule::in(WorkList::RANGES)]], ['range.in' => 'Diesen Zeitraum gibt es nicht.']);

        return response()->json($list->page($request->user()->role, max(1, (int) $request->query('page', 1)), $data['range'] ?? 'woche'));
    }
}
