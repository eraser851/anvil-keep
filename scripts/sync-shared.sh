#!/usr/bin/env bash
# sync-shared.sh - Anvil Keep's pinned copy of the shared packages (plan decision K1).
#
# Keep runs on the platform that Anvil Books builds: packages/core, packages/platform
# (with its desktop/ folder) and packages/ui. They are made and changed in Anvil Books
# only. Keep holds a byte-for-byte copy of them at one Books commit, and
# packages/SHARED.lock records that commit and the SHA-256 of every file.
#
# Usage:
#   bash scripts/sync-shared.sh --commit REV [--books DIR]
#       Copy the three packages from the Anvil Books repository at REV (a commit, tag or
#       branch, read from git: never from Books' working tree), replacing Keep's copy, and
#       write packages/SHARED.lock. DIR is Books' repository (default: ../anvil-books
#       beside this repository). Then it checks the copy, as --check does.
#   bash scripts/sync-shared.sh --check
#       Check Keep's copy against packages/SHARED.lock: every file it lists must be there
#       with the same SHA-256, and there must be no other file in the three packages.
#       Needs nothing but this repository, so it runs in CI.
#
# Output:  "changed:", "missing:" or "extra:" lines for the files that differ, then
#          PASS: or FAIL:. The sync also prints what it copied.
# Exit codes: 0 the copy matches the lock, 1 it does not, 2 usage or setup error
#             (unknown option, no lock, git missing, REV not found in Books).
# Behaves like sync-shared.ps1: same options, same lock file, same output.
#
# A file in the three packages is never edited in Keep. A change is made in Anvil Books,
# committed there, and then brought in with --commit.

set -u
set -o pipefail

PACKAGES=(core platform ui)
LOCK_REL="packages/SHARED.lock"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)" || exit 2

die() {
    echo "ERROR: $*" >&2
    exit 2
}

usage() {
    echo "Usage: bash scripts/sync-shared.sh --commit REV [--books DIR]" >&2
    echo "       bash scripts/sync-shared.sh --check" >&2
    exit 2
}

# ---- options ------------------------------------------------------------------

MODE=""
REV=""
BOOKS=""

while [ $# -gt 0 ]; do
    case "$1" in
        --check) MODE="check"; shift ;;
        --commit)
            [ $# -ge 2 ] || usage
            MODE="${MODE:-sync}"; REV="$2"; shift 2 ;;
        --commit=*) MODE="${MODE:-sync}"; REV="${1#--commit=}"; shift ;;
        --books)
            [ $# -ge 2 ] || usage
            BOOKS="$2"; shift 2 ;;
        --books=*) BOOKS="${1#--books=}"; shift ;;
        -h|--help) usage ;;
        *) echo "ERROR: unknown option: $1" >&2; usage ;;
    esac
done

[ -n "$MODE" ] || usage
if [ "$MODE" = "check" ] && [ -n "$REV" ]; then
    echo "ERROR: use --check or --commit, not both." >&2
    usage
fi

command -v git > /dev/null 2>&1 || die "git is not on PATH."

# ---- helpers ------------------------------------------------------------------

# Prints "<sha256> <path>" for each path given (relative to ROOT), one per line, in the
# order given. sha256sum on Linux and Git Bash, shasum on macOS; both in binary mode,
# so no platform changes a byte.
hash_files() {
    if [ $# -eq 0 ]; then return 0; fi
    if command -v sha256sum > /dev/null 2>&1; then
        (cd "$ROOT" && printf '%s\0' "$@" | xargs -0 sha256sum -b --) | sed -E 's/^\\?([0-9a-f]{64}) \*/\1 /'
    elif command -v shasum > /dev/null 2>&1; then
        (cd "$ROOT" && printf '%s\0' "$@" | xargs -0 shasum -a 256 -b --) | sed -E 's/^\\?([0-9a-f]{64}) \*/\1 /'
    else
        die "sha256sum (or shasum) is not on PATH."
    fi
}

# The files of the three packages in this repository, relative to ROOT, in byte order:
# what git would commit (tracked files that exist, and new files that are not ignored),
# or every file when this is not a git working tree.
list_local_files() {
    local package
    if git -C "$ROOT" rev-parse --is-inside-work-tree > /dev/null 2>&1; then
        git -C "$ROOT" ls-files -z --cached --others --exclude-standard -- \
            "${PACKAGES[@]/#/packages/}" |
            while IFS= read -r -d '' path; do
                [ -f "$ROOT/$path" ] && printf '%s\n' "$path"
            done | LC_ALL=C sort -u
    else
        for package in "${PACKAGES[@]}"; do
            [ -d "$ROOT/packages/$package" ] || continue
            (cd "$ROOT" && find "packages/$package" -type f)
        done | LC_ALL=C sort -u
    fi
}

# ---- check --------------------------------------------------------------------

# Compares the three packages with the lock. Prints the differences and PASS: or FAIL:.
# Returns 0 when they match, 1 when they do not.
run_check() {
    local lock="$ROOT/$LOCK_REL"
    [ -f "$lock" ] || die "$LOCK_REL does not exist. Make it with: bash scripts/sync-shared.sh --commit REV"

    local commit="" source="" count="" line hash path number=0
    declare -A expected=()
    local -a listed=()

    while IFS= read -r line || [ -n "$line" ]; do
        number=$((number + 1))
        line="${line%$'\r'}"
        case "$line" in
            ''|'#'*) continue ;;
            'source '*) source="${line#source }" ;;
            'commit '*) commit="${line#commit }" ;;
            'files '*) count="${line#files }" ;;
            *)
                if [[ "$line" =~ ^([0-9a-f]{64})\ \ (packages/(core|platform|ui)/.+)$ ]]; then
                    hash="${BASH_REMATCH[1]}"
                    path="${BASH_REMATCH[2]}"
                    if [ -n "${expected[$path]+set}" ]; then
                        die "$LOCK_REL line $number lists $path twice."
                    fi
                    expected["$path"]="$hash"
                    listed+=("$path")
                else
                    die "$LOCK_REL line $number cannot be read. The lock is written by this script; make it again with --commit."
                fi
                ;;
        esac
    done < "$lock"

    [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || die "$LOCK_REL names no commit. Make it again with --commit."
    [ "${#listed[@]}" -gt 0 ] || die "$LOCK_REL lists no files. Make it again with --commit."
    if [ -n "$count" ] && [ "$count" != "${#listed[@]}" ]; then
        die "$LOCK_REL says it lists $count files, but it lists ${#listed[@]}. Make it again with --commit."
    fi

    local -a present=() missing=() extra=() changed=()
    declare -A local_set=()

    while IFS= read -r path; do
        [ -n "$path" ] || continue
        local_set["$path"]=1
        if [ -n "${expected[$path]+set}" ]; then
            present+=("$path")
        else
            extra+=("$path")
        fi
    done < <(list_local_files)

    for path in "${listed[@]}"; do
        [ -n "${local_set[$path]+set}" ] || missing+=("$path")
    done

    while IFS= read -r line; do
        [ -n "$line" ] || continue
        hash="${line%% *}"
        path="${line#* }"
        [ "$hash" = "${expected[$path]:-}" ] || changed+=("$path")
    done < <(hash_files "${present[@]}")

    for path in "${changed[@]}"; do echo "changed: $path"; done
    for path in "${missing[@]}"; do echo "missing: $path"; done
    for path in "${extra[@]}"; do echo "extra: $path"; done

    local problems=$(( ${#changed[@]} + ${#missing[@]} + ${#extra[@]} ))
    local from="${source:-anvil-books} ${commit:0:7}"

    if [ "$problems" -gt 0 ]; then
        echo "FAIL: $problems files in packages/core, packages/platform and packages/ui differ from $LOCK_REL ($from):" \
            "${#changed[@]} changed, ${#missing[@]} missing, ${#extra[@]} extra." \
            "These packages are never edited in Keep: make the change in Anvil Books, commit it there," \
            "then run: bash scripts/sync-shared.sh --commit <that commit>"
        return 1
    fi

    echo "PASS: ${#listed[@]} files in packages/core, packages/platform and packages/ui match $LOCK_REL ($from)."
    return 0
}

if [ "$MODE" = "check" ]; then
    run_check
    exit $?
fi

# ---- sync ---------------------------------------------------------------------

if [ -z "$BOOKS" ]; then
    BOOKS="$(dirname "$ROOT")/anvil-books"
fi
[ -d "$BOOKS" ] || die "the Anvil Books repository is not at $BOOKS. Give its folder with --books DIR."
git -C "$BOOKS" rev-parse --git-dir > /dev/null 2>&1 || die "$BOOKS is not a git repository."

COMMIT="$(git -C "$BOOKS" rev-parse --verify --quiet "${REV}^{commit}")" ||
    die "\"$REV\" is not a commit in $BOOKS."

STAGE="$ROOT/packages/.sync-shared-$$"
cleanup() {
    rm -rf "$STAGE"
}
trap cleanup EXIT
rm -rf "$STAGE"
mkdir -p "$STAGE" || die "cannot create $STAGE."

# Every file of the three packages at that commit, with git's own bytes (cat-file
# applies no line-ending or export filter), so the copy is exactly what Books committed.
declare -A seen=()
files=0
while IFS= read -r -d '' entry; do
    meta="${entry%%$'\t'*}"
    path="${entry#*$'\t'}"
    read -r mode type object <<< "$meta"
    case "$mode" in
        100644|100755) ;;
        *) die "$path in $BOOKS at ${COMMIT:0:7} is not a plain file (mode $mode). Only plain files are copied." ;;
    esac
    [ "$type" = "blob" ] || die "$path in $BOOKS at ${COMMIT:0:7} is not a file."
    package="${path#packages/}"
    package="${package%%/*}"
    seen["$package"]=1
    mkdir -p "$STAGE/$(dirname "$path")" || die "cannot create a folder for $path."
    git -C "$BOOKS" cat-file blob "$object" > "$STAGE/$path" || die "cannot read $path from $BOOKS."
    files=$((files + 1))
done < <(git -C "$BOOKS" ls-tree -r -z --full-tree "$COMMIT" -- "${PACKAGES[@]/#/packages/}")

for package in "${PACKAGES[@]}"; do
    [ -n "${seen[$package]+set}" ] || die "packages/$package is not in $BOOKS at ${COMMIT:0:7}."
done

# Replace Keep's copy: the old folders go, the new ones take their place.
for package in "${PACKAGES[@]}"; do
    rm -rf "$ROOT/packages/$package" || die "cannot remove packages/$package."
    mv "$STAGE/packages/$package" "$ROOT/packages/$package" || die "cannot put packages/$package in place."
done

# The lock: the commit and every file's SHA-256, in byte order of the path.
mapfile -t synced < <(cd "$ROOT" && for package in "${PACKAGES[@]}"; do find "packages/$package" -type f; done | LC_ALL=C sort)
[ "${#synced[@]}" -eq "$files" ] || die "copied $files files but found ${#synced[@]}."

{
    echo "# Anvil Keep's copy of the shared packages from Anvil Books (plan decision K1)."
    echo "# Written by scripts/sync-shared.sh (or sync-shared.ps1). Do not edit this file, or any file it"
    echo "# lists: change the packages in Anvil Books, commit there, then sync again at that commit."
    echo "# CI runs scripts/sync-shared.sh --check, which fails on a file that differs, is missing or is extra."
    echo "source anvil-books"
    echo "commit $COMMIT"
    echo "files ${#synced[@]}"
    hash_files "${synced[@]}" | sed -E 's/^([0-9a-f]{64}) /\1  /'
} > "$ROOT/$LOCK_REL.tmp" || die "cannot write $LOCK_REL."
mv "$ROOT/$LOCK_REL.tmp" "$ROOT/$LOCK_REL" || die "cannot write $LOCK_REL."

echo "Copied ${#synced[@]} files of packages/core, packages/platform and packages/ui from Anvil Books at ${COMMIT:0:7}, and wrote $LOCK_REL."
run_check
exit $?
