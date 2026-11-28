<?php
define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Ledcob\Wishlist\Service;

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
$request = Context::getCurrent()->getRequest();
if (!Loader::includeModule('ledcob.wishlist')) {
    http_response_code(503);
    echo '{}';
    exit;
}
if ($request->isPost()) {
    $id = (int)$request->getPost('id');
    $action = $request->getPost('action');
    if (!check_bitrix_sessid() || $id <= 0 || !in_array($action, ['add', 'remove'], true)) {
        http_response_code(400);
        echo '{}';
        exit;
    }
    $action === 'add' ? Service::add($id) : Service::remove($id);
    if (Service::contains($id) !== ($action === 'add')) {
        http_response_code(422);
        echo '{}';
        exit;
    }
}
$ids = Service::getProductIds();
echo json_encode(['ids' => $ids, 'count' => Service::count(), 'sessid' => bitrix_sessid()]);
