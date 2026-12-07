<?php
/**
 * Страница оплаты и возврата из платёжного шлюза: Альфа-Банк (TASK-019) и Банк ВТБ (TASK-020).
 *   ?ORDER_ID=N                 — переход к оплате (или локальный деморежим Beta без запроса в банк);
 *   ?result=success&ORDER_ID=N  — возврат покупателя: URL сам по себе НЕ подтверждает оплату, статус сверяется
 *                                 с БД / API банка (оплачено / ожидание / отказ);
 *   ?result=fail|cancel&ORDER_ID=N — оплата не прошла или отменена, можно повторить.
 * Заказ показывается только его владельцу, автору в текущей сессии или администратору.
 */
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';
/** @global CMain $APPLICATION */
/** @global CUser $USER */
$APPLICATION->SetTitle('Оплата заказа');
$APPLICATION->SetPageProperty('fk_lead', 'Статус и подтверждение оплаты заказа FORKEL.');

use Bitrix\Main\Loader;
use Bitrix\Sale\Order;
use Bitrix\Sale\PaySystem;
use Forkel\AlfaBank;
use Forkel\VtbAcquiring;

$resultParam = (string)($_GET['result'] ?? '');
$rawOrderId = trim((string)($_GET['ORDER_ID'] ?? $_GET['order_id'] ?? ''));
$orderId = (int)$rawOrderId;

$order = null;
$onlinePayment = null;
$offlinePaymentName = '';
if ($rawOrderId !== '' && Loader::includeModule('sale')) {
    $loaded = Order::loadByAccountNumber($rawOrderId);
    if (!$loaded && $orderId > 0) {
        $loaded = Order::load($orderId);
    }
    $sessionOrders = array_map('intval', (array)($_SESSION['SALE_ORDER_ID'] ?? []));
    if ($loaded && (
        ($USER->IsAuthorized() && (int)$loaded->getUserId() === (int)$USER->GetID())
        || in_array((int)$loaded->getId(), $sessionOrders, true)
        || $USER->IsAdmin()
    )) {
        $order = $loaded;
        $orderId = (int)$order->getId();
        $onlinePayment = VtbAcquiring::findOrderOnlinePayment($order);
        if (!$onlinePayment) {
            foreach ($order->getPaymentCollection() as $p) {
                if (!$p->isInner()) {
                    $ps = $p->getPaySystem();
                    $offlinePaymentName = (string)($ps ? $ps->getField('NAME') : $p->getField('PAY_SYSTEM_NAME'));
                    break;
                }
            }
        }
    }
}

$orderNo = $order ? htmlspecialcharsbx((string)$order->getField('ACCOUNT_NUMBER')) : '';
$retryUrl = '/personal/order/payment/?ORDER_ID=' . $orderId;

$payService = $onlinePayment ? $onlinePayment->getPaySystem() : null;
$isVtb = $payService && VtbAcquiring::isVtbService($payService);
$isAlfa = $payService && (string)$payService->getField('ACTION_FILE') === AlfaBank::HANDLER;
$paySystemLabel = $onlinePayment
    ? htmlspecialcharsbx((string)(($payService ? $payService->getField('NAME') : '') ?: $onlinePayment->getField('PAY_SYSTEM_NAME')))
    : htmlspecialcharsbx($offlinePaymentName);

// Статус после возврата по URL: не верим параметру result=success на слово, сверяемся с фактическим статусом / API банка.
$state = '';
if ($order && in_array($resultParam, ['success', 'fail', 'cancel'], true)) {
    if ($order->isPaid() || ($onlinePayment && $onlinePayment->isPaid())) {
        $state = 'paid';
    } elseif ($onlinePayment && $isAlfa) {
        $state = AlfaBank::syncPayment($onlinePayment);
        if ($state === 'paid') {
            $order = Order::load($orderId);
            $onlinePayment = $order ? VtbAcquiring::findOrderOnlinePayment($order) : null;
        }
    } elseif ($onlinePayment && $isVtb && $resultParam === 'success') {
        if ($payService && VtbAcquiring::isBankReady($onlinePayment) && $payService->isCheckable()) {
            $payService->check($onlinePayment);
            $order = Order::load($orderId);
            $onlinePayment = $order ? VtbAcquiring::findOrderOnlinePayment($order) : null;
            if ($order && ($order->isPaid() || ($onlinePayment && $onlinePayment->isPaid()))) {
                $state = 'paid';
            }
        }
    }
}
?>
<section class="fk-sec" style="max-width:720px;margin:0 auto">
<?php if ($resultParam !== '' && $rawOrderId !== '' && !$order) { ?>
    <div class="fk-card" style="padding:32px">
        <h2 style="margin-top:0">Заказ не найден</h2>
        <p>Войдите в личный кабинет, чтобы посмотреть статус оплаты.</p>
        <p><a class="fk-btn fk-btn--primary" href="/personal/orders/">Мои заказы</a></p>
    </div>
<?php } elseif ($state === 'paid') { ?>
    <div class="fk-card" style="padding:32px">
        <h2 style="margin-top:0">Оплата прошла успешно</h2>
        <?php if ($paySystemLabel !== '') { ?>
            <p>Способ оплаты: <strong><?= $paySystemLabel ?></strong></p>
        <?php } ?>
        <p>Спасибо! Платёж по заказу №<?= $orderNo ?> подтверждён. Менеджер приступил к обработке заказа.</p>
        <p><a class="fk-btn fk-btn--primary" href="/personal/orders/">Перейти к моим заказам</a> <a class="fk-btn fk-btn--secondary" href="/catalog/">В каталог</a></p>
    </div>
<?php } elseif ($resultParam === 'fail' || $resultParam === 'cancel' || $state === 'declined') { ?>
    <div class="fk-card" style="padding:32px">
        <h2 style="margin-top:0"><?= $resultParam === 'cancel' ? 'Оплата отменена' : 'Оплата не прошла' ?></h2>
        <?php if ($paySystemLabel !== '') { ?>
            <p>Способ оплаты: <strong><?= $paySystemLabel ?></strong></p>
        <?php } ?>
        <p>Платёж не был завершён, деньги не списаны. Вы можете повторить оплату или связаться с менеджером.</p>
        <p>
            <?php if ($order) { ?>
                <a class="fk-btn fk-btn--primary" href="<?= $retryUrl ?>">Повторить оплату</a>
            <?php } ?>
            <a class="fk-btn fk-btn--secondary" href="/personal/orders/">Мои заказы</a>
        </p>
    </div>
<?php } elseif ($resultParam === 'success') { ?>
    <div class="fk-card" style="padding:32px">
        <h2 style="margin-top:0">Ожидаем подтверждение банка</h2>
        <?php if ($paySystemLabel !== '') { ?>
            <p>Способ оплаты: <strong><?= $paySystemLabel ?></strong></p>
        <?php } ?>
        <p>Платёж по заказу<?= $orderNo !== '' ? ' №' . $orderNo : '' ?> ещё не подтверждён банком. Переход по адресу возврата сам по себе не завершает оплату.</p>
        <?php if ($onlinePayment && $isVtb && VtbAcquiring::isDemoMode($onlinePayment)) { ?>
            <p style="color:#6b7280;font-size:.9375rem">Активен локальный деморежим ВТБ (Beta): чтобы завершить проверку сценария, выполните имитацию на странице оплаты заказа.</p>
        <?php } ?>
        <p>
            <a class="fk-btn fk-btn--primary" href="/personal/order/payment/?result=success&amp;ORDER_ID=<?= $orderId ?>">Проверить снова</a>
            <a class="fk-btn fk-btn--secondary" href="<?= $retryUrl ?>">К странице оплаты</a>
            <a class="fk-btn fk-btn--secondary" href="/personal/orders/">Мои заказы</a>
        </p>
    </div>
<?php } elseif ($rawOrderId !== '' && !$order) { ?>
    <div class="fk-card" style="padding:32px">
        <h2 style="margin-top:0">Заказ не найден</h2>
        <p>Войдите в личный кабинет, чтобы оплатить заказ.</p>
        <p><a class="fk-btn fk-btn--primary" href="/personal/orders/">Мои заказы</a></p>
    </div>
<?php } elseif ($order && ($order->isPaid() || ($onlinePayment && $onlinePayment->isPaid()))) { ?>
    <div class="fk-card" style="padding:32px">
        <h2 style="margin-top:0">Заказ №<?= $orderNo ?> оплачен</h2>
        <?php if ($paySystemLabel !== '') { ?>
            <p>Способ оплаты: <strong><?= $paySystemLabel ?></strong></p>
        <?php } ?>
        <p><a class="fk-btn fk-btn--primary" href="/personal/orders/">Перейти к заказам</a></p>
    </div>
<?php } elseif ($order && $onlinePayment && $isVtb && VtbAcquiring::isDemoMode($onlinePayment)) {
    $wasDemoDeclined = (string)$onlinePayment->getField('PS_STATUS_CODE') === VtbAcquiring::DEMO_STATUS_DECLINED;
    ?>
    <div class="fk-card" style="padding:32px">
        <div style="display:inline-block;padding:4px 10px;border-radius:4px;background:#fef3c7;color:#92400e;font-size:.8125rem;font-weight:600;margin-bottom:12px">
            BETA DEMO — ЛОКАЛЬНАЯ ИМИТАЦИЯ БЕЗ ЗАПРОСА В БАНК
        </div>
        <h2 style="margin-top:0">Оплата заказа №<?= $orderNo ?></h2>
        <p>Способ оплаты: <strong><?= $paySystemLabel ?></strong></p>
        <p>Сумма к оплате: <strong><?= number_format((float)$onlinePayment->getSum(), 2, ',', ' ') ?> ₽</strong></p>
        <p style="color:#6b7280;font-size:.9375rem">
            Реквизиты интернет-эквайринга Банка ВТБ ещё не подключены, явно включён локальный деморежим
            (<code>VTB_DEMO_MODE=1</code>). Запросы в ВТБ не отправляются, реальные средства не списываются.
            После подключения реквизитов мерчанта покупатель будет переходить на платёжную страницу ВТБ
            с выбором карты (Мир, Visa, Mastercard) или СБП.
        </p>
        <?php if ($wasDemoDeclined) { ?>
            <p style="color:#b45309;font-size:.9375rem">Предыдущая демо-попытка завершилась отказом — заказ остаётся неоплаченным, вы можете повторить попытку.</p>
        <?php } ?>
        <p id="fk-vtb-demo-err" style="display:none;color:#b91c1c;font-size:.9375rem"></p>
        <div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:20px">
            <button type="button" class="fk-btn fk-btn--primary" data-vtb-demo="success">Имитировать успешную оплату</button>
            <button type="button" class="fk-btn fk-btn--secondary" data-vtb-demo="fail">Имитировать отказ оплаты</button>
            <a class="fk-btn fk-btn--secondary" href="/personal/order/payment/?result=cancel&amp;ORDER_ID=<?= $orderId ?>">Отменить</a>
        </div>
        <script>
        (function () {
            const buttons = document.querySelectorAll('[data-vtb-demo]');
            const errBox = document.getElementById('fk-vtb-demo-err');
            buttons.forEach(function (btn) {
                btn.addEventListener('click', async function () {
                    const outcome = this.getAttribute('data-vtb-demo');
                    buttons.forEach(function (b) { b.disabled = true; });
                    if (errBox) {
                        errBox.style.display = 'none';
                        errBox.textContent = '';
                    }
                    try {
                        const res = await fetch('/local/ajax/vtb_demo_payment.php?sessid=<?= bitrix_sessid() ?>', {
                            method: 'POST',
                            headers: {'Content-Type': 'application/json'},
                            body: JSON.stringify({order_id: <?= $orderId ?>, outcome: outcome})
                        });
                        const data = await res.json();
                        if (data && data.ok && data.redirect) {
                            location.href = data.redirect;
                            return;
                        }
                        if (errBox) {
                            errBox.textContent = (data && data.error) ? ('Ошибка: ' + data.error) : 'Не удалось выполнить имитацию оплаты.';
                            errBox.style.display = 'block';
                        }
                    } catch (e) {
                        if (errBox) {
                            errBox.textContent = 'Сетевая ошибка при обращении к демо-обработчику.';
                            errBox.style.display = 'block';
                        }
                    }
                    buttons.forEach(function (b) { b.disabled = false; });
                });
            });
        })();
        </script>
    </div>
<?php } elseif ($order && $onlinePayment && $isVtb && !VtbAcquiring::isBankReady($onlinePayment)) { ?>
    <div class="fk-card" style="padding:32px">
        <h2 style="margin-top:0">Оплата заказа №<?= $orderNo ?></h2>
        <p>Способ оплаты: <strong><?= $paySystemLabel ?></strong></p>
        <p>Онлайн-оплата через ВТБ временно недоступна. Ваш заказ №<?= $orderNo ?> сохранён — менеджер свяжется с вами для согласования оплаты.</p>
        <p><a class="fk-btn fk-btn--primary" href="/personal/orders/">Мои заказы</a></p>
    </div>
<?php } elseif ($order && $onlinePayment && $isAlfa && AlfaBank::isSandbox()) { ?>
    <div class="fk-card" style="padding:32px">
        <h2 style="margin-top:0">Beta Sandbox — оплата заказа №<?= $orderNo ?></h2>
        <?php if ($paySystemLabel !== '') { ?>
            <p>Способ оплаты: <strong><?= $paySystemLabel ?></strong></p>
        <?php } ?>
        <p>Сумма к оплате: <strong><?= number_format((float)$onlinePayment->getSum(), 0, '.', ' ') ?> ₽</strong></p>
        <p style="color:#6b7280;font-size:.9375rem">Доступы эквайринга Альфа-Банка (<code>ALFABANK_*</code>) не заданы — активен тестовый режим сайта, деньги не списываются.</p>
        <div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:20px">
            <button type="button" class="fk-btn fk-btn--primary" id="fk-sandbox-pay">Подтвердить тестовую оплату</button>
            <a class="fk-btn fk-btn--secondary" href="/personal/order/payment/?result=cancel&amp;ORDER_ID=<?= $orderId ?>">Отменить оплату</a>
        </div>
        <script>
        document.getElementById('fk-sandbox-pay')?.addEventListener('click', async function () {
            this.disabled = true;
            let ok = false;
            try {
                const res = await fetch('/local/ajax/payment_webhook.php?sessid=<?= bitrix_sessid() ?>', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({order_id: <?= $orderId ?>})
                });
                ok = (await res.json()).ok === true;
            } catch (e) {}
            location.href = '/personal/order/payment/?result=' + (ok ? 'success' : 'fail') + '&ORDER_ID=<?= $orderId ?>';
        });
        </script>
    </div>
<?php } elseif ($order && $onlinePayment) {
    $service = $onlinePayment->getPaySystem();
    $init = $service->initiatePay($onlinePayment, null, PaySystem\BaseServiceHandler::STRING);
    ?>
    <div class="fk-card" style="padding:32px">
        <h2 style="margin-top:0">Оплата заказа №<?= $orderNo ?></h2>
        <?php if ($paySystemLabel !== '') { ?>
            <p>Способ оплаты: <strong><?= $paySystemLabel ?></strong></p>
        <?php } ?>
        <?php if ($init->isSuccess() && $init->getTemplate() !== '') {
            echo $init->getTemplate();
        } else { ?>
            <p>Онлайн-оплата сейчас временно недоступна. Ваш заказ №<?= $orderNo ?> сохранён — попробуйте позже в личном кабинете или дождитесь звонка менеджера.</p>
            <p><a class="fk-btn fk-btn--primary" href="/personal/orders/">Мои заказы</a></p>
        <?php } ?>
    </div>
<?php } elseif ($order) { ?>
    <div class="fk-card" style="padding:32px">
        <h2 style="margin-top:0">Заказ №<?= $orderNo ?></h2>
        <?php if ($paySystemLabel !== '') { ?>
            <p>Способ оплаты: <strong><?= $paySystemLabel ?></strong></p>
        <?php } ?>
        <p>Для этого заказа выбран способ оплаты без онлайн-платежа (при получении или по счёту). Менеджер свяжется с вами.</p>
        <p><a class="fk-btn fk-btn--primary" href="/personal/orders/">Мои заказы</a></p>
    </div>
<?php } else { ?>
    <div class="fk-card" style="padding:32px">
        <h2 style="margin-top:0">Оплата заказа</h2>
        <p>Выберите заказ для оплаты в личном кабинете или оформите новый заказ в корзине.</p>
        <p><a class="fk-btn fk-btn--primary" href="/personal/orders/">Мои заказы</a> <a class="fk-btn fk-btn--secondary" href="/personal/cart/">Корзина</a></p>
    </div>
<?php } ?>
</section>
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php'; ?>
