#!/usr/bin/env bash
# Puts `erp` on your PATH. Does not touch any credentials — run `erp login`
# afterwards, which stores the token in ~/.config/erp/config.json, 0600.
set -euo pipefail

DEST="${1:-$HOME/.local/bin}"
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/bin/erp"

command -v python3 >/dev/null || { echo "python3 is required." >&2; exit 1; }

mkdir -p "$DEST"
install -m 0755 "$SRC" "$DEST/erp"
echo "Installed $DEST/erp"

case ":$PATH:" in
    *":$DEST:"*) ;;
    *) echo; echo "Add it to your PATH:"; echo "  echo 'export PATH=\"$DEST:\$PATH\"' >> ~/.zshrc && exec zsh" ;;
esac

echo
echo "Next:  erp login"
