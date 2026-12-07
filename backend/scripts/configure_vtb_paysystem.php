<?php
/**
 * Идемпотентная синхронизация способа оплаты «Онлайн-оплата через ВТБ» (TASK-020).
 *
 * Запуск после активации лицензии Битрикса и установки vtbpayments.ecom:
 *   docker exec -i forkel-php php < backend/scripts/configure_vtb_paysystem.php
 *   (или напрямую на сервере: php backend/scripts/configure_vtb_paysystem.php)
 *
 * Для первичной регистрации платёжной системы также используйте штатную миграцию:
 *   docker exec forkel-php php /var/www/html/local/modules/sprint.migration/tools/migrate.php up
 *
 * Что делает скрипт:
 * 1. Проверяет установку официального модуля vtbpayments.ecom и наличие обработчика vtbpayments.
 * 2. Находит или создаёт единственную платёжную систему CODE=forkel_vtb_ecom («Онлайн-оплата через ВТБ»),
 *    деактивирует возможные дубли от установщика модуля и проверяет ограничения типов плательщиков [1, 2].
 * 3. Переключает обработчик:
 *    - VTB_DEMO_MODE=1 (не production, без ключей) -> локальный обработчик forkelvtb (Beta Demo);
 *    - установлен vtbpayments.ecom и VTB_DEMO_MODE=0 (или заданы VTB_CLIENT_ID + VTB_CLIENT_SECRET) -> vtbpayments.
 * 4. Если установлен vtbpayments.ecom и в окружении заданы VTB_CLIENT_ID / VTB_CLIENT_SECRET, записывает их
 *    в бизнес-смыслы PAYSYSTEM_<ID> без хранения секретов в Git и выводит список кодов настроек модуля.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$docRoot = realpath(__DIR__ . '/../www');
if ($docRoot === false || !is_dir($docRoot . '/bitrix')) {
    $docRoot = '/var/www/html';
}
$_SERVER['DOCUMENT_ROOT'] = $docRoot;

define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('BX_BUFFER_USED', true);

require $docRoot . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Sale\BusinessValue;
use Bitrix\Sale\Internals\ServiceRestrictionTable;
use Bitrix\Sale\PaySystem;
use Bitrix\Sale\Registry;
use Bitrix\Sale\Services\PaySystem\Restrictions\Manager as PaySystemRestrictionManager;
use Forkel\Env;
use Forkel\VtbAcquiring;

if (!Loader::includeModule('sale')) {
    fwrite(STDERR, "[ERR] Модуль sale недоступен.\n");
    exit(1);
}

$moduleInstalled = VtbAcquiring::isOfficialModuleInstalled();
$handlerAvailable = VtbAcquiring::isOfficialHandlerAvailable();
$demoMode = VtbAcquiring::isDemoMode();

echo "[INFO] APP_ENV=" . Env::get('APP_ENV', 'production')
    . " VTB_DEMO_MODE=" . Env::get('VTB_DEMO_MODE', '0')
    . " VTB_TEST_MODE=" . Env::get('VTB_TEST_MODE', '1') . "\n";
echo "[INFO] vtbpayments.ecom installed=" . ($moduleInstalled ? 'YES' : 'NO')
    . " handler(vtbpayments)=" . ($handlerAvailable ? 'YES' : 'NO')
    . " effectiveDemoMode=" . ($demoMode ? 'YES' : 'NO') . "\n";

$targetHandler = ($handlerAvailable && !$demoMode)
    ? VtbAcquiring::OFFICIAL_HANDLER
    : VtbAcquiring::LOCAL_HANDLER;

$primary = PaySystem\Manager::getList([
    'filter' => ['=CODE' => VtbAcquiring::PAY_SYSTEM_CODE],
    'order' => ['ID' => 'ASC'],
])->fetch();

if (!$primary) {
    $primary = PaySystem\Manager::getList([
        'filter' => ['@ACTION_FILE' => [VtbAcquiring::OFFICIAL_HANDLER, VtbAcquiring::LOCAL_HANDLER]],
        'order' => ['ID' => 'ASC'],
    ])->fetch();
}

$fields = [
    'NAME' => VtbAcquiring::PAY_SYSTEM_NAME,
    'PSA_NAME' => VtbAcquiring::PAY_SYSTEM_NAME,
    'CODE' => VtbAcquiring::PAY_SYSTEM_CODE,
    'ACTION_FILE' => $targetHandler,
    'PS_MODE' => '',
    'ACTIVE' => 'Y',
    'SORT' => VtbAcquiring::PAY_SYSTEM_SORT,
    'DESCRIPTION' => VtbAcquiring::PAY_SYSTEM_DESCRIPTION,
    'NEW_WINDOW' => 'N',
    'HAVE_PAYMENT' => 'Y',
    'IS_CASH' => 'N',
];

if ($primary) {
    $psId = (int)$primary['ID'];
    $res = PaySystem\Manager::update($psId, $fields);
    if (!$res->isSuccess()) {
        fwrite(STDERR, "[ERR] PaySystem update #{$psId}: " . implode('; ', $res->getErrorMessages()) . "\n");
        exit(1);
    }
    echo "[PAY] Updated #{$psId} (" . VtbAcquiring::PAY_SYSTEM_CODE . ") -> {$targetHandler}\n";
} else {
    $res = PaySystem\Manager::add($fields + [
        'ENTITY_REGISTRY_TYPE' => Registry::REGISTRY_TYPE_ORDER,
    ]);
    if (!$res->isSuccess()) {
        fwrite(STDERR, "[ERR] PaySystem add: " . implode('; ', $res->getErrorMessages()) . "\n");
        exit(1);
    }
    $psId = (int)$res->getId();
    echo "[PAY] Created #{$psId} (" . VtbAcquiring::PAY_SYSTEM_CODE . ") -> {$targetHandler}\n";
}

// Синхронизация ограничения по типам плательщиков [1, 2] без дублей
$rstrClass = '\\Bitrix\\Sale\\Services\\PaySystem\\Restrictions\\PersonType';
$rsRstr = ServiceRestrictionTable::getList([
    'filter' => [
        '=SERVICE_ID' => $psId,
        '=SERVICE_TYPE' => PaySystemRestrictionManager::SERVICE_TYPE_PAYMENT,
        '=CLASS_NAME' => $rstrClass,
    ],
    'order' => ['ID' => 'ASC'],
]);
$firstRstr = null;
while ($r = $rsRstr->fetch()) {
    if ($firstRstr === null) {
        $firstRstr = $r;
    } else {
        ServiceRestrictionTable::delete((int)$r['ID']);
    }
}
$rstrFields = [
    'SERVICE_ID' => $psId,
    'SERVICE_TYPE' => PaySystemRestrictionManager::SERVICE_TYPE_PAYMENT,
    'CLASS_NAME' => $rstrClass,
    'SORT' => 100,
    'PARAMS' => ['PERSON_TYPE_ID' => [1, 2]],
];
if ($firstRstr !== null) {
    ServiceRestrictionTable::update((int)$firstRstr['ID'], $rstrFields);
} else {
    ServiceRestrictionTable::add($rstrFields);
}

// Деактивация лишних дублей ВТБ
$rsDup = PaySystem\Manager::getList([
    'filter' => [
        '=ACTIVE' => 'Y',
        '@ACTION_FILE' => [VtbAcquiring::OFFICIAL_HANDLER, VtbAcquiring::LOCAL_HANDLER],
    ],
]);
while ($row = $rsDup->fetch()) {
    if ((int)$row['ID'] !== $psId) {
        PaySystem\Manager::update((int)$row['ID'], ['ACTIVE' => 'N']);
        echo "[PAY] Deactivated duplicate VTB PaySystem #{$row['ID']}\n";
    }
}

// Если активен официальный обработчик vtbpayments — инспектируем его CODES и синхронизируем из .env при наличии
if ($targetHandler === VtbAcquiring::OFFICIAL_HANDLER && VtbAcquiring::isOfficialModuleLoaded()) {
    $psRow = PaySystem\Manager::getById($psId);
    $service = new PaySystem\Service($psRow);
    $desc = $service->getHandlerDescription();
    $codes = is_array($desc['CODES'] ?? null) ? $desc['CODES'] : [];
    $consumerKey = 'PAYSYSTEM_' . $psId;

    echo "[VTB] Обнаружено параметров обработчика vtbpayments: " . count($codes) . "\n";

    $clientId = trim(Env::get('VTB_CLIENT_ID'));
    $clientSecret = trim(Env::get('VTB_CLIENT_SECRET'));
    $testMode = VtbAcquiring::isTestMode();
    $returnUrl = VtbAcquiring::returnUrlTemplate();

    foreach ($codes as $code => $meta) {
        $label = mb_strtolower((string)($meta['NAME'] ?? '') . ' ' . $code);
        $type = strtoupper((string)($meta['INPUT']['TYPE'] ?? $meta['TYPE'] ?? ''));
        $valueToSet = null;

        if ($clientId !== '' && (str_contains($label, 'client id') || str_contains($label, 'client_id'))) {
            $valueToSet = $clientId;
        } elseif ($clientSecret !== '' && (str_contains($label, 'client secret') || str_contains($label, 'client_secret'))) {
            $valueToSet = $clientSecret;
        } elseif (str_contains($label, 'test') || str_contains($label, 'тестов')) {
            if ($type === 'Y/N' || $type === 'CHECKBOX') {
                $valueToSet = $testMode ? 'Y' : 'N';
            } elseif (isset($meta['INPUT']['OPTIONS']) && is_array($meta['INPUT']['OPTIONS'])) {
                foreach ($meta['INPUT']['OPTIONS'] as $optKey => $optTitle) {
                    $optNorm = mb_strtolower((string)$optKey . ' ' . (string)$optTitle);
                    if ($testMode && (str_contains($optNorm, 'test') || str_contains($optNorm, 'тест'))) {
                        $valueToSet = (string)$optKey;
                        break;
                    }
                    if (!$testMode && (str_contains($optNorm, 'prod') || str_contains($optNorm, 'боев') || str_contains($optNorm, 'default') || str_contains($optNorm, 'умолчан'))) {
                        $valueToSet = (string)$optKey;
                        break;
                    }
                }
            }
        } elseif (str_contains($label, 'возврат') && str_contains($label, 'url')) {
            $valueToSet = $returnUrl;
        }

        if ($valueToSet !== null) {
            BusinessValue::setMapping($code, $consumerKey, null, [
                'PROVIDER_KEY' => 'VALUE',
                'PROVIDER_VALUE' => $valueToSet,
            ]);
            $masked = (str_contains($label, 'secret') || str_contains($label, 'client id')) ? '[SET FROM ENV]' : $valueToSet;
            echo "[VTB] Mapped {$code} = {$masked}\n";
        } else {
            echo "[VTB] Available code: {$code} (" . ($meta['NAME'] ?? '') . ")\n";
        }
    }
}

Application::getInstance()->getManagedCache()->cleanAll();
echo "[OK] Синхронизация ВТБ завершена.\n";
