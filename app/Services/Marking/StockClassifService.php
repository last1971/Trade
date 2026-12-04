<?php

namespace App\Services\Marking;

use App\CertificateGood;
use App\Good;
use App\GoodClassif;
use App\GoodName;
use App\MarkCode;
use App\Services\MarketplaceService;
use App\Services\Replenish\ReplenishRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * «Разгребание склада»: стоимость остатка по приходным ценам партий,
 * отсортированная по деньгам, с фильтрами-«проблемами» (маркировка, сертификаты).
 *
 * Полный расчёт стоимости по складу — ~2.5 мин (580k PR_META × 1.5M FIFO_T),
 * поэтому тяжёлая часть считается командой stock:classif и лежит в кэше;
 * классификация и сертификаты читаются живьём — вердикт сразу меняет список.
 * Firebird только читается, никаких новых таблиц/процедур.
 */
class StockClassifService
{
    public const CACHE_SNAP = 'stock-classif:snap';
    public const CACHE_UPDATED_AT = 'stock-classif:updated_at';
    public const CACHE_RUNNING = 'stock-classif:running';

    public function __construct(private ReplenishRepository $stock)
    {
    }

    /**
     * Пересчитать снапшот стоимости остатка (склад s_s=0 или магазин s_s=1 —
     * по config marking.stock_mode) в кэш.
     * Зовётся только из artisan stock:classif — долгий (~2.5 мин).
     */
    public function refresh(): int
    {
        // Режим инсталляции: опт считает по SKLAD, магазин — по SHOPSKLAD (та же пара GOODSCODE/QUAN).
        $ss = StockMode::ss();

        // Остаток и стоимость по приходным ценам партий (ядро из спеки S11), дата самой старой партии с остатком.
        // База в 1-м диалекте Firebird — CAST AS NUMERIC(15,2) недоступен, округляем здесь.
        $values = [];
        $lastIn = [];
        $rows = DB::connection('firebird')->select(
            'select pm.goodscode,
                    sum(pm.quan - coalesce(f.q, 0)) as ost,
                    sum((pm.quan - coalesce(f.q, 0)) * pm.price) as val,
                    min(case when pm.quan - coalesce(f.q, 0) > 0 then pm.data end) as last_in
             from pr_meta pm
             left join (select pr_meta_in_id, sum(quan) as q from fifo_t group by pr_meta_in_id) f
                    on f.pr_meta_in_id = pm.id
             where pm.p_r = 0 and pm.s_s = ' . $ss . '
             group by pm.goodscode
             having sum(pm.quan - coalesce(f.q, 0)) > 0'
        );
        foreach ($rows as $row) {
            $values[intval($row->GOODSCODE)] = [floatval($row->OST), round(floatval($row->VAL), 2)];
            $lastIn[intval($row->GOODSCODE)] = $row->LAST_IN ? substr($row->LAST_IN, 0, 10) : null;
        }

        // Сверка с живым остатком SKLAD/SHOPSKLAD: у старых товаров расходы не покрыты FIFO_T,
        // и «приход − FIFO» даёт остаток-призрак (пример: APM-4150 — 6 шт при пустом складе).
        // Живой остаток — истина; стоимость ужимаем пропорционально (цены партионные).
        $sklad = DB::connection('firebird')
            ->select('select goodscode, quan from ' . ($ss === 1 ? 'shopsklad' : 'sklad'));
        $real = [];
        foreach ($sklad as $row) {
            $real[intval($row->GOODSCODE)] = floatval($row->QUAN);
        }
        foreach ($values as $code => [$ost, $val]) {
            $quan = $real[$code] ?? 0;
            if ($quan <= 0) {
                unset($values[$code]);
            } elseif ($quan < $ost) {
                $values[$code] = [$quan, round($val * $quan / $ost, 2)];
            }
        }

        // Непокрытые кодами штуки — готовая процедура (только товары из GOODS_CLASSIF).
        $uncovered = [];
        $rows = DB::connection('firebird')->select(
            "select goodscode, uncovered from MARK_UNCOVERED_STOCK($ss)"
        );
        foreach ($rows as $row) {
            $uncovered[intval($row->GOODSCODE)] = intval($row->UNCOVERED);
        }

        // Штуки под живыми свободными кодами — для сверки с остатком.
        // Именно SUM(QUANTITY), не COUNT: количественный код кроет N штук.
        $codes = MarkCode::query()
            ->free()
            ->selectRaw('GOODSCODE, SUM(QUANTITY) AS CNT')
            ->groupBy('GOODSCODE')
            ->pluck('CNT', 'GOODSCODE')
            ->map(fn($cnt) => intval($cnt))
            ->all();

        Cache::put(self::CACHE_SNAP, [
            'values' => $values,
            'lastIn' => $lastIn,
            'uncovered' => $uncovered,
            'codes' => $codes,
            'mp' => $this->marketplaceMap(),
            'categories' => $this->categoryMap(array_keys($values)),
        ]);
        Cache::put(self::CACHE_UPDATED_AT, now()->format('Y-m-d H:i'));

        return count($values);
    }

    /**
     * Карта «товар → маркетплейсы» из Nest-сервиса (sku-list).
     * GOODSCODE = числовой префикс SKU ("498824-1000" → 498824).
     * Если сервис недоступен — его данные берутся из прошлого снапшота.
     *
     * @return array [goodscode => ['ozon', 'wb']]
     */
    private function marketplaceMap(): array
    {
        $previous = Cache::get(self::CACHE_SNAP)['mp'] ?? [];
        $map = [];
        foreach (['ozon', 'wb'] as $service) {
            try {
                $skus = app(MarketplaceService::class)->skuList($service);
                foreach ($skus as $sku) {
                    $goodscode = intval($sku);
                    if ($goodscode > 0 && !in_array($service, $map[$goodscode] ?? [])) {
                        $map[$goodscode][] = $service;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("stock:classif: sku-list {$service} недоступен, беру прошлый снапшот: " . $e->getMessage());
                foreach ($previous as $goodscode => $services) {
                    if (in_array($service, $services) && !in_array($service, $map[$goodscode] ?? [])) {
                        $map[$goodscode][] = $service;
                    }
                }
            }
        }
        return $map;
    }

    /**
     * Карта «товар → [категория, подкатегория]» из GOODS для товаров снапшота —
     * чтобы фильтровать список по категории/подкатегории без запросов на каждую страницу.
     *
     * @param array<int, int> $codes
     * @return array<int, array{0: int, 1: int|null}>
     */
    private function categoryMap(array $codes): array
    {
        $map = [];
        foreach (array_chunk($codes, 1000) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            $rows = DB::connection('firebird')->select(
                "select goodscode, categorycode, subcategory_id from goods where goodscode in ($in)"
            );
            foreach ($rows as $row) {
                $map[intval($row->GOODSCODE)] = [
                    intval($row->CATEGORYCODE),
                    $row->SUBCATEGORY_ID !== null ? intval($row->SUBCATEGORY_ID) : null,
                ];
            }
        }

        return $map;
    }

    /**
     * Дерево категорий, реально присутствующих в снапшоте (не все 133), с их
     * подкатегориями — для селектов фильтра на странице.
     *
     * @return array<int, array{code: int, name: string, subcategories: array<int, array{id: int, name: string}>}>
     */
    public function categories(): array
    {
        $snap = Cache::get(self::CACHE_SNAP);
        if (!$snap || empty($snap['categories'])) {
            return [];
        }

        $catCodes = [];
        $subIds = [];
        foreach ($snap['categories'] as [$cat, $sub]) {
            if ($cat) {
                $catCodes[$cat] = true;
            }
            if ($sub) {
                $subIds[$sub] = true;
            }
        }
        if (empty($catCodes)) {
            return [];
        }

        $db = DB::connection('firebird');
        $cats = $db->select('select categorycode, category from CATEGORY where categorycode in ('
            . implode(',', array_keys($catCodes)) . ') order by category');

        $subsByCat = [];
        if (!empty($subIds)) {
            $subs = $db->select('select id, categorycode, subcategory from SUBCATEGORY where id in ('
                . implode(',', array_keys($subIds)) . ') order by subcategory');
            foreach ($subs as $s) {
                $subsByCat[intval($s->CATEGORYCODE)][] = ['id' => intval($s->ID), 'name' => $s->SUBCATEGORY];
            }
        }

        $out = [];
        foreach ($cats as $c) {
            $code = intval($c->CATEGORYCODE);
            $out[] = [
                'code' => $code,
                'name' => $c->CATEGORY,
                'subcategories' => $subsByCat[$code] ?? [],
            ];
        }

        return $out;
    }

    /**
     * Страница списка: фильтр «проблем», сортировка по стоимости, пагинация
     * поверх снапшота; имена и классификация — только для строк страницы.
     */
    /**
     * Коды товаров «не проверяли» (нет ни одной строки GOODS_CLASSIF) из снапшота
     * склада, по убыванию стоимости остатка — та же выборка, что даёт список на
     * экране «Разгребание склада». Источник для команды авто-классификации.
     *
     * $exclude — коды, которые уже где-то в работе (например, лежат в подборе на
     * ревью): их пропускаем, чтобы добрать следующую пачку свежих товаров.
     *
     * @param array<int, int> $exclude
     * @return array<int, int>
     */
    public function uncheckedCodes(int $limit, array $exclude = []): array
    {
        $snap = Cache::get(self::CACHE_SNAP);
        if (!$snap) {
            return [];
        }
        $values = $snap['values'];
        $classif = $this->classifMap();
        $excluded = array_flip($exclude);
        uasort($values, fn($a, $b) => $b[1] <=> $a[1]);

        $codes = [];
        foreach (array_keys($values) as $code) {
            if (!isset($classif[$code]) && !isset($excluded[$code])) {
                $codes[] = $code;
                if (count($codes) >= $limit) {
                    break;
                }
            }
        }

        return $codes;
    }

    /**
     * Классификация живьём: GOODSCODE → MAX(MARK_REQUIRED). Общий источник для
     * list() (фильтр «подлежит»/«не проверяли») и uncheckedCodes() — без дублей.
     *
     * @return array<int, int>
     */
    private function classifMap(): array
    {
        return GoodClassif::query()
            ->selectRaw('GOODSCODE, MAX(MARK_REQUIRED) AS MR')
            ->groupBy('GOODSCODE')
            ->pluck('MR', 'GOODSCODE')
            ->map(fn($mr) => intval($mr))
            ->all();
    }

    /**
     * @param bool $all весь список без нарезки на страницы (выгрузка в Excel)
     */
    public function list(Request $request, bool $all = false): array
    {
        $snap = Cache::get(self::CACHE_SNAP);
        if (!$snap) {
            return ['data' => [], 'total' => 0, 'updated_at' => null];
        }
        $values = $snap['values'];
        $uncovered = $snap['uncovered'];
        $codes = $snap['codes'];
        $mp = $snap['mp'] ?? [];
        $cats = $snap['categories'] ?? [];

        // Классификация живьём: MAX(MARK_REQUIRED) по товару (строк — сотни).
        $classif = $this->classifMap();

        // Товары с действующим сертификатом (MySQL, живьём).
        $certified = CertificateGood::query()
            ->whereHas('certificate', function ($query) {
                $query->where(function ($query) {
                    $query->whereNull('date_to')->orWhere('date_to', '>=', today());
                });
            })
            ->pluck('good_id')
            ->flip()
            ->all();

        // Именованные «проблемы»; следующая (например, по качеству фото) — ещё одна строка.
        // Для «подлежит» кроме снапшотного UNCOVERED смотрим «кодов < остатка»:
        // свежий вердикт «подлежит» ещё не пересчитан процедурой (UNCOVERED=0),
        // но кодов у товара нет — он должен остаться в списке проблемным.
        $problems = [
            'marking' => fn(int $code) => !isset($classif[$code])
                || ($classif[$code] === 1
                    && (($uncovered[$code] ?? 0) > 0 || ($codes[$code] ?? 0) < $values[$code][0])),
            'noCert' => fn(int $code) => !isset($certified[$code]),
        ];
        $enabled = array_intersect($request->input('problems', []), array_keys($problems));

        // Поиск по имени/коду — тот же механизм, что на странице Товары.
        $found = null;
        if (trim($request->input('search', '')) !== '') {
            $found = GoodName::query()
                ->where('NAME', 'CONTAINING', GoodName::normalize($request->input('search')))
                ->pluck('GOODSCODE')
                ->flip()
                ->all();
        }

        // Фильтр по маркетплейсу: ozon/wb — конкретный, any — на любом, none — нет ни на одном.
        $marketplace = $request->input('marketplace', '');

        // Фильтры по категории/подкатегории (из снапшота) и статусу разбора.
        $category = intval($request->input('category', 0));
        $subcategory = intval($request->input('subcategory', 0));
        $status = $request->input('status', 'all'); // all | checked | unchecked

        uasort($values, fn($a, $b) => $b[1] <=> $a[1]);

        $list = [];
        foreach (array_keys($values) as $code) {
            if ($found !== null && !isset($found[$code])) {
                continue;
            }
            if ($category && ($cats[$code][0] ?? 0) !== $category) {
                continue;
            }
            if ($subcategory && ($cats[$code][1] ?? null) !== $subcategory) {
                continue;
            }
            if ($status === 'unchecked' && isset($classif[$code])) {
                continue;
            }
            if ($status === 'checked' && !isset($classif[$code])) {
                continue;
            }
            if ($marketplace === 'any' && empty($mp[$code])) {
                continue;
            }
            if ($marketplace === 'none' && !empty($mp[$code])) {
                continue;
            }
            if (in_array($marketplace, ['ozon', 'wb']) && !in_array($marketplace, $mp[$code] ?? [])) {
                continue;
            }
            $sick = [];
            foreach ($problems as $problem => $isSick) {
                if ($isSick($code)) {
                    $sick[] = $problem;
                }
            }
            if ($enabled && !array_intersect($enabled, $sick)) {
                continue;
            }
            $list[$code] = $sick;
        }

        $total = count($list);
        if (!$all) {
            $perPage = max(1, intval($request->input('itemsPerPage', 25)));
            $page = max(1, intval($request->input('page', 1)));
            $list = array_slice($list, ($page - 1) * $perPage, $perPage, true);
        }

        return [
            'data' => $this->hydrate($list, $values, $uncovered, $codes, $mp, $cats, $snap['lastIn'] ?? []),
            'total' => $total,
            'updated_at' => Cache::get(self::CACHE_UPDATED_AT),
        ];
    }

    /**
     * Прайс остатков по тем же фильтрам, что список. Свободно = остаток режима базы минус резерв
     * (ReplenishRepository::stock — та же формула, что в расчёте закупки; подобранное уже снято
     * с остатка); цена = средняя приходная цена остатка × коэффициент, руб. с НДС; датакод = «ГГ+»
     * по году самой старой партии с остатком, без даты «18+»; title = партномер из наименования, полное
     * наименование — в description (решения владельца 21.10 и 30.10.2026).
     * Без свободного остатка, с нулевой ценой или из PRICE_EXPORT_EXCLUDED — не в прайс.
     *
     * @return array [{code, title, description, dc, brand, available, price}]
     */
    public function priceList(Request $request, float $coef): array
    {
        $rows = $this->list($request, true)['data'];
        $excluded = array_fill_keys(array_map(
            fn($row) => intval($row->GOODSCODE),
            DB::connection('firebird')->select('select goodscode from PRICE_EXPORT_EXCLUDED')
        ), true);
        $rows = array_values(array_filter($rows,
            fn($row) => !isset($excluded[intval($row['GOODSCODE'])])
        ));
        $stock = $this->stock->stock(array_column($rows, 'GOODSCODE'));
        $own = StockMode::ss() === StockMode::SHOP ? 'retail' : 'warehouse';

        $result = [];
        foreach ($rows as $row) {
            $s = $stock[$row['GOODSCODE']] ?? null;
            $available = $s ? $s[$own] - $s['reserved'] : 0;
            if ($available <= 0 || $row['OST'] <= 0) {
                continue;
            }
            $price = round($row['VAL'] / $row['OST'] * $coef, 2);
            if ($price <= 0) {
                continue;
            }
            $result[] = [
                'code' => $row['GOODSCODE'],
                'title' => $this->partNumber($row['NAME']),
                'description' => $row['NAME'],
                'dc' => ($row['LAST_IN'] ? substr($row['LAST_IN'], 2, 2) : '18') . '+',
                'brand' => $row['PRODUCER'],
                'available' => $available,
                'price' => $price,
            ];
        }
        return $result;
    }

    /**
     * Партномер из наименования: самое длинное слово с латиницей и цифрой без кириллицы
     * («Микросхема INA215AIDCKR» → INA215AIDCKR). Не нашлось — наименование целиком.
     */
    private function partNumber(string $name): string
    {
        $best = '';
        foreach (preg_split('/[\s,;]+/u', $name) as $word) {
            $word = trim($word, '"\'.:');
            // Скобки по краям — только обрамляющие или непарные: «(L-KLS8…)» → L-KLS8…, «…00A(H)» цел
            if (preg_match('/^\((.*)\)$/u', $word, $m)) {
                $word = $m[1];
            }
            if (substr_count($word, '(') > substr_count($word, ')')) {
                $word = ltrim($word, '(');
            } elseif (substr_count($word, ')') > substr_count($word, '(')) {
                $word = rtrim($word, ')');
            }
            if (preg_match('/[A-Za-z]/', $word) && preg_match('/\d/', $word)
                && !preg_match('/\p{Cyrillic}/u', $word) && mb_strlen($word) > mb_strlen($best)) {
                $best = $word;
            }
        }
        return $best !== '' ? $best : trim($name);
    }

    /**
     * Собрать строки страницы: имена и строки GOODS_CLASSIF только по кодам страницы.
     *
     * @param array $list [goodscode => список проблем товара]
     */
    private function hydrate(
        array $list,
        array $values,
        array $uncovered,
        array $codes,
        array $mp,
        array $cats,
        array $lastIn
    ): array
    {
        if (!$list) {
            return [];
        }
        // Порциями: у Firebird в IN не больше 1500 значений, а выгрузка берёт весь список.
        $goods = collect();
        $classifs = collect();
        foreach (array_chunk(array_keys($list), 1000) as $chunk) {
            // Только код и имя: BLOB-поля карточки Firebird отдаёт построчно — на всём списке это минуты
            $goods = $goods->union(Good::query()
                ->select(['GOODSCODE', 'NAMECODE', 'PRODUCER'])
                ->with('name:NAMECODE,NAME')
                ->whereIn('GOODSCODE', $chunk)
                ->get()
                ->keyBy('GOODSCODE'));
            $classifs = $classifs->union(GoodClassif::query()
                ->whereIn('GOODSCODE', $chunk)
                ->orderByDesc('IS_PRIMARY')
                ->orderBy('GTIN')
                ->get()
                ->groupBy('GOODSCODE'));
        }

        $rows = [];
        foreach ($list as $code => $sick) {
            $good = $goods->get($code);
            $rows[] = [
                'GOODSCODE' => $code,
                'NAME' => $good && $good->name ? $good->name->NAME : '',
                'OST' => $values[$code][0],
                'VAL' => $values[$code][1],
                'LAST_IN' => $lastIn[$code] ?? null,
                'PRODUCER' => $good ? trim((string)$good->PRODUCER) : '',
                'UNCOVERED' => $uncovered[$code] ?? 0,
                'CODES' => $codes[$code] ?? 0,
                'mp' => $mp[$code] ?? [],
                'category' => $cats[$code][0] ?? 0,
                'subcategory' => $cats[$code][1] ?? null,
                'problem_marking' => in_array('marking', $sick),
                'problem_no_cert' => in_array('noCert', $sick),
                'classifs' => $classifs->get($code, collect())->values(),
            ];
        }
        return $rows;
    }
}
