<?php

use Bitrix\Main\Loader;

Loader::registerAutoLoadClasses('ledcob.wishlist', [
    'Ledcob\\Wishlist\\ItemTable' => 'lib/itemtable.php',
    'Ledcob\\Wishlist\\Service' => 'lib/service.php',
    'Ledcob\\Wishlist\\EventHandler' => 'lib/eventhandler.php',
    'Ledcob\\Wishlist\\Agent' => 'lib/agent.php',
    'Ledcob\\Wishlist\\Controller\\Api' => 'lib/controller/api.php',
]);
