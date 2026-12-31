#!/usr/bin/env bash
# Vendor the Libre Science Simulate runtime bundle + self-hosted KaTeX into
# extensions/Animations/resources/simulate/ and record MANIFEST.json.
# Usage: vendor-simulate.sh <runtime-tag e.g. v1.0.0> <katex-version e.g. 0.19.6>
set -euo pipefail

RUNTIME_TAG="${1:?runtime tag required (e.g. v1.0.0)}"
KATEX_VERSION="${2:?katex version required (e.g. 0.19.6)}"
RUNTIME_VERSION="${RUNTIME_TAG#v}"
REPO_URL="https://github.com/Ron-RONZZ-org/librescience-simulate"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BASE="$HERE/resources/simulate"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

mkdir -p "$BASE/katex-$KATEX_VERSION/fonts"
curl -fsSL "$REPO_URL/releases/download/$RUNTIME_TAG/lssim-$RUNTIME_VERSION.js" -o "$BASE/lssim-$RUNTIME_VERSION.js" \
  || curl -fsSL "$REPO_URL/raw/$RUNTIME_TAG/dist/lssim-$RUNTIME_VERSION.js" -o "$BASE/lssim-$RUNTIME_VERSION.js"
curl -fsSL "$REPO_URL/raw/$RUNTIME_TAG/contract.json" -o "$BASE/contract.json"

(cd "$TMP" && npm pack "katex@$KATEX_VERSION" --silent >/dev/null && tar xzf "katex-$KATEX_VERSION.tgz")
cp "$TMP/package/dist/katex.min.js" "$BASE/katex-$KATEX_VERSION/katex.min.js"
cp "$TMP/package/dist/fonts/"*.woff2 "$BASE/katex-$KATEX_VERSION/fonts/"
python3 - "$TMP/package/dist/katex.min.css" "$BASE/katex-$KATEX_VERSION/katex.min.css" <<'PY'
import re, sys
from pathlib import Path
css = Path(sys.argv[1]).read_text()
css = re.sub(r'url\(fonts/(KaTeX_[A-Za-z0-9_-]+)\.woff\)[^,}]*', '', css)
css = re.sub(r'url\(fonts/(KaTeX_[A-Za-z0-9_-]+)\.ttf\)[^,}]*', '', css)
css = css.replace(',,', ',')
css = re.sub(r',\s*}', '}', css)
Path(sys.argv[2]).write_text(css)
PY
python3 - "$BASE" "$RUNTIME_VERSION" "$RUNTIME_TAG" "$KATEX_VERSION" <<'PY'
import hashlib, json, sys
from pathlib import Path
base = Path(sys.argv[1]); rv, tag, kv = sys.argv[2:5]
files = sorted(p for p in base.rglob("*") if p.is_file() and p.name != "MANIFEST.json")
manifest = {
  "runtime": {"name": "librescience-simulate", "version": rv, "repo": "https://github.com/Ron-RONZZ-org/librescience-simulate", "tag": tag},
  "katex": {"name": "katex", "version": kv, "license": "MIT", "source": f"https://registry.npmjs.org/katex/-/katex-{kv}.tgz", "fonts": "woff2 only; CSS font-face src trimmed to woff2"},
  "files": {str(p.relative_to(base)): hashlib.sha256(p.read_bytes()).hexdigest() for p in files},
}
(base/"MANIFEST.json").write_text(json.dumps(manifest, indent=2, sort_keys=True)+"\n")
PY
echo "vendored runtime $RUNTIME_TAG and KaTeX $KATEX_VERSION into $BASE"
