<?php
namespace Forkel;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\IO\File;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Sale\Order;
use Bitrix\Sale\Payment;
use Bitrix\Sale\PaySystem;
use Bitrix\Sale\PriceMaths;

/**
 * Интернет-эквайринг Банка ВТБ (официальный модуль vtbpayments.ecom + локальный Beta Demo) — TASK-020.
 *
 * Режимы работы:
 * 1. Банковский режим (официальный модуль vtbpayments.ecom, обработчик vtbpayments):
 *    - используется при установленном модуле vtbpayments.ecom, заполненных реквизитах мерчанта
 *      (Client ID / Client Secret) и выключенном VTB_DEMO_MODE (в production деморежим всегда отключён);
 *    - выбор способа оплаты (банковская карта Мир/Visa/Mastercard или СБП) происходит на платёжной
 *      странице ВТБ, если оба продукта включены в договоре мерчанта;
 *    - уведомления банка обрабатываются штатным механизмом модуля vtbpayments.ecom (PaySystem\Service::processRequest
 *      через /bitrix/tools/sale_ps_result.php или выделенный маршрут /local/ajax/vtb_webhook.php) со сверкой
 *      принадлежности оплаты, суммы и валюты и защитой от повторных изменений при дублирующих уведомлениях.
 * 2. Явный локальный деморежим Beta (VTB_DEMO_MODE=1 при APP_ENV != production и без реквизитов банка):
 *    - позволяет оформить заказ со способом «Онлайн-оплата через ВТБ» и пройти локальную имитацию
 *      успешной или неуспешной оплаты без обращения к серверам ВТБ (только для своего заказа с sessid).
 * 3. Банковский режим без настроенных реквизитов / модуля (VTB_DEMO_MODE=0 или APP_ENV=production):
 *    - заказ сохраняется со способом «Онлайн-оплата через ВТБ», покупателю выводится понятное сообщение
 *      о временной недоступности онлайн-оплаты без имитации платежа.
 */
final class VtbAcquiring
{
    public const PAY_SYSTEM_CODE = 'forkel_vtb_ecom';
    public const PAY_SYSTEM_NAME = 'Онлайн-оплата через ВТБ';
    public const PAY_SYSTEM_DESCRIPTION = 'Оплата банковской картой (Мир, Visa, Mastercard) или через СБП на защищённой платёжной странице Банка ВТБ.';
    public const PAY_SYSTEM_SORT = 250;

    public const OFFICIAL_MODULE = 'vtbpayments.ecom';
    public const OFFICIAL_MODULE_VERSION = '1.15.28';
    public const OFFICIAL_HANDLER = 'vtbpayments';
    public const LOCAL_HANDLER = 'forkelvtb';

    public const DEMO_STATUS_PAID = 'vtb_demo_paid';
    public const DEMO_STATUS_DECLINED = 'vtb_demo_declined';

    /** В production (и если APP_ENV не задан) деморежим жёстко запрещён. */
    public static function isProductionEnv(): bool
    {
        $env = strtolower(trim(Env::get('APP_ENV', 'production')));
        return $env === '' || $env === 'production' || $env === 'prod';
    }

    public static function hasEnvCredentials(): bool
    {
        return trim(Env::get('VTB_CLIENT_ID')) !== ''
            && trim(Env::get('VTB_CLIENT_SECRET')) !== '';
    }

    public static function isTestMode(): bool
    {
        return Env::get('VTB_TEST_MODE', '1') !== '0';
    }

    public static function returnUrlTemplate(): string
    {
        $tpl = trim(Env::get('VTB_RETURN_URL', '/personal/order/payment/?ORDER_ID=#ID#'));
        return $tpl !== '' ? $tpl : '/personal/order/payment/?ORDER_ID=#ID#';
    }

    public static function isOfficialModuleInstalled(): bool
    {
        return class_exists(ModuleManager::class)
            && ModuleManager::isModuleInstalled(self::OFFICIAL_MODULE);
    }

    public static function isOfficialModuleLoaded(): bool
    {
        return self::isOfficialModuleInstalled()
            && Loader::includeModule(self::OFFICIAL_MODULE);
    }

    /** Проверяет наличие установленного модуля vtbpayments.ecom и системного обработчика vtbpayments. */
    public static function isOfficialHandlerAvailable(): bool
    {
        if (!self::isOfficialModuleInstalled() || !Loader::includeModule('sale')) {
            return false;
        }
        $docRoot = Application::getDocumentRoot();
        foreach (PaySystem\Manager::getHandlerDirectories() as $dir) {
            if (File::isFileExists($docRoot . $dir . self::OFFICIAL_HANDLER . '/handler.php')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Проверяет, что у официального обработчика vtbpayments заполнены обязательные реквизиты мерчанта
     * (Client ID и Client Secret в бизнес-смыслах Битрикса PAYSYSTEM_<ID>).
     */
    public static function isOfficialHandlerConfigured(PaySystem\Service $service, Payment $payment): bool
    {
        if ((string)$service->getField('ACTION_FILE') !== self::OFFICIAL_HANDLER) {
            return false;
        }
        if (!self::isOfficialModuleLoaded() || !self::isOfficialHandlerAvailable()) {
            return false;
        }

        $busValues = $service->getParamsBusValue($payment);
        if (!is_array($busValues) || $busValues === []) {
            return false;
        }

        $desc = $service->getHandlerDescription();
        $codes = is_array($desc['CODES'] ?? null) ? $desc['CODES'] : [];

        $clientIdKey = self::detectParamKey($codes, $busValues, ['client_id', 'clientid', 'user_name', 'username', 'merchant_login']);
        $clientSecretKey = self::detectParamKey($codes, $busValues, ['client_secret', 'clientsecret', 'secret_key', 'password']);

        if ($clientIdKey !== null && $clientSecretKey !== null) {
            return trim((string)($busValues[$clientIdKey] ?? '')) !== ''
                && trim((string)($busValues[$clientSecretKey] ?? '')) !== '';
        }

        // Если модуль использует нестандартные коды в новой версии: проверяем по названиям полей из описания.
        $idFound = false;
        $secretFound = false;
        foreach ($codes as $code => $meta) {
            $label = mb_strtolower((string)($meta['NAME'] ?? '') . ' ' . $code);
            $val = trim((string)($busValues[$code] ?? ''));
            if (str_contains($label, 'client id') || str_contains($label, 'идентификатор')) {
                $idFound = $val !== '';
            }
            if (str_contains($label, 'client secret') || str_contains($label, 'секрет') || str_contains($label, 'ключ')) {
                $secretFound = $val !== '';
            }
        }

        return $idFound && $secretFound;
    }

    /**
     * Явный локальный деморежим Beta:
     * - должен быть явно включён через VTB_DEMO_MODE=1;
     * - никогда не работает в production (APP_ENV=production);
     * - автоматически уступает банковскому режиму, если заданы реквизиты VTB_CLIENT_ID / VTB_CLIENT_SECRET
     *   или настроен официальный обработчик vtbpayments.
     */
    public static function isDemoMode(?Payment $payment = null): bool
    {
        if (self::isProductionEnv()) {
            return false;
        }
        if (Env::get('VTB_DEMO_MODE', '0') !== '1') {
            return false;
        }
        if (self::hasEnvCredentials()) {
            return false;
        }
        if ($payment !== null) {
            $service = $payment->getPaySystem();
            if ($service && self::isOfficialHandlerConfigured($service, $payment)) {
                return false;
            }
        }
        return true;
    }

    /** Готов ли банковский режим ВТБ к реальному переходу на платёжную страницу банка. */
    public static function isBankReady(Payment $payment): bool
    {
        if (self::isDemoMode($payment)) {
            return false;
        }
        $service = $payment->getPaySystem();
        return $service !== null && self::isOfficialHandlerConfigured($service, $payment);
    }

    public static function isVtbService(?PaySystem\Service $service): bool
    {
        if ($service === null) {
            return false;
        }
        $code = (string)$service->getField('CODE');
        $action = (string)$service->getField('ACTION_FILE');
        return $code === self::PAY_SYSTEM_CODE
            || in_array($action, [self::LOCAL_HANDLER, self::OFFICIAL_HANDLER], true);
    }

    public static function isVtbPayment(Payment $payment): bool
    {
        return self::isVtbService($payment->getPaySystem());
    }

    /** Находит оплату ВТБ в заказе (приоритет у ещё не оплаченной внешней оплаты). */
    public static function findOrderVtbPayment(Order $order): ?Payment
    {
        $found = null;
        foreach ($order->getPaymentCollection() as $payment) {
            if ($payment->isInner()) {
                continue;
            }
            if (self::isVtbPayment($payment)) {
                $found = $payment;
                if (!$payment->isPaid()) {
                    return $payment;
                }
            }
        }
        return $found;
    }

    /** Находит онлайн-оплату заказа (Альфа-Банк или ВТБ) для страницы /personal/order/payment/. */
    public static function findOrderOnlinePayment(Order $order): ?Payment
    {
        $found = null;
        foreach ($order->getPaymentCollection() as $payment) {
            if ($payment->isInner()) {
                continue;
            }
            $service = $payment->getPaySystem();
            if (!$service) {
                continue;
            }
            $isAlfa = (string)$service->getField('ACTION_FILE') === AlfaBank::HANDLER;
            if ($isAlfa || self::isVtbService($service)) {
                $found = $payment;
                if (!$payment->isPaid()) {
                    return $payment;
                }
            }
        }
        return $found;
    }

    public static function normalizeCurrency(?string $currency): string
    {
        $norm = strtoupper(trim((string)$currency));
        if (in_array($norm, ['643', '810', 'RUR', 'RUB'], true)) {
            return 'RUB';
        }
        return $norm;
    }

    /**
     * Сверка суммы и валюты платежа перед подтверждением оплаты.
     * @param mixed $reportedSum
     * @return array{ok: bool, reason: string}
     */
    public static function isAmountAndCurrencyValid(Payment $payment, $reportedSum, ?string $reportedCurrency): array
    {
        $expectedCurrency = self::normalizeCurrency($payment->getCurrency() ?: 'RUB');
        if ($reportedCurrency !== null && trim($reportedCurrency) !== '') {
            $actualCurrency = self::normalizeCurrency($reportedCurrency);
            if ($actualCurrency !== $expectedCurrency) {
                return [
                    'ok' => false,
                    'reason' => "currency mismatch (expected {$expectedCurrency}, got {$actualCurrency})",
                ];
            }
        }

        if ($reportedSum !== null && $reportedSum !== '') {
            if (!is_numeric($reportedSum)) {
                return ['ok' => false, 'reason' => 'non-numeric PS_SUM'];
            }
            $expectedSum = PriceMaths::roundPrecision((float)$payment->getSum());
            $actualSum = PriceMaths::roundPrecision((float)$reportedSum);
            if ($actualSum <= 0 || abs($expectedSum - $actualSum) > 0.001) {
                return [
                    'ok' => false,
                    'reason' => sprintf('amount mismatch (expected %.2f, got %.2f)', $expectedSum, $actualSum),
                ];
            }
        }

        return ['ok' => true, 'reason' => ''];
    }

    /**
     * Защита инициализации платежа (sale:onSalePsBeforeInitiatePay):
     * если выбран системный обработчик vtbpayments, но реквизиты банка ещё не настроены,
     * блокируем некорректный вызов внешнего шлюза и отдаём понятное сообщение покупателю.
     */
    public static function guardBeforeInitiatePay(Event $event): ?EventResult
    {
        $payment = $event->getParameter('payment');
        $service = $event->getParameter('service');
        if (!($payment instanceof Payment) || !($service instanceof PaySystem\Service)) {
            return null;
        }
        if (!self::isVtbService($service) || (string)$service->getField('ACTION_FILE') !== self::OFFICIAL_HANDLER) {
            return null;
        }
        if (!self::isOfficialHandlerConfigured($service, $payment)) {
            self::log(
                'INIT_UNCONFIGURED',
                'Order #' . $payment->getOrderId() . ' payment #' . $payment->getId() . ': vtbpayments credentials are not configured'
            );
            return new EventResult(EventResult::ERROR, [
                'ERROR' => new Error('Онлайн-оплата через ВТБ временно недоступна. Заказ сохранён — менеджер свяжется с вами для согласования оплаты.'),
            ]);
        }
        return null;
    }

    /**
     * Защита сохранения оплаты ВТБ (sale:OnBeforeSalePaymentEntitySaved):
     * 1) При переходе PAID N -> Y через официальный обработчик vtbpayments сверяет сумму и валюту
     *    (если обработчик записал PS_SUM / PS_CURRENCY); при расхождении отменяет перевод в PAID=Y.
     * 2) При повторном уведомлении по уже оплаченной оплате (PAID Y -> Y без возврата) сохраняет исходную
     *    дату оплаты DATE_PAID, исключая повторные изменения.
     */
    public static function guardPaymentBeforeSave(Event $event): void
    {
        $payment = $event->getParameter('ENTITY');
        if (!($payment instanceof Payment) || !self::isVtbPayment($payment)) {
            return;
        }
        $service = $payment->getPaySystem();
        if (!$service || (string)$service->getField('ACTION_FILE') !== self::OFFICIAL_HANDLER) {
            return;
        }

        $original = (array)$event->getParameter('VALUES');
        $wasPaid = ($original['PAID'] ?? 'N') === 'Y';
        $nowPaid = $payment->isPaid();

        if ($wasPaid && $nowPaid && (string)$payment->getField('IS_RETURN') === Payment::RETURN_NONE) {
            if (!empty($original['DATE_PAID']) && $payment->getFields()->isChanged('DATE_PAID')) {
                $payment->setFieldNoDemand('DATE_PAID', $original['DATE_PAID']);
            }
            self::log(
                'WEBHOOK_REPEAT_NOOP',
                'Order #' . $payment->getOrderId() . ' payment #' . $payment->getId() . ' already paid; duplicate update ignored'
            );
            return;
        }

        if (!$wasPaid && $nowPaid) {
            $check = self::isAmountAndCurrencyValid(
                $payment,
                $payment->getField('PS_SUM'),
                $payment->getField('PS_CURRENCY') !== null ? (string)$payment->getField('PS_CURRENCY') : null
            );
            if (!$check['ok']) {
                $payment->setFieldNoDemand('PAID', 'N');
                $payment->setFieldNoDemand('PS_STATUS', 'N');
                $desc = trim((string)$payment->getField('PS_STATUS_DESCRIPTION'));
                $payment->setFieldNoDemand(
                    'PS_STATUS_DESCRIPTION',
                    mb_substr(($desc !== '' ? $desc . '; ' : '') . 'Отклонено сверкой FORKEL: ' . $check['reason'], 0, 250)
                );
                self::log(
                    'WEBHOOK_MISMATCH_BLOCKED',
                    'Order #' . $payment->getOrderId() . ' payment #' . $payment->getId() . ': ' . $check['reason']
                );
            }
        }
    }

    public static function log(string $status, string $message): void
    {
        $docRoot = ($_SERVER['DOCUMENT_ROOT'] ?? '') !== '' ? $_SERVER['DOCUMENT_ROOT'] : '/var/www/html';
        $dir = rtrim($docRoot, '/') . '/local/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $safeStatus = preg_replace('/[^A-Z0-9_-]/i', '', $status) ?: 'INFO';
        $safeMessage = str_replace(["\r", "\n"], ' ', $message);
        @file_put_contents(
            $dir . '/vtb_payment.log',
            '[' . date('Y-m-d H:i:s') . '] [' . $safeStatus . '] ' . $safeMessage . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }

    /**
     * @param array<string, mixed> $codes
     * @param array<string, mixed> $busValues
     * @param string[] $needles
     */
    private static function detectParamKey(array $codes, array $busValues, array $needles): ?string
    {
        $allKeys = array_unique(array_merge(array_keys($codes), array_keys($busValues)));
        foreach ($needles as $needle) {
            $needleNorm = str_replace(['_', '-'], '', strtolower($needle));
            foreach ($allKeys as $key) {
                $keyNorm = str_replace(['_', '-'], '', strtolower((string)$key));
                if ($keyNorm === $needleNorm || str_ends_with($keyNorm, $needleNorm)) {
                    return (string)$key;
                }
            }
        }
        return null;
    }
}
