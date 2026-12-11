# Шаблоны документов пациенту — конструктор из блоков

> **Раскладка кода изменилась (2026-12-11):** основа и инфраструктура — composer-пакеты `medportal/core`, `storage`, `backup`, `netshare`, `ldap` (репозитории `medportal-<имя>`), `platform/` переименована в `skeleton/` (только скелет приложения). Пути `platform/…` и `modules/<id>/…` ниже — исторические; где что лежит сейчас — `README.md` и `STATE.md`.

Модуль «Печать и отправка пациенту» (`handout`). Цель — все документы пациенту (буклеты, инструкция, письма) правятся в backend без разработчика:
состав и порядок блоков, тексты на трёх языках, вид блоков (их шаблоны — код), общее оформление.

Подробная справка для того, кто правит, — в backend: **Модули → Печать и отправка пациенту → Справка** (`handout-doc/help`).
Ниже — устройство для разработчика.

## Состав

| Что | Где правят | Где лежит |
|---|---|---|
| Документ — дерево блоков, тексты по языкам, тема письма | backend → Шаблоны документов → документ (конструктор, `handout-doc/edit`) | по умолчанию — JSON у модуля-владельца (`TplSource::defaultDocument()`); изменённый — `handout_document` |
| Тип блока — поля + шаблоны Twig: печать и PDF, письмо, текст письма, CSS | backend → Шаблоны документов → Типы блоков (`handout-block/edit`) | встроенные — `clinic/common/components/handout/tpl/blocks/<код>/` (`block.json`, `print.twig`, `mail.twig`, `text.twig`, `style.css`); изменённые и свои — `handout_block_type` |
| Оформление — цвета, шрифты, письмо, свой CSS | backend → Оформление (`handout-block/theme`) | `handout_document`, код `_theme`; по умолчанию — `Tpl::THEME_DEFAULT` |
| Рамка документа (CSS листа, оболочка письма, текста) | тип блока `frame` | `tpl/blocks/frame/` |
| Версии (всё, что сохраняли) | «Версии» на каждой странице | `handout_version` (`kind`: document, block, theme; `body` NULL — «вернули по умолчанию») |
| Картинки | поле `image` блока, «Загрузить…» | `handout_asset` |

Перенос между серверами: «Выгрузить файлом» / «Загрузить из файла» в конструкторе (документ + изменённые/свои типы блоков в нём + картинки).

## Движок (`common\components\handout\tpl`)

- `Tpl` — хранилище: типы, документы, оформление, версии, картинки; `sources()` — документы включённых модулей (точка `handout.document`).
- `TplRenderer` — сборка: `print()` (листы, низ листа, CSS), `mail()` (письмо целиком), `text()`; Twig 3 в песочнице (`SecurityPolicy`: теги if/for/set/apply,
  перечень фильтров и функций, без методов объектов). Ошибка шаблона блока — красная пометка на месте блока и `warnings()`, документ собирается дальше.
  Опции: `showHidden`, `trace` (предпросмотр), `mask` (пароль точками в тексте для истории уведомлений), `embed` (картинки письма — вложениями).
- Функции шаблонов: `qr()`, `logo()`, `image()`, `contacts()`, `t()`, фильтр `md` (Markdown → HtmlPurifier; `md(true)` — сквозная нумерация «## »).
- `TplFields` — поля блоков: типы, переводимые значения (`{"uk","ru","en"}` или строка), подстановки `{имя}` и `{if флаг}…{/if}`.
- `TplExpr` — условие блока: `a`, `!a`, `a | b`, `a & b`.
- `TplDoc` — документ с данными пациента для окна печати (`HandoutDoc` + `HandoutOwnLayout`: шапка — блок), PDF (`HandoutPdf`), писем (`HandoutMail` с `html`-функцией).
- Условия-цели: у всех документов есть флаги `print`, `mail` (и текст письма), `web` (страница портала) — «где показывать блок».
- `TplRenderer::web(отложенные флаги)` — страница портала: блоки подряд, без рамки; условия по отложенным флагам (модули клиники) остаются `data-tpl-if` — их решает портал (`Guide::web`), нумерация «## » — счётчиком CSS. `TplPublisher::publish()` — после каждого сохранения документа, типа блока, оформления (`Tpl::published`): инструкция пересобирает `guide.web_<язык>` (JSON title/html/css, ≤ 60 000 байт; не влезает — без встроенных картинок).
- Особые типы (`block.json` → `system`): `frame`, `page-break` (новый лист, верхний уровень), `page-footer` (низ каждого листа, верхний уровень).

## Варианты документа

У документа может быть несколько вариантов: основной (код документа) и копии (`<код>.<n>`, строки `handout_document` с полем `title`) — «Варианты → Создать копию» в конструкторе. Какой использовать, выбирает модуль, которому нужен документ: настройка с `'options_from' => 'common\\components\\handout\\tpl\\Tpl::variantOptions', 'options_arg' => код документа` (основа показывает её выпадающим списком — общий механизм `options_from` «Класс::метод»), в коде — `Tpl::chosen(настройка, код)`. Сейчас: `cabinet.login_booklet`, `cabinet.study_booklet` (модуль «Кабинет пациента»), `guide.doc` («Инструкция для пациента»; смена варианта пересобирает страницу портала — `Tpl::settingChanged` из `settingChanged` в project.php). Используемый вариант удалить нельзя; удалённый в настройке — основной.

## Документы

| Код | Модуль | Источник (`TplSource`) | Данные | Где используется |
|---|---|---|---|---|
| `cabinet-login` | cabinet | `LoginBookletDoc` | `BookletDocs::login()`: name, link, portal, login, password; флаги link, password | окно «Печать и отправка» (`CabinetLoginHandout`), `BookletMail::cabinet`, `Booklet::html` (API) |
| `guide` | guide | `GuideDoc` (+ `TplPublisher`) | `GuideDoc::data()`: portal; флаги — точка `guide.condition` (video, upload) | окно «Печать и отправка» (`GuideHandout`), приложение к буклету входа, страница портала (`guide.web_<язык>`) |
| `study` | cabinet | `StudyBookletDoc` | `BookletDocs::study()`: name, link, what, date, until; флаги what, date, until | `StudyBooklet::html` (страница буклета, API), `BookletMail::study`, `BookletMail::studyNotice` (письмо «исследование готово») |

Новый документ: класс `TplSource` (подстановки, условия, пример, документ по умолчанию — JSON) в `extensions()` модуля под `handout.document`,
место сборки — `new TplDoc(код, ['vars' => …, 'flags' => …, 'contacts' => …])`.

## Дальше

1. Письма пациенту («новый документ», «новое видео», обычное «исследование готово» без буклета) и общая рамка писем вместо `common/mail/layouts/html.php`.
2. SMS и письма сотрудникам (`StaffMailer`, сейчас — прежняя модель `BookletSheet::study` + `mail/booklet-mail-html`).
