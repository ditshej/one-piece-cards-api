#!/bin/sh
set -eu

# Runs on the Mac. Deploys the newest release tag (vX.Y.Z) on origin, or the tag given as
# argument: ./deploy.sh v1.2.0. The server fetches the repository itself;
# this script builds the assets and triggers _deploy.sh over SSH.

cd "$(dirname "$0")"

if [ ! -f .env.deploy ]; then
    echo "Error: .env.deploy not found. Copy .env.deploy.example and fill in the server values." >&2
    exit 1
fi

set -a
. ./.env.deploy
set +a

: "${DEPLOY_PHP:?set DEPLOY_PHP in .env.deploy}"

# A release tag is exactly vX.Y.Z (digits only), so no other characters
# reach git or the SSH command.
is_release_tag() {
    case "$1" in
        v*.*.*) ;;
        *) return 1 ;;
    esac
    set -- "${1#v}"
    major=${1%%.*}
    rest=${1#*.}
    minor=${rest%%.*}
    patch=${rest#*.}
    for part in "$major" "$minor" "$patch"; do
        case "$part" in
            '' | *[!0-9]*) return 1 ;;
        esac
    done
}

git fetch --quiet --tags origin

if [ $# -gt 0 ]; then
    TAG=$1
else
    # Newest vX.Y.Z tag on origin, in version order (not local tags).
    TAG=$(git ls-remote --tags --refs origin 'refs/tags/v*' \
        | sed 's|^.*refs/tags/||' \
        | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' \
        | sort -t . -k 1.2,1n -k 2,2n -k 3,3n \
        | tail -n 1) || true
    if [ -z "$TAG" ]; then
        echo "Deploy aborted: no release tag (vX.Y.Z) found on origin. Make a release first, e.g. v0.1.0." >&2
        exit 1
    fi
fi
if ! is_release_tag "$TAG"; then
    echo "Deploy aborted: '$TAG' is not a release tag (vX.Y.Z)." >&2
    exit 1
fi
if ! git ls-remote --exit-code --tags origin "refs/tags/$TAG" >/dev/null; then
    echo "Deploy aborted: tag '$TAG' not found on origin." >&2
    exit 1
fi

build_dir=$(mktemp -d)
trap 'rm -rf "$build_dir"' EXIT

echo "Building frontend assets from $TAG..."
git archive "refs/tags/$TAG" | tar -x -C "$build_dir"
(cd "$build_dir" && npm ci --silent && npm run build)

echo "Uploading build assets..."
rsync -az --delete -e "ssh -p $DEPLOY_PORT" \
    "$build_dir/public/build/" \
    "$DEPLOY_USER@$DEPLOY_HOST:$DEPLOY_PATH/public/build/"

echo "Deploying $TAG..."
ssh -p "$DEPLOY_PORT" "$DEPLOY_USER@$DEPLOY_HOST" -t \
    "cd '$DEPLOY_PATH' && DEPLOY_PHP='$DEPLOY_PHP' sh ./_deploy.sh '$TAG'"
