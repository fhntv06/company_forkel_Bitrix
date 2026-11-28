<?php
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';
$APPLICATION->SetTitle('Избранное');
$APPLICATION->IncludeComponent('ledcob:wishlist.widget', '', ['MODE' => 'list']);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
