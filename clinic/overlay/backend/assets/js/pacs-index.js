// Настройки PACS: добавление и удаление строк приёмников DICOM (AE Title, порт, активен).
// Вкладки C-MOVE / DICOMweb: при входе открыта вкладка выбранного способа (или та, где есть ошибка).
// Подключается из pacs/update.php через ViewScript::js().
(function () {
    var box = document.getElementById("receivers");
    var next = box.querySelectorAll(".receiver-row").length;
    document.getElementById("add-receiver").addEventListener("click", function () {
        var i = next++;
        var row = document.createElement("div");
        row.className = "row g-2 mb-2 receiver-row";
        row.innerHTML =
            '<div class="col-md-3"><input class="form-control" name="receivers[' + i + '][aet]" placeholder="AE title" maxlength="16"></div>' +
            '<div class="col-md-2"><input class="form-control" name="receivers[' + i + '][port]" placeholder="порт"></div>' +
            '<div class="col-md-3 pt-1"><label><input type="hidden" name="receivers[' + i + '][active]" value="0"><input type="checkbox" name="receivers[' + i + '][active]" value="1" checked> включён</label></div>' +
            '<div class="col-md-2"><button type="button" class="btn btn-outline-danger btn-sm remove-receiver">Удалить</button></div>';
        box.appendChild(row);
    });
    box.addEventListener("click", function (e) {
        if (e.target.classList.contains("remove-receiver")) { e.target.closest(".receiver-row").remove(); }
    });
})();

(function () {
    var root = document.getElementById("dl-tabs");
    if (!root) { return; }
    var select = document.getElementById("pacsserver-engine");
    function show(name) {
        root.querySelectorAll("[data-tab]").forEach(function (b) { b.classList.toggle("active", b.getAttribute("data-tab") === name); });
        root.querySelectorAll("[data-pane]").forEach(function (p) { p.style.display = p.getAttribute("data-pane") === name ? "" : "none"; });
    }
    root.querySelectorAll("[data-tab]").forEach(function (b) {
        b.addEventListener("click", function () { show(b.getAttribute("data-tab")); });
    });
    var start = root.getAttribute("data-engine") === "dicomweb" ? "dicomweb" : "python";
    var bad = root.querySelector(".is-invalid");
    if (bad) { start = bad.closest("[data-pane]").getAttribute("data-pane"); }
    show(start);
    if (select) { select.addEventListener("change", function () { show(select.value === "dicomweb" ? "dicomweb" : "python"); }); }
})();
