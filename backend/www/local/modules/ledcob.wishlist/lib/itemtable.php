<?php

namespace Ledcob\Wishlist;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

class ItemTable extends DataManager
{
    public static function getTableName()
    {
        return 'b_wishlist_module';
    }

    public static function getMap()
    {
        return [
            new IntegerField('ID', [
                'primary' => true,
                'autocomplete' => true,
            ]),
            new StringField('SITE_ID', [
                'required' => true,
                'size' => 2,
            ]),
            new IntegerField('USER_ID', [
                'required' => true,
                'default_value' => 0,
            ]),
            new StringField('TOKEN', [
                'required' => false,
                'size' => 32,
                'default_value' => '',
            ]),
            new StringField('SESSION_ID', [
                'required' => false,
                'size' => 128,
                'default_value' => '',
            ]),
            new IntegerField('PRODUCT_ID', [
                'required' => true,
            ]),
            new IntegerField('IBLOCK_ID', [
                'required' => true,
                'default_value' => 0,
            ]),
            new DatetimeField('DATE_INSERT', [
                'required' => true,
            ]),
        ];
    }
}
