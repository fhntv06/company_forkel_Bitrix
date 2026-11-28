<?php

namespace Ledcob\Wishlist;

use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Bitrix\Main\Page\Asset;
use Bitrix\Main\Web\Json;

class EventHandler
{
    public static function onAfterUserAuthorize($params)
    {
        if (!Loader::includeModule('ledcob.wishlist')) {
            return;
        }

        $userId = 0;
        if (is_array($params)) {
            $userId = (int)($params['user_fields']['ID'] ?? $params['ID'] ?? 0);
        }
        if ($userId <= 0) {
            global $USER;
            if (is_object($USER) && $USER->IsAuthorized()) {
                $userId = (int)$USER->GetID();
            }
        }

        $token = (string)Context::getCurrent()->getRequest()->getCookie(Service::COOKIE);
        Service::mergeTokenToUser($token, $userId);
    }

    public static function onAfterElementDelete($id, $fields = [])
    {
        if (!Loader::includeModule('ledcob.wishlist')) {
            return;
        }

        $productId = is_array($id) ? (int)($id['ID'] ?? 0) : (int)$id;
        if ($productId <= 0 && is_array($fields)) {
            $productId = (int)($fields['ID'] ?? 0);
        }
        Service::deleteProduct($productId);
    }

    public static function onEpilog()
    {
        if (defined('ADMIN_SECTION') && ADMIN_SECTION === true) {
            return;
        }
        if (!Loader::includeModule('ledcob.wishlist')) {
            return;
        }

        $request = Context::getCurrent()->getRequest();
        if ($request->isAjaxRequest()) {
            return;
        }

        $js = getLocalPath('modules/ledcob.wishlist/install/js/script.js');
        $css = getLocalPath('modules/ledcob.wishlist/install/css/style.css');
        if (!$js) {
            return;
        }

        $asset = Asset::getInstance();
        if ($css) {
            $asset->addCss($css);
        }
        $asset->addString(
            '<script>window.LedcobWishlistConfig=' . Json::encode([
                'ajaxUrl' => '/bitrix/tools/ledcob.wishlist/ajax.php',
                'sessid' => bitrix_sessid(),
            ]) . ';</script>',
            true
        );
        $asset->addJs($js);
    }
}
