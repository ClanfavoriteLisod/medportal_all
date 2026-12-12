#!/usr/bin/env python3
"""Коды текстов, которые пишутся в БД: дополняет codes.php пакета medportal/common (vendor/medportal/common/common/messages).

    python3 tools/gen-codes.py            найти новые тексты Tr::src / Tr::fmt и дописать им коды
    python3 tools/gen-codes.py --check    только проверить: код выхода 1, если у какого-то текста нет кода
    python3 tools/gen-codes.py --dry-run  показать, какие коды были бы добавлены, файл не менять

Как это устроено (см. common/components/i18n/Tr.php): в коде текст пишется по-русски через Tr::src('…') или
Tr::fmt('…{param}…', [...]), а в БД сохраняется код ('study_queued_for_download_from_pacs?name=a.zip').
codes.php — таблица «код => русский ключ словаря» по категориям ('medadmin', 'portal').

Правила:
  * Выданные коды НЕ меняются и НЕ удаляются: они уже лежат в БД. Скрипт только добавляет.
  * Код строится из английского перевода (en-US словарь категории): значимые слова через «_», не длиннее 36 символов;
    нет перевода — из транслитерации русского текста. Совпадение с уже занятым кодом — суффикс _2, _3 …
  * Категория — словарь, в котором есть ключ: medadmin (клиника) или portal (общий); нет ни в одном — medadmin.
  * Сначала добавьте переводы (tools/i18n-check.py покажет, каких не хватает), потом запускайте генерацию —
    тогда коды получатся по-английски.
Учитываются только литералы в одинарных кавычках: Tr::src('…'), Tr::fmt('…', …).
"""
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CODES = os.path.join(ROOT, 'vendor/medportal/common/common/messages/codes.php')
DICTS = {'medadmin': 'clinic/common/messages', 'portal': 'vendor/medportal/common/common/messages'}
CATEGORIES = ('medadmin', 'portal')
# основа и пакеты medportal: vendor/medportal/<имя> (composer install в корне); основу можно указать CORE_DIR
CORE_DIR = os.environ.get('CORE_DIR') or os.path.join(ROOT, 'vendor', 'medportal', 'core')
_PKG = os.path.join(ROOT, 'vendor', 'medportal')
PACKAGE_DIRS = tuple(sorted(({os.path.abspath(CORE_DIR)} if os.path.isdir(CORE_DIR) else set())
                            | {os.path.abspath(os.path.join(_PKG, d)) for d in (os.listdir(_PKG) if os.path.isdir(_PKG) else [])
                               if d != 'core' and os.path.isfile(os.path.join(_PKG, d, 'composer.json'))}))
PHP_DIRS = ('skeleton', 'clinic', 'portal') + PACKAGE_DIRS
SKIP_DIRS = {'node_modules', 'vendor', 'site', 'messages', 'third-party'}
MAXLEN = 36
STOP = set('a an the in to was were is are be been being of on at by for with has have had it its as '
           'this that these those or nor so'.split())
SQ = r"'((?:[^'\\]|\\.)*)'"
ENTRY = re.compile(r"^\s*" + SQ + r"\s*=>\s*" + SQ + r",?\s*$")
TR = re.compile(r"Tr::(?:src|fmt)\(\s*" + SQ)
TRANSLIT = dict(zip('абвгдеёжзийклмнопрстуфхцчшщъыьэюяіїєґ',
                    ['a', 'b', 'v', 'g', 'd', 'e', 'e', 'zh', 'z', 'i', 'y', 'k', 'l', 'm', 'n', 'o', 'p', 'r', 's', 't',
                     'u', 'f', 'kh', 'ts', 'ch', 'sh', 'shch', '', 'y', '', 'e', 'yu', 'ya', 'i', 'yi', 'ye', 'g']))


def unq(s):
    return re.sub(r"\\(['\\])", r"\1", s)


def q(s):
    return "'" + s.replace('\\', '\\\\').replace("'", "\\'") + "'"


def read_dict(path):
    out = {}
    if os.path.isfile(path):
        for line in open(path, encoding='utf-8'):
            m = ENTRY.match(line)
            if m:
                out[unq(m.group(1))] = unq(m.group(2))
    return out


def read_codes():
    """codes.php -> (шапка до 'return [', {категория: {код: ключ}})."""
    text = open(CODES, encoding='utf-8').read()
    head = text[:text.index('return [')]
    cats, cat = {c: {} for c in CATEGORIES}, None
    for line in text.splitlines():
        mc = re.match(r"^    '(\w+)' => \[", line)
        if mc:
            cat = mc.group(1)
            cats.setdefault(cat, {})
            continue
        m = ENTRY.match(line)
        if m and cat:
            cats[cat][unq(m.group(1))] = unq(m.group(2))
    return head, cats


def write_codes(head, cats):
    lines = [head + 'return [']
    for cat, items in cats.items():
        lines.append(f"    '{cat}' => [")
        for code in sorted(items):
            lines.append(f"        {q(code)} => {q(items[code])},")
        lines.append('    ],')
    lines.append('];')
    with open(CODES, 'w', encoding='utf-8', newline='\n') as f:
        f.write('\n'.join(lines) + '\n')


def slug(text):
    """Английский (или транслитерированный) текст -> код из значимых слов не длиннее MAXLEN."""
    low = ''.join(TRANSLIT.get(ch, ch) for ch in text.lower())
    words = [w for w in re.findall(r'[a-z0-9]+', low) if w not in STOP] or ['text']
    out = ''
    for w in words:
        cand = out + '_' + w if out else w
        if len(cand) > MAXLEN:
            break
        out = cand
    out = out or words[0][:MAXLEN]
    return out if out[0].isalpha() else 't_' + out


def sources():
    """Русские тексты Tr::src / Tr::fmt -> первое место «файл:строка»."""
    found = {}
    for base in PHP_DIRS:
        for d, dirs, files in os.walk(os.path.join(ROOT, base)):
            dirs[:] = [x for x in dirs if x not in SKIP_DIRS]
            for fn in files:
                if not fn.endswith('.php'):
                    continue
                p = os.path.join(d, fn)
                text = open(p, encoding='utf-8').read()
                text = re.sub(r'/\*.*?\*/', lambda m: '\n' * m.group(0).count('\n'), text, flags=re.S)
                for m in TR.finditer(text):
                    key = unq(m.group(1))
                    where = os.path.relpath(p, ROOT).replace(os.sep, '/') + ':' + str(text.count('\n', 0, m.start()) + 1)
                    found.setdefault(key, where)
    return found


def main(argv):
    check, dry = '--check' in argv, '--dry-run' in argv
    head, cats = read_codes()
    known = {key for items in cats.values() for key in items.values()}
    taken = {code for items in cats.values() for code in items}
    dicts = {c: (read_dict(os.path.join(ROOT, d, 'uk-UA', c + '.php')), read_dict(os.path.join(ROOT, d, 'en-US', c + '.php')))
             for c, d in DICTS.items()}
    src = sources()
    new = []
    for key, where in sorted(src.items(), key=lambda x: x[1]):
        if key in known:
            continue
        cat = next((c for c in CATEGORIES if key in dicts[c][0] or key in dicts[c][1]), 'medadmin')
        en = dicts[cat][1].get(key)
        base = slug(en if en else key)
        code, n = base, 2
        while code in taken:
            code, n = f'{base}_{n}', n + 1
        taken.add(code)
        new.append((cat, code, key, where, en is not None))

    for cat, code, key, where, has_en in new:
        note = '' if has_en else '  (нет перевода en-US — код из транслитерации)'
        print(f'{"нет кода" if check else "новый код"}: {cat}.{code} ← «{key}»  [{where}]{note}')
    stale = sorted(key for key in known if key not in src)
    if stale and not check:
        print(f'текстов в codes.php, которых уже нет в Tr::src/Tr::fmt: {len(stale)} — коды оставлены (они могут быть в БД)')

    if check:
        print(f'проверено текстов: {len(src)}, без кода: {len(new)}')
        return 1 if new else 0
    if new and not dry:
        for cat, code, key, _, _ in new:
            cats.setdefault(cat, {})[code] = key
        write_codes(head, cats)
        print(f'добавлено кодов: {len(new)} → {os.path.relpath(CODES, ROOT)}')
    elif not new:
        print(f'новых текстов нет (проверено {len(src)})')
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
