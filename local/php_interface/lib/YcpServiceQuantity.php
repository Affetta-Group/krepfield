<?php

namespace Krepfield;

use Bitrix\Catalog\ProductTable;
use Bitrix\Catalog\StoreProductTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Bitrix\Main\EventResult;
use Bitrix\Sale\Configuration;
use Bitrix\Sale\Order;
use Bitrix\Sale\ResultError;
use Yandex\Market\Checkout\Handlers\OrdersHandler;

final class YcpServiceQuantity
{
    private const SERVICE = 316426;
    private const STORE = 1;
    private static $orderId = '';
    private static $units = 0;
    private static $installed = false;

    public static function register(): void
    {
        $manager = EventManager::getInstance();
        $manager->addEventHandler('yandex.market', 'OnCheckBasketResponse', [self::class, 'onBasket']);
        $manager->addEventHandler('sale', 'OnSaleOrderBeforeSaved', [self::class, 'guardOrder']);
    }

    private static function isService(): bool
    {
        if (Configuration::useStoreControl()
            || Option::get('yandex.market', 'USE_GENERAL_STOCK_ONLY', 'N') === 'Y'
            || Option::get('yandex.market', 'SELL_WITHOUT_STOCK_CHECK', 'N') === 'Y'
            || Option::get('yandex.market', 'YAKIT_PRODUCT_ID_FIELD', 'ID') !== 'ID') {
            return false;
        }
        $product = ProductTable::getById(self::SERVICE)->fetch();
        if (!$product || $product['AVAILABLE'] !== 'Y' || $product['QUANTITY_TRACE'] !== 'N'
            || $product['CAN_BUY_ZERO'] !== 'Y' || (float)$product['QUANTITY'] !== 0.0
            || (float)$product['QUANTITY_RESERVED'] !== 0.0) {
            return false;
        }
        $store = StoreProductTable::getList([
            'filter' => ['=PRODUCT_ID' => self::SERVICE, '=STORE_ID' => self::STORE],
            'select' => ['AMOUNT', 'QUANTITY_RESERVED'],
        ])->fetch();
        return $store && (float)$store['AMOUNT'] === 0.0 && (float)$store['QUANTITY_RESERVED'] === 0.0;
    }

    public static function onBasket(Event $event): ?EventResult
    {
        self::$units = 0;
        self::$orderId = '';
        if (Context::getCurrent()->getSite() !== 's1') {
            return null;
        }
        $request = $event->getParameter('request');
        $items = $event->getParameter('response')['items'] ?? [];
        $products = [];
        $services = [];
        foreach ($items as $index => $item) {
            $id = (int)($item['id'] ?? 0);
            if ($id === self::SERVICE) {
                $services[] = $index;
            } elseif ($id > 0) {
                $products[$id] = true;
            }
        }
        $count = count($products);
        if ($event->getParameter('delivery') !== null && !empty($request['order_id'])) {
            // Order pricing has quantities but no warehouse rows. Never alter prices.
            self::$orderId = (string)$request['order_id'];
            if (!$count || count($services) !== 1 || (float)($items[$services[0]]['quantity'] ?? 0) !== (float)$count
                || (string)$event->getParameter('warehouse_id') !== (string)self::STORE || !self::isService()) {
                return null;
            }
            self::$units = $count;
            if (!self::$installed) {
                ProductTable::getEntity()->getField('QUANTITY')->addFetchDataModifier([self::class, 'readQuantity']);
                self::$installed = true;
            }
            return null;
        }

        if (!$count || count($services) !== 1 || !self::isService()) {
            return null;
        }
        $index = $services[0];
        foreach ($items[$index]['warehouses'] ?? [] as $key => $store) {
            if ((string)$store['id'] === (string)self::STORE && $store['available_quantity'] === 0) {
                $items[$index]['warehouses'][$key]['available_quantity'] = $count;
                return new EventResult(EventResult::SUCCESS, ['items' => $items]);
            }
        }
        return null;
    }

    public static function readQuantity($value, $query, $row)
    {
        // Only the single inventory read in yandex.market 3.4.24. Never affect other reads or writes.
        if (!self::$units || (int)($row['ID'] ?? 0) !== self::SERVICE || !is_numeric($value)
            || (float)$value !== 0.0 || $query->getSelect() !== ['ID', 'QUANTITY']) {
            return $value;
        }
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
            if (($frame['class'] ?? '') === OrdersHandler::class && $frame['function'] === 'checkInventoryConflicts') {
                $quantity = self::$units;
                self::$units = 0;
                return $quantity;
            }
        }
        return $value;
    }

    public static function guardOrder(Event $event): ?EventResult
    {
        $order = $event->getParameter('ENTITY');
        if (self::$orderId === '' || !$order instanceof Order || $order->getId()
            || $order->getSiteId() !== 's1' || (string)$order->getField('XML_ID') !== self::$orderId) {
            return null;
        }
        self::$units = 0;
        $products = [];
        $services = [];
        foreach ($order->getBasket() as $item) {
            if ((int)$item->getProductId() === self::SERVICE) {
                $services[] = (float)$item->getQuantity();
            } elseif ($item->getQuantity() > 0) {
                $products[$item->getProductId()] = true;
            }
        }
        if (!$products || $services !== [(float)count($products)]) {
            return new EventResult(EventResult::ERROR, new ResultError(
                'Проверьте количество услуг упаковки в корзине.', 'KF_YCP_PACKAGING'
            ));
        }
        return null;
    }
}
