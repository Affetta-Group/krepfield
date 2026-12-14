<?php
// Isolated CLI process only. No Bitrix bootstrap or database. Pass the original checkout library directory.
namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
}
namespace Bitrix\Main {
    class Loader {
        public static function includeModule($name) { return true; }
    }
}
namespace Bitrix\Main\Config {
    class Option {
        public static $general = false;
        public static function get($module, $key, $default) {
            if ($key === 'default_quantity_trace') return 'Y';
            if ($key === 'USE_GENERAL_STOCK_ONLY') return self::$general ? 'Y' : 'N';
            return $default;
        }
    }
}
namespace Bitrix\Catalog {
    class Result {
        private $row;
        public function __construct($row) { $this->row = $row; }
        public function fetch() {
            $row = $this->row;
            $this->row = false;
            return $row;
        }
    }
    class ProductTable {
        public static $quantity;
        public static function getList($query) {
            $id = $query['filter']['ID'];
            return new Result(['ID' => $id, 'QUANTITY' => $id === 316426 ? self::$quantity : 190]);
        }
    }
    class StoreProductTable {
        public static $amount;
        public static function getList($query) {
            $amount = $query['filter']['PRODUCT_ID'] === 316426 ? self::$amount : 190;
            return new Result(isset($query['filter']['>AMOUNT']) && !$amount
                ? false : ['STORE_ID' => 1, 'AMOUNT' => $amount]);
        }
    }
    class StoreTable {
        public static function getList($query) { return self::getById(1); }
        public static function getById($id) { return new Result(['ID' => 1, 'ACTIVE' => 'Y']); }
    }
}
namespace Bitrix\Sale {
    class Configuration {
        public static function useStoreControl() { return false; }
    }
    class Order {
        private $ids;
        public function __construct(array $ids = [245922,316426]) { $this->ids = $ids; }
        public function getBasket() { return array_map(static function ($id) { return new Item($id); }, $this->ids); }
    }
    class Item {
        private $id;
        public function __construct($id) { $this->id = $id; }
        public function getProductId() { return $this->id; }
        public function getBasePrice() { return $this->id === 316426 ? 60 : 515; }
        public function getPrice() { return $this->getBasePrice(); }
    }
}
namespace Yandex\Market\Checkout {
    class ProductIdResolver {
        public static function resolveToInternalId($id) { return (int)$id; }
        public static function getExternalId($id) { return (string)$id; }
    }
}
namespace {
    use Yandex\Market\Checkout\Handlers\CheckBasketHandler;
    use Yandex\Market\Checkout\Handlers\OrdersHandler;

    $dir = $argv[1] ?? __DIR__.'/../bitrix/modules/yandex.market/lib/checkout';
    foreach (['handlers/BaseHandler', 'handlers/CheckBasketHandler', 'handlers/OrdersHandler',
              'services/BasketPriceValidator'] as $file) {
        require $dir.'/'.$file.'.php';
    }
    $check = (new ReflectionClass(CheckBasketHandler::class))->newInstanceWithoutConstructor();
    $orders = (new ReflectionClass(OrdersHandler::class))->newInstanceWithoutConstructor();
    $stock = new ReflectionMethod($check, 'getWarehouseAvailability');
    $validate = new ReflectionMethod($orders, 'checkInventoryConflicts');
    $stock->setAccessible(true);
    $validate->setAccessible(true);
    // General quantity, store amount, general-only mode, packages, units, price, shown, conflicting IDs.
    foreach ([
        [0, 0, false, 1, 1, 60, 0, [316426]],
        [0, 2, false, 1, 1, 60, 2, [316426]],
        [2, 0, false, 1, 1, 60, 0, []],
        [2, 2, false, 2, 1, 60, 2, []],
        [2, 2, false, 3, 1, 60, 2, [316426]],
        [2, 0, true,  1, 1, 60, 2, []],
        [0, 0, true,  1, 1, 60, 0, [316426]],
        [2, 2, false, 1, 191, 60, 2, [245922]],
        [2, 2, false, 1, 1, 59, 2, [316426]],
    ] as $case => [$quantity, $amount, $general, $packages, $units, $price, $shown, $conflicts]) {
        Bitrix\Catalog\ProductTable::$quantity = $quantity;
        Bitrix\Catalog\StoreProductTable::$amount = $amount;
        Bitrix\Main\Config\Option::$general = $general;
        $actual = $stock->invoke($check, 316426, '1')['warehouses'][0]['available_quantity'];
        $prices = [
            ['id'=>'245922', 'regular_price'=>515, 'final_price'=>515],
            ['id'=>'316426', 'regular_price'=>60, 'final_price'=>$price],
        ];
        $result = $validate->invoke($orders, new Bitrix\Sale\Order(), '1', $prices,
            [245922 => $units, 316426 => $packages]);
        $ids = array_map('intval', array_column($result['items'] ?? [], 'id'));
        if ($actual !== $shown || $ids !== $conflicts) {
            throw new RuntimeException("Unexpected inventory result in case $case");
        }
        echo "OK $case stock=$actual conflicts=".json_encode($ids).PHP_EOL;
    }

    require __DIR__.'/ycp-import-model.php';
    Bitrix\Main\Config\Option::$general = false;
    foreach (['both','hybrid','responseOnly'] as $mode) {
        $qty = $mode === 'responseOnly' ? 0 : PackagingImportModel::productDelta(316426,$product,$limit)['QUANTITY'];
        Bitrix\Catalog\ProductTable::$quantity = $qty;
        Bitrix\Catalog\StoreProductTable::$amount = $mode === 'both'
            ? PackagingImportModel::warehouseDelta($store,$limit)['AMOUNT'] : 0;
        $rows = [['id'=>'316426','warehouses'=>$stock->invoke($check,316426,'1')['warehouses']]];
        if ($mode !== 'both') {
            $rows = PackagingImportModel::response($rows,$mode === 'responseOnly' ? $limit : $qty);
        }
        checkModel($rows[0]['warehouses'][0]['available_quantity'],$limit,"visible $mode");
        foreach ([[1,1,60], [2,1,60], [39,1,60], [$limit,1,60], [1,191,60], [1,1,59]] as [$n,$units,$price]) {
            $quantities = array_fill_keys(range(245922,245922+$n-1),1);
            $quantities[245922] = $units;
            $quantities[316426] = $n;
            $order = new Bitrix\Sale\Order(array_keys($quantities));
            $prices = [];
            foreach ($order->getBasket() as $item) {
                $id = $item->getProductId();
                $prices[] = ['id'=>(string)$id, 'regular_price'=>$item->getPrice(),
                    'final_price'=>$id === 316426 ? $price : $item->getPrice()];
            }
            $result = $validate->invoke($orders,$order,'1',$prices,$quantities);
            $expected = $units > 190 ? [245922] : [];
            if ($mode === 'responseOnly' || $price !== 60) $expected[] = 316426;
            checkModel(array_map('intval',array_column($result['items'] ?? [],'id')), $expected, "$mode n=$n");
        }
        echo "OK $mode: 6 simulated orders\n";
    }
}
