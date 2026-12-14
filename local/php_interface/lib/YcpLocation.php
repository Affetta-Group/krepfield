<?php

namespace Krepfield;

use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Bitrix\Sale\Location\LocationTable;
use Bitrix\Sale\Order;

final class YcpLocation
{
    private static $orderId = '';
    private static $address = [];

    public static function register(): void
    {
        $manager = EventManager::getInstance();
        $manager->addEventHandler('yandex.market', 'OnCheckBasketResponse', [self::class, 'captureDelivery']);
        $manager->addEventHandler('sale', 'OnSaleOrderBeforeSaved', [self::class, 'fillLocation']);
    }

    // Only the order creation branch includes delivery in the pricing event.
    public static function captureDelivery(Event $event): void
    {
        $delivery = $event->getParameter('delivery');
        $request = $event->getParameter('request');
        self::$orderId = is_scalar($request['order_id'] ?? null) ? (string)$request['order_id'] : '';
        self::$address = is_array($delivery['address'] ?? null) ? $delivery['address'] : [];
    }

    public static function fillLocation(Event $event): void
    {
        $order = $event->getParameter('ENTITY');
        if (self::$orderId === '' || !self::$address || !$order instanceof Order || $order->getId()
            || $order->getSiteId() !== 's1' || (int)$order->getPersonTypeId() !== 1
            || $order->getField('XML_ID') !== self::$orderId) {
            return;
        }

        $props = $order->getPropertyCollection();
        $location = $props->getItemByOrderPropertyCode('LOCATION');
        if (!$location || $location->getValue()) {
            return;
        }

        $address = self::$address;
        self::$address = [];
        $city = is_string($address['city'] ?? null) ? trim($address['city']) : '';
        $locality = is_string($address['locality'] ?? null) ? trim($address['locality']) : '';
        $region = is_string($address['region'] ?? null) ? trim($address['region']) : '';
        if ($city === '' && $locality === '') {
            return;
        }

        if ($city !== '' && $region === '' && mb_strtolower($city) !== mb_strtolower($locality)) {
            $region = $locality;
        }
        $code = self::resolve($city ?: $locality, $region);
        if ($code !== null) {
            $location->setValue($code);
            return;
        }

        // Preserve the text for fulfilment when there is no unique directory entry.
        $street = $props->getItemByOrderPropertyCode('ADDRESS');
        if ($street) {
            $value = (string)$street->getValue();
            $parts = [];
            foreach (array_unique([$region, $locality, $city]) as $part) {
                if ($part !== '' && mb_stripos($value, $part) === false) {
                    $parts[] = $part;
                }
            }
            if ($parts) {
                $parts[] = $value;
                $street->setValue(implode(', ', array_filter($parts, 'strlen')));
            }
        }
    }

    private static function resolve(string $place, string $region): ?string
    {
        $names = [];
        foreach (explode(',', $place . ',' . $region) as $part) {
            $name = preg_replace('/^(?:г\.|город\s+)\s*/iu', '', trim($part));
            $name = preg_replace('/\s+обл\.?$/iu', ' область', $name);
            if ($name !== '' && mb_strtolower($name) !== 'россия') {
                $names[mb_strtolower($name)] = $name;
            }
        }
        if (!$names || count($names) > 2) {
            return null;
        }

        $rows = LocationTable::getList([
            'filter' => [
                '=COUNTRY_ID' => 1, // Россия в справочнике Krepfield
                '=NAME.LANGUAGE_ID' => 'ru',
                '=NAME.NAME' => array_values($names),
                '=TYPE.CODE' => ['CITY', 'VILLAGE', 'REGION'],
            ],
            'select' => ['ID', 'CODE', 'REGION_ID', 'KIND' => 'TYPE.CODE'],
        ])->fetchAll();

        $regions = [];
        $places = [];
        foreach ($rows as $row) {
            if ($row['KIND'] === 'REGION') {
                $regions[] = $row['ID'];
            } else {
                $places[] = $row;
            }
        }
        if (count($regions) !== count($names) - 1) {
            return null;
        }
        if ($regions) {
            $places = array_values(array_filter($places, static function ($row) use ($regions) {
                return $row['REGION_ID'] === $regions[0];
            }));
        }

        return count($places) === 1 ? $places[0]['CODE'] : null;
    }
}
