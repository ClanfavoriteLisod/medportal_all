<?php
// namespace backend\views\dashboard

use Medportal\Core\Models\AuditLog;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array $stats usersTotal, usersActive, usersLdap, roles */
/** @var \Medportal\Core\Models\AuditLog[] $recentLogs */

$this->title = Yii::t('app', 'Панель управления');
$this->params['breadcrumbs'][] = $this->title;

$cards = [
    ['value' => $stats['usersTotal'], 'label' => Yii::t('app', 'Пользователей')],
    ['value' => $stats['usersActive'], 'label' => Yii::t('app', 'Активных')],
    ['value' => $stats['usersLdap'], 'label' => Yii::t('app', 'Из LDAP')],
    ['value' => $stats['roles'], 'label' => Yii::t('app', 'Ролей')],
];
?>
<div class="dashboard-index">

    <h1><?= Html::encode($this->title) ?></h1>

    <div class="row g-3 mb-4">
        <?php foreach ($cards as $card): ?>
            <div class="col-md-3 col-sm-6 col-6">
                <div class="card text-center h-100">
                    <div class="card-body">
                        <h2 class="mb-0"><?= (int) $card['value'] ?></h2>
                        <p class="text-muted mb-0"><?= Html::encode($card['label']) ?></p>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="d-flex align-items-center mb-2">
        <h5 class="mb-0"><?= Yii::t('app', 'Подключения') ?></h5>
        <span class="text-muted small ms-3" id="conn-at"></span>
        <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" id="conn-refresh">Проверить сейчас</button>
    </div>
    <div class="card mb-4">
        <div class="card-body p-0">
            <table class="table table-sm mb-0" id="conn-table">
                <tbody><tr><td class="text-muted ps-3">Проверяем…</td></tr></tbody>
            </table>
        </div>
    </div>

    <h5><?= Yii::t('app', 'Последние события') ?></h5>
    <div class="card">
        <div class="card-body p-0">
            <table class="table table-striped table-sm mb-0">
                <thead>
                <tr>
                    <th class="ps-3"><?= Yii::t('app', 'Время') ?></th>
                    <th><?= Yii::t('app', 'Кто') ?></th>
                    <th><?= Yii::t('app', 'Сущность') ?></th>
                    <th class="pe-3"><?= Yii::t('app', 'Действие') ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($recentLogs as $log): /** @var AuditLog $log */ ?>
                    <tr>
                        <td class="ps-3 text-nowrap"><?= Html::encode($log->created_at) ?></td>
                        <td><?= $log->user !== null
                            ? Html::encode($log->user->username)
                            : Html::tag('span', Yii::t('app', 'система'), ['class' => 'text-muted']) ?></td>
                        <td>
                            <?= Html::encode($log->getEntityLabel()) ?>
                            <span class="text-muted">#<?= Html::encode($log->entity_id) ?></span>
                        </td>
                        <td class="pe-3"><?= Html::encode($log->getActionLabel()) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($recentLogs)): ?>
                    <tr><td colspan="4" class="text-muted ps-3"><?= Yii::t('app', 'Пока пусто.') ?></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <p class="mt-3 mb-0"><?= Html::a(Yii::t('app', 'Весь журнал аудита'), ['/audit-log/index']) ?></p>

</div>

<?php
$url = json_encode(\yii\helpers\Url::to(['dashboard/connections']));
$liveUrl = json_encode(\yii\helpers\Url::to(['dashboard/server-live']));
$this->registerJs(<<<JS
(function () {
    var url = $url, table = document.getElementById('conn-table'), at = document.getElementById('conn-at'), btn = document.getElementById('conn-refresh');
    var badge = {ok: ['success', 'OK'], warn: ['warning', 'внимание'], fail: ['danger', 'сбой']};
    function cell(tag, text, cls) { var e = document.createElement(tag); e.textContent = text; if (cls) { e.className = cls; } return e; }
    function render(d) {
        var body = document.createElement('tbody'), group = null;
        d.items.forEach(function (i) {
            if (i.group !== group) {
                group = i.group;
                var h = document.createElement('tr'), c = cell('td', group, 'ps-3 pt-3 text-muted small text-uppercase fw-semibold border-bottom-0');
                c.colSpan = 4; h.appendChild(c); body.appendChild(h);
            }
            var tr = document.createElement('tr'), b = badge[i.state] || badge.warn, span = cell('span', b[1], 'badge text-bg-' + b[0]);
            var s = document.createElement('td'); s.className = 'ps-3'; s.style.width = '1%'; s.appendChild(span);
            tr.appendChild(s);
            if (i.key) { tr.setAttribute('data-live', i.key); }
            tr.appendChild(cell('td', i.name));
            tr.appendChild(cell('td', i.detail || '', i.state === 'fail' ? 'text-danger small' : 'text-muted small'));
            tr.appendChild(cell('td', i.ms === null ? '' : i.ms + ' мс', 'text-muted small text-end pe-3 text-nowrap'));
            body.appendChild(tr);
        });
        table.replaceChild(body, table.tBodies[0]);
        var dt = new Date(d.at * 1000);
        at.textContent = 'проверено ' + dt.toLocaleDateString('ru-RU') + ' ' + dt.toLocaleTimeString('ru-RU', {hour: '2-digit', minute: '2-digit'});
    }
    function load(fresh) {
        btn.disabled = true; btn.textContent = 'Проверяем…';
        fetch(url + (fresh ? '?fresh=1' : ''), {credentials: 'same-origin', headers: {'Accept': 'application/json'}})
            .then(function (r) { return r.json(); }).then(render)
            .catch(function () { at.textContent = 'не удалось получить состояние подключений'; })
            .then(function () { btn.disabled = false; btn.textContent = 'Проверить сейчас'; });
    }
    btn.addEventListener('click', function () { load(true); });
    load(false);

    // «Живые» показатели сервера: процессор, память, сеть — раз в 3 секунды, пока вкладка открыта.
    var liveUrl = $liveUrl, prev = null;
    function gb(v) { return (v / 1073741824).toFixed(1); }
    function rate(bps) { var m = bps * 8 / 1e6; return (bps / 1048576).toFixed(2) + ' МБ/с (' + (m >= 100 ? m.toFixed(0) : m.toFixed(1)) + ' Мбит/с)'; }
    function setRow(key, state, text) {
        var tr = table.querySelector('tr[data-live="' + key + '"]');
        if (!tr) { return; }
        var b = badge[state] || badge.warn, span = tr.querySelector('.badge');
        if (span) { span.className = 'badge text-bg-' + b[0]; span.textContent = b[1]; }
        var d = tr.children[2]; d.textContent = text; d.className = state === 'fail' ? 'text-danger small' : 'text-muted small';
    }
    function live(d) {
        var m = d.memory, l = d.load, parts, cpuPct = null, net = '';
        if (m.total) {
            var pct = 100 * m.available / m.total, t = 'доступно ' + gb(m.available) + ' из ' + gb(m.total) + ' ГБ (занято ' + Math.round(100 - pct) + '%)';
            if (m.swap_total) { t += '; подкачка занята ' + gb(m.swap_total - m.swap_free) + ' из ' + gb(m.swap_total) + ' ГБ'; }
            setRow('mem', pct < 5 ? 'fail' : (pct < 15 ? 'warn' : 'ok'), t);
        }
        if (prev && d.cpu && prev.cpu && d.cpu.total > prev.cpu.total) {
            var dt = d.cpu.total - prev.cpu.total;
            cpuPct = Math.max(0, Math.min(100, 100 * (1 - (d.cpu.idle - prev.cpu.idle) / dt)));
        }
        var avg = l.avg ? l.avg.join(' / ') : '?', up = l.uptime ? '; работает ' + Math.floor(l.uptime / 86400) + ' сут ' + Math.floor(l.uptime % 86400 / 3600) + ' ч ' + Math.floor(l.uptime % 3600 / 60) + ' мин' : '';
        setRow('cpu', cpuPct === null ? 'ok' : (cpuPct >= 90 ? 'fail' : (cpuPct >= 75 ? 'warn' : 'ok')),
            (cpuPct === null ? 'замер…' : 'занято ' + cpuPct.toFixed(0) + '%') + '; нагрузка ' + avg + (l.cpus ? ' (ядер: ' + l.cpus + ')' : '') + up);
        if (prev && d.net && prev.net && d.t > prev.t) {
            var sec = (d.t - prev.t) / 1000, rx = Math.max(0, d.net.rx - prev.net.rx) / sec, tx = Math.max(0, d.net.tx - prev.net.tx) / sec;
            var ifs = d.net.ifaces.map(function (i) { return i.name + (i.speed ? ' (' + i.speed + ' Мбит/с)' : ''); }).join(', ');
            setRow('net', 'ok', 'приём ' + rate(rx) + ' · передача ' + rate(tx) + (ifs ? ' · ' + ifs : ''));
        }
        prev = d;
    }
    function poll() {
        if (document.hidden) { return; }
        fetch(liveUrl, {credentials: 'same-origin', headers: {'Accept': 'application/json'}}).then(function (r) { return r.json(); }).then(live).catch(function () {});
    }
    setInterval(poll, 3000);
    poll();
})();
JS);
?>
