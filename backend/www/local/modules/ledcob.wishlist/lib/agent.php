<?php

namespace Ledcob\Wishlist;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;

class Agent
{
    public static function cleanup()
    {
        if (!Loader::includeModule('ledcob.wishlist')) {
            return '\\Ledcob\\Wishlist\\Agent::cleanup();';
        }

        $connection = Application::getConnection();
        $table = ItemTable::getTableName();
        if (!$connection->isTableExists($table)) {
            return '\\Ledcob\\Wishlist\\Agent::cleanup();';
        }

        $helper = $connection->getSqlHelper();
        if ($connection->isTableExists('b_iblock_element')) {
            $connection->queryExecute(
                'DELETE w FROM ' . $helper->quote($table) . ' w '
                . 'LEFT JOIN b_iblock_element e ON e.ID = w.PRODUCT_ID '
                . 'WHERE e.ID IS NULL'
            );
        }

        $days = (int)Option::get('ledcob.wishlist', 'cleanup_guest_days', '60');
        if ($days > 0) {
            $limit = (new DateTime())->add('-' . $days . ' days');
            $connection->queryExecute(
                'DELETE FROM ' . $helper->quote($table)
                . ' WHERE USER_ID = 0 AND DATE_INSERT < ' . $helper->convertToDbDateTime($limit)
            );
        }

        return '\\Ledcob\\Wishlist\\Agent::cleanup();';
    }
}
