<?php
/**
 * Локальная имитация оплаты ВТБ на стенде Beta (TASK-020).
 *
 * Доступна ТОЛЬКО когда одновременно выполняются все условия:
 * - окружение не production (APP_ENV != production);
 * - деморежим явно включён (VTB_DEMO_MODE=1);
 * - банковские реквизиты ВТБ ещё не подключены;
 * - POST-запрос с валидным CSRF-токеном Битрикса (sessid);
 * - заказ принадлежит текущему авторизованному пользователю или текущей сессии оформления (либо администратору);
 * - внешняя оплата заказа относится к способу «Онлайн-оплата через ВТБ».
 *
 * Запросы к серверам Банка ВТБ не выполняются. Журнал: local/logs/vtb_payment.log.
 */
define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Bitrix\Sale\Order;
use Forkel\RateLimiter;
use Forkel\VtbAcquiring;

header('Content-Type: application/json; charset=UTF-8');

$respond = static function (int $code, array $data): void {
    http_response_code($code);
    echo Json::encode($data);
    die();
};

if (!RateLimiter::check('vtb_demo_payment', 60, 60)) {
    VtbAcquiring::log('DEMO_RATE_LIMIT', 'Too many requests');
    $respond(429, ['ok' => false, 'error' => 'Too many requests']);
}

if (!Loader::includeModule('sale')) {
    $respond(500, ['ok' => false, 'error' => 'Sale module unavailable']);
}

if (!VtbAcquiring::isDemoMode()) {
    VtbAcquiring::log('DEMO_DISABLED', 'Rejected demo request: VTB demo mode is off or production environment');
    $respond(403, ['ok' => false, 'error' => 'VTB demo mode is disabled']);
}

$request = Application::getInstance()->getContext()->getRequest();
if ($request->getRequestMethod() !== 'POST') {
    $respond(405, ['ok' => false, 'error' => 'Method not allowed']);
}

if (!check_bitrix_sessid()) {
    VtbAcquiring::log('DEMO_CSRF_DENIED', 'Missing or invalid sessid');
    $respond(403, ['ok' => false, 'error' => 'Invalid CSRF token']);
}

try {
    $payload = Json::decode((string)file_get_contents('php://input'));
} catch (\Throwable $e) {
    $payload = [];
}
if (!is_array($payload)) {
    $payload = [];
}

$orderId = (int)($payload['order_id'] ?? 0);
$outcome = (string)($payload['outcome'] ?? '');
if ($orderId <= 0 || !in_array($outcome, ['success', 'fail'], true)) {
    $respond(400, ['ok' => false, 'error' => 'Invalid order_id or outcome']);
}

$order = Order::load($orderId);
global $USER;
$sessionOrders = array_map('intval', (array)($_SESSION['SALE_ORDER_ID'] ?? []));
$isOwner = $order && (
    ($USER->IsAuthorized() && (int)$order->getUserId() === (int)$USER->GetID())
    || in_array((int)$order->getId(), $sessionOrders, true)
    || $USER->IsAdmin()
);
if (!$isOwner) {
    VtbAcquiring::log('DEMO_OWNER_DENIED', "Order #$orderId: not found or not owned by current user");
    $respond(403, ['ok' => false, 'error' => 'Forbidden']);
}

if ($order->isCanceled()) {
    $respond(409, ['ok' => false, 'error' => 'Order is canceled']);
}

$payment = VtbAcquiring::findOrderVtbPayment($order);
if (!$payment) {
    VtbAcquiring::log('DEMO_WRONG_PS', "Order #$orderId: does not use VTB pay system");
    $respond(400, ['ok' => false, 'error' => 'Order does not have a VTB payment']);
}

if (!VtbAcquiring::isDemoMode($payment)) {
    VtbAcquiring::log('DEMO_BANK_ACTIVE', "Order #$orderId: bank credentials configured, demo disallowed");
    $respond(403, ['ok' => false, 'error' => 'Bank mode is active for this payment']);
}

if ($outcome === 'success') {
    if ($payment->isPaid()) {
        $respond(200, [
            'ok' => true,
            'order_id' => $orderId,
            'state' => 'paid',
            'already_paid' => true,
            'redirect' => '/personal/order/payment/?result=success&ORDER_ID=' . $orderId,
        ]);
    }

    $payment->setFields([
        'PS_STATUS' => 'Y',
        'PS_STATUS_CODE' => VtbAcquiring::DEMO_STATUS_PAID,
        'PS_STATUS_DESCRIPTION' => 'Beta Demo ВТБ: локальная имитация успешной оплаты (без запроса в банк)',
        'PS_INVOICE_ID' => 'vtb_demo_' . $payment->getId() . '_' . time(),
        'PS_SUM' => $payment->getSum(),
        'PS_CURRENCY' => $payment->getCurrency() ?: 'RUB',
        'PS_RESPONSE_DATE' => new DateTime(),
    ]);
    $paidResult = $payment->setPaid('Y');
    $saveResult = $paidResult->isSuccess() ? $order->save() : $paidResult;
    if (!$saveResult->isSuccess()) {
        VtbAcquiring::log('DEMO_SAVE_ERR', "Order #$orderId: " . implode('; ', $saveResult->getErrorMessages()));
        $respond(500, ['ok' => false, 'error' => 'Order save failed']);
    }

    VtbAcquiring::log('DEMO_PAID', "Order #$orderId payment #{$payment->getId()} marked PAID (Beta Demo VTB)");
    $respond(200, [
        'ok' => true,
        'order_id' => $orderId,
        'state' => 'paid',
        'redirect' => '/personal/order/payment/?result=success&ORDER_ID=' . $orderId,
    ]);
}

// outcome === 'fail'
if ($payment->isPaid()) {
    $respond(409, ['ok' => false, 'error' => 'Order is already paid']);
}

$payment->setFields([
    'PS_STATUS' => 'N',
    'PS_STATUS_CODE' => VtbAcquiring::DEMO_STATUS_DECLINED,
    'PS_STATUS_DESCRIPTION' => 'Beta Demo ВТБ: локальная имитация отказа оплаты (без запроса в банк)',
    'PS_RESPONSE_DATE' => new DateTime(),
]);
$saveResult = $order->save();
if (!$saveResult->isSuccess()) {
    VtbAcquiring::log('DEMO_SAVE_ERR', "Order #$orderId (fail): " . implode('; ', $saveResult->getErrorMessages()));
    $respond(500, ['ok' => false, 'error' => 'Order save failed']);
}

VtbAcquiring::log('DEMO_DECLINED', "Order #$orderId payment #{$payment->getId()} simulated DECLINE (Beta Demo VTB)");
$respond(200, [
    'ok' => true,
    'order_id' => $orderId,
    'state' => 'declined',
    'redirect' => '/personal/order/payment/?result=fail&ORDER_ID=' . $orderId,
]);
