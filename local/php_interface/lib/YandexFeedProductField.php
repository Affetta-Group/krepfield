<?php

namespace Krepfield\YandexFeed;

use Bitrix\Iblock\Template\Functions\FunctionBase;

final class ProductField extends FunctionBase
{
    public function calculate(array $parameters)
    {
        return match ($parameters[0] ?? null) {
            'standard' => $this->standard($parameters[1] ?? null),
            'thread' => $this->thread($parameters[1] ?? null),
            'length_mm' => $this->lengthInMillimetres($parameters[1] ?? null, $parameters[2] ?? null, $parameters[3] ?? null),
            'sale_form' => $this->saleForm($parameters[1] ?? null, $parameters[2] ?? null, $parameters[3] ?? null, $parameters[4] ?? null),
            default => '',
        };
    }

    private function standard($value): string
    {
        if (!is_string($value) || !preg_match('/\A\s*(?:DIN|ISO|ART)\s+\d/iu', $value)) {
            return '';
        }

        return trim($value);
    }

    private function thread($value): string
    {
        if (!is_string($value) || !preg_match('/\A\s*[MМ]\s*(\d+(?:[.,]\d+)?)(?=\s*(?:[xх×]|\z))/iu', $value, $matches)) {
            return '';
        }

        return 'М' . str_replace(',', '.', $matches[1]);
    }

    private function lengthInMillimetres($length, $labelledQuantity, $standard): string
    {
        if ($this->standard($standard) === '' || Measure::parse($labelledQuantity, 'м') !== '') {
            return '';
        }

        if (!is_string($length) || !preg_match('/\A\d+(?:[.,]\d+)?\z/', trim($length))) {
            return '';
        }

        $number = str_replace(',', '.', trim($length));

        return (float) $number > 0 ? $number : '';
    }

    private function saleForm($name, $unit, $labelledQuantity, $packaging): string
    {
        if ($unit === 'м') {
            return 'отрез';
        }

        if ($unit !== 'шт' || !is_string($name)) {
            return '';
        }

        if (preg_match('/\(набор\)|\A(?:комплект|набор)\b/iu', $name)) {
            return 'комплект';
        }

        if ((is_string($packaging) && trim($packaging) !== '') || (int) Measure::parse($labelledQuantity, 'шт') > 1) {
            return 'упаковка';
        }

        $metres = Measure::parse($labelledQuantity, 'м');
        if ($metres !== '' && preg_match('/\b(?:трос|цепь)\b/iu', $name)
            && str_ends_with(trim(str_replace(',', '.', $name)), '-' . $metres)) {
            return 'упаковка';
        }

        return 'штука';
    }
}
