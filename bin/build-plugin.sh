#!/usr/bin/env bash
#
# Assemble the distributable plugin package.
#
# Usage: bin/build-plugin.sh <output dir>
#
# Copies the allowlisted plugin files into <output dir>/bulk-plugin-installer/.
# The folder name is the plugin slug; release.yml and plugin-check.yml both use
# this script so the checked package and the released ZIP cannot drift apart.
# Run `composer install --no-dev` first so vendor/ holds production dependencies.

set -euo pipefail

if [ "$#" -ne 1 ]; then
  echo "Usage: $0 <output dir>" >&2
  exit 1
fi

PLUGIN_DIR="bulk-plugin-installer"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
mkdir -p "$1"
BUILD_DIR="$(cd "$1" && pwd)/${PLUGIN_DIR}"

# Never clear a folder that is, or contains, the repository itself.
REAL_ROOT="$(cd "${ROOT}" && pwd -P)"
REAL_OUT="$(cd "$1" && pwd -P)"
case "${REAL_ROOT}/" in
  "${REAL_OUT}/"* )
    echo "Refusing to build into ${REAL_OUT}: it contains the repository." >&2
    exit 1
    ;;
esac
case "${REAL_OUT}/${PLUGIN_DIR}/" in
  "${REAL_ROOT}/" )
    echo "Refusing to build into the repository root." >&2
    exit 1
    ;;
esac

rm -rf "${BUILD_DIR}"
mkdir -p "${BUILD_DIR}"

cd "${ROOT}"

# Allowlist: only copy files required for the plugin to run.
cp bulk-plugin-installer.php "${BUILD_DIR}/"
cp uninstall.php "${BUILD_DIR}/"
cp readme.txt "${BUILD_DIR}/"
cp LICENSE "${BUILD_DIR}/"

cp -r includes/ "${BUILD_DIR}/includes/"
cp -r assets/ "${BUILD_DIR}/assets/"
cp -r languages/ "${BUILD_DIR}/languages/"

# Vendor (production only, installed with --no-dev).
if [ -d vendor ]; then
  cp -r vendor/ "${BUILD_DIR}/vendor/"
fi

# Remove any stray .gitkeep files.
find "${BUILD_DIR}" -name '.gitkeep' -delete

echo "Built ${BUILD_DIR}"
