#!/usr/bin/env python3
"""Проверка, что основа (medportal-core + скелет platform/) самостоятельна: в дереве только из основы каждый класс проекта,
на который ссылается код (use common\\…; \\common\\…::class; new \\backend\\…), есть в этом же дереве.

    python tools/platform-check.py ДЕРЕВО      (build.sh собирает дерево tools/apps/empty — скелет platform/ + medportal-core — и вызывает проверку)

Ещё ловится неполное имя класса без use (`ViewScript::js`, `new Foo(`, `Foo::class`) в файле с namespace: по правилам PHP это класс
того же пространства имён — его файл тоже должен быть в дереве.
Не считаются: строки с class_exists(...) (необязательная зависимость), комментарии.
Выход 1 и список, если основа ссылается на класс, которого в ней нет (например, затащили медицинский класс из shared/apps).
"""
import os
import re
import sys

ROOTS = ('common', 'backend', 'frontend', 'console')
REF = re.compile(r'(?<![\w\\])\\?((?:common|backend|frontend|console)(?:\\[A-Za-z_][A-Za-z0-9_]*)+)')
NS = re.compile(r'^\s*namespace\s+((?:common|backend|frontend|console)(?:\\\w+)*)\s*;', re.M)
USE = re.compile(r'^\s*use\s+([\w\\]+?)(?:\s+as\s+(\w+))?\s*;', re.M)
BARE = re.compile(r'(?<![\w\\$>:])(?:new\s+)?([A-Z][A-Za-z0-9_]*)(?=\s*(?:::|\())')
SKIP_BARE = {'self', 'static', 'parent', 'Yii'}


def main() -> int:
    if len(sys.argv) != 2 or not os.path.isdir(sys.argv[1]):
        print(__doc__)
        return 2
    tree = sys.argv[1]
    missing = {}
    for d, _, files in os.walk(tree):
        rel_d = os.path.relpath(d, tree)
        if rel_d.split(os.sep)[0] in ('vendor', 'environments', 'docs'):
            continue
        for f in files:
            if not f.endswith('.php'):
                continue
            path = os.path.join(d, f)
            text = open(path, encoding='utf-8', errors='replace').read()
            nsm = NS.search(text)
            imported = {(m.group(2) or m.group(1).split('\\')[-1]) for m in USE.finditer(text)}
            for no, line in enumerate(text.splitlines(), 1):
                s = line.strip()
                if nsm is None or s.startswith(('*', '//', '/*', '#', 'namespace ', 'use ')) or 'class_exists(' in s:
                    continue
                s = re.sub(r"'(?:[^'\\\\]|\\\\.)*'", "''", s.split(' // ')[0])  # без строк и комментария в конце строки
                for m in BARE.finditer(s):
                    name = m.group(1)
                    if name in SKIP_BARE or name in imported:
                        continue
                    is_new = m.group(0).startswith('new')
                    after = s[m.end():].lstrip()
                    if not is_new and not after.startswith('::'):
                        continue  # вызов функции Foo(...) — не класс
                    parts = nsm.group(1).split('\\') + [name]
                    if not os.path.isfile(os.path.join(tree, *parts) + '.php'):
                        missing.setdefault('\\'.join(parts), []).append(f'{os.path.relpath(path, tree)}:{no}')
            for no, line in enumerate(text.splitlines(), 1):
                s = line.strip()
                if s.startswith(('*', '//', '/*', '#')) or 'class_exists(' in s:
                    continue
                if s.startswith('namespace '):
                    continue
                for m in REF.finditer(s):
                    name = m.group(1)
                    parts = name.split('\\')
                    # пространство имён целиком (use common\models;) или функция — пропускаем; ищем файл класса
                    cand = os.path.join(tree, *parts) + '.php'
                    if os.path.isfile(cand):
                        continue
                    # use common\x\Y as Z / ссылка на пространство имён без класса
                    if os.path.isdir(os.path.join(tree, *parts)):
                        continue
                    missing.setdefault(name, []).append(f'{os.path.relpath(path, tree)}:{no}')
    if missing:
        print('основа ссылается на классы, которых в ней нет:')
        for name, where in sorted(missing.items()):
            print(f'  {name}  ←  {", ".join(where[:3])}{" …" if len(where) > 3 else ""}')
        return 1
    print('основа самостоятельна: все классы, на которые ссылается код, есть в основе (medportal-core + скелет platform/)')
    return 0


if __name__ == '__main__':
    sys.exit(main())
