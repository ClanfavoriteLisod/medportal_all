#!/usr/bin/env bash
# Выложить собранные наборы в релиз GitHub (из .github/workflows/build.yml; нужен gh и GH_TOKEN с contents: write).
#   тег v*  → релиз с этим тегом;
#   ветка   → предрелиз branch-<ветка>: прежний удаляется вместе с тегом и создаётся заново на текущем коммите.
set -euo pipefail
cd "$(dirname "$0")/.."
REF="${GITHUB_REF_NAME:?}"
if [[ "${GITHUB_REF_TYPE:-branch}" == tag ]]; then
    KIND=tag; TAG="$REF"
else
    KIND=branch; TAG="branch-${REF//\//-}"
fi
PREV=""
if gh release view "$TAG" >/dev/null 2>&1; then
    gh release download "$TAG" -p build.json -O /tmp/prev-build.json --clobber 2>/dev/null && PREV="$(python3 -c 'import json;print(json.load(open("/tmp/prev-build.json")).get("commit",""))')" || true
fi
python3 tools/ci-build-json.py --ref "$REF" --kind "$KIND" --prev "$PREV" > dist/build.json
FILES=(dist/build.json)
for z in dist/*.zip; do
    (cd dist && sha256sum "$(basename "$z")" > "$(basename "$z").sha256")
    FILES+=("$z" "$z.sha256")
done
NOTES="$(python3 - <<'PY'
import json
b = json.load(open('dist/build.json'))
print(f"Сборка {b['build']}: {b['ref']} · {b['short']} · {b['built_at']}\n")
if b['kind'] == 'tag':  # у выпуска — что вошло с прошлого выпуска (у первого — что пришло в main этим слиянием)
    prev = b['prev'] or ''
    print((f"Изменения с {prev}:" if prev.startswith('v') else "Изменения:") + "\n" if b['commits'] else "Изменений в коде нет.\n")
for c in b['commits'][:100]:
    print(f"- {c['subject']} ({c['commit'][:7]})")
if len(b['commits']) > 100:
    print(f"- … и ещё {len(b['commits']) - 100} (полный список — build.json)")
for n, s in b['sets'].items():
    print(f"\n{n}: {s['size']} байт, sha256 {s['sha256']}")
PY
)"
if [[ "$KIND" == branch ]]; then
    gh release delete "$TAG" --cleanup-tag -y >/dev/null 2>&1 || true
    gh release create "$TAG" "${FILES[@]}" --prerelease --target "${GITHUB_SHA:?}" --title "$REF (сборка ${GITHUB_RUN_NUMBER:-0})" --notes "$NOTES"
else
    gh release create "$TAG" "${FILES[@]}" --title "$TAG" --notes "$NOTES" || gh release upload "$TAG" "${FILES[@]}" --clobber
fi
echo "выложено: $TAG"
