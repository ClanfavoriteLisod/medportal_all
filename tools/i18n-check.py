#!/usr/bin/env python3
"""Проверка словарей перевода (uk-UA, en-US) против исходников клиники и портала.

    python3 tools/i18n-check.py              отчёт; код выхода 1, если есть ошибки
    python3 tools/i18n-check.py --unused     ещё и полный список неиспользуемых ключей
    python3 tools/i18n-check.py --strict     неиспользуемые ключи тоже считаются ошибкой

Что проверяется (ключ словаря — русский текст):
  1. У каждого Yii::t('medadmin'|'portal', '…') в PHP есть перевод в обоих словарях этой категории.
  2. У pt('…') в assets/js портала — перевод в словарях portal; у mt('…') в JS кабинета — в словарях medadmin.
     (SPA убран 2026-12-01; если папка spa/ появится снова, её тексты '…' | t, i18n.t('…'), tr('…') тоже проверяются.)
  3. У каждого русского ключа из codes.php (тексты в БД, Tr::src / Tr::fmt) есть перевод в словарях его категории.
  4. Параметры {name} в переводе те же, что в ключе; в английском переводе нет кириллицы; нет повторяющихся
     ключей; словари uk-UA и en-US содержат одни и те же ключи; в коде портала пациента нет украинского текста
     мимо словаря. Учитываются также mt('…') в JS кабинета (medadmin) и PortalLang::t('…') (portal).
  5. Неиспользуемые ключи: ключ не встречается в исходниках ни одной строкой в кавычках (в т.ч. в таблицах статусов и
     codes.php) — предупреждение, их можно удалить.

Динамические ключи (Yii::t('medadmin', $label)) статически не видны: такие тексты должны где-то лежать
строкой-литералом, иначе ключ попадёт в «неиспользуемые».
Словарь 'app' (основа, medportal-core: common/messages) не проверяется.
"""
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
LANGS = ('uk-UA', 'en-US')
# категория -> каталог messages, где лежат её словари
DICTS = {
    'medadmin': 'clinic/common/messages',
    'portal': 'vendor/medportal/common/common/messages',
}
CODES = 'vendor/medportal/common/common/messages/codes.php'
# основа и пакеты medportal: vendor/medportal/<имя> (composer install в корне); основу можно указать CORE_DIR
CORE_DIR = os.environ.get('CORE_DIR') or os.path.join(ROOT, 'vendor', 'medportal', 'core')
_PKG = os.path.join(ROOT, 'vendor', 'medportal')
PACKAGE_DIRS = tuple(sorted(({os.path.abspath(CORE_DIR)} if os.path.isdir(CORE_DIR) else set())
                            | {os.path.abspath(os.path.join(_PKG, d)) for d in (os.listdir(_PKG) if os.path.isdir(_PKG) else [])
                               if d != 'core' and os.path.isfile(os.path.join(_PKG, d, 'composer.json'))}))
PHP_DIRS = ('skeleton', 'clinic', 'portal') + PACKAGE_DIRS
SPA_DIR = 'spa/medadmin-spa/src'
SKIP_DIRS = {'node_modules', 'vendor', 'site', '.angular', 'dist', 'messages', 'third-party'}

SQ = r"'((?:[^'\\]|\\.)*)'"          # строка в одинарных кавычках
DQ = r'"((?:[^"\\]|\\.)*)"'          # строка в двойных кавычках
ENTRY = re.compile(r"^\s*" + SQ + r"\s*=>\s*" + SQ + r",?\s*(?://.*)?$")
PARAM = re.compile(r"\{(\w+)")


def unq(s):
    """Снять экранирование PHP/JS одинарных кавычек: \\' -> ', \\\\ -> \\."""
    return re.sub(r"\\(['\\\"])", r"\1", s)


def rel(p):
    return os.path.relpath(p, ROOT).replace(os.sep, '/')


def read_dict(path):
    """Словарь PHP вида 'ключ' => 'перевод', — возвращает (dict, повторы[(ключ, строка)])."""
    out, dup = {}, []
    if not os.path.isfile(path):
        return None, dup
    with open(path, encoding='utf-8') as f:
        for n, line in enumerate(f, 1):
            m = ENTRY.match(line)
            if not m:
                continue
            k, v = unq(m.group(1)), unq(m.group(2))
            if k in out:
                dup.append((k, n))
            out[k] = v
    return out, dup


def portal_code(p):
    """Код только портала: папка portal/ репозитория."""
    return rel(p).startswith('portal/')


def walk(base, exts):
    base = os.path.join(ROOT, base)
    for d, dirs, files in os.walk(base):
        dirs[:] = [x for x in dirs if x not in SKIP_DIRS]
        for fn in files:
            if fn.endswith(exts) and not fn.endswith('.spec.ts'):
                yield os.path.join(d, fn)


def nocomments(text):
    """Убрать блочные комментарии /* … */ (примеры в документации не должны считаться использованием), сохранив номера строк."""
    return re.sub(r'/\*.*?\*/', lambda m: '\n' * m.group(0).count('\n'), text, flags=re.S)


def line_of(text, pos):
    return text.count('\n', 0, pos) + 1


def main(argv):
    show_unused = '--unused' in argv
    strict = '--strict' in argv
    errors, warnings = [], []

    # словари
    dicts = {}
    for cat, d in DICTS.items():
        for lang in LANGS:
            path = os.path.join(ROOT, d, lang, cat + '.php')
            data, dup = read_dict(path)
            if data is None:
                errors.append(f'нет словаря {rel(path)}')
                data = {}
            for k, n in dup:
                errors.append(f'{rel(path)}:{n}: повтор ключа «{k}»')
            dicts[(cat, lang)] = data

    # исходники
    used = {}          # (категория, ключ) -> первое место использования «файл:строка»
    blob = []          # весь текст исходников для поиска «где-нибудь встречается»
    yii_t = re.compile(r"Yii::t\(\s*'(\w+)'\s*,\s*(?:" + SQ + '|' + DQ + ')')
    js_pt = re.compile(r"\bpt\(\s*" + SQ)  # JS портала пациента: pt('…') — словарь portal
    js_mt = re.compile(r"\bmt\(\s*" + SQ)  # JS страниц кабинета: mt('…') — словарь medadmin
    portal_t = re.compile(r"PortalLang::t\(\s*" + SQ)  # PortalLang::t('…', $params, $lang) — словарь portal
    uk_lit = re.compile(r"(['\"])[^'\"\n]*[іїєґІЇЄҐ][^'\"\n]*\1")
    for base in PHP_DIRS:
        for p in walk(base, ('.php', '.js')):
            text = open(p, encoding='utf-8').read()
            blob.append(text)
            text = nocomments(text)
            if portal_code(p):  # украинский текст в коде портала мимо словаря
                for n, line in enumerate(text.splitlines(), 1):
                    if not re.match(r'\s*(//|#|\*)', line) and uk_lit.search(line):
                        errors.append(f'{rel(p)}:{n}: украинский текст в коде мимо словаря (нужен русский ключ и перевод в portal.php)')
            if p.endswith('.js'):
                for rx, cat in ((js_pt, 'portal'), (js_mt, 'medadmin')):
                    for m in rx.finditer(text):
                        used.setdefault((cat, unq(m.group(1))), f'{rel(p)}:{line_of(text, m.start())}')
                continue
            for m in portal_t.finditer(text):
                used.setdefault(('portal', unq(m.group(1))), f'{rel(p)}:{line_of(text, m.start())}')
            for m in yii_t.finditer(text):
                cat = m.group(1)
                if cat not in DICTS:
                    continue
                key = unq(m.group(2)) if m.group(2) is not None else unq(m.group(3))
                used.setdefault((cat, key), f'{rel(p)}:{line_of(text, m.start())}')
    spa_pipe = re.compile(SQ + r"\s*\|\s*t\b")
    spa_call = re.compile(r"(?:\.t|\btr)\(\s*" + SQ)
    for p in (walk(SPA_DIR, ('.html', '.ts')) if os.path.isdir(os.path.join(ROOT, SPA_DIR)) else ()):
        text = open(p, encoding='utf-8').read()
        blob.append(text)
        text = nocomments(text)
        for rx in (spa_pipe, spa_call):
            for m in rx.finditer(text):
                key = unq(m.group(1))
                used.setdefault(('medadmin', key), f'{rel(p)}:{line_of(text, m.start())}')

    # codes.php: русские ключи текстов в БД
    codes_path = os.path.join(ROOT, CODES)
    if os.path.isfile(codes_path):
        text = open(codes_path, encoding='utf-8').read()
        blob.append(text)
        cat = None
        for n, line in enumerate(text.splitlines(), 1):
            mc = re.match(r"^\s*'(\w+)'\s*=>\s*\[", line)
            if mc:
                cat = mc.group(1)
                continue
            m = ENTRY.match(line)
            if m and cat in DICTS:
                used.setdefault((cat, unq(m.group(2))), f'{CODES}:{n}')

    # 1–3: нет перевода
    missing = 0
    for (cat, key), where in sorted(used.items(), key=lambda x: x[1]):
        for lang in LANGS:
            if key not in dicts[(cat, lang)]:
                errors.append(f'{where}: нет перевода {lang}/{cat}: «{key}»')
                missing += 1

    # 4: параметры и совпадение набора ключей
    for cat in DICTS:
        uk, en = dicts[(cat, 'uk-UA')], dicts[(cat, 'en-US')]
        for lang, d in (('uk-UA', uk), ('en-US', en)):
            for k, v in d.items():
                if set(PARAM.findall(k)) != set(PARAM.findall(v)):
                    errors.append(f'{lang}/{cat}: параметры не совпадают: «{k}» → «{v}»')
                if lang == 'en-US' and re.search('[А-Яа-яЁёІіЇїЄєҐґ]', PARAM.sub('', v)):
                    errors.append(f'en-US/{cat}: в английском переводе русские/украинские буквы: «{k}» → «{v}»')
        for k in sorted(set(uk) - set(en)):
            if (cat, k) not in used:  # используемые уже попали в «нет перевода»
                errors.append(f'en-US/{cat}: нет ключа, который есть в uk-UA: «{k}»')
        for k in sorted(set(en) - set(uk)):
            if (cat, k) not in used:
                errors.append(f'uk-UA/{cat}: нет ключа, который есть в en-US: «{k}»')

    # 5: неиспользуемые
    src = '\n'.join(blob)
    unused = []
    for cat in DICTS:
        keys = set(dicts[(cat, 'uk-UA')]) | set(dicts[(cat, 'en-US')])
        for k in sorted(keys):
            if (cat, k) in used:
                continue
            # ключ должен встречаться целой строкой в кавычках, а не куском более длинного текста
            forms = ("'" + k.replace('\\', '\\\\').replace("'", "\\'") + "'", "'" + k + "'",
                     '"' + k.replace('"', '\\"') + '"', '`' + k + '`')
            if not any(f in src for f in forms):
                unused.append((cat, k))
    if unused:
        msg = f'неиспользуемых ключей: {len(unused)} (не встречаются в исходниках; можно удалить из обоих словарей)'
        (errors if strict else warnings).append(msg)

    # отчёт
    for e in errors:
        print('ОШИБКА  ' + e)
    for w in warnings:
        print('внимание ' + w)
    if unused and (show_unused or strict):
        for cat, k in unused:
            print(f'  не используется {cat}: «{k}»')
    total = sum(len(v) for v in dicts.values())
    print(f'проверено: ключей в словарях {total}, текстов в исходниках {len(used)}; '
          f'ошибок {len(errors)}, без перевода {missing}, неиспользуемых {len(unused)}')
    return 1 if errors else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
