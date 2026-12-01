// Поля секретов в формах backend (SecretField): кнопка «Показать» подгружает сохранённое значение с сервера,
// нетронутые поля при отправке формы не уходят (пароль не меняется).
(function () {
    var cfg = (window.pageConfig || {})['secret-field'] || {};
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    var param = (document.querySelector('meta[name="csrf-param"]') || {}).content || '_csrf';

    function reveal(input) {
        var body = new URLSearchParams();
        body.set(param, csrf);
        body.set('kind', input.dataset.kind);
        body.set('id', input.dataset.id);
        body.set('column', input.dataset.column);
        return fetch(cfg.url, { method: 'POST', credentials: 'same-origin', body: body, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json(); });
    }

    document.querySelectorAll('input[data-secret]').forEach(function (input) {
        var btn = input.parentNode.querySelector('.secret-toggle');
        var form = input.form;
        if (form && !form.dataset.secretBound) {
            form.dataset.secretBound = '1';
            form.addEventListener('submit', function () {
                form.querySelectorAll('input[data-secret]').forEach(function (i) {
                    if (i.dataset.masked === '1' || (i.dataset.orig !== undefined && i.value === i.dataset.orig)) { i.disabled = true; }
                });
            });
        }
        input.addEventListener('input', function () { input.dataset.masked = '0'; });
        btn.addEventListener('click', function () {
            if (input.type === 'text') { input.type = 'password'; btn.textContent = 'Показать'; return; }
            if (input.dataset.masked !== '1') { input.type = 'text'; btn.textContent = 'Скрыть'; return; }
            btn.disabled = true;
            reveal(input).then(function (j) {
                if (j && typeof j.value === 'string') {
                    input.value = j.value; input.dataset.orig = j.value; input.dataset.masked = '0';
                    input.type = 'text'; btn.textContent = 'Скрыть';
                } else { alert((j && j.error) || 'Не удалось получить значение.'); }
            }).catch(function () { alert('Не удалось получить значение.'); }).then(function () { btn.disabled = false; });
        });
    });
})();
