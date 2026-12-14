<?php
// Offline model only. No handlers are registered and no rows are saved.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class PackagingImportModel
{
    // $source describes a verified, complete pair of XML values, not partial POST fields.
    public static function limit(array $source): ?int
    {
        if (!$source['catalogImport'] || !$source['protectedFeeds'] || !$source['hiddenService']
            || !$source['sameXmlId'] || !$source['sameWarehouse'] || $source['storeControl']
            || $source['activeStores'] !== 1 || $source['iblock'] !== 10 || $source['product'] !== 316426
            || $source['trace'] !== 'N' || $source['canBuyZero'] !== 'Y'
            || $source['reserved'] !== 0 || $source['warehouseReserved'] !== 0
            || !is_int($source['otherProducts']) || $source['otherProducts'] < 1) {
            return null;
        }
        foreach (['catalogQty', 'warehouseQty'] as $field) {
            if (!isset($source[$field]) || !is_numeric($source[$field]) || (float)$source[$field] !== 0.0) {
                return null;
            }
        }
        return $source['otherProducts'];
    }

    public static function productDelta(int $id, array $fields, ?int $limit): array
    {
        if ($id !== 316426 || !$limit || !isset($fields['QUANTITY'])
            || !is_numeric($fields['QUANTITY']) || (float)$fields['QUANTITY'] !== 0.0
            || ($fields['QUANTITY_TRACE'] ?? 'N') !== 'N' || ($fields['CAN_BUY_ZERO'] ?? 'Y') !== 'Y') {
            return [];
        }
        return ['QUANTITY' => $limit];
    }

    public static function warehouseDelta(array $fields, ?int $limit): array
    {
        if (!$limit || (int)($fields['PRODUCT_ID'] ?? 0) !== 316426 || (int)($fields['STORE_ID'] ?? 0) !== 1
            || !isset($fields['AMOUNT']) || !is_numeric($fields['AMOUNT']) || (float)$fields['AMOUNT'] !== 0.0) {
            return [];
        }
        return ['AMOUNT' => $limit];
    }

    // Hybrid alternative. Only change an existing warehouse row in checkBasket.
    public static function response(array $items, int $general): array
    {
        foreach ($items as $i => $item) {
            if ((string)$item['id'] !== '316426' || $general < 1) continue;
            foreach ($item['warehouses'] ?? [] as $k => $store) {
                if ((string)$store['id'] === '1' && $store['available_quantity'] === 0) {
                    $items[$i]['warehouses'][$k]['available_quantity'] = $general;
                }
            }
        }
        return $items;
    }
}

$checks = 0;
function checkModel($actual, $expected, string $test): void
{
    global $checks;
    if ($actual !== $expected) throw new RuntimeException($test);
    ++$checks;
}

$source = [
    'catalogImport'=>true, 'protectedFeeds'=>true, 'hiddenService'=>true, 'sameXmlId'=>true,
    'sameWarehouse'=>true, 'storeControl'=>false, 'activeStores'=>1, 'iblock'=>10, 'product'=>316426,
    'trace'=>'N', 'canBuyZero'=>'Y', 'reserved'=>0, 'warehouseReserved'=>0,
    'otherProducts'=>1960, 'catalogQty'=>'0.0000', 'warehouseQty'=>0,
];
$limit = PackagingImportModel::limit($source);
checkModel($limit, 1960, 'upper bound');
foreach ([
    'catalogImport'=>false, 'protectedFeeds'=>false, 'hiddenService'=>false, 'sameXmlId'=>false,
    'sameWarehouse'=>false, 'storeControl'=>true, 'activeStores'=>2, 'iblock'=>11, 'product'=>245922,
    'trace'=>'Y', 'canBuyZero'=>'N', 'reserved'=>1, 'warehouseReserved'=>1,
    'otherProducts'=>0, 'catalogQty'=>1, 'warehouseQty'=>-1,
] as $key=>$value) {
    checkModel(PackagingImportModel::limit([$key=>$value]+$source), null, $key);
}
foreach (['catalogQty','warehouseQty'] as $key) {
    checkModel(PackagingImportModel::limit(array_diff_key($source, [$key=>1])), null, "partial $key");
    checkModel(PackagingImportModel::limit([$key=>'invalid']+$source), null, "invalid $key");
}
$product = ['QUANTITY'=>0, 'WEIGHT'=>3, 'VAT_ID'=>1];
$store = ['PRODUCT_ID'=>316426, 'STORE_ID'=>1, 'AMOUNT'=>0];
foreach ([['product','store'], ['store','product']] as $order) {
    foreach ([1,2] as $cycle) {
        foreach ($order as $step) {
            if ($step === 'product') {
                $p = PackagingImportModel::productDelta(316426, $product, $limit) + $product;
            } else {
                $s = PackagingImportModel::warehouseDelta($store, $limit) + $store;
            }
        }
        checkModel($p, ['QUANTITY'=>1960]+$product, 'product unchanged fields');
        checkModel($s, ['AMOUNT'=>1960]+$store, 'warehouse unchanged fields');
    }
}
foreach ([[], ['QUANTITY'=>-1], ['QUANTITY'=>5], ['QUANTITY'=>0,'QUANTITY_TRACE'=>'Y']] as $fields) {
    checkModel(PackagingImportModel::productDelta(316426,$fields,$limit), [], 'nonzero, absent or tracked');
}
checkModel(PackagingImportModel::productDelta(245922,$product,$limit), [], 'ordinary SKU');
checkModel(PackagingImportModel::productDelta(316426,$product,null), [], 'off');
foreach ([['STORE_ID'=>2], ['PRODUCT_ID'=>245922], ['AMOUNT'=>1], ['AMOUNT'=>-2]] as $override) {
    checkModel(PackagingImportModel::warehouseDelta($override+$store,$limit), [], 'unrelated warehouse change');
}
$items = [
    ['id'=>'245922','warehouses'=>[['id'=>'1','available_quantity'=>0]]],
    ['id'=>'316426','final_price'=>60,'warehouses'=>[['id'=>'1','available_quantity'=>0],['id'=>'2','available_quantity'=>0]]],
];
$wanted = $items;
$wanted[1]['warehouses'][0]['available_quantity'] = 1960;
checkModel(PackagingImportModel::response($items,$limit), $wanted, 'hybrid');
checkModel(PackagingImportModel::response($items,0), $items, 'zero general stock');
$prices = [['id'=>'316426','regular_price'=>60,'final_price'=>60,'quantity'=>2]];
checkModel(PackagingImportModel::response($prices,$limit), $prices, 'orders price response');
echo "OK $checks import model checks\n";
