<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Sale\PaySystem;

/**
 * Локальный обработчик способа оплаты «Онлайн-оплата через ВТБ» (TASK-020)
 * для работы в явном деморежиме Beta и безопасного fallback до установки/настройки
 * официального модуля vtbpayments.ecom (системный обработчик vtbpayments).
 */
$data = [
    'NAME' => 'FORKEL: ВТБ (Beta Demo / ожидание настройки vtbpayments.ecom)',
    'DESCRIPTION' => 'Локальный обработчик для способа «Онлайн-оплата через ВТБ» до подключения реквизитов '
        . 'официального модуля vtbpayments.ecom (vtbpayments). Секреты в БД и Git не хранятся — см. docs/development/payments-vtb.md.',
    'SORT' => 250,
    'IS_AVAILABLE' => PaySystem\Manager::HANDLER_AVAILABLE_TRUE,
    'CODES' => [],
];
