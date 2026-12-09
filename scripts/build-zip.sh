#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
PKG_HANDLE="paymos_payments"
RAW_OUT="${1:-${ROOT_DIR}/${PKG_HANDLE}.zip}"

# Canonicalize output path BEFORE changing working directory into TMP_DIR
case "${RAW_OUT}" in
    /*|[A-Za-z]:/*|[A-Za-z]:\\*)
        OUT_ZIP="${RAW_OUT}"
        ;;
    *)
        OUT_ZIP="$(pwd)/${RAW_OUT}"
        ;;
esac

OUT_DIR="$(dirname "${OUT_ZIP}")"
OUT_BASE="$(basename "${OUT_ZIP}")"
mkdir -p "${OUT_DIR}"
OUT_ZIP="$(cd "${OUT_DIR}" && pwd)/${OUT_BASE}"

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "${TMP_DIR}"' EXIT

STAGE_DIR="${TMP_DIR}/${PKG_HANDLE}"
mkdir -p "${STAGE_DIR}"

cp "${ROOT_DIR}/controller.php" "${STAGE_DIR}/"
cp "${ROOT_DIR}/icon.png" "${STAGE_DIR}/"
cp "${ROOT_DIR}/LICENSE.TXT" "${STAGE_DIR}/"
cp "${ROOT_DIR}/README.md" "${STAGE_DIR}/"
cp "${ROOT_DIR}/CHANGELOG.md" "${STAGE_DIR}/"

cp -R "${ROOT_DIR}/src" "${STAGE_DIR}/src"
cp -R "${ROOT_DIR}/blocks" "${STAGE_DIR}/blocks"
cp -R "${ROOT_DIR}/controllers" "${STAGE_DIR}/controllers"
cp -R "${ROOT_DIR}/single_pages" "${STAGE_DIR}/single_pages"

if [ -d "${ROOT_DIR}/docs" ]; then
    cp -R "${ROOT_DIR}/docs" "${STAGE_DIR}/docs"
fi

rm -f "${OUT_ZIP}"

if command -v zip >/dev/null 2>&1; then
    (cd "${TMP_DIR}" && zip -r -q "${OUT_ZIP}" "${PKG_HANDLE}")
elif command -v python3 >/dev/null 2>&1; then
    python3 - "${TMP_DIR}" "${PKG_HANDLE}" "${OUT_ZIP}" <<'PY'
import pathlib, sys, zipfile
tmp = pathlib.Path(sys.argv[1])
pkg = sys.argv[2]
out = pathlib.Path(sys.argv[3])
with zipfile.ZipFile(out, 'w', compression=zipfile.ZIP_DEFLATED) as zf:
    for p in sorted((tmp / pkg).rglob('*')):
        if p.is_file():
            zf.write(p, p.relative_to(tmp).as_posix())
PY
else
    echo "Error: zip or python3 is required to build ${PKG_HANDLE}.zip" >&2
    exit 1
fi

echo "Built Concrete CMS package archive: ${OUT_ZIP}"
