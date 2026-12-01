#!/usr/bin/env python3
"""Проверка, что основа (platform/) самостоятельна: в дереве только из platform/ каждый класс проекта,
на который ссылается код (use common\\…; \\common\\…::class; new \\backend\\…), есть в этом же дереве.

    python tools/platform-check.py ДЕРЕВО      (build.sh собирает дерево apps/empty — только platform — и вызывает проверку)

Не считаются: строки с class_exists(...) (необязательная зависимость), комментарии.
Выход 1 и список, если основа ссылается на класс, которого в ней нет (например, затащили медицинский класс из shared/apps).
"""
import os
import re
import sys

ROOTS = ('common', 'backend', 'frontend', 'console')
REF = re.compile(r'(?<![\w\\])\\?((?:common|backend|frontend|console)(?:\\[A-Za-z_][A-Za-z0-9_]*)+)')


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
            for no, line in enumerate(open(path, encoding='utf-8', errors='replace'), 1):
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
    print('основа самостоятельна: все классы, на которые ссылается код, есть в platform/')
    return 0


if __name__ == '__main__':
    sys.exit(main())
