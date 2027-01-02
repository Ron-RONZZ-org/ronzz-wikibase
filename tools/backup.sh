#!/usr/bin/env bash
# Consistent pre-deploy snapshot of a deployed wiki directory.
#
# Copies SOURCE into a temporary staging directory with rsync, then tars the
# staging copy. The tarball therefore reads a stable tree: a deploy rsync
# running while the tar was being written can no longer produce a partial or
# "file changed as we read it" archive. The copy is taken BEFORE the deploy
# rsync starts; delete the tarball once the deployment is verified.
#
# Use --exclude to leave a subtree out of the snapshot (for example a
# directory that is about to be replaced and whose previous state is in git).
#
# Usage:
#   tools/backup.sh SOURCE [--name NAME] [--out DIR] [--exclude PATTERN]...
#
#   SOURCE            directory to snapshot (e.g. the deployed extension dir
#                     /var/www/wikibase/extensions/LibreScienceTools)
#   --name NAME       base name of the tarball (default: basename of SOURCE)
#   --out DIR         directory to write the tarball into (default: /tmp)
#   --exclude PATTERN rsync --exclude pattern, repeatable
#
# Prints the tarball path as SNAPSHOT=<path> on stdout and exits 0 on success.
# Exits non-zero with a clear message on failure (and leaves no partial file).
#
# The routine whole-server backup remains the OCI boot-volume backup policy;
# this script is only the ad-hoc pre-deploy snapshot.
#
# Requires `rsync` and `tar`.
#
# License: GPL-2.0-or-later (repo tools)

set -euo pipefail

usage() {
	sed -n '2,30p' "$0" | sed 's/^# \{0,1\}//'
}

if [ "$#" -lt 1 ] || [ "${1:-}" = "-h" ] || [ "${1:-}" = "--help" ]; then
	usage
	[ "$#" -lt 1 ] && exit 2 || exit 0
fi

source_dir=$1
shift

name=""
out_dir="/tmp"
excludes=()

while [ "$#" -gt 0 ]; do
	case "$1" in
		--name)
			[ "$#" -ge 2 ] || { echo "ERROR: --name needs a value" >&2; exit 2; }
			name=$2; shift 2 ;;
		--out)
			[ "$#" -ge 2 ] || { echo "ERROR: --out needs a value" >&2; exit 2; }
			out_dir=$2; shift 2 ;;
		--exclude)
			[ "$#" -ge 2 ] || { echo "ERROR: --exclude needs a value" >&2; exit 2; }
			excludes+=(--exclude "$2"); shift 2 ;;
		*)
			echo "ERROR: unknown argument: $1" >&2; usage >&2; exit 2 ;;
	esac
done

if [ ! -d "$source_dir" ]; then
	echo "ERROR: source is not a directory: $source_dir" >&2
	exit 1
fi
if [ ! -d "$out_dir" ]; then
	echo "ERROR: output directory does not exist: $out_dir" >&2
	exit 1
fi
if ! command -v rsync >/dev/null 2>&1; then
	echo "ERROR: rsync is required" >&2
	exit 1
fi

source_dir=$(cd "$source_dir" && pwd -P)
out_dir=$(cd "$out_dir" && pwd -P)
if [ -z "$name" ]; then
	name=$(basename "$source_dir")
fi

timestamp=$(date -u +%Y%m%d%H%M%S)
tarball="${out_dir}/${name}-${timestamp}.tgz"
if [ -e "$tarball" ]; then
	echo "ERROR: snapshot already exists: $tarball (pass --name)" >&2
	exit 1
fi

stage=$(mktemp -d "${TMPDIR:-/tmp}/wikibase-snapshot.XXXXXX")
tmp_tarball="${tarball}.partial.$$"
cleanup() {
	rm -rf "$stage"
	rm -f "$tmp_tarball"
}
trap cleanup EXIT

rsync -a --delete "${excludes[@]}" "${source_dir}/" "${stage}/"
tar -C "$stage" -czf "$tmp_tarball" .
tar -tzf "$tmp_tarball" >/dev/null
mv "$tmp_tarball" "$tarball"
size=$(du -h "$tarball" | cut -f1)
echo "SNAPSHOT=${tarball} (${size})"
