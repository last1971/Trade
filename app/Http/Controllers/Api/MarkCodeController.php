<?php

namespace App\Http\Controllers\Api;

use App\Interfaces\IMarkCodeDocument;
use App\Invoice;
use App\MarkCode;
use App\Services\Marking\ChzOutboxService;
use App\Services\Marking\MarkCodeChzService;
use App\Services\MarkCodeService;
use App\Services\Marking\MarkCodeTransferService;
use App\TransferOut;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MarkCodeController extends ModelController
{
    /**
     * Документы, по которым коды маркировки уезжают покупателю.
     * Вид передачи и причина вывода живут в самих моделях, не здесь.
     */
    private const DOCUMENTS = [
        'invoice' => Invoice::class,
        'transfer-out' => TransferOut::class,
    ];

    public function __construct()
    {
        parent::__construct(MarkCodeService::class);
    }

    public function markAsTransferred(Request $request, MarkCodeTransferService $service)
    {
        $count = $service->markAsTransferred($this->document($request));

        return ['count' => $count];
    }

    public function unmarkAsTransferred(Request $request, MarkCodeTransferService $service)
    {
        $count = $service->unmarkAsTransferred($this->document($request));

        return ['count' => $count];
    }

    /** Состояние пометки: какую кнопку показывать в карточке документа. */
    public function transferState(Request $request, MarkCodeTransferService $service)
    {
        return $service->state($this->document($request));
    }

    /**
     * Найти код по КИ — чтобы со сканера попадать сразу в карточку.
     * Скан разбирает фронт (helpers/markScan.js, единственная читалка КМ
     * в этом приложении), сюда приходит уже чистый КИ.
     *
     * Не нашли — нормальный ответ, а не ошибка: кода может не быть в нашей
     * базе (чужой, ещё не принят приходом), и человеку надо сказать именно это.
     */
    public function find(Request $request)
    {
        $ki = trim((string)$request->input('ki', ''));
        if ($ki === '') {
            return ['found' => false, 'message' => 'Код не указан'];
        }

        $code = MarkCode::where('KI', $ki)->first();
        if (!$code) {
            return ['found' => false, 'ki' => $ki, 'message' => 'Такого кода нет в базе: ' . $ki];
        }
        return ['found' => true, 'ki' => $ki, 'id' => intval($code->MARKCODE)];
    }

    /**
     * Что о коде знает ГИС МТ — для карточки кода. Наши данные и данные ЧЗ
     * расходятся штатно (у нас «выведен» значит «продан»), поэтому показываем
     * оба источника рядом, а не пытаемся их слить.
     */
    public function chzInfo(int $id, MarkCodeChzService $service)
    {
        return $service->info(trim((string)MarkCode::findOrFail($id)->KI));
    }

    /** То же для кода, которого в нашей базе нет: отсканировали — спрашиваем ЧЗ напрямую. */
    public function chzInfoByCode(Request $request, MarkCodeChzService $service)
    {
        return $service->info($request->validate(['code' => 'required|string|max:255'])['code']);
    }

    /** Этикетки PDF: выбранные наши коды и/или отсканированные. Печатается то, что ЧЗ числит за нами. */
    public function labels(Request $request, MarkCodeChzService $service)
    {
        $data = $request->validate([
            'ids' => 'array',
            'ids.*' => 'integer',
            'codes' => 'array',
            'codes.*' => 'string|max:255',
            'template' => 'sometimes|string|in:35x61,35x61-name,35x61-quantity,35x61-name-quantity',
        ]);
        return $service->labels($data['ids'] ?? [], $data['codes'] ?? [], $data['template'] ?? '35x61');
    }

    /** Вернуть снятый с отправки код в очередь — прямо из его карточки. */
    public function unskip(int $id, ChzOutboxService $outbox)
    {
        $code = MarkCode::findOrFail($id);
        return ['returned' => $outbox->unskip([trim((string)$code->KI)])];
    }

    private function document(Request $request): IMarkCodeDocument
    {
        $data = $request->validate([
            'document' => ['required', Rule::in(array_keys(self::DOCUMENTS))],
            'document_id' => 'required|integer',
        ]);

        $model = self::DOCUMENTS[$data['document']];

        return $model::with('buyer')->findOrFail($data['document_id']);
    }
}
