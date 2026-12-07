<?php

namespace Sale\Handlers\PaySystem;

use Bitrix\Main\Error;
use Bitrix\Main\Request;
use Bitrix\Sale\Payment;
use Bitrix\Sale\PaySystem;
use Forkel\VtbAcquiring;

/**
 * Локальный обработчик способа оплаты «Онлайн-оплата через ВТБ» (TASK-020).
 *
 * Используется до установки/настройки официального модуля vtbpayments.ecom (обработчик vtbpayments):
 * - при включённом VTB_DEMO_MODE=1 (не в production) направляет покупателя на страницу
 *   /personal/order/payment/?ORDER_ID=N для явно обозначенной локальной имитации успеха или отказа;
 * - если банковский режим включён без необходимых настроек (VTB_DEMO_MODE=0 или APP_ENV=production),
 *   сохраняет заказ и выводит понятное сообщение о временной недоступности оплаты.
 *
 * Внешние webhook-запросы этот обработчик не принимает (getIndicativeFields() пуст),
 * поэтому он не пересекается с /bitrix/tools/sale_ps_result.php и /local/ajax/payment_webhook.php.
 */
class ForkelVtbHandler extends PaySystem\ServiceHandler
{
    public function getCurrencyList()
    {
        return ['RUB'];
    }

    protected function isTestMode(Payment $payment = null)
    {
        return VtbAcquiring::isTestMode();
    }

    public function initiatePay(Payment $payment, Request $request = null)
    {
        $result = new PaySystem\ServiceResult();
        $order = $payment->getOrder();
        $orderId = $order ? (int)$order->getId() : (int)$payment->getOrderId();

        $params = [
            'URL' => '',
            'SUM' => (float)$payment->getSum(),
            'CURRENCY' => $payment->getCurrency() ?: 'RUB',
            'ORDER_ID' => $orderId,
            'ACCOUNT_NUMBER' => $order ? (string)$order->getField('ACCOUNT_NUMBER') : (string)$orderId,
            'PAY_SYSTEM_NAME' => (string)($this->service->getField('NAME') ?: VtbAcquiring::PAY_SYSTEM_NAME),
            'PAID' => $payment->isPaid(),
            'DEMO' => false,
            'ERROR' => '',
        ];

        if ($params['PAID']) {
            // Заказ уже оплачен — шаблон отобразит статус.
        } elseif (VtbAcquiring::isDemoMode($payment)) {
            $params['DEMO'] = true;
            $params['URL'] = '/personal/order/payment/?ORDER_ID=' . $orderId;
        } else {
            $params['ERROR'] = 'Онлайн-оплата через ВТБ временно недоступна. Ваш заказ сохранён — менеджер свяжется с вами для согласования оплаты.';
            PaySystem\Logger::addError(static::class . ': VTB acquiring is not configured (module vtbpayments.ecom / merchant credentials missing)');
            VtbAcquiring::log('UNAVAILABLE', 'Order #' . $orderId . ' payment #' . $payment->getId() . ': bank mode active without configured vtbpayments.ecom');
        }

        $this->setExtraParams($params);
        $template = $this->showTemplate($payment, 'template');
        if ($template->isSuccess()) {
            $result->setTemplate($template->getTemplate());
        } else {
            $result->addErrors($template->getErrors());
        }
        if ($params['URL'] !== '') {
            $result->setPaymentUrl($params['URL']);
        }

        return $result;
    }

    public function processRequest(Payment $payment, Request $request)
    {
        $result = new PaySystem\ServiceResult();
        $result->addError(new Error('Local handler forkelvtb does not accept bank webhooks; switch to official handler vtbpayments'));
        return $result;
    }

    public function getPaymentIdFromRequest(Request $request)
    {
        return null;
    }

    public static function getIndicativeFields()
    {
        return [];
    }
}
