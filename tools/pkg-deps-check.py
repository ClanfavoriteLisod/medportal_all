#!/usr/bin/env python3
"""Границы пакетов medportal (spec/PACKAGES.md): каждый пакет ссылается только на свои классы, классы основы (medportal/core) и пакетов из
своих зависимостей (`require` в composer.json, вместе с их зависимостями) или необязательных (`suggest` — файл, который ссылается на класс
такого пакета, обязан проверять наличие класса этого пакета: class_exists / interface_exists). Классы приложения (clinic/, portal/) пакету недоступны вовсе: связь с приложением — интерфейсы, крючки, точки расширения.

    python tools/pkg-deps-check.py vendor/medportal        (вызывает build.sh вместе с проверкой основы)

Ссылки: `use …;` и полные имена `\\common\\…`, `\\Medportal\\…` (также backend\\, frontend\\, console\\). Комментарии не считаются.
Выход 1 и список нарушений: «пакет → класс (чей)».
"""
import json
import os
import re
import sys

PREFIX = r'(?:common|backend|frontend|console|Medportal)'
USE = re.compile(r'^\s*use\s+(' + PREFIX + r'(?:\\\w+)+)(?:\s+as\s+\w+)?\s*;', re.M)
REF = re.compile(r'(?<![\w\\])\\?(' + PREFIX + r'(?:\\[A-Za-z_]\w*)+)')
NS = re.compile(r'^\s*namespace\s+([\w\\]+)\s*;', re.M)
DEF = re.compile(r'^\s*(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)', re.M)
HEAD = re.compile(r'^\s*(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface)\s+(\w+)((?:\s+(?:extends|implements)\s+[\w\\, ]+)*)', re.M)
USE_ALIAS = re.compile(r'^\s*use\s+([\w\\]+)(?:\s+as\s+(\w+))?\s*;', re.M)
EXISTS = re.compile(r'(?:class|interface)_exists\(\s*(?:([\w\\]+)::class|[\'"]\\?(' + PREFIX + r'(?:\\\\?\w+)+)[\'"])')
COMMENT = re.compile(r'/\*.*?\*/|//[^\n]*|#(?!\[)[^\n]*', re.S)


def resolve(name, aliases, ns):
    """Полное имя класса из записи в extends / implements (с учётом use … as …)."""
    if name.startswith('\\'):
        return name[1:]
    head, _, rest = name.partition('\\')
    if head in aliases:
        return aliases[head] + ('\\' + rest if rest else '')
    return (ns + '\\' if ns else '') + name


def guarded(code):
    """Классы, наличие которых файл проверяет: class_exists(X::class) (с учётом use) / class_exists('X')."""
    ns = NS.search(code)
    aliases = {(m.group(2) or m.group(1).rsplit('\\', 1)[-1]): m.group(1) for m in USE_ALIAS.finditer(code)}
    return {resolve(m.group(1), aliases, ns.group(1) if ns else '') if m.group(1) else m.group(2).replace('\\\\', '\\') for m in EXISTS.finditer(code)}


def php_files(root):
    for d, dirs, files in os.walk(root):
        dirs[:] = [x for x in dirs if x not in ('.git', 'vendor', 'node_modules')]
        for f in files:
            if f.endswith('.php'):
                yield os.path.join(d, f)


def main() -> int:
    if len(sys.argv) != 2 or not os.path.isdir(sys.argv[1]):
        print(__doc__)
        return 2
    base = sys.argv[1]
    pkgs = sorted(p for p in os.listdir(base) if os.path.isfile(os.path.join(base, p, 'composer.json')))
    meta, owner, texts, parents = {}, {}, {}, {}
    for p in pkgs:
        j = json.load(open(os.path.join(base, p, 'composer.json'), encoding='utf-8'))
        short = lambda k: k.split('/', 1)[1]
        meta[p] = ([short(k) for k in j.get('require', {}) if k.startswith('medportal/')],
                   [short(k) for k in j.get('suggest', {}) if k.startswith('medportal/')])
        for f in php_files(os.path.join(base, p)):
            text = open(f, encoding='utf-8', errors='replace').read()
            texts[f] = (p, text)
            ns = NS.search(text)
            for m in DEF.finditer(text):
                owner[(ns.group(1) + '\\' if ns else '') + m.group(1)] = p
            aliases = {(m.group(2) or m.group(1).rsplit('\\', 1)[-1]): m.group(1) for m in USE_ALIAS.finditer(text)}
            for m in HEAD.finditer(text):
                names = re.findall(r'[\w\\]+', re.sub(r'\b(?:extends|implements)\b', ' ', m.group(2) or ''))
                parents[(ns.group(1) + '\\' if ns else '') + m.group(1)] = [resolve(n, aliases, ns.group(1) if ns else '') for n in names]

    def closure(p, seen):
        for d in meta.get(p, ([], []))[0]:
            if d not in seen:
                seen.add(d)
                closure(d, seen)
        return seen

    allowed, required = {}, {}
    for p in pkgs:
        ok = closure(p, {p, 'core'})
        required[p] = set(ok)
        for s in meta[p][1]:
            ok |= closure(s, {s})
        allowed[p] = ok
    def tied(c, o, seen=None):
        """Класс наследует или реализует класс пакета o (напрямую или через свои классы): без пакета o он не загружается."""
        seen = seen or set()
        for x in parents.get(c, []):
            if x in seen:
                continue
            seen.add(x)
            if owner.get(x) == o or tied(x, o, seen):
                return True
        return False

    errors = set()
    for f, (p, text) in texts.items():
        code = COMMENT.sub('', text)
        refs = {m.group(1) for m in USE.finditer(code)} | {m.group(1) for m in REF.finditer(code)}
        for c in refs:
            o = owner.get(c)
            if o is None:
                # пространство имён (use common\components\mis;), а не класс, — не нарушение; иначе класс приложения
                if any(k.startswith(c + '\\') for k in owner):
                    continue
                errors.add(f'{p}: {c} — класс не из пакетов (приложение?)  [{os.path.relpath(f, base)}]')
            elif o not in allowed[p]:
                errors.add(f'{p}: {c} — пакет {o}, его нет в require/suggest  [{os.path.relpath(f, base)}]')
            elif o not in required[p] and not any(owner.get(x) == o for x in guarded(code)) \
                    and not any(tied((NS.search(text).group(1) + '\\' if NS.search(text) else '') + d.group(1), o) for d in DEF.finditer(text)):
                # необязательный пакет (suggest): в файле должна быть проверка наличия его класса (spec/AUDIT-FIXES.md 4.25)
                errors.add(f'{p}: {c} — необязательный пакет {o} без проверки наличия (class_exists / interface_exists)  [{os.path.relpath(f, base)}]')
    if errors:
        print('Границы пакетов нарушены (spec/PACKAGES.md: только свои классы, основа и зависимости из composer.json):')
        for e in sorted(errors):
            print('  ' + e)
        return 1
    print(f'границы пакетов: {len(pkgs)} пакетов, нарушений нет')
    return 0


if __name__ == '__main__':
    sys.exit(main())
