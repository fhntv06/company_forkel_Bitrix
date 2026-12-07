<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}
/** @var array $params */
$url = (string)($params['URL'] ?? '');
$sum = number_format((float)($params['SUM'] ?? 0), 2, ',', ' ');
$psName = (string)($params['PAY_SYSTEM_NAME'] ?? 'Онлайн-оплата через ВТБ');
?>
<div class="fk-pay fk-pay--vtb">
    <p>Способ оплаты: <strong><?= htmlspecialcharsbx($psName) ?></strong></p>
<?php if (!empty($params['PAID'])) { ?>
    <p><strong>Заказ оплачен.</strong> Спасибо!</p>
<?php } elseif (!empty($params['ERROR'])) { ?>
    <p><?= htmlspecialcharsbx($params['ERROR']) ?></p>
<?php } elseif (!empty($params['DEMO']) && $url !== '') { ?>
    <p>Сумма к оплате: <strong><?= $sum ?> ₽</strong></p>
    <p style="color:#6b7280">Локальный деморежим (Beta): реквизиты эквайринга ВТБ ещё не подключены, запрос в банк не отправляется.</p>
    <p><a class="fk-btn fk-btn--primary" href="<?= htmlspecialcharsbx($url) ?>">Перейти к демо-оплате ВТБ</a></p>
<?php } ?>
</div>
