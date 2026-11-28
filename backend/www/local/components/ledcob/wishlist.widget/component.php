<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

if (!\Bitrix\Main\Loader::includeModule('ledcob.wishlist')) {
    return;
}

$arResult['MODE'] = $arParams['MODE'] ?? 'button';
$arResult['PRODUCT_ID'] = (int)($arParams['PRODUCT_ID'] ?? 0);
$arResult['LIST_URL'] = $arParams['LIST_URL'] ?? SITE_DIR . 'wishlist/';
if ($arResult['MODE'] === 'assets') {
    \Bitrix\Main\Page\Asset::getInstance()->addJs($this->getPath() . '/templates/.default/script.js');
    return;
}
if ($arResult['MODE'] === 'list') {
    $arResult['ITEMS'] = \Ledcob\Wishlist\Service::getElements();
}
$this->includeComponentTemplate();
