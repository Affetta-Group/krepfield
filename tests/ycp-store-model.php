<?php
// Run only with CLI and a standalone copy of the original /bitrix/modules directory.
// The database adapter captures the fields reaching SQL generation. No connection is opened.
namespace Bitrix\Catalog {
    final class StoreProductTable {
        public static $exists;
        public static function getList($query) { return new self(); }
        public function fetch() { return self::$exists ? ['ID'=>777] : false; }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    require __DIR__.'/ycp-import-model.php';
    final class CaptureStoreFields {
        public $fields;
        public function PrepareInsert($table, $fields) {
            $this->fields = $fields;
            return ['dummy', 'dummy'];
        }
        public function PrepareUpdate($table, $fields) {
            $this->fields = $fields;
            return 'dummy';
        }
        public function Query($sql, $ignore = false) { return true; }
        public function LastID() { return 777; }
    }
    function IncludeModuleLangFile($file) {}
    function GetModuleEvents($module, $type, $asArray) {
        global $limit;
        $update = static function ($id, &$fields) use ($limit) {
            $fields = PackagingImportModel::warehouseDelta($fields, $limit) + $fields;
        };
        if ($type === 'OnBeforeStoreProductUpdate') return [$update];
        if ($type === 'OnBeforeStoreProductAdd') {
            return [static function (&$fields) use ($update) { $update(null, $fields); }];
        }
        return [];
    }
    function ExecuteModuleEventEx($handler, $args) { return call_user_func_array($handler, $args); }
    $_SERVER['DOCUMENT_ROOT'] = $argv[1] ?? dirname(__DIR__);
    $DB = new CaptureStoreFields();
    require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/catalog/mysql/store_product.php';
    foreach ([true,false] as $exists) {
        Bitrix\Catalog\StoreProductTable::$exists = $exists;
        foreach ([[], ['STORE_ID'=>2], ['PRODUCT_ID'=>245922], ['AMOUNT'=>17]] as $override) {
            $DB->fields = null;
            $input = $override + $store;
            CCatalogStoreProduct::UpdateFromForm($input);
            $expected = $override ? $input : ['AMOUNT'=>$limit]+$input;
            checkModel($DB->fields, $expected, 'fields passed to database adapter');
        }
    }
    echo "OK 8 store add/update cases\n";
}
