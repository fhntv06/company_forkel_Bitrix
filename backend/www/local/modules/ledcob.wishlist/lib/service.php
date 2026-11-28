<?php

namespace Ledcob\Wishlist;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Cookie;

class Service
{
    public const COOKIE = 'LEDCOB_WISHLIST';
    public const MODULE_ID = 'ledcob.wishlist';

    public static function option($name, $default = '')
    {
        return Option::get(self::MODULE_ID, $name, (string)$default);
    }

    public static function currentSiteId()
    {
        return defined('SITE_ID') && SITE_ID !== '' ? (string)SITE_ID : 's1';
    }

    public static function currentUserId()
    {
        global $USER;
        if (is_object($USER) && method_exists($USER, 'IsAuthorized') && $USER->IsAuthorized()) {
            return (int)$USER->GetID();
        }

        return 0;
    }

    public static function existingToken()
    {
        $token = (string)Context::getCurrent()->getRequest()->getCookie(self::COOKIE);
        if ($token === '' && isset($_COOKIE[self::COOKIE])) {
            $token = (string)$_COOKIE[self::COOKIE];
        }

        return preg_match('/^[a-f0-9]{32}$/', $token) ? $token : '';
    }

    public static function ensureToken()
    {
        $token = self::existingToken();
        if ($token !== '') {
            return $token;
        }

        $token = bin2hex(random_bytes(16));
        $days = (int)self::option('cookie_days', '180');
        if ($days < 1) {
            $days = 1;
        }
        if ($days > 3650) {
            $days = 3650;
        }

        $request = Context::getCurrent()->getRequest();
        $cookie = new Cookie(self::COOKIE, $token, time() + $days * 86400);
        $cookie->setPath('/');
        $cookie->setHttpOnly(true);
        $cookie->setSecure($request->isHttps());
        Context::getCurrent()->getResponse()->addCookie($cookie);
        $_COOKIE[self::COOKIE] = $token;

        return $token;
    }

    public static function ownerFilter()
    {
        $filter = ['=SITE_ID' => self::currentSiteId()];
        $userId = self::currentUserId();
        if ($userId > 0) {
            $filter['=USER_ID'] = $userId;
            return $filter;
        }

        $filter['=USER_ID'] = 0;
        $or = ['LOGIC' => 'OR'];
        $token = self::existingToken();
        $sessionId = self::sessionId();
        if ($token !== '') {
            $or[] = ['=TOKEN' => $token];
        }
        if ($sessionId !== '') {
            $or[] = ['=SESSION_ID' => $sessionId];
        }
        if (count($or) === 1) {
            $filter['=ID'] = 0;
            return $filter;
        }

        $filter[] = $or;
        return $filter;
    }

    public static function getProductIds()
    {
        $ids = [];
        $rows = ItemTable::getList([
            'filter' => self::ownerFilter(),
            'select' => ['PRODUCT_ID'],
            'order' => ['DATE_INSERT' => 'DESC', 'ID' => 'DESC'],
        ]);
        while ($row = $rows->fetch()) {
            $id = (int)$row['PRODUCT_ID'];
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    public static function count(array $arFilter = [])
    {
        $ids = self::getProductIds();
        if (!$ids) {
            return 0;
        }
        if (!Loader::includeModule('iblock')) {
            return count($ids);
        }

        $filter = [
            'ID' => $ids,
            'ACTIVE' => 'Y',
            'SITE_ID' => self::currentSiteId(),
            'CHECK_PERMISSIONS' => 'Y',
        ];
        if (!empty($arFilter['IBLOCK_ID'])) {
            $filter['IBLOCK_ID'] = $arFilter['IBLOCK_ID'];
        }
        if (!empty($arFilter['IBLOCK_TYPE'])) {
            $filter['IBLOCK_TYPE'] = $arFilter['IBLOCK_TYPE'];
        }

        return (int)\CIBlockElement::GetList([], $filter, []);
    }

    public static function contains($productId)
    {
        $productId = (int)$productId;
        if ($productId <= 0) {
            return false;
        }

        $filter = self::ownerFilter();
        $filter['=PRODUCT_ID'] = $productId;
        $row = ItemTable::getList([
            'filter' => $filter,
            'select' => ['ID'],
            'limit' => 1,
        ])->fetch();

        return (bool)$row;
    }

    public static function add($productId)
    {
        $productId = (int)$productId;
        if ($productId <= 0) {
            return self::fail('Invalid product ID');
        }

        $userId = self::currentUserId();
        if ($userId <= 0 && self::option('allow_guests', 'Y') !== 'Y') {
            return self::fail('\u0410\u0432\u0442\u043e\u0440\u0438\u0437\u0443\u0439\u0442\u0435\u0441\u044c, \u0447\u0442\u043e\u0431\u044b \u0434\u043e\u0431\u0430\u0432\u0438\u0442\u044c \u0442\u043e\u0432\u0430\u0440 \u0432 \u0438\u0437\u0431\u0440\u0430\u043d\u043d\u043e\u0435.');
        }

        if (!Loader::includeModule('iblock')) {
            return self::fail('\u041c\u043e\u0434\u0443\u043b\u044c \u0418\u043d\u0444\u043e\u0431\u043b\u043e\u043a\u0438 \u043d\u0435 \u0443\u0441\u0442\u0430\u043d\u043e\u0432\u043b\u0435\u043d.');
        }

        $element = \CIBlockElement::GetList(
            [],
            ['ID' => $productId, 'ACTIVE' => 'Y', 'SITE_ID' => self::currentSiteId(), 'CHECK_PERMISSIONS' => 'Y'],
            false,
            false,
            ['ID', 'IBLOCK_ID']
        )->Fetch();
        if (!$element) {
            return self::fail('\u0422\u043e\u0432\u0430\u0440 \u043d\u0435 \u043d\u0430\u0439\u0434\u0435\u043d.');
        }

        $allowed = self::allowedIblocks();
        $iblockId = (int)$element['IBLOCK_ID'];
        if ($allowed && !in_array($iblockId, $allowed, true)) {
            return self::fail('\u042d\u0442\u043e\u0442 \u0442\u043e\u0432\u0430\u0440 \u043d\u0435\u043b\u044c\u0437\u044f \u0434\u043e\u0431\u0430\u0432\u0438\u0442\u044c \u0432 \u0438\u0437\u0431\u0440\u0430\u043d\u043d\u043e\u0435.');
        }

        if (self::contains($productId)) {
            return self::fail('\u041f\u0440\u043e\u0434\u0443\u043a\u0442 \u0443\u0436\u0435 \u0432 \u0441\u043f\u0438\u0441\u043a\u0435 \u0438\u0437\u0431\u0440\u0430\u043d\u043d\u043e\u0433\u043e.');
        }

        $max = (int)self::option('max_items', '200');
        if ($max > 0 && count(self::getProductIds()) >= $max) {
            return self::fail('\u0412 \u0438\u0437\u0431\u0440\u0430\u043d\u043d\u043e\u043c \u0443\u0436\u0435 \u043c\u0430\u043a\u0441\u0438\u043c\u0443\u043c \u0442\u043e\u0432\u0430\u0440\u043e\u0432.');
        }

        $event = new Event(self::MODULE_ID, 'OnBeforeAdd', ['PRODUCT_ID' => $productId, 'IBLOCK_ID' => $iblockId]);
        $event->send();
        foreach ($event->getResults() as $result) {
            if ($result->getType() === EventResult::ERROR) {
                $params = $result->getParameters();
                $message = is_array($params) ? (string)($params['message'] ?? '') : '';
                return self::fail($message !== '' ? $message : '\u0414\u043e\u0431\u0430\u0432\u043b\u0435\u043d\u0438\u0435 \u043e\u0442\u043c\u0435\u043d\u0435\u043d\u043e.');
            }
        }

        $token = $userId > 0 ? '' : self::ensureToken();
        $add = ItemTable::add([
            'SITE_ID' => self::currentSiteId(),
            'USER_ID' => $userId,
            'TOKEN' => $token,
            'SESSION_ID' => $userId > 0 ? '' : self::sessionId(),
            'PRODUCT_ID' => $productId,
            'IBLOCK_ID' => $iblockId,
            'DATE_INSERT' => new DateTime(),
        ]);
        if (!$add->isSuccess()) {
            return self::fail(implode(' ', $add->getErrorMessages()));
        }

        (new Event(self::MODULE_ID, 'OnAfterAdd', ['PRODUCT_ID' => $productId, 'IBLOCK_ID' => $iblockId]))->send();

        return [
            'status' => 'success',
            'message' => '\u041f\u0440\u043e\u0434\u0443\u043a\u0442 \u0434\u043e\u0431\u0430\u0432\u043b\u0435\u043d \u0432 \u0441\u043f\u0438\u0441\u043e\u043a \u0438\u0437\u0431\u0440\u0430\u043d\u043d\u043e\u0433\u043e.',
        ];
    }

    public static function remove($productId)
    {
        $productId = (int)$productId;
        if ($productId <= 0) {
            return self::fail('Invalid product ID');
        }
        if (!self::contains($productId)) {
            return self::fail('\u041f\u0440\u043e\u0434\u0443\u043a\u0442 \u0435\u0449\u0451 \u043d\u0435 \u0434\u043e\u0431\u0430\u0432\u043b\u0435\u043d.');
        }

        $filter = self::ownerFilter();
        $filter['=PRODUCT_ID'] = $productId;
        $rows = ItemTable::getList([
            'filter' => $filter,
            'select' => ['ID'],
        ]);
        while ($row = $rows->fetch()) {
            ItemTable::delete((int)$row['ID']);
        }

        (new Event(self::MODULE_ID, 'OnAfterRemove', ['PRODUCT_ID' => $productId]))->send();

        return [
            'status' => 'success',
            'message' => '\u041f\u0440\u043e\u0434\u0443\u043a\u0442 \u0443\u0434\u0430\u043b\u0435\u043d \u0438\u0437 \u0441\u043f\u0438\u0441\u043a\u0430.',
        ];
    }

    public static function deleteProduct($productId)
    {
        $productId = (int)$productId;
        if ($productId <= 0) {
            return;
        }

        $rows = ItemTable::getList([
            'filter' => ['=PRODUCT_ID' => $productId],
            'select' => ['ID'],
        ]);
        while ($row = $rows->fetch()) {
            ItemTable::delete((int)$row['ID']);
        }
    }

    public static function mergeTokenToUser($token, $userId)
    {
        $userId = (int)$userId;
        if ($userId <= 0) {
            return;
        }

        $siteId = self::currentSiteId();
        $owned = [];
        $existing = ItemTable::getList([
            'filter' => ['=SITE_ID' => $siteId, '=USER_ID' => $userId],
            'select' => ['PRODUCT_ID'],
        ]);
        while ($row = $existing->fetch()) {
            $owned[(int)$row['PRODUCT_ID']] = true;
        }

        $guestFilter = [
            '=SITE_ID' => $siteId,
            '=USER_ID' => 0,
        ];
        $or = ['LOGIC' => 'OR'];
        $token = (string)$token;
        if (preg_match('/^[a-f0-9]{32}$/', $token)) {
            $or[] = ['=TOKEN' => $token];
        }
        $sessionId = self::sessionId();
        if ($sessionId !== '') {
            $or[] = ['=SESSION_ID' => $sessionId];
        }
        if (count($or) === 1) {
            return;
        }
        $guestFilter[] = $or;

        $guests = ItemTable::getList([
            'filter' => $guestFilter,
            'select' => ['ID', 'PRODUCT_ID'],
        ]);
        while ($row = $guests->fetch()) {
            $productId = (int)$row['PRODUCT_ID'];
            if (isset($owned[$productId])) {
                ItemTable::delete((int)$row['ID']);
                continue;
            }
            ItemTable::update((int)$row['ID'], [
                'USER_ID' => $userId,
                'TOKEN' => '',
                'SESSION_ID' => '',
            ]);
            $owned[$productId] = true;
        }
    }

    public static function getElements(array $arFilter = [], $limit = 0, $sortField = 'DATE_INSERT', $sortOrder = 'DESC')
    {
        $ids = self::getProductIds();
        if (!$ids || !Loader::includeModule('iblock')) {
            return [];
        }

        $limit = (int)$limit;
        if ($limit > 0 && count($ids) > $limit) {
            $ids = array_slice($ids, 0, $limit);
        }

        $filter = [
            'ID' => $ids,
            'ACTIVE' => 'Y',
            'SITE_ID' => self::currentSiteId(),
            'CHECK_PERMISSIONS' => 'Y',
        ];
        if (!empty($arFilter['IBLOCK_ID'])) {
            $filter['IBLOCK_ID'] = $arFilter['IBLOCK_ID'];
        }
        if (!empty($arFilter['IBLOCK_TYPE'])) {
            $filter['IBLOCK_TYPE'] = $arFilter['IBLOCK_TYPE'];
        }

        $orderField = in_array($sortField, ['NAME', 'SORT', 'ID', 'TIMESTAMP_X', 'ACTIVE_FROM'], true) ? $sortField : 'ID';
        $orderDir = strtoupper((string)$sortOrder) === 'ASC' ? 'ASC' : 'DESC';
        $position = array_flip($ids);

        $items = [];
        $result = \CIBlockElement::GetList(
            [$orderField => $orderDir],
            $filter,
            false,
            false,
            ['ID', 'IBLOCK_ID', 'NAME', 'PREVIEW_TEXT', 'PREVIEW_PICTURE', 'DETAIL_PICTURE', 'DETAIL_PAGE_URL']
        );
        while ($element = $result->GetNext()) {
            $element['IS_IN_WISHLIST'] = true;
            $element['PREVIEW_PICTURE_SRC'] = self::pictureSrc($element);
            $price = self::price((int)$element['ID']);
            $element['PRICE'] = $price['FORMATTED'];
            $element['PRICE_VALUE'] = $price['VALUE'];
            $element['CURRENCY'] = $price['CURRENCY'];
            $element['SORT_WISHLIST'] = $position[(int)$element['ID']] ?? 0;
            $items[] = $element;
        }

        if (!in_array($sortField, ['NAME', 'SORT', 'ID', 'TIMESTAMP_X', 'ACTIVE_FROM'], true)) {
            usort($items, static function ($a, $b) use ($orderDir) {
                $cmp = $a['SORT_WISHLIST'] <=> $b['SORT_WISHLIST'];
                return $orderDir === 'ASC' ? -$cmp : $cmp;
            });
        }

        return $items;
    }

    public static function installSchema()
    {
        $connection = Application::getConnection();
        $table = ItemTable::getTableName();
        $helper = $connection->getSqlHelper();
        $quoted = $helper->quote($table);

        $legacyTable = 'b_ledcob_wishlist';
        if ($connection->isTableExists($legacyTable)) {
            if ($connection->isTableExists($table)) {
                throw new \RuntimeException('Both wishlist module tables exist. Resolve the table conflict before migrating.');
            }
            $connection->queryExecute('RENAME TABLE ' . $helper->quote($legacyTable) . ' TO ' . $quoted);
        }

        if (!$connection->isTableExists($table)) {
            $connection->queryExecute(
                'CREATE TABLE ' . $quoted . ' ('
                . 'ID INT NOT NULL AUTO_INCREMENT,'
                . 'SITE_ID CHAR(2) NOT NULL,'
                . 'USER_ID INT NOT NULL DEFAULT 0,'
                . 'TOKEN CHAR(32) NOT NULL DEFAULT \'\','
                . 'SESSION_ID VARCHAR(128) NOT NULL DEFAULT \'\','
                . 'PRODUCT_ID INT NOT NULL,'
                . 'IBLOCK_ID INT NOT NULL DEFAULT 0,'
                . 'DATE_INSERT DATETIME NOT NULL,'
                . 'PRIMARY KEY (ID),'
                . 'KEY IX_LEDCOB_WISHLIST_USER (SITE_ID, USER_ID),'
                . 'KEY IX_LEDCOB_WISHLIST_TOKEN (SITE_ID, TOKEN),'
                . 'KEY IX_LEDCOB_WISHLIST_SESSION (SESSION_ID),'
                . 'KEY IX_LEDCOB_WISHLIST_PRODUCT (PRODUCT_ID)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        } else {
            $fields = $connection->getTableFields($table);
            if (!isset($fields['SESSION_ID'])) {
                $connection->queryExecute(
                    'ALTER TABLE ' . $quoted . ' ADD SESSION_ID VARCHAR(128) NOT NULL DEFAULT \'\''
                );
            }
            if (!isset($fields['TOKEN'])) {
                $connection->queryExecute(
                    'ALTER TABLE ' . $quoted . ' ADD TOKEN CHAR(32) NOT NULL DEFAULT \'\''
                );
            }
            if (!isset($fields['IBLOCK_ID'])) {
                $connection->queryExecute(
                    'ALTER TABLE ' . $quoted . ' ADD IBLOCK_ID INT NOT NULL DEFAULT 0'
                );
            }
        }


        return true;
    }

    public static function uninstallSchema()
    {
        $connection = Application::getConnection();
        $table = ItemTable::getTableName();
        if ($connection->isTableExists($table)) {
            $connection->dropTable($table);
        }
    }

    public static function migrateLegacy()
    {
        $connection = Application::getConnection();
        if (!$connection->isTableExists('b_wishlist') || !$connection->isTableExists(ItemTable::getTableName())) {
            return;
        }

        $fields = $connection->getTableFields('b_wishlist');
        if (!isset($fields['PRODUCT_ID'])) {
            return;
        }

        $helper = $connection->getSqlHelper();
        $rows = $connection->query('SELECT * FROM ' . $helper->quote('b_wishlist'));
        while ($row = $rows->fetch()) {
            $productId = (int)($row['PRODUCT_ID'] ?? 0);
            $userId = (int)($row['USER_ID'] ?? 0);
            if ($productId <= 0 || $userId <= 0) {
                continue;
            }
            $siteId = substr((string)($row['SITE_ID'] ?? 's1'), 0, 2);
            if ($siteId === '') {
                $siteId = 's1';
            }
            $exists = ItemTable::getList([
                'filter' => [
                    '=SITE_ID' => $siteId,
                    '=USER_ID' => $userId,
                    '=PRODUCT_ID' => $productId,
                ],
                'select' => ['ID'],
                'limit' => 1,
            ])->fetch();
            if ($exists) {
                continue;
            }

            $date = new DateTime();
            if (!empty($row['DATE_ADDED'])) {
                try {
                    $date = new DateTime((string)$row['DATE_ADDED'], 'Y-m-d H:i:s');
                } catch (\Exception $exception) {
                    $date = new DateTime();
                }
            }

            ItemTable::add([
                'SITE_ID' => $siteId,
                'USER_ID' => $userId,
                'TOKEN' => '',
                'SESSION_ID' => '',
                'PRODUCT_ID' => $productId,
                'IBLOCK_ID' => 0,
                'DATE_INSERT' => $date,
            ]);
        }
    }

    public static function totalRows()
    {
        $connection = Application::getConnection();
        $table = ItemTable::getTableName();
        if (!$connection->isTableExists($table)) {
            return 0;
        }
        $row = $connection->query('SELECT COUNT(*) CNT FROM ' . $connection->getSqlHelper()->quote($table))->fetch();

        return (int)($row['CNT'] ?? 0);
    }

    private static function allowedIblocks()
    {
        $raw = (string)self::option('iblocks', '');
        if ($raw === '') {
            return [];
        }

        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $id = (int)trim($part);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private static function sessionId()
    {
        $sessionId = function_exists('session_id') ? (string)session_id() : '';
        if ($sessionId === '' || strlen($sessionId) > 128) {
            return '';
        }

        return $sessionId;
    }

    private static function pictureSrc(array $element)
    {
        $fileId = (int)($element['PREVIEW_PICTURE'] ?? 0);
        if ($fileId <= 0) {
            $fileId = (int)($element['DETAIL_PICTURE'] ?? 0);
        }
        if ($fileId <= 0) {
            return '';
        }

        $path = \CFile::GetPath($fileId);

        return is_string($path) ? $path : '';
    }

    private static function price($productId)
    {
        $empty = ['VALUE' => 0, 'CURRENCY' => '', 'FORMATTED' => ''];
        if (!Loader::includeModule('catalog') || !Loader::includeModule('currency')) {
            return $empty;
        }

        global $USER;
        $groups = is_object($USER) ? $USER->GetUserGroupArray() : [2];
        $optimal = \CCatalogProduct::GetOptimalPrice($productId, 1, $groups, 'N');
        if (!is_array($optimal) || empty($optimal['RESULT_PRICE'])) {
            return $empty;
        }

        $value = (float)($optimal['RESULT_PRICE']['DISCOUNT_PRICE'] ?? 0);
        $currency = (string)($optimal['RESULT_PRICE']['CURRENCY'] ?? '');
        $formatted = $currency !== '' ? \CCurrencyLang::CurrencyFormat($value, $currency, true) : (string)$value;

        return [
            'VALUE' => $value,
            'CURRENCY' => $currency,
            'FORMATTED' => $formatted,
        ];
    }

    private static function fail($message)
    {
        return [
            'status' => 'error',
            'message' => (string)$message,
        ];
    }
}
