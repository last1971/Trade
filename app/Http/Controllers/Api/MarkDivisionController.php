<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\MarkDivision;
use App\Services\Marking\ChzOrderService;
use App\Services\Marking\MarkingException;
use App\Services\Marking\Division\DivisionService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MarkDivisionController extends Controller
{
    public function __construct(private DivisionService $service)
    {
    }

    public function show(int $id)
    {
        return ['operation' => optional($this->service->latest($id))->progress()];
    }

    public function labels(int $id, string $operationId, ChzOrderService $orders)
    {
        $operation = MarkDivision::where('markcode', $id)->findOrFail($operationId);
        if (!$operation->issuedLabelsReady()) throw new MarkingException('Выпуск новых марок ещё не завершён');

        // chunk=0: все коды именно этого заказа в одном PDF, без запроса количества в ГИС МТ.
        $pdf = $orders->pdfChunk($operation->order_id, 1, 0);
        return new Response((string)$pdf->getBody(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="division_' . $operation->id . '.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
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
