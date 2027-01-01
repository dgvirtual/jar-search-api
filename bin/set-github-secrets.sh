#!/usr/bin/env bash
#
# Fills in the GitHub Actions deployment secrets of this repository.
#
# Run it locally, once, on a machine where the GitHub CLI is authenticated
# (`gh auth login`) and from which the deploy key can be read over ssh
# (`ssh lapas ...`, see the `lapas` entry of ~/.ssh/config):
#
#   ./bin/set-github-secrets.sh
#
# The script is idempotent: run it again after rotating the key.
#
# Secrets written (the names match the parking project, so the values can be
# copied between the two repositories):
#
#   HOST             lapas.info
#   USERNAME         dg
#   PORT             22
#   SSH_PRIVATE_KEY  ~dg/.ssh/jar_deploy_ed25519 on the server

set -euo pipefail

REPO="${REPO:-dgvirtual/jar-search-api}"
DEPLOY_HOST="${DEPLOY_HOST:-lapas.info}"
DEPLOY_USER="${DEPLOY_USER:-dg}"
DEPLOY_PORT="${DEPLOY_PORT:-22}"
SSH_TARGET="${SSH_TARGET:-lapas}"
DEPLOY_KEY_NAME="${DEPLOY_KEY_NAME:-jar_deploy_ed25519}"

die() {
    echo "Error: $*" >&2
    exit 1
}

command -v gh >/dev/null 2>&1 || die "The GitHub CLI is not installed (https://cli.github.com)."
gh auth status >/dev/null 2>&1 || die "The GitHub CLI is not authenticated. Run: gh auth login"

echo "Reading ~$DEPLOY_USER/.ssh/$DEPLOY_KEY_NAME from $SSH_TARGET ..."
key="$(ssh -o BatchMode=yes "$SSH_TARGET" "cat ~/.ssh/$DEPLOY_KEY_NAME")" \
    || die "Could not read the private key. Is the deploy key installed on $SSH_TARGET?"

case "$key" in
    *"PRIVATE KEY"*) ;;
    *) die "The value read from $SSH_TARGET is not a private key." ;;
esac

echo "Setting the secrets of $REPO ..."
gh secret set HOST --repo "$REPO" --body "$DEPLOY_HOST"
gh secret set USERNAME --repo "$REPO" --body "$DEPLOY_USER"
gh secret set PORT --repo "$REPO" --body "$DEPLOY_PORT"
printf '%s\n' "$key" | gh secret set SSH_PRIVATE_KEY --repo "$REPO"

echo
gh secret list --repo "$REPO"
