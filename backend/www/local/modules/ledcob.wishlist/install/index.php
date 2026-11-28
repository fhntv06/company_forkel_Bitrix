<?php

use Bitrix\Main\ModuleManager;

class ledcob_wishlist extends CModule
{
    public $MODULE_ID = 'ledcob.wishlist';

    public function __construct()
    {
        require __DIR__ . '/version.php';
        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
        $this->MODULE_NAME = 'Избранное LEDCOB';
        $this->MODULE_DESCRIPTION = 'Список избранных товаров';
    }

    public function DoInstall()
    {
        require_once dirname(__DIR__) . '/lib/itemtable.php';
        require_once dirname(__DIR__) . '/lib/service.php';
        \Ledcob\Wishlist\Service::installSchema();
        $this->InstallFiles();
        ModuleManager::registerModule($this->MODULE_ID);
        RegisterModuleDependences('main', 'OnAfterUserAuthorize', $this->MODULE_ID, 'Ledcob\\Wishlist\\EventHandler', 'onAfterUserAuthorize');
        RegisterModuleDependences('iblock', 'OnAfterIBlockElementDelete', $this->MODULE_ID, 'Ledcob\\Wishlist\\EventHandler', 'onAfterElementDelete');
    }

    public function DoUninstall()
    {
        UnRegisterModuleDependences('main', 'OnAfterUserAuthorize', $this->MODULE_ID, 'Ledcob\\Wishlist\\EventHandler', 'onAfterUserAuthorize');
        UnRegisterModuleDependences('iblock', 'OnAfterIBlockElementDelete', $this->MODULE_ID, 'Ledcob\\Wishlist\\EventHandler', 'onAfterElementDelete');
        ModuleManager::unRegisterModule($this->MODULE_ID);
        $this->UnInstallFiles();
    }
    public function InstallFiles()
    {
        $root = \Bitrix\Main\Application::getDocumentRoot();
        if (!CopyDirFiles(__DIR__ . '/components', $root . '/local/components', true, true)
            || !CopyDirFiles(__DIR__ . '/tools', $root . '/bitrix/tools', true, true)
        ) {
            throw new \RuntimeException('Не удалось скопировать файлы модуля избранного.');
        }
    }

    public function UnInstallFiles()
    {
        DeleteDirFilesEx('/local/components/ledcob/wishlist.widget');
        DeleteDirFilesEx('/bitrix/tools/ledcob.wishlist.php');
    }
}
