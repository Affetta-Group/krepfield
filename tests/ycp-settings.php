<?php
// Run from the Bitrix document root: php tests/ycp-settings.php
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Sale\PersonType;
use Bitrix\Sale\Registry;
use Yandex\Market\Checkout\OrderPropertyResolver;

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

$report = [];
foreach (['sale', 'catalog', 'yandex.market'] as $module) {
    if (!Loader::includeModule($module)) {
        throw new RuntimeException("Module unavailable: $module");
    }
    $report['versions'][$module] = Bitrix\Main\ModuleManager::getVersion($module);
}
foreach (['JWT_TOKEN', 'YANDEX_KIT_EXTERNAL_API_TOKEN', 'YANDEX_KIT_CREDENTIALS', 'YA_PAY_MERCHANT_ID'] as $key) {
    $report['present'][$key] = trim(Option::get('yandex.market', $key, '')) !== '';
}
$keys = [
    'YAKIT_PRODUCT_ID_FIELD', 'YAKIT_PRODUCT_IBLOCK_ID', 'YAKIT_PRODUCT_ID_PROPERTY',
    'YAKIT_PRODUCT_IMAGE_PROPERTY', 'USE_SKU', 'SKU_IBLOCK_ID', 'USE_GENERAL_STOCK_ONLY',
    'SELL_WITHOUT_STOCK_CHECK', 'DEFAULT_PRODUCT_QUANTITY', 'USE_ORDER_MAP_UNIQUENESS',
    'SEND_ORDER_EMAILS', 'YANDEX_KIT_DELIVERY_ID', 'YANDEX_KIT_PAY_SYSTEM_ID',
    'STATUS_ON_PLACED', 'STATUS_ON_PLACED_ON_DELIVERY', 'STATUS_ON_CANCEL', 'STATUS_ON_DELIVERED',
    'SHIPMENT_STATUS_ON_PLACED', 'SHIPMENT_STATUS_ON_PLACED_ON_DELIVERY',
    'SHIPMENT_STATUS_ON_CANCEL', 'SHIPMENT_STATUS_ON_DELIVERED',
    'AUTO_CANCEL_ON_STATUS_CHANGE', 'AUTO_CANCEL_STATUS', 'AUTO_COMPLETE_ON_STATUS_CHANGE',
    'SHOW_BUTTON', 'YAKIT_BASKET_PAGE_PATH', 'BUTTON_ANCHOR', 'YAKIT_BUTTON_INSERT_AFTER',
    'YAKIT_HIDE_ORIGINAL_BASKET_BUTTON', 'YAKIT_ORIGINAL_BASKET_BUTTON_SELECTOR',
    'PRODUCTS_PRICES_ENABLED', 'PRODUCTS_AVAILABILITY_STOCK_MODE',
];
foreach ($keys as $key) {
    $report['options'][$key] = Option::get('yandex.market', $key, '(unset)');
}
$types = PersonType::getList([
    'filter' => [
        '=ACTIVE' => 'Y',
        '=PERSON_TYPE_SITE.SITE_ID' => 's1',
        '=ENTITY_REGISTRY_TYPE' => Registry::REGISTRY_TYPE_ORDER,
    ],
    'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
    'select' => ['ID', 'NAME', 'SORT'],
])->fetchAll();
$report['types'] = $types;
if (!$types) {
    throw new RuntimeException('No payer type for s1');
}
$typeId = (int)$types[0]['ID'];
foreach (OrderPropertyResolver::getRoleDefinitions() as $role => $definition) {
    $report['codes'][$role] = OrderPropertyResolver::getMappedCode($role, $typeId);
}
$connection = Application::getConnection();
$fields = array_intersect([
    'ID', 'CODE', 'NAME', 'TYPE', 'ACTIVE', 'REQUIRED', 'REQUIED', 'IS_EMAIL', 'IS_PHONE',
    'IS_PAYER', 'IS_PROFILE_NAME', 'IS_LOCATION', 'UTIL', 'ENTITY_REGISTRY_TYPE',
], array_keys($connection->getTableFields('b_sale_order_props')));
$columns = implode(',', $fields);
$queries = [
    'props' => "SELECT $columns FROM b_sale_order_props WHERE PERSON_TYPE_ID=$typeId ORDER BY ID",
    'relations' => "SELECT R.PROPERTY_ID,R.ENTITY_TYPE,R.ENTITY_ID FROM b_sale_order_props_relation R
                    JOIN b_sale_order_props P ON P.ID=R.PROPERTY_ID WHERE P.PERSON_TYPE_ID=$typeId",
    'statuses' => "SELECT S.TYPE,S.ID,L.NAME FROM b_sale_status S JOIN b_sale_status_lang L
                   ON S.ID=L.STATUS_ID WHERE L.LID='ru' ORDER BY S.TYPE,S.SORT",
    'payment' => 'SELECT ID,NAME,ACTIVE FROM b_sale_pay_system_action',
    'shipping' => 'SELECT ID,NAME,ACTIVE FROM b_sale_delivery_srv WHERE ID=14',
    'stores' => 'SELECT ID,TITLE,ACTIVE FROM b_catalog_store',
    'products' => 'SELECT E.ID,E.IBLOCK_ID,E.ACTIVE,P.TYPE,P.AVAILABLE,P.QUANTITY,
                   (SELECT SUM(S.AMOUNT) FROM b_catalog_store_product S WHERE S.PRODUCT_ID=E.ID) STORE_SUM
                   FROM b_iblock_element E JOIN b_catalog_product P ON P.ID=E.ID
                   WHERE E.ID IN (245922,8589,9432,263846,316426)',
    'photos' => "SELECT ID,CODE,NAME FROM b_iblock_property WHERE IBLOCK_ID=10 AND PROPERTY_TYPE='F' AND ACTIVE='Y'",
    'catalog' => 'SELECT IBLOCK_ID,PRODUCT_IBLOCK_ID FROM b_catalog_iblock',
];
foreach ($queries as $name => $sql) {
    try {
        $report[$name] = $connection->query($sql)->fetchAll();
    } catch (Throwable $error) {
        $report['failed'][] = $name;
    }
}
// Reproduce the refresh stage on unsaved baskets with each provider separately.
foreach (['CCatalogProductProvider', Bitrix\Catalog\Product\CatalogProvider::class] as $provider) {
    foreach ([245922, 316426] as $id) {
        try {
            $basket = Bitrix\Sale\Basket::create('s1');
            $item = $basket->createItem('catalog', $id);
            $setup = $item->setFields([
                'CURRENCY' => 'RUB', 'LID' => 's1', 'PRODUCT_PROVIDER_CLASS' => $provider, 'QUANTITY' => 1,
            ]);
            $order = Bitrix\Sale\Order::create('s1', null, 'RUB');
            $order->setMathActionOnly(true);
            $attached = $order->appendBasket($basket);
            $before = $item->getField('PRICE');
            foreach (['DATE_REFRESH', 'PRICE', 'BASE_PRICE'] as $field) {
                $item->getFields()->init($field, null);
            }
            $item->getFields()->init('DISCOUNT_PRICE', 0);
            $refresh = $basket->refresh();
            $report['refresh'][$provider][$id] = [
                'setup' => $setup->isSuccess(), 'attached' => $attached->isSuccess(),
                'before' => $before, 'success' => $refresh->isSuccess(),
                'price' => $item->getField('PRICE'), 'base' => $item->getField('BASE_PRICE'),
            ];
        } catch (Throwable $error) {
            $report['refresh'][$provider][$id] = [get_class($error), basename($error->getFile()), $error->getLine()];
        }
    }
}
ob_end_clean();
echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
