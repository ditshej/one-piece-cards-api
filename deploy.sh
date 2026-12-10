#!/bin/sh
set -eu

# Runs on the Mac. Deploys the newest release tag (v*), or the tag given as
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

git fetch --quiet --tags origin

TAG="${1:-$(git tag --list 'v*' --sort=-v:refname | head -n 1)}"
if [ -z "$TAG" ]; then
    echo "Deploy aborted: no release tag (v*) found. Make a release first, e.g. v0.1.0." >&2
    exit 1
fi
case "$TAG" in
    v*) ;;
    *)
        echo "Deploy aborted: '$TAG' is not a release tag (v*)." >&2
        exit 1
        ;;
esac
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
    "cd '$DEPLOY_PATH' && DEPLOY_PHP='${DEPLOY_PHP:-}' sh ./_deploy.sh '$TAG'"
