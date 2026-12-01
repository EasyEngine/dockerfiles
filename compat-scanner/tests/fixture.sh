#!/usr/bin/env bash
# Builds the fixture trees for run.sh. Sourced, not run.

# Writes a PHP file: php_file <path> [body]
php_file() {
	mkdir -p "$(dirname "$1")"
	printf '<?php\n%s\n' "${2:-}" > "$1"
}

# wp_fixture <app-dir> <errors:0|1> <unreadable:0|1>
# Lays out <app>/htdocs/current -> releases/1 (the public dir) with the WordPress cases of the EE tests.
wp_fixture() {
	local app=$1 errors=$2 unreadable=$3
	local rel="$app/htdocs/releases/1"
	local wc="$rel/wp-content"
	local bad=''
	[ "$errors" = 1 ] && bad='each( $a );'

	mkdir -p "$wc"
	ln -s /var/www/htdocs/releases/1 "$app/htdocs/current"

	# Core: never scanned. Code outside the public dir is.
	php_file "$rel/wp-includes/core.php" 'each( $a );'
	php_file "$rel/wp-settings.php" 'each( $a );'

	# wp-config.php above the release, loaded through releases/wp-config.php: scanned as its own component.
	php_file "$app/htdocs/wp-config.php" "define( 'DB_NAME', 'wp' );
$bad"
	ln -s ../wp-config.php "$app/htdocs/releases/wp-config.php"
	php_file "$app/htdocs/wp-content/plugins/outside/outside.php" "$bad"

	# Plugin with a header and two removed functions.
	php_file "$wc/plugins/legacy/legacy.php" "/**
 * Plugin Name: Legacy Plugin
 * Version: 1.2.3
 */
$( [ "$errors" = 1 ] && printf '%s\n%s' '$f = create_function( "", "return 1;" );' 'each( $a );' )"
	php_file "$wc/plugins/legacy/inc/more.php" 'function legacy_more() { return 1; }'

	# WordPress' header-less stub in plugins/ belongs to `other`.
	php_file "$wc/plugins/index.php" '// Silence is golden.'

	# Single-file plugin.
	php_file "$wc/plugins/hello.php" "/*
Plugin Name: Hello Single
Version: 0.9
*/
$( [ "$errors" = 1 ] && printf '%s' 'ereg( "a", "b" );' )"

	# Warnings only: deprecated in 8.x, still works in 8.4.
	php_file "$wc/plugins/warnonly/warnonly.php" '/**
 * Plugin Name: Warn Only
 * Version: 3.0
 */
$x = utf8_encode( "a" );
$y = utf8_decode( "b" );'

	# Clean plugin, with node_modules and .git (skipped at any depth): only their code files are checked.
	php_file "$wc/plugins/clean/clean.php" '/**
 * Plugin Name: Clean Plugin
 */
function clean_plugin() { return 1; }'
	if [ "$errors" = 1 ]; then
		php_file "$wc/plugins/clean/node_modules/pkg/x.php" 'each( $a );'
		php_file "$wc/plugins/clean/.git/hooks/y.php" 'each( $a );'
	else
		mkdir -p "$wc/plugins/clean/node_modules/pkg" "$wc/plugins/clean/.git/hooks"
		printf 'module.exports = 1;\n' > "$wc/plugins/clean/node_modules/pkg/index.js"
		printf '#!/bin/sh\n' > "$wc/plugins/clean/.git/hooks/pre-commit.sample"
	fi

	# A plugin's own cache/, languages/ and plugins/ dirs are real code.
	php_file "$wc/plugins/cachey/cachey.php" '/* Plugin Name: Cachey */'
	php_file "$wc/plugins/cachey/cache/c.php" "$bad"
	php_file "$wc/plugins/cachey/plugins/p.php" "$bad"
	php_file "$wc/plugins/cachey/languages/l.php" 'return [];'

	# Bundled vendor/ library is kept.
	php_file "$wc/plugins/bundled/bundled.php" '/* Plugin Name: Bundled */'
	php_file "$wc/plugins/bundled/vendor/acme/lib/Old.php" "$( [ "$errors" = 1 ] && printf '%s' '$m = get_magic_quotes_runtime();' )"

	# Symlink loop: a link back to the plugin's own dir.
	php_file "$wc/plugins/loop/loop.php" '/* Plugin Name: Loop */'
	ln -s /var/www/htdocs/current/wp-content/plugins/loop "$wc/plugins/loop/self"

	# A syntax error: the lint's finding.
	[ "$errors" = 1 ] && php_file "$wc/plugins/broken/broken.php" "/* Plugin Name: Broken */
function broken( \$a, {
each( \$a );"

	# PHPCS annotations are ignored: none of these hides the error.
	php_file "$wc/plugins/annotated/annotated.php" "/* Plugin Name: Annotated */
// phpcs:ignore PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecatedRemoved
$bad"
	php_file "$wc/plugins/annotated/whole.php" "// phpcs:ignoreFile
$bad"
	printf '<?php\n/**\n * File doc.\n *\n */\n// phpcs:ignoreFile\n%s\n' "$bad" > "$wc/plugins/annotated/late.php"
	php_file "$wc/plugins/annotated/disable.php" "// phpcs:disable
$bad"
	php_file "$wc/plugins/annotated/inline.php" "$bad // phpcs:ignore"

	# Hard links: one file, counted once.
	php_file "$wc/plugins/hardlink/h1.php" "/* Plugin Name: Hardlink */
$bad"
	ln "$wc/plugins/hardlink/h1.php" "$wc/plugins/hardlink/h2.php"

	# A .php link to a file with another extension is code WordPress loads.
	php_file "$wc/plugins/incl/incl.php" '/* Plugin Name: Incl */'
	php_file "$wc/plugins/incl/real.inc" "$bad"
	ln -s real.inc "$wc/plugins/incl/link.php"

	# Files are recorded in name order, also when one goes through STDIN (newline in the name).
	php_file "$wc/plugins/order/a
b.php" "$bad"
	php_file "$wc/plugins/order/b.php" "$bad"
	php_file "$wc/plugins/order/c.php" "/* Plugin Name: Order */
$bad"

	# Control, bidi and C1 characters in a file name and a header become U+FFFD.
	php_file "$wc/plugins/ctl/ctl.php" "/* Plugin Name: Ctl$(printf '\xe2\x80\xae')evil$(printf '\xc2\x9b')2J$(printf '\x7f') */"
	php_file "$wc/plugins/ctl/x$(printf '\xe2\x80\xae')gpj$(printf '\x1b')[31m.php" "$bad"

	# File name with invalid UTF-8.
	php_file "$wc/plugins/utf/utf.php" '/* Plugin Name: Utf */'
	php_file "$wc/plugins/utf/bad$(printf '\xff\xfe')name.php" "$bad"

	# More than 1,000 findings in one component.
	if [ "$errors" = 1 ]; then
		php_file "$wc/plugins/many/many.php" "/* Plugin Name: Many */
$(for _ in $(seq 1 1100); do printf 'each( $a );\n'; done)"
	fi

	if [ "$unreadable" = 1 ]; then
		# Dangling-symlink plugin, and a plugin dir uid 33 can't list.
		ln -s /var/www/htdocs/nowhere/dangling "$wc/plugins/dangling"
		php_file "$wc/plugins/locked/locked.php" '/* Plugin Name: Locked */'
		chmod 0700 "$wc/plugins/locked"
	fi

	# Theme with a style.css header and a removed call, plus a loose themes/ file.
	mkdir -p "$wc/themes/demo"
	printf '/*\nTheme Name: Demo Theme\nVersion: 2.1\n*/\n' > "$wc/themes/demo/style.css"
	php_file "$wc/themes/demo/functions.php" "$( [ "$errors" = 1 ] && printf '%s' '$q = get_magic_quotes_gpc();' )"
	php_file "$wc/themes/index.php" '// Silence is golden.'

	# A FIFO as style.css must not hang the scan; the theme is named by its slug.
	mkdir -p "$wc/themes/fifo"
	mkfifo "$wc/themes/fifo/style.css"
	php_file "$wc/themes/fifo/index.php" '// Theme index.'

	# mu-plugins is one component.
	php_file "$wc/mu-plugins/loader.php" 'require __DIR__ . "/sub/x.php";'
	php_file "$wc/mu-plugins/sub/x.php" '$s = "${a}";'

	# Drop-in and an unknown directory: `other`.
	php_file "$wc/object-cache.php" 'function wp_cache_init() {}'
	php_file "$wc/lib/helper.php" "$( [ "$errors" = 1 ] && printf '%s' '$h = create_function( "", "" );' )"

	# Links elsewhere to a plugin, a theme root or a plugin file: the component keeps its files.
	ln -s plugins/legacy "$wc/alib"
	ln -s plugins/hello.php "$wc/advanced-cache.php"

	# Links to the WordPress directory or an ancestor: walked by their real path, no entry (links into core: corelink).
	ln -s /var/www "$wc/zlib"
	ln -s .. "$wc/core"

	# Top-level skips of the content root: only their code files are checked; with none they add nothing.
	if [ "$errors" = 1 ]; then
		php_file "$wc/uploads/evil.php" 'each( $a );'
		php_file "$wc/cache/c.php" 'each( $a );'
		php_file "$wc/upgrade/u.php" 'each( $a );'
		php_file "$wc/node_modules/n.php" 'each( $a );'
	else
		mkdir -p "$wc/uploads/2026/11" "$wc/cache/page" "$wc/upgrade" "$wc/node_modules/pkg"
		printf 'GIF89a\0\0' > "$wc/uploads/2026/11/a.gif"
		printf '<html></html>\n' > "$wc/cache/page/index.html"
		printf 'module.exports = 1;\n' > "$wc/node_modules/pkg/index.js"
	fi
	# languages/ is scanned: WordPress 6.5+ includes its .l10n.php files.
	php_file "$wc/languages/de_DE.l10n.php" "return [ 'messages' => [ 'a' => 'b' ] ];
$bad"

	# Branch layout: wp-content/main is a second content root; the top-level skips apply only to wp-content itself.
	php_file "$wc/main/plugins/branchy/branchy.php" "/**
 * Plugin Name: Branchy
 * Version: 0.1
 */
$bad"
	php_file "$wc/main/uploads/evil.php" "$bad"
	# Not skipped by name in a branch: a link that dangles or leaves the mount is unreadable.
	if [ "$errors" = 1 ]; then
		ln -s /mnt/shared/upgrade "$wc/main/upgrade"
		ln -s ../../../../../../elsewhere/cache "$wc/main/cache"
	fi
	php_file "$wc/main/lib2/x.php" 'function main_lib2() {}'
	ln -s ../themes "$wc/main/themes"

	chmod -R a+rX "$app"
	[ "$unreadable" = 1 ] && chmod 0700 "$wc/plugins/locked"
	return 0
}

# php_fixture <app-dir>: a plain PHP site; the root is htdocs, not the public dir.
php_fixture() {
	local app=$1 h="$1/htdocs"
	php_file "$h/index.php" 'require "app/boot.php";'
	php_file "$h/app/boot.php" 'each( $a );'
	php_file "$h/app/lib/util.php" '$x = utf8_encode( "a" );'
	php_file "$h/public/index.php" 'require "../app/boot.php";'
	php_file "$h/uploads/up.php" 'each( $a );'
	php_file "$h/cache/c.php" 'function c() {}'
	php_file "$h/vendor/acme/Old.php" '$h = create_function( "", "" );'
	php_file "$h/node_modules/x.php" 'each( $a );'
	php_file "$h/.git/y.php" 'each( $a );'
	mkdir -p "$h/assets/node_modules/pkg" && printf 'module.exports = 1;\n' > "$h/assets/node_modules/pkg/index.js"
	chmod -R a+rX "$app"
}

# oom_fixture <app-dir>: one file whose PHPCS run outgrows a small container.
oom_fixture() {
	local p="$1/htdocs/wp-content/plugins/big"
	mkdir -p "$p"
	{ printf '<?php\n/* Plugin Name: Big */\n'; for i in $(seq 1 3000); do printf '$a%d = array( %d, "x" );\n' "$i" "$i"; done; } > "$p/chunk"
	{ cat "$p/chunk"; for _ in $(seq 1 99); do tail -n +3 "$p/chunk"; done; } > "$p/big.php"
	rm "$p/chunk"
	chmod -R a+rX "$1"
}

# flood_fixture <app-dir>: 20,000 findings in one file.
flood_fixture() {
	local p="$1/htdocs/wp-content/plugins/flood"
	mkdir -p "$p"
	{ printf '<?php\n/* Plugin Name: Flood */\n'; for _ in $(seq 1 20000); do printf 'each( $a );\n'; done; } > "$p/flood.php"
	chmod -R a+rX "$1"
}

# wide_fixture <app-dir>: 20,000 empty PHP files in one plugin.
wide_fixture() {
	local p="$1/htdocs/wp-content/plugins/wide"
	local d
	for d in $(seq 1 20); do
		mkdir -p "$p/d$d"
		seq 1 1000 | sed "s|^|$p/d$d/file-with-a-longer-name-|; s|\$|.php|" | xargs touch
	done
	chmod -R a+rX "$1"
}

# wpcfg_fixture <app-dir> <dir|parent>: wp-config.php in the WordPress dir (htdocs) or only in its parent.
wpcfg_fixture() {
	local app=$1 where=$2
	php_file "$app/htdocs/wp-content/plugins/p/p.php" '/* Plugin Name: P */'
	php_file "$app/wp-config.php" 'each( $a );'
	[ "$where" = dir ] && php_file "$app/htdocs/wp-config.php" '$f = create_function( "", "" );'
	chmod -R a+rX "$app"
}

# php_release_fixture <app-dir> <real|link>: a php site with htdocs/current -> releases/2.
# With `link`, releases/ is itself a symlink, so the layout isn't recognised and every release is scanned.
php_release_fixture() {
	local app=$1 kind=$2 h="$1/htdocs"
	local store="$h/releases"
	[ "$kind" = link ] && store="$h/release-store"
	php_file "$h/index.php" '// front controller'
	php_file "$store/1/app.php" 'each( $a );'
	php_file "$store/1/public/index.php" 'require "../app.php";'
	php_file "$store/2/app.php" 'each( $a );'
	php_file "$store/2/public/index.php" 'require "../app.php";'
	php_file "$store/hook.php" '// deploy hook'
	php_file "$h/shared/lib.php" '$h = create_function( "", "" );'
	[ "$kind" = link ] && ln -s release-store "$h/releases"
	ln -s releases/2 "$h/current"
	chmod -R a+rX "$app"
}

# slow_php <path>: a clean file that keeps one PHPCS run busy for about two seconds.
slow_php() {
	mkdir -p "$(dirname "$1")"
	{ printf '<?php\n'; for i in $(seq 1 6000); do printf '$a%d = array( 1, 2, 3 ) + [ %d ];\n' "$i" "$i"; done; } > "$1"
}

# switch_fixture <app-dir>: a php site with htdocs/current -> releases/A; B fixes A's error and adds a new one.
switch_fixture() {
	local h="$1/htdocs"
	slow_php "$h/releases/A/public/a-slow.php"
	php_file "$h/releases/A/public/b.php" 'each( $a );'
	slow_php "$h/releases/B/public/a-slow.php"
	php_file "$h/releases/B/public/b.php" '$b = 1;'
	php_file "$h/releases/B/public/c.php" 'each( $a );'
	ln -s releases/A "$h/current"
	chmod -R a+rX "$1"
}

# changed_fixture <app-dir>: a plugin whose second file run.sh grows while the first one is scanned.
changed_fixture() {
	local p="$1/htdocs/wp-content/plugins/p"
	slow_php "$p/a-slow.php"
	php_file "$p/z.php" '$z = 1;'
	chmod -R a+rX "$1"
}

# locked_root_fixture <app-dir>: a wp site whose htdocs uid 33 can't search.
locked_root_fixture() {
	php_file "$1/htdocs/wp-content/plugins/p/p.php" 'each( $a );'
	chmod -R a+rX "$1"
	chmod 0700 "$1/htdocs"
}

# bigmsg_fixture <app-dir>: a finding whose message quotes more than 1 MiB of code.
bigmsg_fixture() {
	local p="$1/htdocs/wp-content/plugins/p"
	mkdir -p "$p"
	printf "<?php\nfunction f() {\n\tglobal \$\$x['%s'];\n}\n" "$(head -c 1100000 /dev/zero | tr '\0' a)" > "$p/big.php"
	chmod -R a+rX "$1"
}

# wpscope_fixture <app-dir>: WordPress at htdocs with code outside wp-content. Everything but core is scanned:
# links into the WordPress directory, custom endpoints, a second app, a content dir beside wp-content, a subdirectory install.
wpscope_fixture() {
	local h="$1/htdocs" wc="$1/htdocs/wp-content"
	# Core, here and in a subdirectory install: never scanned.
	php_file "$h/wp-settings.php" 'each( $a );'
	php_file "$h/wp-includes/version.php" 'each( $a );'
	php_file "$h/wp-admin/admin.php" 'each( $a );'
	php_file "$h/index.php" 'each( $a );'
	php_file "$h/xmlrpc.php" 'each( $a );'
	php_file "$h/wp/wp-settings.php" 'each( $a );'
	php_file "$h/wp/wp-includes/load.php" 'each( $a );'
	php_file "$h/wp/wp-load.php" 'each( $a );'
	php_file "$h/wp/wp-content/plugins/stock/stock.php" 'each( $a );'
	# Code that isn't core: a custom endpoint and a second app.
	php_file "$h/custom-api.php" 'each( $a );'
	php_file "$h/forum/index.php" 'each( $a );'
	# A plugin, a theme and an mu-plugin linked from elsewhere in the WordPress directory keep their component.
	php_file "$h/shared/plug-in/plug-in.php" "/* Plugin Name: Plug In */
each( \$a );"
	mkdir -p "$h/shared/theme-in"
	printf '/*\nTheme Name: Theme In\n*/\n' > "$h/shared/theme-in/style.css"
	php_file "$h/shared/theme-in/functions.php" 'each( $a );'
	php_file "$h/shared/mu-link.php" 'each( $a );'
	php_file "$h/shared/loose.php" 'each( $a );'
	php_file "$h/vendor/acme/plug-v/plug-v.php" "/* Plugin Name: Plug V */
each( \$a );"
	mkdir -p "$wc/plugins" "$wc/themes" "$wc/mu-plugins"
	ln -s ../../shared/plug-in "$wc/plugins/plug-in"
	ln -s ../../vendor/acme/plug-v "$wc/plugins/plug-v"
	ln -s ../../shared/theme-in "$wc/themes/theme-in"
	ln -s ../../shared/mu-link.php "$wc/mu-plugins/mu-link.php"
	# Links into the root's core are unreadable entries; into another install's core, its nested_wordpress entry.
	ln -s ../wp-includes "$wc/inc"
	ln -s ../wp/wp-load.php "$wc/load.php"
	ln -s ../wp-includes/version.php "$wc/core-version.php"
	ln -s ../../wp/wp-includes "$wc/mu-plugins/inc"
	# A version.php outside core is code.
	php_file "$h/forum/inc/version.php" 'each( $a );'
	# A content dir beside wp-content (moved WP_CONTENT_DIR): a branch root with its own top-level skips.
	php_file "$h/content/plugins/moved/moved.php" "/* Plugin Name: Moved */
each( \$a );"
	php_file "$h/content/uploads/up.php" 'each( $a );'
	php_file "$h/content/object-cache.php" 'each( $a );'
	chmod -R a+rX "$1"
}

# wpmoved_fixture <app-dir>: no wp-content; WP_CONTENT_DIR is htdocs/app.
wpmoved_fixture() {
	local h="$1/htdocs"
	php_file "$h/wp-settings.php" 'each( $a );'
	mkdir -p "$h/wp-includes"
	php_file "$h/app/plugins/p/p.php" "/* Plugin Name: P */
each( \$a );"
	php_file "$1/wp-config.php" "define( 'WP_CONTENT_DIR', __DIR__ . '/htdocs/app' );"
	chmod -R a+rX "$1"
}

# badlink_fixture <app-dir> <wp|php> <target>: wp-content (wp) or htdocs (php) is a link that dangles or leaves the mount.
badlink_fixture() {
	local app=$1 type=$2 target=$3
	mkdir -p "$app/htdocs"
	if [ "$type" = wp ]; then
		php_file "$app/htdocs/wp-settings.php"
		mkdir -p "$app/htdocs/wp-includes"
		ln -s "$target" "$app/htdocs/wp-content"
	else
		rmdir "$app/htdocs"
		ln -s "$target" "$app/htdocs"
	fi
	chmod -R a+rX "$app"
}

# phpbeside_fixture <app-dir>: a php site whose htdocs links to app/public, with the app's code beside it in /var/www.
phpbeside_fixture() {
	local a=$1
	php_file "$a/app/public/index.php" 'require "../src/boot.php";'
	php_file "$a/app/src/boot.php" 'each( $a );'
	php_file "$a/lib.php" '$h = create_function( "", "" );'
	# The www-data user's home: tool caches, not site code.
	php_file "$a/.composer/vendor/x/y.php" 'each( $a );'
	php_file "$a/.wp-cli/packages/z.php" 'each( $a );'
	ln -s app/public "$a/htdocs"
	chmod -R a+rX "$a"
}

# bedrock_fixture <app-dir>: Bedrock in htdocs (config/ and vendor/ beside web/, content in web/app, core in web/wp).
bedrock_fixture() {
	local h="$1/htdocs"
	php_file "$h/config/application.php" "Config::define( 'WP_CONTENT_DIR', \$webroot_dir . '/app' );
each( \$a );"
	php_file "$h/vendor/acme/lib/Lib.php" 'each( $a );'
	php_file "$h/web/index.php" "require __DIR__ . '/wp/wp-blog-header.php';"
	php_file "$h/web/wp-config.php" "require dirname( __DIR__ ) . '/config/application.php';"
	php_file "$h/web/app/plugins/p/p.php" "/* Plugin Name: P */
each( \$a );"
	php_file "$h/web/app/mu-plugins/m.php" 'each( $a );'
	php_file "$h/web/app/uploads/u.php" 'each( $a );'
	php_file "$h/web/wp/wp-settings.php" 'each( $a );'
	php_file "$h/web/wp/wp-load.php" 'each( $a );'
	php_file "$h/web/wp/wp-includes/x.php" 'each( $a );'
	php_file "$h/web/wp/wp-admin/y.php" 'each( $a );'
	chmod -R a+rX "$1"
}

# ext_fixture <app-dir>: a wp site with PHP code in other extensions and in upper/mixed-case names.
ext_fixture() {
	local wc="$1/htdocs/wp-content" f
	php_file "$wc/plugins/ext/ext.php" '/* Plugin Name: Ext */'
	for f in x.inc x.phtml x.module x.install x.theme x.engine x.php5 x.php7 UPPER.PHP Mixed.Inc; do
		php_file "$wc/plugins/ext/$f" 'each( $a );'
	done
	# Not code: never listed.
	for f in readme.txt x.phps x.js; do php_file "$wc/plugins/ext/$f" 'each( $a );'; done
	ln -s nowhere.inc "$wc/plugins/ext/gone.inc"
	# A dangling link under a backup name still counts: the php container may see a file there.
	ln -s nowhere.old "$wc/plugins/ext/gone.old"

	# Only a lowercase .php file is a single-file plugin or a header candidate, as in WordPress.
	php_file "$wc/plugins/legacy.inc" '/* Plugin Name: Not A Plugin */
each( $a );'
	php_file "$wc/plugins/Loose.PHP" '/* Plugin Name: Not A Plugin Either */
each( $a );'
	ln -s nowhere.inc "$wc/plugins/gone.inc"
	php_file "$wc/plugins/hdr/main.inc" '/* Plugin Name: Wrong */'
	php_file "$wc/plugins/hdr/MAIN.PHP" '/* Plugin Name: Wrong Too */'

	# One file under two code names: the first in sorted order wins. A code name linking to a non-code file is checked under the link name.
	php_file "$wc/plugins/dedup/dedup.php" '/* Plugin Name: Dedup */'
	php_file "$wc/plugins/dedup/a.inc" 'each( $a );'
	ln -s a.inc "$wc/plugins/dedup/z.php"
	php_file "$wc/plugins/dedup/data.txt" 'each( $a );'
	ln -s data.txt "$wc/plugins/dedup/b.inc"

	mkdir -p "$wc/themes"
	ln -s nowhere.inc "$wc/themes/gone.inc"
	chmod -R a+rX "$1"
}

# ext_php_fixture <app-dir>: a php site with code only in non-.php names.
ext_php_fixture() {
	local h="$1/htdocs"
	php_file "$h/x.inc" 'each( $a );'
	php_file "$h/app/Y.PHTML" 'each( $a );'
	php_file "$h/app/readme.txt" 'each( $a );'
	mkdir -p "$h" && ln -s nowhere.inc "$h/gone.inc"
	chmod -R a+rX "$1"
}

# tempbackup_fixture <app-dir>: a clean plugin beside WordPress' rollback copies in wp-content/upgrade-temp-backup/.
tempbackup_fixture() {
	local wc="$1/htdocs/wp-content"
	wp_core "$1/htdocs" 6.8.3
	php_file "$wc/plugins/p/p.php" '/* Plugin Name: P */'
	php_file "$wc/upgrade-temp-backup/plugins/old/old.php" '/* Plugin Name: Old */
each( $a );'
	php_file "$wc/upgrade-temp-backup/themes/oldt/functions.php" 'each( $a );'
	chmod -R a+rX "$1"
}

# phpdeep_fixture <app-dir>: htdocs links two levels into the app beside it (project/app/public).
phpdeep_fixture() {
	local a=$1
	php_file "$a/project/app/public/index.php" 'require "../src/boot.php";'
	php_file "$a/project/app/src/boot.php" 'each( $a );'
	php_file "$a/project/lib/x.php" 'each( $a );'
	ln -s project/app/public "$a/htdocs"
	chmod -R a+rX "$a"
}

# wflogs <dir>: Wordfence 9.1.1's WAF files (tests/wflogs, written by its own code with tests/wflogs-gen.php: data files that
# start `<?php exit('Access denied'); __halt_compiler(); ?>`, and a compiled rules.php), plus the template.php it writes.
wflogs() {
	mkdir -p "$1"
	cp "$HERE"/wflogs/*.php "$1/"
	printf "<?php exit('Access denied'); __halt_compiler(); ?>\n" > "$1/template.php"
}

# skipdirs_fixture <app-dir>: code in every directory the scanner skips by name; its code files are checked, not walked whole.
skipdirs_fixture() {
	local h="$1/htdocs" wc="$1/htdocs/wp-content"
	php_file "$h/wp-settings.php"
	mkdir -p "$h/wp-includes"
	php_file "$wc/plugins/p/p.php" '/* Plugin Name: P */'
	php_file "$wc/plugins/p/node_modules/pkg/x.php" 'each( $a );'
	php_file "$wc/plugins/p/.git/y.php" 'each( $a );'
	# No code in it: silent, unless the search budget is gone.
	mkdir -p "$wc/plugins/q/node_modules/pkg" && printf 'module.exports = 1;\n' > "$wc/plugins/q/node_modules/pkg/index.js"
	wflogs "$wc/uploads/wflogs"
	php_file "$wc/uploads/2026/11/deep/shell.PHP" 'each( $a );'
	printf 'GIF89a\0\0<?php each( $a );' > "$wc/uploads/2026/11/a.gif"
	printf '<?php each( $a );' > "$wc/uploads/2026/11/not-sniffed.txt"
	# Links out of scope inside a skipped dir are ignored there too: the WordPress dir and an ancestor.
	ln -s ../../.. "$wc/uploads/2026/up"
	ln -s /var/www "$wc/uploads/2026/www"
	php_file "$wc/cache/object/c.php" 'each( $a );'
	mkdir -p "$wc/upgrade" && printf '<?php __HALT_COMPILER();' > "$wc/upgrade/pkg.phar"
	php_file "$wc/upgrade-temp-backup/plugins/old/old.php" '/* Plugin Name: Old */'
	php_file "$wc/node_modules/n.php" 'each( $a );'
	php_file "$wc/.git/hooks/h.php" 'each( $a );'
	php_file "$h/node_modules/x.php" 'each( $a );'
	# A skipped name that dangles can't be searched.
	ln -s /var/www/nowhere "$h/.git"
	chmod -R a+rX "$1"
}

# wordfence_fixture <app-dir>: a clean site with Wordfence's WAF data in wflogs/ (both places it has used).
wordfence_fixture() {
	local wc="$1/htdocs/wp-content"
	php_file "$1/htdocs/wp-settings.php"
	mkdir -p "$1/htdocs/wp-includes"
	php_file "$wc/plugins/p/p.php" '/* Plugin Name: P */'
	wflogs "$wc/uploads/wflogs"
	wflogs "$wc/wflogs"
	printf 'GIF89a\0\0' > "$wc/uploads/a.gif"
	chmod -R a+rX "$1"
}

# contentlike_fixture <app-dir>: a directory holding themes/ is a content root, but only wp-content has the top-level skips.
contentlike_fixture() {
	local h="$1/htdocs"
	php_file "$h/wp-settings.php"
	mkdir -p "$h/wp-includes" "$h/tools/themes"
	php_file "$h/tools/cache/shell.php" 'each( $a );'
	php_file "$h/wp-content/main/plugins/b/b.php" '/* Plugin Name: B */'
	php_file "$h/wp-content/main/uploads/u.php" 'each( $a );'
	chmod -R a+rX "$1"
}

# pluginnm_fixture <app-dir>: a plugin dir and a theme dir named node_modules or .git are scanned like any other.
pluginnm_fixture() {
	local wc="$1/htdocs/wp-content"
	php_file "$wc/plugins/node_modules/evil.php" '/* Plugin Name: Evil */
each( $a );'
	php_file "$wc/plugins/.git/g.php" 'each( $a );'
	mkdir -p "$wc/themes/node_modules"
	printf '/*\nTheme Name: NM\n*/\n' > "$wc/themes/node_modules/style.css"
	php_file "$wc/themes/node_modules/functions.php" 'each( $a );'
	chmod -R a+rX "$1"
}

# l10n_fixture <app-dir>: WordPress 6.5+ translation files in wp-content/languages are PHP.
l10n_fixture() {
	local wc="$1/htdocs/wp-content"
	php_file "$wc/languages/de_DE.l10n.php" "return [ 'messages' => [ 'a' => 'b' ] ];"
	php_file "$wc/languages/plugins/x-de_DE.l10n.php" 'each( $a );
return [];'
	printf 'msgid ""\n' > "$wc/languages/de_DE.po"
	chmod -R a+rX "$1"
}

# sniff_fixture <app-dir>: PHP in files without a code extension, a phar, and non-PHP files.
sniff_fixture() {
	local p="$1/htdocs/wp-content/plugins/p"
	php_file "$p/p.php" '/* Plugin Name: P */'
	php_file "$p/views/admin.tpl" 'each( $a );'
	mkdir -p "$p/bin" && printf '#!/usr/bin/env php\n<?php\neach( $a );\n' > "$p/bin/tool"
	printf '\xef\xbb\xbf<?= each( $a ); ?>\n' > "$p/views/bom.html"
	printf '<div>\n<?php each( $a ); ?>\n</div>\n' > "$p/views/page.html"
	printf '<p>\n<?php $x = utf8_encode( "a" ); ?>\n' > "$p/views/warn.html"
	# Never templates: docs, scripts, styles and data aren't sniffed, whatever they quote.
	for f in README.md notes.txt app.js app.ts style.css data.json; do printf 'x <?php each( $a ); ?>\n' > "$p/$f"; done
	{ printf '<p>\n'; head -c 1100000 /dev/zero | tr '\0' a; printf '\n'; } > "$p/big.txt"
	{ printf 'x <?php echo 1; ?>\n'; head -c 1100000 /dev/zero | tr '\0' a; } > "$p/big-mixed.tpl"
	printf '\x89PNG\r\n\x1a\n\0\0\0\r<?php each( $a );' > "$p/logo.png"
	printf '{"a": "<?xml version=1.0?>"}\n' > "$p/data.json"
	printf '<?php __HALT_COMPILER();' > "$p/lib.phar"
	printf 'x' > "$p/lib.phar.tar.gz"
	ln -s lib.phar "$p/a-lib.php"
	printf '<p>\n<?php each( $a ); ?>\n' > "$p/tpl.php"
	ln -s tpl.php "$p/a-tpl.txt"
	ln -s nowhere.phar "$p/gone.phar"
	chmod -R a+rX "$1"
}

# nested_fixture <app-dir>: another WordPress install below the root (and inside a plugin): its core isn't skipped silently.
nested_fixture() {
	local h="$1/htdocs" wc="$1/htdocs/wp-content"
	php_file "$h/wp-settings.php" 'each( $a );'
	php_file "$h/wp-includes/load.php" 'each( $a );'
	php_file "$h/index.php" 'each( $a );'
	# The root's own files with other names are code.
	php_file "$h/wp-custom.php" 'each( $a );'
	php_file "$h/old/wp-settings.php" 'each( $a );'
	php_file "$h/old/wp-includes/x.php" 'each( $a );'
	php_file "$h/old/index.php" 'each( $a );'
	php_file "$h/old/xmlrpc.php" 'each( $a );'
	php_file "$h/old/custom.php" 'each( $a );'
	php_file "$h/old/wp-content/plugins/q/q.php" 'each( $a );'
	php_file "$wc/plugins/fakecore/index.php" '/* Plugin Name: Fake Core */
each( $a );'
	php_file "$wc/plugins/fakecore/wp-settings.php" 'each( $a );'
	mkdir -p "$wc/plugins/fakecore/wp-includes"
	ln -s ../old/wp-includes "$wc/inc"
	chmod -R a+rX "$1"
}

# hang_fixture <app-dir>: sniffed templates whose PHPCS run is cut by COMPAT_SNIFFED_TIMEOUT: a slow one, and one that
# hangs PHPCompatibility 10.0.0-alpha3 (from CodeMirror's mode/php/test.js, MIT; PHPCS reads `<?php]` as a short tag).
hang_fixture() {
	local p="$1/htdocs/wp-content/plugins/p"
	php_file "$p/p.php" '/* Plugin Name: P */'
	mkdir -p "$p/views"
	# Deterministic: plain PHP under a template name that takes PHPCS far longer than the 1 s cap the test sets.
	{ printf '<?php\n'; for i in $(seq 1 40000); do printf '$a%d = array( 1, 2, 3 ) + [ %d ];\n' "$i" "$i"; done; } > "$p/views/slow.tpl"
	cat > "$p/views/hang.tpl" <<'TPL'
<p>
<?php ?>
     '[meta <?php] [comment /* Escaping */]',
     '[keyword echo] [string "aaa\\$aaaa->aaa.aaa"];',
     '[keyword echo] [string "aaa\\$aaaa[[2]]aaa.aaa"];',
     '[keyword echo] [string "aaa\\$aaaa[[asd]]aaa.aaa"];',
     '[keyword echo] [string "aaa{\\$aaaa->aaa.aaa"];',
     '[keyword echo] [string "aaa{\\$aaaa[[2]]aaa.aaa"];',
     '[keyword echo] [string "aaa{\\aaaaa[[asd]]aaa.aaa"];',
     '[keyword echo] [string "aaa\\${aaaa->aaa.aaa"];',
TPL
	chmod -R a+rX "$1"
}

# cache_fixture <app-dir> <n>: <n> W3TC disk cache files (`<?php exit; ?>` + expiry + data), WP Super Cache legacy pages
# (`<?php die(); ?>` + HTML), Docket Cache files (real `return` code, checked) and a header followed by another open tag.
cache_fixture() {
	local wc="$1/htdocs/wp-content" n=$2 d
	php_file "$1/htdocs/wp-settings.php"
	mkdir -p "$1/htdocs/wp-includes"
	php_file "$wc/plugins/p/p.php" '/* Plugin Name: P */'
	for d in $(seq 0 $(( (n - 1) / 1000 ))); do
		mkdir -p "$wc/cache/object/$d"
		seq $(( d * 1000 + 1 )) $(( d * 1000 + 1000 < n ? d * 1000 + 1000 : n )) | sed "s|^|$wc/cache/object/$d/|; s|\$|.php|" |
			xargs -n 500 sh -c 'for f; do printf "<?php exit; ?>1795600000a:1:{s:3:\"key\";s:5:\"value\";}" > "$f"; done' sh
	done
	mkdir -p "$wc/cache/supercache" "$wc/cache/docket-cache"
	printf '<?php die(); ?><!DOCTYPE html><html><body>cached page</body></html>' > "$wc/cache/wp-cache-1a2b.php"
	printf "<?php exit('Access denied'); ?>\\n<html></html>" > "$wc/cache/supercache/page.php"
	printf "<?php if(!\\\\defined('ABSPATH')){return false;}\\nreturn array('key'=>'k','group'=>'options','data'=>array('a'=>1));\\n/*@DOCKET_CACHE_EOF*/" > "$wc/cache/docket-cache/0a1b2c.php"
	printf '<?php exit; ?>data\n<?php each( $a );\n' > "$wc/cache/object/tail.php"
	# Too large to read to the end: scanned like other code, not counted as data.
	{ printf '<?php exit; ?>'; head -c 9000000 /dev/zero | tr '\0' a; } > "$wc/cache/object/huge.php"
	chmod -R a+rX "$1"
}

# stdin_fixture <app-dir>: files PHPCS reads through STDIN (a non-lowercase code extension, a newline in the name, a
# sniffed file) whose first line starts with `phpcs_input_file:`, which PHPCS's STDIN reader would take as a file name and
# drop; names that differ only in control characters on record()'s not_checked route; a skipped dir under a non-UTF-8 name.
stdin_fixture() {
	local p="$1/htdocs/wp-content/plugins/s" l1="phpcs_input_file: <?php \$f = create_function( '', '' );"
	php_file "$p/s.php" '/* Plugin Name: S */'
	printf '%s\neach( $a );\n' "$l1" > "$p/X.PHP"
	printf '%s\r\neach( $a );\r\n' "$l1" > "$p/crlf.PHP"
	printf '%s\reach( $a );\r' "$l1" > "$p/cr.PHP"
	printf '%s\neach( $a );\n' "$l1" > "$p/new"$'\n'"line.php"
	: > "$p/empty.PHP"
	mkdir -p "$p/bin" && printf '%s\n' "$l1" > "$p/bin/tool"
	printf '<p>\n<?php each( $a ); ?>\n' > "$p/t"$'\x01'".tpl"
	printf '<p>\n<?php each( $a ); ?>\n' > "$p/t"$'\x02'".tpl"
	php_file "$1/htdocs/wp-content/plugins/"$'\xff'"/node_modules/x/tool" 'each( $a );'
	chmod -R a+rX "$1"
}

# phpdot_fixture <app-dir> <beside|root>: a php site whose public dir is in a dot entry of /var/www (beside: htdocs ->
# .release/public, code in .release/lib; root: htdocs -> .release), beside the www-data home's tool caches.
phpdot_fixture() {
	local a=$1
	if [ "$2" = beside ]; then
		php_file "$a/.release/public/index.php" 'require "../lib/helper.php";'
		php_file "$a/.release/lib/helper.php" '$f = create_function( "", "" );'
		ln -s .release/public "$a/htdocs"
		# Code in the home: WP-CLI packages, a script without a code extension, a dot file.
		php_file "$a/.wp-cli/packages/vendor/v/v.php" 'each( $a );'
		php_file "$a/.composer/vendor/bin/tool" 'each( $a );'
		php_file "$a/.user.php" 'each( $a );'
	else
		php_file "$a/.release/index.php" 'echo 1;'
		ln -s .release "$a/htdocs"
	fi
	# No code: caches, history, docs and binaries that quote a tag.
	mkdir -p "$a/.composer/cache/files/x" "$a/.wp-cli/cache/core" "$a/.cache" "$a/.npm/_cacache"
	printf 'PK\3\4<?php ' > "$a/.composer/cache/files/x/a.zip"
	printf 'x' > "$a/.wp-cli/cache/core/wordpress-7.1.4-en_US.tar.gz"
	printf '{"a": "<?php"}' > "$a/.cache/x.json"
	printf '\0<?php each( $a );' > "$a/.npm/_cacache/0123abcd"
	printf 'x <?php each( $a ); ?>\n' > "$a/.cache/notes.md"
	printf 'ls\n' > "$a/.bash_history"
	chmod -R a+rX "$a"
}

# untraversable_fixture <app-dir>: directories uid 33 can list but not search (r without x), in a plugin and in uploads/.
untraversable_fixture() {
	local wc="$1/htdocs/wp-content"
	php_file "$wc/plugins/lk/lk.php" '/* Plugin Name: LK */'
	php_file "$wc/plugins/lk/locked/c.php" 'each( $a );'
	php_file "$wc/plugins/lk/locked/sub/a.php" 'each( $a );'
	php_file "$wc/plugins/lk/locked/lib.v2/b.php" 'each( $a );'
	php_file "$wc/uploads/locked/sub/d.php" 'each( $a );'
	php_file "$wc/uploads/locked/lib.v2/e.php" 'each( $a );'
	chmod -R a+rX "$1"
	chmod 0744 "$wc/plugins/lk/locked" "$wc/uploads/locked"
}

# pharflood_fixture <app-dir> <n>: n empty .phar files under long names: not_checked entries without a PHPCS run.
pharflood_fixture() {
	local d="$1/htdocs/wp-content/plugins/p/$(printf 'd%.0s' $(seq 1 200))"
	php_file "$1/htdocs/wp-content/plugins/p/p.php" '/* Plugin Name: P */'
	mkdir -p "$d"
	(cd "$d" && seq -f "f%06g-$(printf 'n%.0s' $(seq 1 100)).phar" 1 "$2" | xargs touch)
	chmod -R a+rX "$1"
}

# oldlink_fixture <app-dir>: a php CI/CD site whose live release links into an old release (a reused vendor/, a file, a
# relative dir) and shared/ links there too; previous -> releases/1 beside current is a release pointer, not an include.
oldlink_fixture() {
	local h="$1/htdocs"
	php_file "$h/releases/1/vendor/autoload.php" '$f = create_function( "", "" );'
	php_file "$h/releases/1/h.php" 'each( $a );'
	php_file "$h/releases/1/lib/l.php" 'each( $a );'
	php_file "$h/releases/1/public/index.php" 'require "../vendor/autoload.php";'
	printf 'notes\n' > "$h/releases/1/notes.txt"
	php_file "$h/releases/2/public/index.php" 'require "../vendor/autoload.php";'
	ln -s /var/www/htdocs/releases/1/vendor "$h/releases/2/vendor"
	ln -s ../1/h.php "$h/releases/2/h.php"
	ln -s ../1/lib "$h/releases/2/lib"
	ln -s ../1/notes.txt "$h/releases/2/notes.txt"
	mkdir -p "$h/shared"
	ln -s ../releases/1/vendor "$h/shared/vendor"
	ln -s releases/2 "$h/current"
	ln -s releases/1 "$h/previous"
	# A top-level link into the old release (scanTop).
	ln -s releases/1/vendor "$h/vend"
	chmod -R a+rX "$1"
}

# corelink_fixture <app-dir>: links from plugins into the WordPress root's core (a file, a dir, a whole plugin dir), and
# non-code-named links leaving /var/www (lib.d dangles in the scanner, part reaches a file outside the mount).
corelink_fixture() {
	local h="$1/htdocs" wc="$1/htdocs/wp-content"
	php_file "$h/wp-settings.php" '// core'
	php_file "$h/wp-includes/version.php" '// core'
	php_file "$h/wp-includes/custom/evil.php" '$f = create_function( "", "" );'
	php_file "$h/wp-admin/includes/x.php" '// core'
	printf 'x\n' > "$h/wp-includes/x.txt"
	php_file "$wc/plugins/clean/clean.php" '/* Plugin Name: Clean */'
	ln -s ../../../wp-includes/custom/evil.php "$wc/plugins/clean/boot.php"
	ln -s ../../../wp-admin/includes "$wc/plugins/clean/inc"
	ln -s ../../../wp-includes/x.txt "$wc/plugins/clean/v.txt"
	ln -s ../../wp-includes/custom "$wc/plugins/coreplug"
	# The other walk sites: a theme dir, mu-plugins itself, a skipped name, and links found in a skipped dir.
	mkdir -p "$wc/themes" "$wc/uploads"
	ln -s ../../wp-includes/custom "$wc/themes/t"
	ln -s ../wp-includes/custom "$wc/mu-plugins"
	ln -s ../wp-includes/custom "$wc/cache"
	ln -s ../../wp-includes/custom "$wc/uploads/d"
	ln -s ../../wp-includes/custom/evil.php "$wc/uploads/x.php"
	php_file "$wc/plugins/lnk/lnk.php" '/* Plugin Name: Lnk */'
	ln -s /usr/local/etc/php/mylib "$wc/plugins/lnk/lib.d"
	ln -s /usr/local/etc/php/php.ini-production "$wc/plugins/lnk/part"
	ln -s /dev/stdout "$wc/plugins/lnk/debug.log"
	# Log sinks EE accepts: exactly /dev/null, /dev/stdout, /dev/stderr, whatever the name; /dev/shm isn't one.
	ln -s /dev/stderr "$wc/plugins/lnk/error_log"
	ln -s /dev/stdout "$wc/plugins/lnk/access"
	ln -s /dev/null "$wc/plugins/lnk/trace"
	ln -s /dev/shm/lib "$wc/plugins/lnk/shm"
	ln -s /var/log/php/x.log "$wc/plugins/lnk/out.log"
	ln -s /nowhere/readme.txt "$wc/plugins/lnk/readme.txt"
	chmod -R a+rX "$1"
}

# phphome_fixture <app-dir>: php dot entries of /var/www that hold no code, a dot link to a sibling code dir, dirs uid 33
# can't open (one empty), and a dangling code-named dot link.
phphome_fixture() {
	local a=$1
	php_file "$a/htdocs/index.php" 'echo 1;'
	php_file "$a/lib/l.php" 'echo 2;'
	ln -s lib "$a/.rel-link"
	mkdir -p "$a/.venv/bin" "$a/.config/chromium" "$a/.emptylocked" "$a/.locked2"
	ln -s /usr/bin/python3-nowhere "$a/.venv/bin/python"
	ln -s host-1234 "$a/.config/chromium/SingletonLock"
	ln -s /nowhere/.bashrc "$a/.bashrc"
	ln -s /nowhere/x.php "$a/.x.php"
	php_file "$a/.locked2/f.php" 'each( $a );'
	chmod -R a+rX "$a"
	chmod 0700 "$a/.emptylocked" "$a/.locked2"
}

# slowcode_fixture <app-dir>: a code-named file that keeps PHPCompatibility looping (an unterminated nested string, as in
# PHPCS's own DoubleQuotedStringTest.inc), beside clean files and one with an error, all in one batch.
slowcode_fixture() {
	local p="$1/htdocs/wp-content/plugins/p"
	php_file "$p/p.php" '/* Plugin Name: P */'
	php_file "$p/a.php" 'echo 1;'
	printf '<?php\n"${foo["${bar\n' > "$p/slow.php"
	php_file "$p/z.php" 'ereg( "a", "b" );'
	chmod -R a+rX "$1"
}

# bigstdin_fixture <app-dir>: files PHPCS reads through STDIN: a 2 MiB one with a finding on its last line, and one over
# the copy cap (17 MiB, mostly a comment).
bigstdin_fixture() {
	local p="$1/htdocs/wp-content/plugins/p"
	php_file "$p/p.php" '/* Plugin Name: P */'
	{ printf '<?php\n'; for i in $(seq 1 40000); do printf '$a%d = 1; // padding padding\n' "$i"; done; printf 'each( $a );\n'; } > "$p/BIG.PHP"
	{ printf '<?php\n/*\n'; head -c 17825792 /dev/zero | tr '\0' 'x'; printf '\n*/\neach( $a );\n'; } > "$p/HUGE.PHP"
	chmod -R a+rX "$1"
}

# bak_fixture <app-dir>: backup copies with errors, never read, even one wp-config.php requires (an accepted miss).
bak_fixture() {
	local h="$1/htdocs"
	php_file "$h/wp-settings.php"
	mkdir -p "$h/wp-includes"
	php_file "$h/wp-config.php" "require __DIR__ . '/wp-config.php.orig';"
	php_file "$h/wp-config.php.orig" 'each( $a );'
	php_file "$h/wp-content/themes/t/functions.php" 'echo 1;'
	php_file "$h/wp-content/themes/t/functions.php.bak" 'each( $a );'
	php_file "$h/wp-content/themes/t/OLD.PHP.SAVE" 'each( $a );'
	php_file "$h/dump.sql" 'each( $a );'
	chmod -R a+rX "$1"
}

# wp_core <dir> <version>: a WordPress install's core, with each() in it, which is never scanned.
wp_core() {
	php_file "$1/wp-settings.php" 'each( $a );'
	php_file "$1/wp-includes/version.php" "\$wp_version = '$2';"
	php_file "$1/wp-admin/admin.php" 'each( $a );'
}

# wpapp_fixture <app-dir>: WordPress in htdocs, and code beside it in /var/www: a vendor/ dir, adminer.php, a full copy
# of an older install, and a WP-CLI package in the www-data home.
wpapp_fixture() {
	local a=$1
	wp_core "$a/htdocs" 6.8.3
	php_file "$a/htdocs/wp-config.php" "require __DIR__ . '/../vendor/autoload.php';"
	php_file "$a/htdocs/wp-content/plugins/p/p.php" '/* Plugin Name: P */'
	php_file "$a/htdocs/wp-content/uploads/u.php" 'each( $a );'
	printf '<?php each( $a );\n' > "$a/htdocs/wp-content/uploads/not-sniffed"
	php_file "$a/vendor/autoload.php" 'each( $a );'
	php_file "$a/adminer.php" 'each( $a );'
	wp_core "$a/htdocs-backup" 6.1.1
	php_file "$a/htdocs-backup/wp-content/plugins/q/q.php" 'each( $a );'
	php_file "$a/.wp-cli/packages/vendor/x/legacy.php" 'each( $a );'
	chmod -R a+rX "$a"
}

# nolive_fixture <app-dir>: the scan path isn't an install (no wp-settings.php there); one install beside it.
nolive_fixture() {
	local a=$1
	php_file "$a/htdocs/wp-content/uploads/u.php" 'each( $a );'
	printf '<?php each( $a );\n' > "$a/htdocs/wp-content/uploads/sniffed"
	wp_core "$a/htdocs/wp" 6.8.1
	chmod -R a+rX "$a"
}

# phpwpcore_fixture <app-dir>: a php site holding a WordPress copy, whose core PHPCompatibility would flag.
phpwpcore_fixture() {
	local h="$1/htdocs"
	php_file "$h/index.php" 'echo 1;'
	wp_core "$h/blog" 6.8.3
	php_file "$h/blog/wp-includes/class-x.php" 'each( $a );'
	php_file "$h/blog/wp-content/plugins/p/p.php" '/* Plugin Name: P */'
	chmod -R a+rX "$1"
}

# mountcore_fixture <app-dir>: WordPress 6.8.3 in htdocs; <app-dir>-61 holds a 6.1.1 wp-includes that run.sh mounts over it.
mountcore_fixture() {
	wp_core "$1/htdocs" 6.8.3
	php_file "$1/htdocs/wp-content/plugins/p/p.php" '/* Plugin Name: P */'
	php_file "$1-61/version.php" "\$wp_version = '6.1.1';"
	chmod -R a+rX "$1" "$1-61"
}

# wpquotes_fixture <app-dir>: version.php in either quote style; a double-quoted value PHP would expand, or one over 64
# characters, stays unknown.
wpquotes_fixture() {
	local a=$1
	wp_core "$a/htdocs" 6.8.3
	php_file "$a/htdocs/wp-includes/version.php" '$wp_version = "6.8.3";'
	wp_core "$a/single" 6.9.1
	wp_core "$a/dollar" 6.8.1
	php_file "$a/dollar/wp-includes/version.php" '$wp_version = "6.8.$x";'
	wp_core "$a/brace" 6.8.1
	php_file "$a/brace/wp-includes/version.php" '$wp_version = "6.8.{$x}";'
	# 64 characters is the longest version kept; one more is unknown.
	wp_core "$a/max" "6.8.$(printf 'a%.0s' {1..60})"
	wp_core "$a/long" "6.8.$(printf 'a%.0s' {1..61})"
	chmod -R a+rX "$a"
}

# wpold_fixture <app-dir>: a WordPress CI/CD site, htdocs/current -> releases/3, with errors in the old releases; each
# release has the index.php nginx serves.
wpold_fixture() {
	local h="$1/htdocs"
	wp_core "$h/releases/3" 6.8.3
	php_file "$h/releases/3/wp-content/plugins/p/p.php" '/* Plugin Name: P */'
	php_file "$h/releases/1/wp-content/plugins/old/old.php" 'each( $a );'
	php_file "$h/releases/2/x.php" 'each( $a );'
	for r in 1 2 3; do php_file "$h/releases/$r/index.php" 'echo 1;'; done
	ln -s releases/3 "$h/current"
	chmod -R a+rX "$1"
}

# extraroot_fixture <dir>: <dir>/app with uploads linked to /mnt/media/uploads; <dir>/media and <dir>/shared, mounted
# by run.sh at /mnt/media and /srv/shared.
extraroot_fixture() {
	local wc="$1/app/htdocs/wp-content"
	wp_core "$1/app/htdocs" 6.8.3
	php_file "$wc/plugins/p/p.php" '/* Plugin Name: P */'
	ln -s /mnt/media/uploads "$wc/uploads"
	php_file "$1/media/uploads/2026/x.php" 'each( $a );'
	printf 'GIF89a' > "$1/media/uploads/2026/a.gif"
	php_file "$1/shared/lib/y.inc" 'each( $a );'
	printf '<?php each( $a );\n' > "$1/shared/lib/noext"
	chmod -R a+rX "$1"
}

# require_fixture <app-dir>: prepend and append values in .user.ini files; run.sh adds COMPAT_REQUIRE.
require_fixture() {
	local h="$1/htdocs"
	wp_core "$h" 6.8.3
	php_file "$h/wordfence-waf.php" 'echo 1;'
	printf 'notes\n' > "$h/notes.txt"
	printf '<?php __HALT_COMPILER();' > "$h/wp-cli.phar"
	printf 'auto_prepend_file = "/var/www/htdocs/wordfence-waf.php" ; Wordfence\nauto_append_file = none\n' > "$h/.user.ini"
	mkdir -p "$h/wp-content/uploads"
	printf "auto_prepend_file='waf.php'\nauto_append_file = /opt/append.php\n" > "$h/wp-content/uploads/.user.ini"
	chmod -R a+rX "$1"
}

# phar_fixture <app-dir> <none|named|upper|split|pharmacy>: phars, and a plugin file naming one (or a word starting `.phar`).
phar_fixture() {
	local p="$1/htdocs/wp-content/plugins/p" pad
	wp_core "$1/htdocs" 6.8.3
	php_file "$p/p.php" '/* Plugin Name: P */'
	printf '<?php __HALT_COMPILER();' > "$1/htdocs/wp-cli.phar"
	printf '<?php __HALT_COMPILER();' > "$p/lib.phar"
	case $2 in
		named) php_file "$p/boot.php" "include 'phar://' . __DIR__ . '/lib.phar/x.php';" ;;
		upper) php_file "$p/boot.php" "\$x = 'LIB.PHAR';" ;;
		pharmacy) php_file "$p/boot.php" "echo 'https://shop.example.pharmacy/';" ;;
		split)
			# `.phar` across the first 64 KiB read: 8 bytes of tag and comment start, then the pad, then `*/ $x = 'l`.
			pad=$(head -c 65516 /dev/zero | tr '\0' a)
			printf "<?php\n/*%s*/ \$x = 'l.phar';\n" "$pad" > "$p/boot.php"
			;;
	esac
	chmod -R a+rX "$1"
}

# lint_fixture <app-dir>: files PHP 8.4 can't parse though PHPCompatibility passes them, also templates with text before their tag, and files it can.
lint_fixture() {
	local p="$1/htdocs/wp-content/plugins/p"
	wp_core "$1/htdocs" 6.8.3
	php_file "$p/p.php" '/* Plugin Name: P */'
	printf '<?php\n#[Production]\ndefine( "A", 1 );\n' > "$p/attr.php"
	printf '<?php\necho 1;\n/* never closed\n' > "$p/unclosed.php"
	printf '<?php\n$x = "a" |> strtoupper(...);\n' > "$p/pipe.php"
	printf '<?xml version="1.0"?>\n<feed><?php echo 1; ?></feed>\n' > "$p/feed.php"
	php_file "$p/dup1.php" 'function same() {}'
	php_file "$p/dup2.php" 'function same() {}'
	mkdir -p "$p/views" && printf '<p>\n<?php function ( { ?>\n' > "$p/views/broken.tpl"
	printf '<div>\n<?php\n#[Production]\ndefine( "A", 1 );\n' > "$p/views/attr.tpl"
	printf '<p>hi</p>\n<?php echo 1;\n/* never closed\n' > "$p/views/unclosed.tpl"
	chmod -R a+rX "$1"
}

# longline_fixture <app-dir>: a php site with a .user.ini and a version.php of one 64 MiB line, a .user.ini whose last line, with no line break, is exactly as long as the scanner's line buffer, and a version.php of 48 long version lines.
longline_fixture() {
	local h="$1/htdocs"
	php_file "$h/index.php" 'echo 1;'
	mkdir -p "$h/edge"
	truncate -s 64M "$h/.user.ini"
	head -c 1048575 /dev/zero | tr '\0' ' ' > "$h/edge/.user.ini"
	wp_core "$h/blog" 6.8.3
	truncate -s 64M "$h/blog/wp-includes/version.php"
	wp_core "$h/many" 6.8.3
	line="\$wp_version = '$(head -c 1000000 /dev/zero | tr '\0' 1)';"
	for _ in $(seq 48); do printf '%s\n' "$line"; done > "$h/many/wp-includes/version.php"
	chmod -R a+rX "$1"
}

# bigdecl_fixture <app-dir>: a php site whose gen.php declares 1,800 classes of 650-character names (a list longer than the scanner's line), beside an index.php that calls each().
bigdecl_fixture() {
	local h="$1/htdocs" pad
	printf -v pad '%650s' '' && pad=${pad// /x}
	php_file "$h/index.php" '$a = [ 1 ]; each( $a );'
	for i in $(seq 1800); do printf 'class C%s%d {}\n' "$pad" "$i"; done | php_file "$h/gen.php" "$(cat)"
	chmod -R a+rX "$1"
}

# userini_fixture <app-dir>: a php site with one .user.ini per line style PHP reads (plain, BOM, CR only, CRLF, a
# section on the same line), each prepending a text file the scan doesn't read, and two setting the source encoding.
userini_fixture() {
	local h="$1/htdocs" d
	php_file "$h/index.php" 'echo 1;'
	for d in plain bom cr crlf section; do mkdir -p "$h/$d" && printf 'notes\n' > "$h/$d/pre.txt"; done
	printf 'auto_prepend_file = /var/www/htdocs/plain/pre.txt\n' > "$h/plain/.user.ini"
	printf '\xEF\xBB\xBFauto_prepend_file = /var/www/htdocs/bom/pre.txt\n' > "$h/bom/.user.ini"
	printf '; WAF\rauto_prepend_file = /var/www/htdocs/cr/pre.txt\r' > "$h/cr/.user.ini"
	printf '; WAF\r\nauto_prepend_file = /var/www/htdocs/crlf/pre.txt\r\n' > "$h/crlf/.user.ini"
	printf '[PHP] auto_prepend_file = /var/www/htdocs/section/pre.txt\n' > "$h/section/.user.ini"
	# The source encoding PHP reads with: set in one, switched off in the other.
	mkdir -p "$h/sjis" "$h/off"
	printf 'zend.multibyte = On\nzend.script_encoding = SJIS\n' > "$h/sjis/.user.ini"
	printf 'zend.multibyte = 0\nzend.script_encoding = none\n' > "$h/off/.user.ini"
	chmod -R a+rX "$1"
}

# coreini_fixture <app-dir>: a WordPress CI/CD site, htdocs/current -> releases/2, with a .user.ini in the live core, in the core of an install below it and in the old release (never served), each prepending a file there; and a .user.ini link in each core that dangles or leaves /var/www.
coreini_fixture() {
	local h="$1/htdocs" r
	for r in 1 2; do wp_core "$h/releases/$r" 6.8.3 && php_file "$h/releases/$r/index.php" 'echo 1;'; done
	php_file "$h/releases/2/wp-admin/waf.php" 'each( $a );'
	printf 'auto_prepend_file = /var/www/htdocs/current/wp-admin/waf.php\n' > "$h/releases/2/wp-admin/.user.ini"
	wp_core "$h/releases/2/blog" 6.8.1
	printf 'auto_prepend_file = /var/www/htdocs/current/blog/wp-includes/boot.php\n' > "$h/releases/2/blog/wp-includes/.user.ini"
	php_file "$h/releases/1/boot.php" 'each( $a );'
	ln -s /var/www/nowhere.ini "$h/releases/2/wp-includes/.user.ini"
	ln -s /etc/passwd "$h/releases/2/blog/wp-admin/.user.ini"
	printf 'auto_prepend_file = /var/www/htdocs/releases/1/boot.php\n' > "$h/releases/1/.user.ini"
	ln -s releases/2 "$h/current"
	chmod -R a+rX "$1"
}

# secretroot_fixture <dir>: <dir>/app's wp-config.php links into <dir>/secrets, which run.sh mounts at /mnt/secrets;
# <dir>/one.php is mounted as a file where a directory is expected.
secretroot_fixture() {
	wp_core "$1/app/htdocs" 6.8.3
	php_file "$1/secrets/wp-config.php" 'each( $a );'
	ln -s /mnt/secrets/wp-config.php "$1/app/htdocs/wp-config.php"
	php_file "$1/one.php" 'each( $a );'
	chmod -R a+rX "$1"
}

# nohtdocs_fixture <app-dir> <missing|dangling>: a php site whose htdocs is missing or a dangling link, with code beside it;
# <app-dir>-mnt is mounted by run.sh.
nohtdocs_fixture() {
	php_file "$1/lib/old.php" 'each( $a );'
	[ "$2" = dangling ] && ln -s /var/www/nowhere "$1/htdocs"
	php_file "$1-mnt/y.php" 'each( $a );'
	chmod -R a+rX "$1" "$1-mnt"
}

# history_fixture <app-dir>: a WordPress site with text files that quote `<?php` after other text: the www-data shell
# history `ee shell` leaves in /var/www, and a deploy script.
history_fixture() {
	wp_core "$1/htdocs" 6.8.3
	php_file "$1/htdocs/wp-content/plugins/p/p.php" '/* Plugin Name: P */'
	printf 'ls\necho "<?php phpinfo();" > info.php\nexit\n' > "$1/.bash_history"
	printf '#!/bin/sh\nset -e\necho "<?php require \"boot.php\";" > "$1/index.php"\n' > "$1/htdocs/deploy.sh"
	chmod -R a+rX "$1"
}

# native_fixture <app-dir>: global functions named like ones PHP added in 8.4, 8.5 and 8.6, unguarded, guarded by function_exists() on their name or a PHP_VERSION_ID bound below them (as in a Symfony polyfill bootstrap), in a namespace or as a method, or in a block that guards nothing (a braced global namespace, try, if ( true ), an include guard, a check on another name or a bound above, another function's body, an early return on the version); classes and interfaces named like ones PHP added in 8.1, 8.3 and 8.5, unguarded, guarded by the check that sees them or a PHP_VERSION_ID bound below them, by the wrong check or a bound above, or in a namespace; and declarations fatal on every version (a built-in, a function declared twice), also after one of a function PHP added in 8.4.
native_fixture() {
	local p="$1/htdocs/wp-content/plugins/p"
	wp_core "$1/htdocs" 6.8.3
	php_file "$p/p.php" '/* Plugin Name: P */'
	php_file "$p/find.php" 'function array_find( $a, $f ) { return null; }'
	# PHP 8.4 prints a deprecation for the first function while compiling, before the redeclare.
	php_file "$p/legacy.php" 'function p_old( array $x = null ) {}
function array_find( $a, $f ) { return null; }'
	php_file "$p/first.php" 'if ( function_exists( "array_first" ) ) { return; }
function Array_First( $a ) { return null; }'
	php_file "$p/clamp.php" 'function clamp( $v, $min, $max ) { return $v; }'
	php_file "$p/guarded.php" 'if ( ! function_exists( "array_last" ) ) {
	function array_last( $a ) { return null; }
}'
	php_file "$p/alt.php" 'if ( ! function_exists( "array_last" ) ) :
	function array_last( $a ) { return null; }
endif;'
	php_file "$p/ns.php" 'namespace P;
function array_first( $a ) { return null; }'
	php_file "$p/method.php" 'class C { function array_first( $a ) { return null; } }'
	php_file "$p/strlen.php" 'function strlen( $s ) { return 0; }'
	php_file "$p/twice.php" 'function p_twice() {}
function p_twice() {}'
	php_file "$p/fq.php" "if ( ! \\function_exists( 'Array_Last' ) ) {
	function array_last( \$a ) { return null; }
}"
	php_file "$p/elseif.php" 'if ( false ) {
} elseif ( ! function_exists( "array_last" ) ) {
	function array_last( $a ) { return null; }
}'
	php_file "$p/nsbrace.php" 'namespace {
	function array_first( $a ) { return null; }
}'
	php_file "$p/try.php" 'try {
	function array_first( $a ) { return null; }
} catch ( Error $e ) {}'
	php_file "$p/iftrue.php" 'if ( true ) {
	function array_last( $a ) { return null; }
}'
	php_file "$p/defined.php" 'if ( ! defined( "P_HELPERS" ) ) {
	define( "P_HELPERS", 1 );
	function array_last( $a ) { return null; }
}'
	php_file "$p/nested.php" 'function p_setup() {
	function array_first( $a ) { return null; }
}'
	php_file "$p/other.php" 'if ( ! function_exists( "array_first" ) ) {
	function array_last( $a ) { return null; }
}'
	php_file "$p/verguard.php" 'if ( \PHP_VERSION_ID < 80500 ) {
	function array_first( $a ) { return null; }
}'
	php_file "$p/verhigh.php" 'if ( PHP_VERSION_ID < 80600 ) {
	function array_last( $a ) { return null; }
}'
	php_file "$p/earlyver.php" 'if ( PHP_VERSION_ID >= 80500 ) {
	return;
}
function array_first( $a ) { return null; }'
	php_file "$p/sfboot.php" "if ( \\PHP_VERSION_ID >= 80500 ) {
	return;
}
if ( ! function_exists( 'array_last' ) ) {
	function array_last( array \$array ) { return null; }
}"
	php_file "$p/override.php" 'class Override {}'
	php_file "$p/overrideguard.php" "if ( ! class_exists( 'Override' ) ) {
	final class Override {}
}"
	php_file "$p/stub.php" 'if ( \PHP_VERSION_ID < 80300 ) {
	final class Override {}
}'
	php_file "$p/stublate.php" 'if ( PHP_VERSION_ID < 80400 ) {
	final class Override {}
}'
	php_file "$p/nodiscard.php" 'final class NoDiscard {}'
	php_file "$p/nodiscardguard.php" 'if ( ! class_exists( "NoDiscard", false ) ) {
	final class NoDiscard {}
}'
	php_file "$p/nsclass.php" 'namespace P;
class Override {}
final class NoDiscard {}'
	php_file "$p/unitenum.php" "if ( ! class_exists( 'UnitEnum' ) ) {
	interface UnitEnum {}
}"
	php_file "$p/backedenum.php" "if ( ! interface_exists( 'BackedEnum' ) ) {
	interface BackedEnum {}
}"
	php_file "$p/poly.php" 'function array_find( $a, $f ) { return null; }
function str_contains( $h, $n ) { return false; }'
	php_file "$p/polytwice.php" 'function array_find( $a, $f ) { return null; }
function p_poly() {}
function p_poly() {}'
	chmod -R a+rX "$1"
}

# relshared_fixture <app-dir>: a php CI/CD site, htdocs/current -> releases/5, with a shared/ dir kept in releases/ that
# the live release requires; releases/4 is an old release; releases/3 has a directory where the live one has index.php.
relshared_fixture() {
	local r="$1/htdocs/releases"
	php_file "$r/5/public/index.php" 'require __DIR__ . "/../../shared/lib.php";'
	php_file "$r/4/public/index.php" 'each( $a );'
	php_file "$r/shared/lib.php" 'each( $a );'
	mkdir -p "$r/3/public/index.php" && php_file "$r/3/lib.php" 'each( $a );'
	ln -s releases/5 "$1/htdocs/current"
	chmod -R a+rX "$1"
}

# contentout_fixture <app-dir> <shared|away|app|mount>: wp-content links out of the WordPress directory, with code beside its target: a shared/ dir of a release layout, a dir beside htdocs, a dir inside htdocs, or a mount (<app-dir>-mnt, at /mnt/shared in run.sh).
contentout_fixture() {
	local a=$1 h="$1/htdocs" c
	case $2 in
		shared)
			wp_core "$h/releases/3" 6.8.3
			c="$h/shared"
			ln -s ../../shared/wp-content "$h/releases/3/wp-content"
			ln -s ../../shared/wp-config.php "$h/releases/3/wp-config.php"
			php_file "$c/wp-config.php" "require __DIR__ . '/vendor/acme/x.php';"
			php_file "$c/vendor/acme/x.php" 'each( $a );'
			php_file "$c/lib.php" 'each( $a );'
			ln -s releases/3 "$h/current"
			;;
		away)
			wp_core "$h" 6.8.3
			c="$a/content"
			ln -s /var/www/content/wp-content "$h/wp-content"
			php_file "$c/lib/x.php" 'each( $a );'
			;;
		app)
			wp_core "$h" 6.8.3
			c="$h/app/content"
			ln -s app/content/wp-content "$h/wp-content"
			php_file "$h/app/vendor/x.php" 'each( $a );'
			php_file "$h/app/bootstrap.php" 'each( $a );'
			;;
		mount)
			wp_core "$h" 6.8.3
			c="$a-mnt"
			ln -s /mnt/shared/wp-content "$h/wp-content"
			php_file "$c/lib/x.php" 'each( $a );'
			chmod -R a+rX "$c"
			;;
	esac
	php_file "$c/wp-content/plugins/p/p.php" '/* Plugin Name: P */'
	chmod -R a+rX "$a"
}

# inialias_fixture <app-dir>: a php site whose .user.ini, prepending a file the scan doesn't read, has a code-named hard link listed before it.
inialias_fixture() {
	local h="$1/htdocs"
	php_file "$h/index.php" 'echo 1;'
	mkdir -p "$h/alias" && printf 'notes\n' > "$h/alias/pre.txt"
	printf 'auto_prepend_file = /var/www/htdocs/alias/pre.txt\n' > "$h/alias/.user.ini"
	ln "$h/alias/.user.ini" "$h/alias/-.php"
	chmod -R a+rX "$1"
}

# datacap_fixture <app-dir>: a `<?php exit; ?>` data file over 8 MiB in uploads/cache/.
datacap_fixture() {
	local u="$1/htdocs/wp-content/uploads/cache"
	wp_core "$1/htdocs" 6.8.3
	mkdir -p "$u"
	{ printf '<?php exit; ?>'; head -c 9437184 /dev/zero | tr '\0' a; } > "$u/x.php"
	chmod -R a+rX "$1"
}

# pharslow_fixture <app-dir>: a site holding a phar, and a sparse 64 GiB code file read for a phar reference.
pharslow_fixture() {
	local p="$1/htdocs/wp-content/plugins/p"
	wp_core "$1/htdocs" 6.8.3
	php_file "$p/p.php" '/* Plugin Name: P */'
	printf '<?php __HALT_COMPILER();' > "$1/htdocs/wp-cli.phar"
	printf '<?php\n' > "$p/big.php"
	truncate -s 64G "$p/big.php"
	chmod -R a+rX "$1"
}

# burst_fixture <app-dir>: a php site with 400 small files and 2 broken ones, so each batch's lint fails and every file of it is linted on its own, one quick run after another.
burst_fixture() {
	local h="$1/htdocs" i
	for i in $(seq -w 400); do php_file "$h/lib/f$i.php" "echo '$i';"; done
	printf '<?php\n#[Production]\ndefine( "A", 1 );\n' > "$h/lib/f100x.php"
	printf '<?php\n#[Production]\ndefine( "B", 1 );\n' > "$h/lib/f300x.php"
	chmod -R a+rX "$1"
}

# dirlinks_fixture <app-dir>: a php site with one file and 12,000 links to empty directories below its doc root, and no .user.ini.
dirlinks_fixture() {
	local h="$1/htdocs"
	php_file "$h/index.php" "echo 1;"
	mkdir -p "$h/l"
	(cd "$h" && seq 12000 | sed 's#^#d/#' | xargs mkdir -p && seq 12000 | sed 's#^#../d/#' | xargs ln -s -t l)
	chmod -R a+rX "$1"
}

# slowlint_fixture <app-dir>: a php site whose only code is a template-named file starting with `<?php`, so large that its own lint outlasts the scan's deadline.
slowlint_fixture() {
	mkdir -p "$1/htdocs"
	{ printf '<?php\n'; awk 'BEGIN { for ( i = 0; i < 3500000; i++ ) print "$a = 1 + 2;" }'; } > "$1/htdocs/big.tpl"
	chmod -R a+rX "$1"
}

# wpextra_fixture <dir> <dir|parent>: WordPress in <dir>/srv, which run.sh mounts at /srv/wp, and <dir>/app/htdocs a link to it (dir) or to its public/ (parent, wp-config.php one level up); wp-config.php has an error.
wpextra_fixture() {
	local w="$1/srv"
	[ "$2" = parent ] && w="$1/srv/public"
	wp_core "$w" 6.8.3
	php_file "$w/wp-content/plugins/p/p.php" '/* Plugin Name: P */'
	php_file "$1/srv/wp-config.php" 'each( $a );'
	mkdir -p "$1/app"
	ln -s "/srv/wp${w#"$1/srv"}" "$1/app/htdocs"
	chmod -R a+rX "$1"
}

# contentold_fixture <app-dir>: a WordPress CI/CD site, htdocs/current -> releases/3, whose wp-content links into the previous release, where a plugin has an error.
contentold_fixture() {
	local h="$1/htdocs" r
	for r in 2 3; do wp_core "$h/releases/$r" 6.8.3 && php_file "$h/releases/$r/index.php" 'echo 1;'; done
	php_file "$h/releases/2/wp-content/plugins/p/p.php" '/* Plugin Name: P */
each( $a );'
	ln -s ../2/wp-content "$h/releases/3/wp-content"
	ln -s releases/3 "$h/current"
	chmod -R a+rX "$1"
}

# relname_fixture <app-dir> <noindex|stub>: a php CI/CD site, htdocs/current -> releases/2, whose code requires releases/shared/config.php (an error); the releases serve index.html (noindex) or index.php, and shared/ holds an index.php stub too (stub).
relname_fixture() {
	local r="$1/htdocs/releases" n
	for n in 1 2; do
		php_file "$r/$n/api/ping.php" 'require __DIR__ . "/../../shared/config.php";'
		if [ "$2" = noindex ]; then printf '<p>hi</p>\n' > "$r/$n/index.html"; else php_file "$r/$n/index.php" 'echo 1;'; fi
	done
	php_file "$r/shared/config.php" 'each( $a );'
	[ "$2" = stub ] && php_file "$r/shared/index.php" '// Silence is golden.'
	ln -s releases/2 "$1/htdocs/current"
	chmod -R a+rX "$1"
}

# coreout_fixture <dir>: <dir>/app's wp-admin links to /srv/core, which run.sh mounts from <dir>/core (not an extra root), holding a .user.ini.
coreout_fixture() {
	wp_core "$1/app/htdocs" 6.8.3
	rm -rf "$1/app/htdocs/wp-admin"
	ln -s /srv/core "$1/app/htdocs/wp-admin"
	mkdir -p "$1/core/sub"
	printf 'auto_prepend_file = /srv/core/x.php\n' > "$1/core/sub/.user.ini"
	chmod -R a+rX "$1"
}

# sparse_fixture <app-dir> <ini|version>: a php site with a 16 GiB sparse .user.ini, or a WordPress install below it with a 16 GiB sparse version.php.
sparse_fixture() {
	php_file "$1/htdocs/index.php" 'echo 1;'
	if [ "$2" = ini ]; then
		truncate -s 16G "$1/htdocs/.user.ini"
	else
		wp_core "$1/htdocs/blog" 6.8.3
		truncate -s 16G "$1/htdocs/blog/wp-includes/version.php"
	fi
	chmod -R a+rX "$1"
}

# lintnames_fixture <app-dir>: a php site with files the lint fails: templates and stubs that start with `<?php` but aren't named as code, templates with text before their tag under the names PHP apps include, names PHP reserved after 8.0, a function declared twice, and a broken code file.
lintnames_fixture() {
	local h="$1/htdocs" e
	php_file "$h/vendor/x/stubs/class.stub" 'namespace {{ namespace }};
class {{ class }} {}'
	php_file "$h/vendor/phpunit/templates/method.tpl" 'function {methodName}() {}'
	for e in thtml pht phps php3 php4 php6 php8 view xhtml; do
		mkdir -p "$h/views" && printf '<html>\n<?php\n#[ old style comment\n$x = 1;\n?>\n' > "$h/views/header.$e"
	done
	php_file "$h/ro.php" 'class Readonly {}'
	php_file "$h/nv.php" 'class Never {}'
	php_file "$h/nw.php" '$x = new Readonly();'
	php_file "$h/tw.php" 'function p_tw() {}
function p_tw() {}'
	printf '<?php\n#[Production]\ndefine( "A", 1 );\n' > "$h/broken.php"
	chmod -R a+rX "$1"
}

# shorttag_fixture <app-dir>: a php site with `<?` blocks, which run only where short_open_tag is on: in a code file, and in a template that starts with one; and an XML file.
shorttag_fixture() {
	local h="$1/htdocs"
	php_file "$h/index.php" 'echo 1;'
	printf '<html>\n<? $x = each( $a ); ?>\n</html>\n' > "$h/short.php"
	mkdir -p "$h/views" && printf '<? $y = each( $b ); ?>\n' > "$h/views/short.tpl"
	printf '<?xml version="1.0"?>\n<schema/>\n' > "$h/views/schema.xsd"
	# Short tags on, only an XML declaration (`<?xml` and a space) is text: `<?xmlwriter_open_memory();` runs.
	printf '<?xmlwriter_open_memory(); $z = each( $c ); ?>\n' > "$h/views/xmlcall.tpl"
	# An XML processing instruction: with short tags off, a file with no code that is checked and gives nothing.
	printf '<?xml version="1.0"?>\n<?xml-stylesheet href="x.xsl" type="text/xsl"?>\n<schema/>\n' > "$h/views/style.xsd"
	chmod -R a+rX "$1"
}

# nativetables_fixture <app-dir>: a php site declaring names PHP added in 8.0 and 8.3 where nothing guards them: classes and an interface at the top, functions in an include guard and in another function's body; and a class Attribute.
nativetables_fixture() {
	local h="$1/htdocs"
	php_file "$h/valueerror.php" 'class ValueError extends Exception {}'
	php_file "$h/stringable.php" 'interface Stringable {}'
	php_file "$h/dateerror.php" 'class DateError extends Error {}'
	php_file "$h/contains.php" 'if ( ! defined( "P_HELPERS" ) ) {
	function str_contains( $h, $n ) { return false; }
}'
	php_file "$h/starts.php" 'function p_boot() {
	function str_starts_with( $h, $n ) { return false; }
}'
	php_file "$h/attribute.php" 'class Attribute { public $name; }'
	chmod -R a+rX "$1"
}

# polyfill_fixture <app-dir>: a php site vendoring real symfony/polyfill files (tests/symfony-polyfill, MIT): stubs that declare only below a PHP version, and polyfill-uuid's bootstrap85.php, which only PHP 8.5 loads; and look-alikes PHP would load: a reserved namespace declaring a native name, a stub gated a version too late, that bootstrap85.php required unconditionally or from 8.4.
polyfill_fixture() {
	local v="$1/htdocs/vendor" d
	mkdir -p "$v/symfony" "$v/composer" && cp -R "$HERE/symfony-polyfill/." "$v/symfony/"
	echo '{"packages":[]}' > "$v/composer/installed.json"
	php_file "$v/acme/random/Engine.php" 'namespace Random;
class Engine {}'
	php_file "$v/acme/pdo/Mysql.php" 'namespace Pdo;
if ( \PHP_VERSION_ID < 80500 ) {
	class Mysql {}
}'
	for d in always from84; do mkdir -p "$v/acme/$d" && cp "$HERE/symfony-polyfill/polyfill-uuid/bootstrap85.php" "$v/acme/$d/"; done
	php_file "$v/acme/always/bootstrap.php" "require __DIR__ . '/bootstrap85.php';"
	php_file "$v/acme/from84/bootstrap.php" "if ( \\PHP_VERSION_ID >= 80400 ) {
	require __DIR__ . '/bootstrap85.php';
}"
	# A string with a quote in it before the gated require, and before an ungated one beside it.
	for d in quoted quotedgate; do mkdir -p "$v/acme/$d" && cp "$HERE/symfony-polyfill/polyfill-uuid/bootstrap85.php" "$v/acme/$d/"; done
	php_file "$v/acme/quoted/gate.php" "if ( \\PHP_VERSION_ID >= 80500 ) {
	require __DIR__ . '/bootstrap85.php';
}"
	php_file "$v/acme/quoted/other.php" "\$n = \"it's\";
require __DIR__ . '/bootstrap85.php';"
	php_file "$v/acme/quotedgate/gate.php" "\$n = \"it's\";
if ( \\PHP_VERSION_ID >= 80500 ) {
	require __DIR__ . '/bootstrap85.php';
}"
	# A gate that 8.4.1 passes, a version_compare() gate, and siblings the gate check can't read.
	for d in gate841 gatevc bigsib unreadsib; do mkdir -p "$v/acme/$d" && cp "$HERE/symfony-polyfill/polyfill-uuid/bootstrap85.php" "$v/acme/$d/"; done
	php_file "$v/acme/gate841/bootstrap.php" "if ( \\PHP_VERSION_ID >= 80401 ) {
	require __DIR__ . '/bootstrap85.php';
}"
	php_file "$v/acme/gatevc/bootstrap.php" "if ( version_compare( PHP_VERSION, '8.5', '>=' ) ) {
	require __DIR__ . '/bootstrap85.php';
}"
	for d in bigsib unreadsib; do
		php_file "$v/acme/$d/bootstrap.php" "if ( \\PHP_VERSION_ID >= 80500 ) {
	require __DIR__ . '/bootstrap85.php';
}"
	done
	{ printf '<?php\n'; head -c 1100000 /dev/zero | tr '\0' ' '; printf "\nrequire __DIR__ . '/bootstrap85.php';\n"; } > "$v/acme/bigsib/load.php"
	php_file "$v/acme/unreadsib/load.php" "require __DIR__ . '/bootstrap85.php';"
	# A gated file Composer's autoloader also loads, as its files list names it.
	mkdir -p "$v/acme/autoloaded" && cp "$HERE/symfony-polyfill/polyfill-uuid/bootstrap85.php" "$v/acme/autoloaded/"
	php_file "$v/acme/autoloaded/bootstrap.php" "if ( \\PHP_VERSION_ID >= 80500 ) {
	require __DIR__ . '/bootstrap85.php';
}"
	php_file "$v/composer/autoload_files.php" "\$vendorDir = dirname(__DIR__);
return array(
    'a1' => \$vendorDir . '/acme/autoloaded/bootstrap.php',
    'a2' => \$vendorDir . '/acme/autoloaded/bootstrap85.php',
);"
	# A gate naming a file that isn't code.
	php_file "$v/acme/gatetxt/bootstrap.php" "if ( \\PHP_VERSION_ID >= 80500 ) {
	require __DIR__ . '/notes.txt';
}"
	printf '<?php\n$x = 1 |> strlen(...);\n' > "$v/acme/gatetxt/broken.php"
	chmod -R a+rX "$1"
	chmod 0 "$v/acme/unreadsib/load.php"
}
# autoloadunknown_fixture <app-dir> big|unread: a gated bootstrap85.php that an autoload_files.php naming it may load on every version, but the list is over 1 MiB or unreadable.
autoloadunknown_fixture() {
	local v="$1/htdocs/vendor"
	mkdir -p "$v/composer" "$v/acme/boot" && cp "$HERE/symfony-polyfill/polyfill-uuid/bootstrap85.php" "$v/acme/boot/"
	echo '{"packages":[]}' > "$v/composer/installed.json"
	php_file "$v/acme/boot/bootstrap.php" "if ( \\PHP_VERSION_ID >= 80500 ) {
	require __DIR__ . '/bootstrap85.php';
}"
	{ printf '<?php\n'; if [ "$2" = big ]; then head -c 1100000 /dev/zero | tr '\0' ' '; fi
		printf "\$vendorDir = dirname(__DIR__);\nreturn array( 'b1' => \$vendorDir . '/acme/boot/bootstrap85.php' );\n"
	} > "$v/composer/autoload_files.php"
	chmod -R a+rX "$1"
	if [ "$2" = unread ]; then chmod 0 "$v/composer/autoload_files.php"; fi
}
# short_open_tag off in the doc root's .user.ini (on <app>/htdocs/sub/.user.ini too with a second argument).
shortrootoff_fixture() {
	local h="$1/htdocs" f
	mkdir -p "$h/sub" && printf 'short_open_tag = Off\n' > "$h/.user.ini"
	if [ -n "${2:-}" ]; then printf 'short_open_tag = On\n' > "$h/sub/.user.ini"; fi
	for f in top.php sub/on.php; do printf '<html>\n<? $x = each( $a ); ?>\n' > "$h/$f"; done
	chmod -R a+rX "$1"
}
# Mis-cased keys in the doc root's .user.ini, which PHP ignores: the default holds and nothing is prepended.
shortcase_fixture() {
	local h="$1/htdocs"
	mkdir -p "$h" && printf 'Short_Open_Tag = Off\nAuto_Prepend_File = /var/www/none.php\n' > "$h/.user.ini"
	printf '<html>\n<? $x = each( $a ); ?>\n' > "$h/top.php"
	chmod -R a+rX "$1"
}
# shortlink_fixture <app-dir> <dir> <On|Off>: the doc root htdocs/public links to <dir>/public, whose .user.ini sets short_open_tag; the walk may reach either name first.
shortlink_fixture() {
	local h="$1/htdocs"
	mkdir -p "$h/$2/public" && ln -s "$2/public" "$h/public"
	printf 'short_open_tag = %s\n' "$3" > "$h/$2/public/.user.ini"
	printf '<html>\n<? $x = each( $a ); ?>\n' > "$h/$2/public/view.php"
	chmod -R a+rX "$1"
}
# WordPress whose plugin p links to /var/www/shared/p, outside htdocs, where a .user.ini turns short tags on.
shortwplink_fixture() {
	local h="$1/htdocs"
	wp_core "$h" 6.8.3
	mkdir -p "$1/shared/p" "$h/wp-content/plugins" && ln -s ../../../shared/p "$h/wp-content/plugins/p"
	printf 'short_open_tag = On\n' > "$1/shared/p/.user.ini"
	php_file "$1/shared/p/p.php" '/* Plugin Name: P */'
	printf '<html>\n<? $x = each( $a ); ?>\n' > "$1/shared/p/view.php"
	chmod -R a+rX "$1"
}
# shortshared_fixture <app-dir> <dir>: htdocs/public/shared links to htdocs/<dir>, whose .user.ini turns short tags on for scripts requested through the link.
shortshared_fixture() {
	local h="$1/htdocs"
	mkdir -p "$h/public" "$h/$2" && ln -s "../$2" "$h/public/shared"
	printf 'short_open_tag = On\n' > "$h/$2/.user.ini"
	printf '<html>\n<? $x = each( $a ); ?>\n' > "$h/$2/view.php"
	chmod -R a+rX "$1"
}
# shortinilink_fixture <app-dir> <On|Off>: the doc root htdocs/public's .user.ini links to htdocs/app/.user.ini, which sets short_open_tag and which the walk reads first.
shortinilink_fixture() {
	local h="$1/htdocs"
	mkdir -p "$h/app" "$h/public" && printf 'short_open_tag = %s\n' "$2" > "$h/app/.user.ini"
	ln -s ../app/.user.ini "$h/public/.user.ini"
	printf '<html>\n<? $x = each( $a ); ?>\n' > "$h/public/view.php"
	chmod -R a+rX "$1"
}
# userinc_fixture <app-dir> <include_path> [<dir> [ini|up]]: release 2 is current and release 1 previous; release 2's <dir>/.user.ini (public by default) sets include_path, and only release 1 has lib/x.php. `ini` links public/.user.ini to it, `up` links public/up to release 2.
userinc_fixture() {
	local h="$1/htdocs"
	mkdir -p "$h/releases/1/lib" "$h/releases/1/public" "$h/releases/2/lib" "$h/releases/2/public"
	ln -s releases/2 "$h/current" && ln -s releases/1 "$h/previous"
	printf 'include_path = "%s"\n' "$2" > "$h/releases/2/${3:-public}/.user.ini"
	case ${4:-} in
		ini) ln -s ../.user.ini "$h/releases/2/public/.user.ini" ;;
		up) ln -s .. "$h/releases/2/public/up" ;;
	esac
	php_file "$h/releases/2/public/index.php" 'require "x.php";'
	php_file "$h/releases/1/public/index.php" 'echo 1;'
	php_file "$h/releases/1/lib/x.php" '$a = [ 1 ]; each( $a );'
	chmod -R a+rX "$1"
}
# shortup_fixture <app-dir> <doc-root>: <doc-root>/up links to its parent, whose app/.user.ini turns short tags on for scripts requested through the link.
shortup_fixture() {
	local a
	a=$(dirname "$1/$2")/app
	mkdir -p "$1/$2" "$a" && ln -s .. "$1/$2/up"
	printf 'short_open_tag = On\n' > "$a/.user.ini"
	printf '<html>\n<? $x = each( $a ); ?>\n' > "$a/view.php"
	chmod -R a+rX "$1"
}
# uiniold_fixture <app-dir> <On|prepend> [shared]: release 2 is current and release 1 left out; release 2's public/.user.ini links to release 1's (or to shared/.user.ini), which turns short tags on or prepends release 1's prepend.php.
uiniold_fixture() {
	local h="$1/htdocs" ini='short_open_tag = On'
	mkdir -p "$h/releases/1/public" "$h/releases/2/public" "$h/shared"
	ln -s releases/2 "$h/current"
	[ "$2" = prepend ] && ini='auto_prepend_file = /var/www/htdocs/releases/1/prepend.php'
	if [ -n "${3:-}" ]; then
		printf '%s\n' "$ini" > "$h/shared/.user.ini" && ln -s ../../../shared/.user.ini "$h/releases/2/public/.user.ini"
	else
		printf '%s\n' "$ini" > "$h/releases/1/public/.user.ini" && ln -s ../../1/public/.user.ini "$h/releases/2/public/.user.ini"
	fi
	php_file "$h/releases/1/public/index.php" 'echo 1;'
	php_file "$h/releases/1/prepend.php" '$a = [ 1 ]; each( $a );'
	php_file "$h/releases/2/public/index.php" 'echo 2;'
	printf '<html>\n<? $a = [ 1 ]; each( $a ); ?>\n' > "$h/releases/2/public/view.php"
	chmod -R a+rX "$1"
}
# rellink_fixture <app-dir> <rels|up|project>: php_release_fixture with shared/rels -> ../releases, shared/up -> .., or htdocs a link to project/, through which nginx serves.
rellink_fixture() {
	php_release_fixture "$1" real
	case $2 in
		rels) ln -s ../releases "$1/htdocs/shared/rels" ;;
		up) ln -s .. "$1/htdocs/shared/up" ;;
		project) mv "$1/htdocs" "$1/project" && ln -s project "$1/htdocs" ;;
	esac
}
# sub/.user.ini turns short tags on; page.php's `<?` block hides a `<?php` block from PHP when short tags are on, and requests outside sub/ run it with them off.
shorthide_fixture() {
	local h="$1/htdocs"
	mkdir -p "$h/sub" && printf 'short_open_tag = On\n' > "$h/sub/.user.ini"
	printf '<html>\n<? /* ?>\n<?php $a = [ 1 ]; each( $a ); /* */ ?>\n</html>\n' > "$h/page.php"
	chmod -R a+rX "$1"
}
# gatechain_fixture <app-dir>: package files loaded only from the next minors on through if/elseif chains (PHP 8.4 syntax in x.php, a PHP 8.2 class in b81.php), and loads that don't gate them.
gatechain_fixture() {
	local v="$1/htdocs/vendor" d
	local hooks='class P_H { public int $x { get => 1; } }'
	mkdir -p "$v/composer" && echo '{"packages":[]}' > "$v/composer/installed.json"
	for d in own php84 low nonver elseonly dir2 dirdir dotdot deep array arraysub unread unreadsub; do php_file "$v/acme/$d/x.php" "$hooks"; done
	php_file "$v/acme/own/load.php" "if ( \\PHP_VERSION_ID >= 80400 ) { } elseif ( \\PHP_VERSION_ID >= 80100 ) { require __DIR__ . '/x.php'; }"
	php_file "$v/acme/php84/stubs/x.php" "if ( \\PHP_VERSION_ID < 80100 ) { } elseif ( \\PHP_VERSION_ID < 80400 ) { require dirname( __DIR__ ) . '/x.php'; }"
	php_file "$v/acme/low/load.php" "if ( \\PHP_VERSION_ID < 80000 ) { } elseif ( \\PHP_VERSION_ID < 80400 ) { require __DIR__ . '/x.php'; }"
	php_file "$v/acme/nonver/load.php" "if ( function_exists( 'p_x' ) ) { } elseif ( \\PHP_VERSION_ID < 80400 ) { require __DIR__ . '/x.php'; }"
	php_file "$v/acme/elseonly/load.php" "if ( \\PHP_VERSION_ID < 80100 ) { } else { require __DIR__ . '/x.php'; }"
	php_file "$v/acme/dir2/sub/load.php" "if ( \\PHP_VERSION_ID >= 80100 ) { require dirname( __DIR__, 2 ) . '/x.php'; }"
	php_file "$v/acme/dirdir/sub/load.php" "if ( \\PHP_VERSION_ID >= 80100 ) { require dirname( dirname( __DIR__ ) ) . '/x.php'; }"
	php_file "$v/acme/dotdot/sub/load.php" "if ( \\PHP_VERSION_ID >= 80100 ) { require __DIR__ . '/../x.php'; }"
	php_file "$v/acme/deep/a/b/load.php" "if ( \\PHP_VERSION_ID >= 80100 ) { require dirname( dirname( __DIR__ ) ) . '/x.php'; }"
	for d in array arraysub unread unreadsub; do php_file "$v/acme/$d/load.php" "if ( \\PHP_VERSION_ID >= 80100 ) { require __DIR__ . '/x.php'; }"; done
	php_file "$v/acme/array/list.php" "\$files = [ 'x.php' ];"
	php_file "$v/acme/arraysub/sub/list.php" "\$files = [ 'x.php' ];"
	php_file "$v/acme/unread/other.php" '$a = 1;'
	php_file "$v/acme/unreadsub/sub/other.php" '$a = 1;'
	php_file "$v/acme/b81/bootstrap.php" "if ( \\PHP_VERSION_ID >= 80100 ) { return require __DIR__ . '/b81.php'; }"
	php_file "$v/acme/b81/b81.php" '$r = new \Random\Randomizer();'
	# A gated file's classes go with its findings: the site's own new Fiber stays reported.
	php_file "$v/acme/decl/load.php" "if ( \\PHP_VERSION_ID >= 80100 ) { require __DIR__ . '/fiber.php'; }"
	php_file "$v/acme/decl/fiber.php" 'class Fiber {}
$r = new \Random\Randomizer();'
	php_file "$1/htdocs/fiber.php" '$f = new Fiber( function () {} );'
	# The php84 shape in app code.
	php_file "$1/htdocs/app/x.php" "$hooks"
	php_file "$1/htdocs/app/stubs/x.php" "if ( \\PHP_VERSION_ID < 80100 ) { } elseif ( \\PHP_VERSION_ID < 80400 ) { require dirname( __DIR__ ) . '/x.php'; }"
	chmod -R a+rX "$1"
	chmod 0 "$v/acme/unread/other.php" "$v/acme/unreadsub/sub/other.php"
}
# Syntax only some targets reject, also inside a file whose code runs only below the target.
targetlint_fixture() {
	local h="$1/htdocs"
	php_file "$h/globals.php" 'function p_g() { $GLOBALS = []; }'
	php_file "$h/statics.php" 'function p_s() { static $a; static $a; }'
	php_file "$h/readonly.php" 'class Readonly {}'
	php_file "$h/newro.php" '$x = new Readonly();'
	php_file "$h/inert.php" 'if ( \PHP_VERSION_ID < 80000 ) {
	function p_i() { $GLOBALS = []; }
}'
	chmod -R a+rX "$1"
}
# Code generator templates in Composer packages, and the same names outside a Composer vendor dir.
pkgtpl_fixture() {
	local h="$1/htdocs"
	mkdir -p "$h/vendor/composer" && echo '{"packages":[]}' > "$h/vendor/composer/installed.json"
	php_file "$h/vendor/laravel/framework/src/Illuminate/Foundation/Console/stubs/model.stub" 'namespace {{ namespace }};

class {{ class }} extends Model {}'
	php_file "$h/vendor/phpunit/phpunit/src/Framework/MockObject/Generator/templates/proxied_method.tpl" '{modifier} function {reference}{method_name}({arguments_decl}){return_declaration} {}'
	php_file "$h/lib/stubs/model.stub" 'namespace {{ namespace }};'
	php_file "$h/vendor/acme/x/views/page.tpl" 'echo 1 |> strlen(...);'
	# A package that ships its own Composer vendor dir, in a copied vendor dir that isn't Composer's.
	mkdir -p "$h/lib/vendor/acme/pkg/vendor/composer" && echo '{"packages":[]}' > "$h/lib/vendor/acme/pkg/vendor/composer/installed.json"
	php_file "$h/lib/vendor/acme/pkg/vendor/local/tool/templates/y.tpl" 'echo 1 |> strlen(...);'
	php_file "$h/index.php" 'echo 1;'
	chmod -R a+rX "$1"
}
# tplalias_fixture <app-dir>: a package template hard-linked as htdocs/x.php, and a template in a vendor dir nested in the package, which only the outer vendor dir makes Composer's.
tplalias_fixture() {
	local h="$1/htdocs"
	mkdir -p "$h/vendor/composer" && echo '{"packages":[]}' > "$h/vendor/composer/installed.json"
	php_file "$h/vendor/acme/pkg/templates/x.tpl" 'echo 1;'
	ln "$h/vendor/acme/pkg/templates/x.tpl" "$h/x.php"
	php_file "$h/vendor/acme/pkg/vendor/local/tool/templates/y.tpl" 'echo 2;'
	chmod -R a+rX "$1"
}
# symfony/polyfill's old unguarded stubs, its current guarded Attribute, and a site's own Attribute.
oldstubs_fixture() {
	local v="$1/htdocs/vendor/symfony"
	php_file "$v/polyfill-php80/Resources/stubs/ValueError.php" 'class ValueError extends Error {}'
	php_file "$v/polyfill-php80/Resources/stubs/Attribute.php" '#[Attribute(Attribute::TARGET_CLASS)]
final class Attribute {}'
	php_file "$v/polyfill-php81/Resources/stubs/ReturnTypeWillChange.php" '#[Attribute(Attribute::TARGET_METHOD)]
final class ReturnTypeWillChange {}'
	php_file "$1/htdocs/vendor/acme/attr/Attribute.php" 'if ( \PHP_VERSION_ID < 80000 ) {
	final class Attribute {}
}'
	php_file "$1/htdocs/app/Attribute.php" 'final class Attribute {}'
	chmod -R a+rX "$1"
}
# Classes PHP added later that the site declares itself where that runs on the target, and ones it doesn't.
declared_fixture() {
	local h="$1/htdocs"
	php_file "$h/vendor/symfony/polyfill-php83/Resources/stubs/DateError.php" 'if ( \PHP_VERSION_ID < 80300 ) {
	class DateError extends Error {}
}'
	php_file "$h/vendor/symfony/polyfill-php83/Resources/stubs/DateRangeError.php" 'if ( \PHP_VERSION_ID < 80300 ) {
	class DateRangeError extends DateError {}
}'
	php_file "$h/vendor/symfony/polyfill-php82/Resources/stubs/Random/RandomError.php" 'namespace Random;
if ( \PHP_VERSION_ID < 80200 ) {
	class RandomError extends \Error {}
}'
	php_file "$h/vendor/symfony/polyfill-php82/Resources/stubs/Random/BrokenRandomEngineError.php" 'namespace Random;
if ( \PHP_VERSION_ID < 80200 ) {
	class BrokenRandomEngineError extends RandomError {}
}'
	php_file "$h/vendor/symfony/polyfill-php82/Resources/stubs/Random/CryptoSafeEngine.php" 'namespace Random;
if ( \PHP_VERSION_ID < 80200 ) {
	interface CryptoSafeEngine {}
}'
	php_file "$h/vendor/symfony/polyfill-php82/Resources/stubs/Random/Engine/Secure.php" 'namespace Random\Engine;
if ( \PHP_VERSION_ID < 80200 ) {
	final class Secure implements \Random\CryptoSafeEngine {}
}'
	php_file "$h/app/random.php" '$r = new \Random\Randomizer();'
	php_file "$h/app/use.php" '$e = new DateRangeError();'
	php_file "$h/app/fiber.php" '$f = new Fiber( function () {} );'
	php_file "$h/app/late.php" 'if ( \PHP_VERSION_ID >= 80100 ) {
	class Fiber {}
}'
	php_file "$h/app/inner.php" 'function p_d() {
	class Fiber {}
}'
	chmod -R a+rX "$1"
}
# Code a file runs before or around the version test the rest of it is wrapped in.
inertedge_fixture() {
	local h="$1/htdocs"
	php_file "$h/left.php" 'if ( each( $a ) && \PHP_VERSION_ID < 80000 ) {
}'
	printf '<?php use Foo\\Bar ?>\n<?php each( $a ); if ( \\PHP_VERSION_ID < 80000 ) { }\n' > "$h/closetag.php"
	php_file "$h/right.php" 'if ( \PHP_VERSION_ID < 80000 && each( $a ) ) {
}'
	chmod -R a+rX "$1"
}
# short_open_tag set by .user.ini files: the doc root's applies below it and to code beside it, a deeper one below itself.
shortini_fixture() {
	local h="$1/htdocs"
	mkdir -p "$h" && printf 'short_open_tag = On\n' > "$h/.user.ini"
	printf '<html>\n<? $x = each( $a ); ?>\n' > "$h/on.php"
	mkdir -p "$h/off" && printf 'short_open_tag = Off\n' > "$h/off/.user.ini"
	printf '<html>\n<? $x = each( $a ); ?>\n' > "$h/off/quiet.php"
	mkdir -p "$1/lib" && printf '<html>\n<? $x = each( $a ); ?>\n' > "$1/lib/beside.php"
	chmod -R a+rX "$1"
}
# short_open_tag off by default, on in sub/ and off again below it: PHP-FPM applies the requested script's chain, and sub/'s scripts may include files anywhere.
shortdeep_fixture() {
	local h="$1/htdocs" f
	mkdir -p "$h/sub/off" && printf 'short_open_tag = On\n' > "$h/sub/.user.ini" && printf 'short_open_tag = Off\n' > "$h/sub/off/.user.ini"
	printf '<?php include __DIR__ . "/off/below.php";\n' > "$h/sub/index.php"
	printf '<?php include __DIR__ . "/../top.php";\n' > "$h/sub/up.php"
	for f in top.php sub/on.php sub/off/below.php; do printf '<html>\n<? $x = each( $a ); ?>\n' > "$h/$f"; done
	chmod -R a+rX "$1"
}
# wp-includes/version.php linked to a file outside /var/www and the extra roots.
wpverout_fixture() {
	local h="$1/app/htdocs"
	wp_core "$h" 6.8.3
	php_file "$1/outside/version.php" "\$wp_version = '6.9.1';"
	rm -f "$h/wp-includes/version.php" && ln -s /srv/outside/version.php "$h/wp-includes/version.php"
	chmod -R a+rX "$1"
}
# App code (no Composer package) that a sibling loads behind a version gate and public/index.php loads always.
appgate_fixture() {
	local h="$1/htdocs"
	mkdir -p "$h/lib" && cp "$HERE/symfony-polyfill/polyfill-uuid/bootstrap85.php" "$h/lib/"
	php_file "$h/lib/bootstrap.php" "if ( \\PHP_VERSION_ID >= 80500 ) {
	require __DIR__ . '/bootstrap85.php';
}"
	php_file "$h/public/index.php" "require __DIR__ . '/../lib/bootstrap85.php';"
	chmod -R a+rX "$1"
}
# A file that fails the lint, with many big code files beside it for the bootstrap check to read.
slowsib_fixture() {
	local v="$1/htdocs/vendor" i
	mkdir -p "$v/composer" "$v/acme/slow" && echo '{"packages":[]}' > "$v/composer/installed.json"
	cp "$HERE/symfony-polyfill/polyfill-uuid/bootstrap85.php" "$v/acme/slow/a.php"
	{ printf '<?php\n'; awk 'BEGIN { for ( i = 0; i < 110000; i++ ) print "$a = 1;" }'; } > "$v/acme/slow/s01.php"
	for i in $(seq 2 40); do ln "$v/acme/slow/s01.php" "$v/acme/slow/s$(printf %02d "$i").php"; done
	chmod -R a+rX "$1"
}
# shortiniwp_fixture <app-dir> <flat|release>: WordPress whose .user.ini turns short tags on, in htdocs or a release behind `current`.
shortiniwp_fixture() {
	local h="$1/htdocs"
	if [ "$2" = release ]; then mkdir -p "$h/releases/1" && ln -s releases/1 "$h/current" && h="$h/releases/1"; fi
	wp_core "$h" 6.8.3
	printf 'short_open_tag = On\n' > "$h/.user.ini"
	php_file "$h/wp-content/plugins/p/p.php" '/* Plugin Name: P */'
	printf '<html>\n<? $x = each( $a ); ?>\n' > "$h/wp-content/plugins/p/view.php"
	chmod -R a+rX "$1"
}
