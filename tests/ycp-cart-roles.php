<?php
// php -d short_open_tag=1 tests/ycp-cart-roles.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!ini_get('short_open_tag')) {
    throw new RuntimeException('Run with -d short_open_tag=1');
}

define('B_PROLOG_INCLUDED', true);
define('SITE_TEMPLATE_PATH', '/local/templates/empty');
class CModule
{
    public static function IncludeModule($module) { return false; }
}

function renderCartTotal(bool $authorized, bool $admin): string
{
    $GLOBALS['USER'] = new class($authorized, $admin) {
        private $authorized;
        private $admin;
        public function __construct($authorized, $admin) {
            $this->authorized = $authorized;
            $this->admin = $admin;
        }
        public function IsAuthorized() { return $this->authorized; }
        public function IsAdmin() { return $this->admin; }
    };
    $userPromo = false;
    $arParams = ['HIDE_COUPON'=>'N'];
    ob_start();
    require dirname(__DIR__).SITE_TEMPLATE_PATH.'/components/bitrix/sale.basket.basket/main/js-templates/basket-total.php';
    return ob_get_clean();
}

$views = [];
foreach (['guest'=>[false,false], 'customer'=>[true,false], 'admin'=>[true,true],
          'loggedOut'=>[false,true], 'guestAgain'=>[false,false]] as $role=>[$authorized,$admin]) {
    $html = renderCartTotal($authorized, $admin);
    $expected = $role === 'admin' ? 1 : 0;
    if (substr_count($html, 'basket-checkout-section-inner') !== $expected
        || substr_count($html, 'data-kf-ycp-admin') !== $expected
        || substr_count($html, 'data-entity="basket-checkout-button"') !== 1) {
        throw new RuntimeException("Unexpected buttons for $role");
    }
    $views[$role] = $html;
}
if ($views['guest'] !== $views['customer'] || $views['guest'] !== $views['guestAgain']) {
    throw new RuntimeException('Non-admin template changed between roles');
}
if (in_array('--json', $argv, true)) {
    echo json_encode($views, JSON_THROW_ON_ERROR);
} else {
    echo "OK guest, customer, admin, logged out, guest after admin\n";
}
