<?php
$arUrlRewrite=array (
  0 => 
  array (
    'CONDITION' => '#^\\/?\\/mobileapp/jn\\/(.*)\\/.*#',
    'RULE' => 'componentName=$1',
    'ID' => NULL,
    'PATH' => '/bitrix/services/mobileapp/jn.php',
    'SORT' => 100,
  ),
  2 => 
  array (
    'CONDITION' => '#^/bitrix/services/ymarket/#',
    'RULE' => '',
    'ID' => '',
    'PATH' => '/bitrix/services/ymarket/index.php',
    'SORT' => 100,
  ),
  10 => 
  array (
    'CONDITION' => '#^/yastore.checkout/#',
    'RULE' => '',
    'ID' => 'yastore:checkout',
    'PATH' => '/yastore.checkout/index.php',
    'SORT' => 100,
  ),
  4 => 
  array (
    'CONDITION' => '#^/knowledge-base/#',
    'RULE' => '',
    'ID' => 'bitrix:news',
    'PATH' => '/knowledge-base/index.php',
    'SORT' => 100,
  ),
  8 => 
  array (
    'CONDITION' => '#^/configurator/#',
    'RULE' => '',
    'ID' => 'bitrix:news',
    'PATH' => '/configurator/index.php',
    'SORT' => 100,
  ),
  5 => 
  array (
    'CONDITION' => '#^/specialists/#',
    'RULE' => '',
    'ID' => 'bitrix:news',
    'PATH' => '/specialists/index.php',
    'SORT' => 100,
  ),
  6 => 
  array (
    'CONDITION' => '#^/personal/#',
    'RULE' => '',
    'ID' => 'bitrix:sale.personal.section',
    'PATH' => '/personal/index.php',
    'SORT' => 100,
  ),
  1 => 
  array (
    'CONDITION' => '#^/rest/#',
    'RULE' => '',
    'ID' => NULL,
    'PATH' => '/bitrix/services/rest/index.php',
    'SORT' => 100,
  ),
  3 => 
  array (
    'CONDITION' => '#^/blog/#',
    'RULE' => '',
    'ID' => 'bitrix:news',
    'PATH' => '/blog/index.php',
    'SORT' => 100,
  ),
  9 => 
  array (
    'CONDITION' => '#^/#',
    'RULE' => '',
    'ID' => 'bitrix:catalog',
    'PATH' => '/catalog/index.php',
    'SORT' => 100,
  ),
);
