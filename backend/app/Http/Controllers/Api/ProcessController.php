<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ProcessList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Vorgänge: die Ansicht der Belege mit einer Zeile je Fahrt (siehe ProcessList). */
class ProcessController extends Controller
{
    public function index(Request $request, ProcessList $list): JsonResponse
    {
        $filter = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'view' => ['nullable', Rule::in(['laufende', 'zu_tun', 'nachfassen', 'abgeschlossen', 'abgesagt', 'alle'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'sort' => ['nullable', Rule::in(['departure', 'customer'])],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ], [
            'view.in' => 'Diese Ansicht gibt es nicht.',
            'from.date_format' => 'Bitte ein gültiges Datum eingeben.',
            'to.date_format' => 'Bitte ein gültiges Datum eingeben.',
        ]);

        return response()->json($list->page($filter, max(1, (int) $request->query('page', 1))));
    }

    /** Startseite: Zähler (zu tun, nachfassen, überfällige Zahlungen) und die dringendsten Vorgänge. */
    public function overview(ProcessList $list): JsonResponse
    {
        return response()->json($list->overview());
    }
}
