#!/usr/bin/env bash
# Builds dist/spoko-headless-rest-api.zip (GitHub build) and dist/wporg/spoko-headless-rest-api.zip
# (WordPress.org build) from the committed HEAD.
# With --publish (on main, in sync with origin) it also creates the GitHub release v<version>
# with the GitHub build; sites pick it up through updater.php.
#
#   bin/release.sh            # build only
#   bin/release.sh --publish  # build and release
set -euo pipefail
cd "$(dirname "$0")/.."

slug=spoko-headless-rest-api

version=$(sed -n 's/^ \* Version: *//p' "$slug.php" | tr -d '\r')
const=$(sed -n "s/^[[:space:]]*public const VERSION = '\(.*\)';.*/\1/p" src/Core/Plugin.php | tr -d '\r')
if [ -z "$version" ] || [ "$version" != "$const" ]; then
	echo "Version header '$version' and Plugin::VERSION '$const' differ." >&2
	exit 1
fi
if [ -n "$(git status --porcelain 2>/dev/null)" ]; then
	echo "Uncommitted changes; the zip is built from HEAD." >&2
	exit 1
fi

stable=$(sed -n 's/^Stable tag: *//p' readme.txt | tr -d '\r')
if [ "$stable" != "$version" ]; then
	echo "readme.txt Stable tag '$stable' differs from version '$version'." >&2
	exit 1
fi

# What ships. Everything else (CLAUDE.md, .claude/, docs/, composer.json, phpcs.xml.dist, art/,
# tests/, bin/) stays in the repository.
files=("$slug.php" uninstall.php src readme.txt LICENSE)

mkdir -p dist/wporg
rm -f "dist/$slug.zip" "dist/wporg/$slug.zip"
# GitHub build: updates itself from GitHub releases (updater.php).
git archive --format=zip --prefix="$slug/" -o "dist/$slug.zip" HEAD "${files[@]}" updater.php README.md
# WordPress.org build: no updater (the directory forbids self-updates), readme.txt as the page.
# Its main file goes in without the block that loads updater.php.
main="dist/wporg/$slug.php"
git show "HEAD:$slug.php" | awk '
	/^\/\/ GitHub build only: begin/ { skip = 1 }
	!skip { print }
	/^\/\/ GitHub build only: end/ { skip = 0 }
' > "$main"
if grep -qi 'updater' "$main" || ! grep -q "^add_action('init'" "$main"; then
	echo "Could not take the updater block out of $slug.php for the WordPress.org build." >&2
	rm -f "$main"
	exit 1
fi
wporg=()
for file in "${files[@]}"; do
	[ "$file" = "$slug.php" ] || wporg+=("$file")
done
git archive --format=zip --prefix="$slug/" --add-file="$main" -o "dist/wporg/$slug.zip" HEAD "${wporg[@]}"
rm -f "$main"
# The listing first: a missing unzip then stops the script (set -e) instead of passing the check.
listing=$(unzip -Z1 "dist/wporg/$slug.zip")
if [ "$(grep -c "^$slug/$slug\.php\$" <<<"$listing")" != 1 ]; then
	echo "The WordPress.org build must hold exactly one $slug.php." >&2
	rm -f "dist/wporg/$slug.zip"
	exit 1
fi
if grep -q '/updater\.php$' <<<"$listing"; then
	echo "The WordPress.org build contains updater.php; WordPress.org rejects self-updating plugins." >&2
	rm -f "dist/wporg/$slug.zip"
	exit 1
fi
echo "Built dist/$slug.zip and dist/wporg/$slug.zip: $version at $(git rev-parse --short HEAD)"

[ "${1:-}" = "--publish" ] || exit 0

if [ "$(git rev-parse --abbrev-ref HEAD)" != "main" ]; then
	echo "Publish from main." >&2
	exit 1
fi
git fetch -q origin main
if [ "$(git rev-parse HEAD)" != "$(git rev-parse origin/main)" ]; then
	echo "Local main differs from origin/main." >&2
	exit 1
fi
if gh release view "v$version" >/dev/null 2>&1; then
	echo "Release v$version already exists. Bump the version first." >&2
	exit 1
fi

# Release notes: this version's entry from the readme.txt changelog (up to the next version or section).
notes=$(awk -v v="= $version =" '
	{ sub(/\r$/, "") }
	$0 == v { on = 1; next }
	on && /^=/ { exit }
	on { print }
' readme.txt)
gh release create "v$version" "dist/$slug.zip" \
	--target "$(git rev-parse HEAD)" --title "$version" --notes "${notes:-Spoko Headless REST API $version}"
