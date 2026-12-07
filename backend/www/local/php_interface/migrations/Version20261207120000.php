<?php

namespace Sprint\Migration;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Sale\Internals\ServiceRestrictionTable;
use Bitrix\Sale\PaySystem\Manager as PaySystemManager;
use Bitrix\Sale\Registry;
use Bitrix\Sale\Services\PaySystem\Restrictions\Manager as PaySystemRestrictionManager;
use Forkel\VtbAcquiring;

/**
 * TASK-020: регистрация отдельного способа оплаты «Онлайн-оплата через ВТБ» (CODE = forkel_vtb_ecom).
 *
 * - Сохраняет все действующие способы оплаты без изменений:
 *   Альфа-Банк Карта (forkel_alfabank_card), Альфа-Банк СБП (forkel_alfabank_sbp),
 *   оплата при получении (cash) и безналичный счёт для юрлиц (bill).
 * - Если официальный модуль vtbpayments.ecom уже установлен на стенде и выключен VTB_DEMO_MODE,
 *   назначает системный обработчик vtbpayments; иначе назначает локальный обработчик forkelvtb
 *   (явный локальный деморежим Beta либо безопасная недоступность без реквизитов).
 * - Если установщик vtbpayments.ecom ранее создал платёжную систему с ACTION_FILE=vtbpayments без CODE,
 *   миграция принимает её как основную запись forkel_vtb_ecom вместо создания второй записи, а лишние
 *   дубли деактивирует.
 * - Идемпотентно: повторный запуск не создаёт дублей платёжных систем и ограничений по типам плательщиков.
 */
class Version20261207120000 extends Version
{
    protected $author = 'FORKEL';

    protected $description = 'TASK-020: добавление способа оплаты «Онлайн-оплата через ВТБ» (forkel_vtb_ecom, Beta Demo / vtbpayments.ecom)';

    protected $moduleVersion = '5.16.1';

    private const PERSON_TYPE_IDS = [1, 2];

    public function up()
    {
        $this->requireModules();

        $useOfficialHandler = VtbAcquiring::isOfficialHandlerAvailable() && !VtbAcquiring::isDemoMode();
        $handler = $useOfficialHandler ? VtbAcquiring::OFFICIAL_HANDLER : VtbAcquiring::LOCAL_HANDLER;

        $primary = $this->findPrimaryVtbPaySystem();
        $fields = [
            'NAME' => VtbAcquiring::PAY_SYSTEM_NAME,
            'PSA_NAME' => VtbAcquiring::PAY_SYSTEM_NAME,
            'CODE' => VtbAcquiring::PAY_SYSTEM_CODE,
            'ACTION_FILE' => $handler,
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
            $res = PaySystemManager::update($psId, $fields);
            $this->assertSuccess($res, 'PaySystem #' . $psId);
            echo "[PAY] Updated #{$psId} " . VtbAcquiring::PAY_SYSTEM_CODE . " -> {$handler}\n";
        } else {
            $res = PaySystemManager::add($fields + [
                'ENTITY_REGISTRY_TYPE' => Registry::REGISTRY_TYPE_ORDER,
            ]);
            $this->assertSuccess($res, 'PaySystem ' . VtbAcquiring::PAY_SYSTEM_CODE);
            $psId = (int)$res->getId();
            echo "[PAY] Created #{$psId} " . VtbAcquiring::PAY_SYSTEM_CODE . " -> {$handler}\n";
        }

        $this->syncPersonTypeRestriction($psId, self::PERSON_TYPE_IDS);
        $this->deactivateDuplicateVtbPaySystems($psId);

        Application::getInstance()->getManagedCache()->cleanAll();
        echo "=== TASK-020 DONE ===\n";
    }

    public function down()
    {
        $this->requireModules();

        $rs = PaySystemManager::getList([
            'filter' => ['=CODE' => VtbAcquiring::PAY_SYSTEM_CODE],
            'order' => ['ID' => 'ASC'],
        ]);
        while ($row = $rs->fetch()) {
            PaySystemManager::update((int)$row['ID'], ['ACTIVE' => 'N']);
            echo "[PAY] Deactivated #{$row['ID']} " . VtbAcquiring::PAY_SYSTEM_CODE . "\n";
        }

        Application::getInstance()->getManagedCache()->cleanAll();
    }

    private function requireModules(): void
    {
        if (!Loader::includeModule('sale')) {
            throw new \RuntimeException('Модуль sale недоступен.');
        }
        if (!class_exists(VtbAcquiring::class)) {
            $path = Application::getDocumentRoot() . '/local/php_interface/classes/VtbAcquiring.php';
            if (is_file($path)) {
                require_once $path;
            }
        }
    }

    private function findPrimaryVtbPaySystem(): ?array
    {
        $byCode = PaySystemManager::getList([
            'filter' => ['=CODE' => VtbAcquiring::PAY_SYSTEM_CODE],
            'order' => ['ID' => 'ASC'],
        ])->fetch();
        if ($byCode) {
            return $byCode;
        }

        // Если официальный модуль vtbpayments.ecom уже создал запись при установке — переиспользуем её без дубля.
        $byHandler = PaySystemManager::getList([
            'filter' => ['@ACTION_FILE' => [VtbAcquiring::OFFICIAL_HANDLER, VtbAcquiring::LOCAL_HANDLER]],
            'order' => ['ID' => 'ASC'],
        ])->fetch();

        return $byHandler ?: null;
    }

    private function syncPersonTypeRestriction(int $psId, array $personTypeIds): void
    {
        $className = '\\Bitrix\\Sale\\Services\\PaySystem\\Restrictions\\PersonType';
        $rs = ServiceRestrictionTable::getList([
            'filter' => [
                '=SERVICE_ID' => $psId,
                '=SERVICE_TYPE' => PaySystemRestrictionManager::SERVICE_TYPE_PAYMENT,
                '=CLASS_NAME' => $className,
            ],
            'order' => ['ID' => 'ASC'],
        ]);

        $first = null;
        while ($row = $rs->fetch()) {
            if ($first === null) {
                $first = $row;
            } else {
                ServiceRestrictionTable::delete((int)$row['ID']);
            }
        }

        $fields = [
            'SERVICE_ID' => $psId,
            'SERVICE_TYPE' => PaySystemRestrictionManager::SERVICE_TYPE_PAYMENT,
            'CLASS_NAME' => $className,
            'SORT' => 100,
            'PARAMS' => ['PERSON_TYPE_ID' => $personTypeIds],
        ];

        if ($first !== null) {
            ServiceRestrictionTable::update((int)$first['ID'], $fields);
        } else {
            ServiceRestrictionTable::add($fields);
        }
    }

    private function deactivateDuplicateVtbPaySystems(int $primaryId): void
    {
        $rs = PaySystemManager::getList([
            'filter' => [
                '=ACTIVE' => 'Y',
                '@ACTION_FILE' => [VtbAcquiring::OFFICIAL_HANDLER, VtbAcquiring::LOCAL_HANDLER],
            ],
            'order' => ['ID' => 'ASC'],
        ]);
        while ($row = $rs->fetch()) {
            $id = (int)$row['ID'];
            if ($id !== $primaryId) {
                PaySystemManager::update($id, ['ACTIVE' => 'N']);
                echo "[PAY] Deactivated duplicate VTB PaySystem #{$id} ({$row['ACTION_FILE']})\n";
            }
        }
    }

    private function assertSuccess($result, string $what): void
    {
        if (!$result->isSuccess()) {
            throw new \RuntimeException($what . ': ' . implode('; ', $result->getErrorMessages()));
        }
    }
}
