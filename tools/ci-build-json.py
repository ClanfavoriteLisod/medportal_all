#!/usr/bin/env python3
"""build.json для релиза (spec/BACKUP-UPDATE.md, 3.1): версия, наборы (размер, sha256, миграции), коммиты с прошлой сборки этой ветки.
   python3 tools/ci-build-json.py --ref dev --kind branch [--prev <коммит прошлой сборки>] > dist/build.json"""
import argparse, hashlib, json, os, subprocess, sys, time

here = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SETS = {'medportal-install': 'clinic', 'patient-portal-install': 'portal'}


def git(*a):
    return subprocess.run(['git', '-C', here, *a], capture_output=True, text=True).stdout.strip()


def sha256(path):
    h = hashlib.sha256()
    with open(path, 'rb') as f:
        for b in iter(lambda: f.read(1 << 20), b''):
            h.update(b)
    return h.hexdigest()


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--ref', required=True)
    ap.add_argument('--kind', choices=['tag', 'branch'], required=True)
    ap.add_argument('--prev', default='')
    a = ap.parse_args()
    commit = git('rev-parse', 'HEAD')
    prev = a.prev
    if not prev and a.kind == 'tag':
        # релиз: что вошло с прошлого выпуска (прошлый тег v*), у первого — что пришло в main этим слиянием
        prev = git('describe', '--tags', '--abbrev=0', '--match', 'v*', 'HEAD^') or git('rev-parse', '--verify', '-q', 'HEAD^1')
    base = git('rev-parse', '--verify', '-q', prev + '^{commit}') if prev else ''  # тег выпуска — аннотированный: берём его коммит
    if base:
        rng = [f'{base}..HEAD']
    else:
        rng = ['-n', '30', 'HEAD']  # прошлой сборки нет (HEAD~30 у короткой истории main не существует — тогда список был пустой)
    # без коммитов слияния («Выпуск v1.0.1», слияния веток задач): в списке — сами изменения
    log = [l.split('\t', 3) for l in git('log', '--no-merges', '--format=%H%x09%ct%x09%an%x09%s', *rng).splitlines() if l]
    sets = {}
    for name, side in SETS.items():
        z = os.path.join(here, 'dist', name + '.zip')
        if not os.path.isfile(z):
            continue
        mig = os.path.join(here, 'dist', name, 'app', 'console', 'migrations')
        sets[name] = {
            'side': side, 'file': name + '.zip', 'size': os.path.getsize(z), 'sha256': sha256(z),
            'migrations': sorted(f[:-4] for f in os.listdir(mig) if f.endswith('.php')) if os.path.isdir(mig) else [],
        }
    out = {
        'format': 1, 'ref': a.ref, 'kind': a.kind, 'commit': commit, 'short': commit[:7],
        'commit_date': git('show', '-s', '--format=%cI', 'HEAD'), 'built_at': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()),
        'build': int(os.environ.get('GITHUB_RUN_NUMBER', '0') or 0), 'prev': prev or None,
        'commits': [{'commit': c[0], 'time': int(c[1]), 'author': c[2], 'subject': c[3]} for c in log if len(c) == 4][:200],
        'sets': sets,
    }
    json.dump(out, sys.stdout, ensure_ascii=False, indent=1)


if __name__ == '__main__':
    main()
