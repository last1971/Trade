<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Marking\Division\DivisionService;
use Illuminate\Http\Request;

class MarkDivisionController extends Controller
{
    public function __construct(private DivisionService $service)
    {
    }

    public function show(int $id)
    {
        return ['operation' => optional($this->service->latest($id))->progress()];
    }

    public function start(Request $request, int $id)
    {
        $data = $request->validate([
            'requestId' => 'required|uuid', 'quantities' => 'required|array|min:1|max:500',
            'quantities.*' => ['required', 'regex:/^[1-9][0-9]*$/D'],
        ]);
        return ['operation' => $this->service->start($id, $data['requestId'], $data['quantities'],
            $request->user()->name)->progress()];
    }

    public function resume(int $id, string $operationId)
    {
        return ['operation' => $this->service->resume($id, $operationId)->progress()];
    }
}
