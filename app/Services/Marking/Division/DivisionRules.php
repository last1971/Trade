<?php

namespace App\Services\Marking\Division;

use App\Services\Marking\MarkingException;

/** Правила деления; используются перед выпуском и повторно под блокировкой записи. */
class DivisionRules
{
    public const MAX_CHILDREN = 500;

    public function quantities(array $values, int $available): array
    {
        if (!$values || count($values) > self::MAX_CHILDREN) {
            throw new MarkingException('Укажите от 1 до 500 новых марок');
        }
        $result = [];
        $left = $available - 1;
        foreach ($values as $value) {
            if ((!is_int($value) && !(is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value)))
                || $value < 1 || $value > $left) {
                throw new MarkingException('Допустимы только целые положительные количества; на исходной марке должна остаться хотя бы 1 шт.');
            }
            $result[] = (int)$value;
            $left -= (int)$value;
        }
        return $result;
    }

    public function parent(array $code, ?int $expected = null): void
    {
        if (!isset($code['QUANTITY']) || (int)$code['QUANTITY'] < 2) {
            throw new MarkingException('Для деления нужно подтверждённое количество больше 1 шт.');
        }
        if ($expected !== null && (int)$code['QUANTITY'] !== $expected) {
            throw new MarkingException('Количество исходной марки изменилось. Выпущенные марки сохранены, деление остановлено.');
        }
        if ((int)$code['STATUS'] !== 5 || (int)($code['TRANSFER_TYPE'] ?? 0) !== 0) {
            throw new MarkingException('Делить можно свободную марку в обороте');
        }
        foreach (['REALPRICECODE', 'REALPRICEFCODE', 'SHOPLOGCODE', 'SPISID', 'SPISSKLADCODE', 'SPISSHOPCODE'] as $field) {
            if (!empty($code[$field])) throw new MarkingException('Марка привязана к документу и недоступна для деления');
        }
        if (!preg_match('/^[0-9]{14}$/D', trim((string)($code['GTIN'] ?? '')))
            || strpos((string)($code['KM_FULL'] ?? ''), chr(29)) === false) {
            throw new MarkingException('Для деления нужны GTIN и полный код исходной марки с криптохвостом');
        }
    }

    public function chz(array $answer, int $expected): void
    {
        $code = $answer['code'] ?? [];
        if (empty($answer['ok']) || empty($code['known']) || empty($code['ours'])
            || ($code['status'] ?? '') !== 'INTRODUCED') {
            throw new MarkingException($answer['error'] ?? 'ЧЗ не подтвердил, что марка принадлежит нам и находится в обороте');
        }
        if (!isset($code['quantity']) || !is_int($code['quantity']) || $code['quantity'] !== $expected) {
            throw new MarkingException('Количество в нашей базе и ЧЗ не совпадает или не подтверждено');
        }
    }
}
