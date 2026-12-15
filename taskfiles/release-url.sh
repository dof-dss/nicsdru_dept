#!/bin/sh
# Prints the release page URL for a Composer package version, falling back to
# FALLBACK_URL when no release page can be found.
#
# Usage: release-url.sh PACKAGE VERSION FALLBACK_URL

PACKAGE=$1
VERSION=$2
FALLBACK=$3

exists() {
  [ "$(curl -s -o /dev/null -w '%{http_code}' -I -L --max-time 10 "$1")" = 200 ]
}

case "$PACKAGE" in
  drupal/*)
    PROJECT=${PACKAGE#drupal/}
    # Core's sub-packages (core-recommended, core-dev...) release as 'drupal'.
    case "$PROJECT" in core | core-*) PROJECT=drupal ;; esac
    BASE="https://www.drupal.org/project/$PROJECT/releases"

    # Modern releases use the Composer version as is (e.g. 2.0.6).
    if exists "$BASE/$VERSION"; then
      echo "$BASE/$VERSION"
      exit 0
    fi

    # Legacy releases map 1.9.0 to 8.x-1.9 and 1.0.0-beta3 to 8.x-1.0-beta3.
    LEGACY=$(echo "$VERSION" | sed -nE 's/^([0-9]+)\.([0-9]+)\.0(-.*)?$/8.x-\1.\2\3/p')
    if [ -n "$LEGACY" ] && exists "$BASE/$LEGACY"; then
      echo "$BASE/$LEGACY"
      exit 0
    fi
    ;;
esac

echo "$FALLBACK"
