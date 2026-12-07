<?php
/**
 * Выделенный маршрут callback/webhook-уведомлений интернет-эквайринга Банка ВТБ (TASK-020).
 *
 * Разделён с маршрутом Альфа-Банка (/local/ajax/payment_webhook.php):
 * - принимает уведомления ТОЛЬКО для официального обработчика vtbpayments (модуль vtbpayments.ecom);
 * - использует штатный механизм обработки уведомлений и подтверждения статуса модуля ВТБ
 *   (PaySystem\Service::processRequest), дополненный проверкой суммы/валюты и защитой от повторных
 *   изменений в VtbAcquiring::guardPaymentBeforeSave (событие OnBeforeSalePaymentEntitySaved).
 *
 * Примечание: стандартная точка входа Битрикса /bitrix/tools/sale_ps_result.php также вызывает
 * PaySystem\Service::processRequest и защищена тем же обработчиком события OnBeforeSalePaymentEntitySaved.
 */
define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('DisableEventsCheck', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;
use Bitrix\Sale\PaySystem;
use Forkel\RateLimiter;
use Forkel\VtbAcquiring;

$respondJson = static function (int $code, array $data): void {
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code($code);
    echo Json::encode($data);
    die();
};

if (!RateLimiter::check('vtb_webhook', 120, 60)) {
    VtbAcquiring::log('WEBHOOK_RATE_LIMIT', 'Too many requests');
    $respondJson(429, ['ok' => false, 'error' => 'Too many requests']);
}

if (!Loader::includeModule('sale')) {
    $respondJson(500, ['ok' => false, 'error' => 'Sale module unavailable']);
}

if (!VtbAcquiring::isOfficialModuleLoaded() || !VtbAcquiring::isOfficialHandlerAvailable()) {
    VtbAcquiring::log('WEBHOOK_NO_MODULE', 'Rejected VTB webhook: vtbpayments.ecom is not installed');
    $respondJson(403, ['ok' => false, 'error' => 'VTB module is not configured']);
}

$request = Application::getInstance()->getContext()->getRequest();
$item = PaySystem\Manager::searchByRequest($request);
if ($item === false || (string)($item['ACTION_FILE'] ?? '') !== VtbAcquiring::OFFICIAL_HANDLER) {
    VtbAcquiring::log('WEBHOOK_NOT_MATCHED', 'Request did not match active vtbpayments pay system');
    $respondJson(404, ['ok' => false, 'error' => 'VTB payment not matched']);
}

$service = new PaySystem\Service($item);
$result = $service->processRequest($request);
if (!$result->isSuccess()) {
    VtbAcquiring::log('WEBHOOK_ERR', 'paySystemId=' . (int)$item['ID'] . ': ' . implode('; ', $result->getErrorMessages()));
} else {
    VtbAcquiring::log('WEBHOOK_OK', 'paySystemId=' . (int)$item['ID'] . ' processed via official vtbpayments handler');
}

global $APPLICATION;
if (is_object($APPLICATION) && method_exists($APPLICATION, 'FinalActions')) {
    $APPLICATION->FinalActions();
}
die();
