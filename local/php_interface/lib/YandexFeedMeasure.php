<?php

namespace Krepfield\YandexFeed;

use Bitrix\Iblock\Template\Functions\FunctionBase;

final class Measure extends FunctionBase
{
    public function calculate(array $parameters)
    {
        return self::parse($parameters[0] ?? null, $parameters[1] ?? null);
    }

    public static function parse($value, $unit): string
    {
        if (!is_string($value) || !in_array($unit, ['шт', 'м'], true)) {
            return '';
        }

        if (!preg_match('/\A\s*([0-9]+(?:[.,][0-9]+)?)\s*(шт|м)\s*\z/u', $value, $matches)
            || $matches[2] !== $unit) {
            return '';
        }

        $number = str_replace(',', '.', $matches[1]);
        if ((float) $number <= 0 || ($unit === 'шт' && str_contains($number, '.'))) {
            return '';
        }

        return $number;
    }
}
