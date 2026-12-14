<?php
// Run from the Bitrix document root: php tests/ycp-stock.php
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$_SERVER['DOCUMENT_ROOT'] = getcwd();
define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
define('DisableEventsCheck', true);
ob_start();
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

foreach (['sale', 'catalog', 'yandex.market'] as $module) {
    if (!Loader::includeModule($module)) {
        throw new RuntimeException("Module unavailable: $module");
    }
}
$report = [
    'trace' => Option::get('catalog', 'default_quantity_trace', 'N'),
    'storeControl' => Bitrix\Sale\Configuration::useStoreControl(),
    'skipStock' => Option::get('yandex.market', 'SELL_WITHOUT_STOCK_CHECK', 'N'),
];
try {
    // Exercise the installed module without calling handle(), save() or sending requests.
    $check = new Yandex\Market\Checkout\Handlers\CheckBasketHandler();
    $orders = new Yandex\Market\Checkout\Handlers\OrdersHandler();
    $stock = new ReflectionMethod($check, 'getWarehouseAvailability');
    $validate = new ReflectionMethod($orders, 'checkInventoryConflicts');
    $stock->setAccessible(true);
    $validate->setAccessible(true);
    foreach ([245922, 316426] as $id) {
        $product = Bitrix\Catalog\ProductTable::getById($id)->fetch();
        $report['products'][$id] = array_intersect_key($product, array_flip([
            'QUANTITY', 'QUANTITY_RESERVED', 'AVAILABLE', 'QUANTITY_TRACE', 'CAN_BUY_ZERO',
        ]));
        $report['products'][$id]['check'] = $stock->invoke($check, $id, '1')['warehouses'];
    }
    $excess = 1 + max(0, (int)$report['products'][245922]['QUANTITY']);
    foreach (['single' => [245922 => 1], 'packed' => [245922 => 1, 316426 => 1],
              'multiple' => [245922 => 2, 316426 => 1],
              'twoProducts' => [245922 => 1, 8589 => 1, 316426 => 2],
              'wrongPrice' => [245922 => 1, 316426 => 1],
              'excess' => [245922 => $excess, 316426 => 1]] as $case => $quantities) {
        $order = Bitrix\Sale\Order::create('s1', null, 'RUB');
        $order->setPersonTypeId(1);
        $basket = Bitrix\Sale\Basket::create('s1');
        $expected = [];
        foreach ($quantities as $id => $quantity) {
            // Identical synthetic prices isolate quantity checks.
            $item = $basket->createItem('catalog', $id);
            foreach (['QUANTITY' => $quantity, 'BASE_PRICE' => 100, 'PRICE' => 100,
                      'CUSTOM_PRICE' => 'Y', 'CURRENCY' => 'RUB', 'LID' => 's1'] as $field => $value) {
                $item->setFieldNoDemand($field, $value);
            }
            $expected[] = ['id' => (string)$id, 'regular_price' => 100, 'final_price' => 100];
        }
        if ($case === 'wrongPrice') {
            $expected[1]['final_price'] = 99;
        }
        $result = $order->setBasket($basket);
        if (!$result->isSuccess()) {
            throw new RuntimeException('Cannot attach diagnostic basket');
        }
        $report['conflicts'][$case] = $validate->invoke($orders, $order, '1', $expected, $quantities);
    }
    $pack = $report['products'][316426];
    $report['stockReadyForTwo'] = ($pack['check'][0]['available_quantity'] ?? 0) >= 2
        && $report['conflicts']['packed'] === [] && $report['conflicts']['multiple'] === []
        && $report['conflicts']['twoProducts'] === [];
    $report['excessRejected'] = in_array(245922, array_map('intval',
        array_column($report['conflicts']['excess']['items'] ?? [], 'id')), true);
    // A stock conflict would mask a price error.
    $report['priceRejected'] = $report['conflicts']['packed'] === []
        ? array_map('intval', array_column($report['conflicts']['wrongPrice']['items'] ?? [], 'id')) === [316426]
        : null;
    $report['pass'] = $report['stockReadyForTwo'] && $report['excessRejected'] && $report['priceRejected'];
} catch (Throwable $e) {
    $report['error'] = [get_class($e), basename($e->getFile()), $e->getLine()];
}
ob_end_clean();
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

exit(!empty($report['pass']) ? 0 : 1);
