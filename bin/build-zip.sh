#!/usr/bin/env bash
#
# Builds the release zip: <target>/iyzico-woocommerce-<version>.zip with a
# single top-level iyzico-woocommerce/ folder, honoring .distignore.
#
# Usage: bin/build-zip.sh [target-dir]   (default: <plugin root>/dist)
#
# Works from a private temp dir and only ever removes that dir; an existing zip
# in the target dir is never overwritten.

set -euo pipefail

SLUG='iyzico-woocommerce'
MAIN_FILE_NAME='woocommerce-gateway-iyzico.php'

die() {
    echo "build-zip: error: $*" >&2
    exit 1
}

warn() {
    echo "build-zip: warning: $*" >&2
}

case "${1:-}" in
    -h|--help)
        sed -n '2,9p' "$0" | sed 's/^# \{0,1\}//'
        exit 0
        ;;
esac

for tool in rsync zip unzip; do
    command -v "$tool" >/dev/null 2>&1 || die "'$tool' is required"
done

ROOT="$(cd "$(dirname "$0")/.." && pwd -P)"
MAIN_FILE="$ROOT/$MAIN_FILE_NAME"
DISTIGNORE="$ROOT/.distignore"

[ -f "$MAIN_FILE" ] || die "plugin main file not found: $MAIN_FILE"
# Without the ignore list samples/ and dev files would ship again (M6).
[ -f "$DISTIGNORE" ] || die ".distignore not found: $DISTIGNORE"

VERSION="$(grep -m 1 -E '^[[:space:]*]*Version:' "$MAIN_FILE" \
    | sed -E 's/^[[:space:]*]*Version:[[:space:]]*//; s/[[:space:]]+$//' || true)"
[ -n "$VERSION" ] || die "no 'Version:' header in $MAIN_FILE_NAME"
case "$VERSION" in
    [0-9]*) ;;
    *) die "unexpected version '$VERSION'" ;;
esac
case "$VERSION" in
    *[!0-9A-Za-z.+-]*) die "unexpected version '$VERSION'" ;;
esac

# Release metadata drift is reported, not fixed: the header is the source of truth.
CONST_VERSION="$(sed -n "s/^const IYZICO_PLUGIN_VERSION = '\([^']*\)';.*/\1/p" "$MAIN_FILE" | head -n 1)"
if [ -n "$CONST_VERSION" ] && [ "$CONST_VERSION" != "$VERSION" ]; then
    warn "IYZICO_PLUGIN_VERSION ($CONST_VERSION) differs from header Version ($VERSION)"
fi
if [ -f "$ROOT/readme.txt" ]; then
    STABLE_TAG="$(sed -n 's/^Stable tag:[[:space:]]*\([^[:space:]]*\).*/\1/p' "$ROOT/readme.txt" | head -n 1)"
    if [ -n "$STABLE_TAG" ] && [ "$STABLE_TAG" != "$VERSION" ]; then
        warn "readme.txt Stable tag ($STABLE_TAG) differs from header Version ($VERSION)"
    fi
fi
# A stale catalog ships new strings untranslated (L16), so it stops the build: the .pot must
# be for this version, every .po merged from it and every .mo compiled from its .po.
I18N_DIR="$ROOT/i18n/languages"
POT_FILE="$I18N_DIR/$SLUG.pot"
po_header() {
    sed -n "s/^\"$1: \(.*\)\\\\n\"\$/\1/p" "$2" | head -n 1
}
if [ -f "$POT_FILE" ]; then
    POT_VERSION="$(sed -n 's/^"Project-Id-Version:.* \([^ ]*\)\\n"$/\1/p' "$POT_FILE" | head -n 1)"
    [ "$POT_VERSION" = "$VERSION" ] \
        || die "i18n/languages/$SLUG.pot is for version ${POT_VERSION:-unknown}, not $VERSION; regenerate the .pot and update the .po/.mo files"
    POT_DATE="$(po_header POT-Creation-Date "$POT_FILE")"
    if command -v msgfmt >/dev/null 2>&1 && command -v msgunfmt >/dev/null 2>&1; then
        CHECK_MO=1
    else
        CHECK_MO=0
        warn "msgfmt/msgunfmt not found, not checking that the .mo files match their .po files"
    fi
    for PO_FILE in "$I18N_DIR/$SLUG"-*.po; do
        [ -f "$PO_FILE" ] || continue
        PO_NAME="${PO_FILE##*/}"
        MO_NAME="${PO_NAME%.po}.mo"
        # msgmerge copies the .pot's POT-Creation-Date into the .po header.
        [ "$(po_header POT-Creation-Date "$PO_FILE")" = "$POT_DATE" ] \
            || die "i18n/languages/$PO_NAME was not merged from the current $SLUG.pot; merge it and rebuild $MO_NAME"
        [ -f "$I18N_DIR/$MO_NAME" ] || die "i18n/languages/$MO_NAME is missing"
        if [ "$CHECK_MO" = 1 ]; then
            # Headers are skipped: compilers differ there, not in the translations.
            MO_FROM_PO="$(msgfmt -o - "$PO_FILE" | msgunfmt --no-wrap | sed '1,/^$/d')" \
                || die "msgfmt failed on i18n/languages/$PO_NAME"
            MO_SHIPPED="$(msgunfmt --no-wrap "$I18N_DIR/$MO_NAME" | sed '1,/^$/d')" \
                || die "i18n/languages/$MO_NAME is not a valid .mo file"
            [ "$MO_FROM_PO" = "$MO_SHIPPED" ] \
                || die "i18n/languages/$MO_NAME does not match $PO_NAME; rebuild it with msgfmt"
        fi
    done
fi

TARGET="${1:-$ROOT/dist}"
mkdir -p -- "$TARGET"
TARGET_ABS="$(cd "$TARGET" && pwd -P)"
ZIP_NAME="$SLUG-$VERSION.zip"
OUT="$TARGET_ABS/$ZIP_NAME"

[ -e "$OUT" ] && die "$OUT already exists; remove it or pick another target dir"

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/$SLUG-build.XXXXXX")"
cleanup() {
    if [ -n "${TMP_DIR:-}" ] && [ -d "$TMP_DIR" ]; then
        rm -rf -- "$TMP_DIR"
    fi
}
trap cleanup EXIT
trap 'exit 130' INT TERM

STAGE="$TMP_DIR/stage/$SLUG"
mkdir -p -- "$STAGE"

# A target dir inside the plugin tree must not be copied into the zip.
EXTRA_EXCLUDE=''
case "$TARGET_ABS/" in
    "$ROOT/"?*) EXTRA_EXCLUDE="/${TARGET_ABS#"$ROOT/"}/" ;;
esac

if [ -n "$EXTRA_EXCLUDE" ]; then
    rsync -a --exclude-from="$DISTIGNORE" --exclude="$EXTRA_EXCLUDE" "$ROOT/" "$STAGE/"
else
    rsync -a --exclude-from="$DISTIGNORE" "$ROOT/" "$STAGE/"
fi

find "$STAGE" -type d -exec chmod 755 {} +
find "$STAGE" -type f -exec chmod 644 {} +

for required in "$MAIN_FILE_NAME" vendor/autoload.php vendor/composer/autoload_real.php \
    vendor/iyzico/iyzipay-php/src/Iyzipay includes/Core/Plugin.php; do
    [ -e "$STAGE/$required" ] || die "required path missing from build: $required"
done

LEAKED="$(cd "$STAGE" && find . \( -name samples -o -name .github -o -name .git -o -name .DS_Store \
    -o -name tests -o -name '*.zip' \) -print)"
[ -z "$LEAKED" ] || die "excluded paths leaked into build:
$LEAKED"
# WordPress.org asks for composer.json whenever vendor/ ships (Plugin Check: missing_composer_json_file).
[ -e "$STAGE/composer.json" ] || die "composer.json missing from build"

# The header checks above miss a string added to the code but not to the catalogs, which ships
# untranslated (L16): every msgid in the shipped code must be in the .pot and in every .po,
# where fuzzy and obsolete entries do not count as they never reach the .mo.
if [ -f "$POT_FILE" ]; then
    FRESH_POT="$TMP_DIR/fresh.pot"
    if ! command -v msgcomm >/dev/null 2>&1 || ! command -v msgattrib >/dev/null 2>&1; then
        warn "msgcomm/msgattrib not found, not checking that the catalogs cover every string in the code"
    elif command -v wp >/dev/null 2>&1; then
        EXTRACT_OUT="$(cd "$TMP_DIR" && wp i18n make-pot "$STAGE" "$FRESH_POT" --domain="$SLUG" --skip-audit 2>&1)" \
            || die "wp i18n make-pot failed:
$EXTRACT_OUT"
    elif command -v xgettext >/dev/null 2>&1; then
        # Plugin PHP only, without the plugin header strings; xgettext cannot filter by text domain.
        (cd "$STAGE" && find . -path ./vendor -prune -o -name '*.php' -print | LC_ALL=C sort \
            | xgettext --files-from=- --language=PHP --from-code=UTF-8 --force-po -o "$FRESH_POT" \
                -k -k__ -k_e -k_x:1,2c -k_ex:1,2c -k_n:1,2 -k_nx:1,2,4c -k_n_noop:1,2 -k_nx_noop:1,2,3c \
                -kesc_html__ -kesc_html_e -kesc_html_x:1,2c -kesc_attr__ -kesc_attr_e -kesc_attr_x:1,2c) \
            || die "xgettext failed"
    else
        warn "neither wp (WP-CLI) nor xgettext found, not checking that the catalogs cover every string in the code"
    fi
    if [ -f "$FRESH_POT" ]; then
        for CATALOG in "$POT_FILE" "$I18N_DIR/$SLUG"-*.po; do
            [ -f "$CATALOG" ] || continue
            # Messages only in the fresh .pot: those unique to either file that the fresh .pot has.
            MISSING="$(msgattrib --force-po --no-obsolete --no-fuzzy "$CATALOG" \
                | msgcomm --force-po --less-than=2 "$FRESH_POT" - \
                | msgcomm --more-than=1 --omit-header --no-location --no-wrap - "$FRESH_POT" \
                | sed -e '/^#/d' -e '/^msgstr/d' -e '/^$/d')" \
                || die "could not compare i18n/languages/${CATALOG##*/} with the strings in the code"
            [ -z "$MISSING" ] \
                || die "i18n/languages/${CATALOG##*/} lacks strings used in the code; regenerate the .pot, merge it into the .po files, translate them and rebuild the .mo files:
$MISSING"
        done
    fi
fi

# .distignore is a denylist, so stray working-tree files would ship silently.
if command -v git >/dev/null 2>&1 && git -C "$ROOT" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    UNTRACKED="$(comm -23 \
        <(cd "$STAGE" && find . -type f | sed 's|^\./||' | LC_ALL=C sort) \
        <(git -C "$ROOT" -c core.quotepath=off ls-files | LC_ALL=C sort))"
    if [ -n "$UNTRACKED" ]; then
        warn "shipping files that git does not track:
$UNTRACKED"
    fi
fi

if command -v php >/dev/null 2>&1; then
    # Plugin code only; the SDK is linted upstream.
    LINT_OUT="$(cd "$STAGE" && find . -path ./vendor -prune -o -name '*.php' -print0 \
        | xargs -0 -n 1 php -l 2>&1)" \
        || die "php -l failed:
$(printf '%s\n' "$LINT_OUT" | grep -v '^No syntax errors detected' || true)"
else
    warn "php not found, skipping lint"
fi

(cd "$TMP_DIR/stage" && zip -r -q -X "$TMP_DIR/$ZIP_NAME" "$SLUG")
unzip -tq "$TMP_DIR/$ZIP_NAME" >/dev/null || die "zip integrity check failed"

[ -e "$OUT" ] && die "$OUT appeared during the build; not overwriting"
mv -n "$TMP_DIR/$ZIP_NAME" "$OUT"
[ ! -e "$TMP_DIR/$ZIP_NAME" ] || die "$OUT appeared during the build; not overwriting"

FILE_COUNT="$(unzip -Z1 "$OUT" | grep -vc '/$' || true)"
echo "Built $OUT"
echo "  version: $VERSION"
echo "  files:   $FILE_COUNT"
if command -v shasum >/dev/null 2>&1; then
    echo "  sha256:  $(shasum -a 256 "$OUT" | cut -d ' ' -f 1)"
elif command -v sha256sum >/dev/null 2>&1; then
    echo "  sha256:  $(sha256sum "$OUT" | cut -d ' ' -f 1)"
fi
