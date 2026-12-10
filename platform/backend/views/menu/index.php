<?php
// namespace backend\views\menu

use common\components\web\MenuConfig;
use yii\helpers\Html;
use yii\helpers\Json;

/** @var yii\web\View $this */
/** @var string $menu backend | frontend */
/** @var list<array> $sections NavMenu::catalog() */
/** @var list<string> $permissions права и роли RBAC */
/** @var array|null $meta когда и кем сохранено */
/** @var bool $enabled модуль «Меню» включён */
/** @var list<string> $locked пункты, которые нельзя скрыть */

$this->title = 'Меню';
$this->params['breadcrumbs'][] = $this->title;
$who = $meta !== null && $meta['updated_by'] ? \common\models\User::findOne($meta['updated_by']) : null;
?>
<div class="menu-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?><div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div><?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$enabled): ?>
        <div class="alert alert-warning">Модуль «Меню» выключен (<?= Html::a('Модули', ['/module/view', 'id' => 'menu']) ?>): правки сохраняются, но меню показывается как в файлах.</div>
    <?php endif; ?>

    <ul class="nav nav-tabs mb-3">
        <?php foreach (MenuConfig::MENUS as $id => $title): ?>
            <li class="nav-item"><?= Html::a(Html::encode($title), ['index', 'menu' => $id], ['class' => 'nav-link' . ($id === $menu ? ' active' : '')]) ?></li>
        <?php endforeach; ?>
    </ul>

    <p class="small text-muted">
        Состав по умолчанию — в файлах (<code><?= $menu ?>/config/menu.php</code> основы и <code>app-menu.php</code> приложения); здесь — правки поверх.
        Перетаскивайте разделы и пункты за <b>⠿</b> (пункт — и в другой раздел). Пустая подпись — подпись из файла.
        <b>Права</b> — права или роли RBAC через запятую: пункт или раздел видит тот, у кого есть любое из них (пусто — как в файле).
        <?php if ($menu === 'frontend'): ?>
            Пункт виден, только если он вообще есть у сотрудника (права раздела, рабочее место) — правка может только убрать или переставить.
            Подписи frontend переводятся на язык сотрудника; своя подпись — одна на все языки.
        <?php endif; ?>
        Пункт, добавленный в файлы позже, появится в конце своего раздела.
        <?php if ($meta !== null): ?>
            <br>Сохранено: <?= Yii::$app->formatter->asDatetime($meta['updated_at'], 'php:d.m.Y H:i') ?><?= $who ? ', ' . Html::encode($who->displayName) : '' ?>.
        <?php else: ?>
            <br>Правок нет — меню как в файлах.
        <?php endif; ?>
    </p>

    <div id="menu-editor"></div>
    <datalist id="menu-perms"><?php foreach ($permissions as $p): ?><option value="<?= Html::encode($p) ?>"><?php endforeach; ?></datalist>

    <div class="d-flex gap-2 mt-3 align-items-start">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="menu-add-section">Добавить раздел</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="menu-add-link">Добавить ссылку</button>
        <div class="ms-auto d-flex gap-2">
            <?= Html::beginForm(['save', 'menu' => $menu], 'post', ['id' => 'menu-save-form']) ?>
                <?= Html::hiddenInput('state', '', ['id' => 'menu-state']) ?>
                <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
            <?= Html::endForm() ?>
            <?php if ($meta !== null): ?>
                <?= Html::beginForm(['reset', 'menu' => $menu], 'post') ?>
                    <?= Html::submitButton('Как в файлах', ['class' => 'btn btn-outline-danger', 'data-confirm' => 'Убрать все правки этого меню (порядок, подписи, права, свои ссылки и разделы)?']) ?>
                <?= Html::endForm() ?>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php
$this->registerCss(<<<'CSS'
.menu-sec { border: 1px solid var(--bs-border-color); border-radius: .5rem; margin-bottom: .75rem; background: var(--bs-body-bg); }
.menu-sec-head { display: flex; gap: .5rem; align-items: center; padding: .5rem .75rem; background: var(--bs-tertiary-bg); border-bottom: 1px solid var(--bs-border-color); border-radius: .5rem .5rem 0 0; }
.menu-items { list-style: none; margin: 0; padding: .25rem .5rem; min-height: 2.25rem; }
.menu-item { display: flex; gap: .5rem; align-items: center; padding: .25rem; border-bottom: 1px dashed var(--bs-border-color-translucent); background: var(--bs-body-bg); }
.menu-item:last-child { border-bottom: 0; }
.menu-handle { cursor: grab; user-select: none; color: var(--bs-secondary-color); font-size: 1.1rem; padding: 0 .25rem; }
.menu-route { font-size: .75rem; color: var(--bs-secondary-color); min-width: 12rem; max-width: 16rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.menu-dragging { opacity: .4; }
.menu-off { opacity: .55; }
.menu-sec .form-control-sm { min-width: 0; }
CSS);
$data = Json::htmlEncode(['sections' => $sections, 'locked' => $locked]);
$this->registerJs(<<<JS
(function () {
    var DATA = $data;
    var root = document.getElementById('menu-editor');
    var seq = 0;
    function uid() { return 'c-' + Date.now().toString(36) + (seq++).toString(36); }
    function el(tag, attrs, kids) {
        var e = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'text') { e.textContent = attrs[k]; } else if (k === 'checked' || k === 'disabled') { e[k] = !!attrs[k]; } else { e.setAttribute(k, attrs[k]); }
        });
        (kids || []).forEach(function (c) { if (c) { e.appendChild(c); } });
        return e;
    }
    function hiddenBox(checked, disabled, title) {
        var cb = el('input', {type: 'checkbox', 'class': 'form-check-input m-0', 'data-f': 'hidden', checked: checked, disabled: disabled});
        return el('label', {'class': 'small text-nowrap d-flex gap-1 align-items-center', title: title || ''}, [cb, document.createTextNode('скрыть')]);
    }
    function permInput(v, disabled) {
        return el('input', {'class': 'form-control form-control-sm', 'data-f': 'permission', list: 'menu-perms', placeholder: 'права (пусто — всем)', value: v || '', style: 'max-width:14rem', disabled: disabled});
    }
    function syncOff(row) { var h = row.querySelector('[data-f=hidden]'); row.classList.toggle('menu-off', !!(h && h.checked)); }

    function itemRow(it) {
        var locked = DATA.locked.indexOf(it.key) >= 0;
        var row = el('li', {'class': 'menu-item', 'data-key': it.key, 'data-custom': it.custom ? '1' : ''});
        row.appendChild(el('span', {'class': 'menu-handle', title: 'Перетащить', text: '⠿'}));
        var label = it.label !== it.default_label ? it.label : '';
        row.appendChild(el('input', {'class': 'form-control form-control-sm', 'data-f': 'label', value: label, placeholder: it.default_label || 'подпись', style: 'max-width:18rem'}));
        if (it.custom) {
            row.appendChild(el('input', {'class': 'form-control form-control-sm', 'data-f': 'url', value: it.url_text || '', placeholder: 'netshare/index или https://…', style: 'max-width:18rem'}));
        } else {
            row.appendChild(el('span', {'class': 'menu-route', title: it.route + (it.module ? ' · модуль ' + it.module : ''), text: it.route + (it.module ? ' · ' + it.module : '')}));
        }
        row.appendChild(permInput(it.permission, locked));
        row.appendChild(hiddenBox(it.hidden, locked, locked ? 'Без этого пункта не открыть редактор' : ''));
        if (it.custom) {
            row.appendChild(el('button', {type: 'button', 'class': 'btn btn-link btn-sm text-danger p-0 ms-auto', 'data-act': 'del-item', text: 'убрать'}));
        }
        syncOff(row);
        return row;
    }
    function sectionBox(s) {
        var box = el('div', {'class': 'menu-sec', 'data-key': s.key, 'data-custom': s.custom ? '1' : ''});
        var head = el('div', {'class': 'menu-sec-head'});
        head.appendChild(el('span', {'class': 'menu-handle', title: 'Перетащить раздел', text: '⠿'}));
        var title = s.title !== s.default_title ? s.title : '';
        head.appendChild(el('input', {'class': 'form-control form-control-sm fw-semibold', 'data-f': 'title', value: title, placeholder: s.default_title || 'название раздела', style: 'max-width:18rem'}));
        head.appendChild(el('span', {'class': 'menu-route', text: s.custom ? 'свой раздел' : s.key}));
        head.appendChild(permInput(s.permission, false));
        head.appendChild(hiddenBox(s.hidden, false));
        if (s.custom) {
            head.appendChild(el('button', {type: 'button', 'class': 'btn btn-link btn-sm text-danger p-0 ms-auto', 'data-act': 'del-sec', text: 'убрать раздел'}));
        }
        box.appendChild(head);
        var list = el('ul', {'class': 'menu-items'});
        (s.items || []).forEach(function (it) { list.appendChild(itemRow(it)); });
        box.appendChild(list);
        syncOff(head);
        return box;
    }
    DATA.sections.forEach(function (s) { root.appendChild(sectionBox(s)); });

    root.addEventListener('change', function (e) {
        if (e.target.matches('[data-f=hidden]')) { syncOff(e.target.closest('.menu-item, .menu-sec-head')); }
    });
    root.addEventListener('click', function (e) {
        var act = e.target.getAttribute('data-act');
        if (act === 'del-item') { e.target.closest('.menu-item').remove(); }
        if (act === 'del-sec') {
            var sec = e.target.closest('.menu-sec');
            if (sec.querySelector('.menu-item')) { alert('Сначала перенесите или уберите пункты раздела.'); return; }
            sec.remove();
        }
    });
    document.getElementById('menu-add-section').addEventListener('click', function () {
        var box = sectionBox({key: uid(), title: '', default_title: '', permission: '', hidden: false, custom: true, items: []});
        root.appendChild(box);
        box.querySelector('[data-f=title]').focus();
    });
    document.getElementById('menu-add-link').addEventListener('click', function () {
        var list = root.querySelector('.menu-items');
        if (!list) { return; }
        var row = itemRow({key: uid(), label: '', default_label: '', url_text: '', permission: '', hidden: false, custom: true});
        list.appendChild(row);
        row.querySelector('[data-f=label]').focus();
    });

    // перетаскивание: пункт — внутри и между разделами, раздел — среди разделов (только за ⠿)
    var drag = null;
    root.addEventListener('mousedown', function (e) {
        var h = e.target.closest('.menu-handle');
        if (!h) { return; }
        var node = h.closest('.menu-item') || h.closest('.menu-sec');
        node.setAttribute('draggable', 'true');
    });
    root.addEventListener('dragstart', function (e) {
        drag = e.target.closest('[draggable=true]');
        if (!drag) { return; }
        drag.classList.add('menu-dragging');
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', '');
    });
    root.addEventListener('dragend', function () {
        if (drag) { drag.classList.remove('menu-dragging'); drag.removeAttribute('draggable'); }
        drag = null;
    });
    function after(container, selector, y) {
        var best = null, off = -Infinity;
        container.querySelectorAll(':scope > ' + selector).forEach(function (c) {
            if (c === drag) { return; }
            var r = c.getBoundingClientRect(), d = y - r.top - r.height / 2;
            if (d < 0 && d > off) { off = d; best = c; }
        });
        return best;
    }
    root.addEventListener('dragover', function (e) {
        if (!drag) { return; }
        e.preventDefault();
        if (drag.classList.contains('menu-item')) {
            var list = e.target.closest('.menu-sec') && e.target.closest('.menu-sec').querySelector('.menu-items');
            if (!list) { return; }
            var b = after(list, '.menu-item', e.clientY);
            if (b) { list.insertBefore(drag, b); } else { list.appendChild(drag); }
        } else {
            var b2 = after(root, '.menu-sec', e.clientY);
            if (b2) { root.insertBefore(drag, b2); } else { root.appendChild(drag); }
        }
    });

    document.getElementById('menu-save-form').addEventListener('submit', function () {
        var v = function (n, f) { var i = n.querySelector('[data-f=' + f + ']'); return i ? (i.type === 'checkbox' ? i.checked : i.value) : ''; };
        var state = {sections: []};
        root.querySelectorAll(':scope > .menu-sec').forEach(function (sec) {
            var head = sec.querySelector('.menu-sec-head');
            var s = {key: sec.getAttribute('data-key'), custom: !!sec.getAttribute('data-custom'), title: v(head, 'title'), permission: v(head, 'permission'), hidden: v(head, 'hidden'), items: []};
            sec.querySelectorAll('.menu-item').forEach(function (row) {
                s.items.push({key: row.getAttribute('data-key'), custom: !!row.getAttribute('data-custom'), label: v(row, 'label'), url: v(row, 'url'), permission: v(row, 'permission'), hidden: v(row, 'hidden')});
            });
            state.sections.push(s);
        });
        document.getElementById('menu-state').value = JSON.stringify(state);
    });
})();
JS);
