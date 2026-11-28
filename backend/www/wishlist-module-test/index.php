<?php
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
if (isset($_GET['forkel']) && in_array($_GET['forkel'], ['on', 'off'], true)) {
    $_SESSION['FK_WISHLIST_MODULE_TEST'] = $_GET['forkel'] === 'on';
    LocalRedirect('/catalog/');
}
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';
$APPLICATION->SetTitle('Тест модуля избранного');
$testUrl = '/wishlist-module-test/';
$APPLICATION->IncludeComponent('ledcob:wishlist.widget', '', [
    'MODE' => 'counter',
    'LIST_URL' => $testUrl . '?view=list',
]);
$view = $_GET['view'] ?? 'catalog';
?>
<nav aria-label="Проверка модуля">
    <a href="<?= $testUrl ?>">Тестовые карточки</a>
    <a href="<?= $testUrl ?>?view=list">Список модуля</a>
</nav>
<?php
if ($view === 'list') {
    $APPLICATION->IncludeComponent('ledcob:wishlist.widget', '', ['MODE' => 'list']);
} elseif (\Bitrix\Main\Loader::includeModule('iblock')) {
    $filter = ['IBLOCK_ID' => fk_iblock_id('catalog'), 'ACTIVE' => 'Y'];
    if ($view === 'detail') {
        $filter['ID'] = (int)($_GET['id'] ?? 0);
    }
    $items = CIBlockElement::GetList(['ID' => 'ASC'], $filter, false, ['nTopCount' => 6], ['ID', 'NAME']);
    while ($item = $items->Fetch()) {
        $id = (int)$item['ID'];
        ?>
        <article class="fk-card">
            <h2><?= htmlspecialcharsbx($item['NAME']) ?></h2>
            <?php if ($view !== 'detail'): ?>
                <a href="<?= $testUrl ?>?view=detail&amp;id=<?= $id ?>">Тестовая детальная товара <?= $id ?></a>
            <?php endif; ?>
            <?php $APPLICATION->IncludeComponent('ledcob:wishlist.widget', '', ['PRODUCT_ID' => $id]); ?>
        </article>
        <?php
    }
}
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
