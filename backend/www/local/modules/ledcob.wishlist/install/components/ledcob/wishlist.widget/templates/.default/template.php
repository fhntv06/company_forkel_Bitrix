<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

$this->setFrameMode(false);
$this->addExternalJs($templateFolder . '/script.js');
switch ($arResult['MODE']):
case 'counter':
?>
<a href="<?= htmlspecialcharsbx($arResult['LIST_URL']) ?>" aria-label="Избранное">♡ <span data-lw-count>…</span></a>
<?php break;
case 'list': ?>
<div data-lw-list>
<p data-lw-empty role="status"<?= $arResult['ITEMS'] ? ' hidden' : '' ?>>В избранном пока ничего нет.</p>
<ul>
<?php foreach ($arResult['ITEMS'] as $item): ?>
<li data-lw-item>
    <?= htmlspecialcharsbx($item['~NAME'] ?? $item['NAME']) ?>
    <button type="button" data-lw-id="<?= (int)$item['ID'] ?>" aria-label="Убрать из избранного" aria-pressed="true" disabled><span aria-hidden="true">♥</span></button>
</li>
<?php endforeach ?>
</ul>
</div>
<?php break;
default:
if ($arResult['PRODUCT_ID'] > 0): ?>
<button type="button" data-lw-id="<?= $arResult['PRODUCT_ID'] ?>" aria-pressed="false" aria-label="В избранное" disabled><span data-lw-glyph aria-hidden="true">♡</span></button>
<?php endif;
endswitch;
