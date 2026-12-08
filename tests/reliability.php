<?php
/**
 * Run with php tests/reliability.php /path/to/disposable/wordpress.
 * Set LLMS_TXT_TEST_SITE to true in that site's wp-config.php and install the plugin.
 */

declare(strict_types=1);

use Llms_Txt\Cache;
use Llms_Txt\Catalog;
use Llms_Txt\Document;
use Llms_Txt\Options;
use Llms_Txt\Plugin;

if (PHP_SAPI !== 'cli') {
	exit;
}

$root = rtrim($argv[1] ?? '', '/\\');
if ($root === '' || ! is_file($root . '/wp-load.php')) {
	throw new RuntimeException('Supply the path to a disposable WordPress installation.');
}
require $root . '/wp-load.php';
if (! defined('LLMS_TXT_TEST_SITE') || ! LLMS_TXT_TEST_SITE || wp_get_environment_type() !== 'local') {
	throw new RuntimeException('Run only on a disposable local WordPress installation.');
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';

function verify(bool $passed, string $message): void {
	if (! $passed) {
		throw new RuntimeException($message);
	}
}

function verify_id($result): int {
	verify(is_int($result) && $result > 0, is_wp_error($result) ? $result->get_error_message() : 'Failed to create fixture.');
	return $result;
}

function verify_cached(string $event, callable $change): void {
	Cache::get();
	$change();
	verify(false === get_transient(Plugin::CACHE_KEY), 'Cache survived ' . $event);
}

$plugin = 'llms-txt/llms-txt.php';
verify(file_exists(WP_PLUGIN_DIR . '/' . $plugin), 'Install llms-txt in the disposable site.');
verify(! is_plugin_active($plugin), 'Start with llms-txt inactive on a fresh fixture.');
update_option('permalink_structure', '/%postname%/');
verify(null === activate_plugin($plugin), 'Activation failed.');
verify(isset(get_option('rewrite_rules')[Plugin::rewrite_regex()]), 'Activation did not persist the rewrite rule.');
delete_option(Plugin::OPTION);
set_transient(Plugin::PREFIX . '_body', 'Legacy protected entry', HOUR_IN_SECONDS);
verify(Cache::get() === '# ' . get_bloginfo('name') . "\n\n> " . get_bloginfo('description') . "\n", 'Unconfigured output or legacy cache is incorrect.');

register_nav_menu('primary', 'Primary navigation');
register_post_type('fixture_visible', array('public' => false, 'publicly_queryable' => true, 'has_archive' => true, 'rewrite' => true));
register_post_type('fixture_hidden', array('public' => true, 'publicly_queryable' => false, 'has_archive' => true));
register_taxonomy('fixture_visible_tax', 'post', array('public' => false, 'publicly_queryable' => true));
register_taxonomy('fixture_hidden_tax', 'post', array('public' => true, 'publicly_queryable' => false));
$catalog = new Catalog();
verify(isset($catalog->post_types()['fixture_visible']) && ! isset($catalog->post_types()['fixture_hidden']), 'Archive eligibility uses the wrong registration flag.');
verify(isset($catalog->taxonomies()['fixture_visible_tax']) && ! isset($catalog->taxonomies()['fixture_hidden_tax']), 'Taxonomy eligibility uses the wrong registration flag.');

$post_ids = array();
foreach (array('publish' => 'Trail guide', 'draft' => 'Draft marker', 'private' => 'Private marker', 'protected' => 'Protected marker') as $kind => $title) {
	$post_ids[$kind] = verify_id(wp_insert_post(array(
		'post_title' => $title,
		'post_name' => sanitize_title($title),
		'post_status' => $kind === 'protected' ? 'publish' : $kind,
		'post_type' => 'post',
		'post_excerpt' => $title . ' excerpt',
		'post_password' => $kind === 'protected' ? 'fixture-password' : '',
	), true));
}
$front = verify_id(wp_insert_post(array('post_title' => 'Welcome', 'post_status' => 'publish', 'post_type' => 'page'), true));
$blog = verify_id(wp_insert_post(array('post_title' => 'Journal', 'post_status' => 'publish', 'post_type' => 'page'), true));
update_option('show_on_front', 'page');
update_option('page_on_front', $front);
update_option('page_for_posts', $blog);
$term = wp_insert_term('Walking', 'category', array('description' => 'Routes and observations from the trail.'));
verify(! is_wp_error($term), 'Could not create the category fixture.');
wp_set_post_categories($post_ids['publish'], array($term['term_id']));
$menu = verify_id(wp_create_nav_menu('Field Notes navigation'));
$other = verify_id(wp_create_nav_menu('Secondary fixture menu'));
set_theme_mod('nav_menu_locations', array('primary' => $menu, 'footer' => $other));

$custom = static function (string $title, string $url) use ($menu): int {
	return verify_id(wp_update_nav_menu_item($menu, 0, array(
		'menu-item-title' => $title,
		'menu-item-url' => $url,
		'menu-item-type' => 'custom',
		'menu-item-status' => 'publish',
	)));
};
$custom('Home', '/');
$custom('Printable map', home_url('/maps/entry (north)'));
$custom('Journal archive', home_url('/journal/'));
foreach ($post_ids as $kind => $id) {
	verify_id(wp_update_nav_menu_item($menu, 0, array(
		'menu-item-object-id' => $id,
		'menu-item-object' => 'post',
		'menu-item-type' => 'post_type',
		'menu-item-status' => 'publish',
	)));
	if ($kind !== 'publish') {
		$custom(ucfirst($kind) . ' custom-ID marker', home_url('/?p=' . $id));
		$custom(ucfirst($kind) . ' custom-slug marker', home_url('/' . get_post($id)->post_name . '/'));
		$custom(ucfirst($kind) . ' custom-query marker', home_url('/?name=' . get_post($id)->post_name));
	}
}
$custom('Bad ID marker', home_url('/?p=0'));

$options = new Options();
$settings = array('menu_location' => 'primary', 'post_types' => array('post'), 'taxonomies' => array('category'), 'include_sitemap' => true);
Cache::get();
$clean = $options->sanitize($settings);
verify(is_string(get_transient(Plugin::CACHE_KEY)), 'Sanitization changed the cache before persistence.');
verify_cached('first settings save', static function () use ($clean): void {
	update_option(Plugin::OPTION, $clean);
});
add_filter('wp_get_nav_menu_items', static function (array $items): array {
	$items[] = (object) array('type' => 'post_type', 'object_id' => 0, 'title' => 'Invalid object marker');
	$items[] = (object) array('type' => 'custom', 'url' => 'javascript:alert(1)', 'title' => 'Unsafe URL marker');
	return $items;
});
$GLOBALS['post'] = get_post($post_ids['publish']);

$body = Cache::get();
foreach (array('## Navigation', '## Content types', '## Categories', '## Optional', '[Home](/)', 'Trail guide excerpt', '/maps/entry%20%28north%29', '[Journal archive]', '/wp-sitemap.xml') as $expected) {
	verify(strpos($body, $expected) !== false, 'Missing output: ' . $expected);
}
foreach (array('Draft', 'Private', 'Protected', 'Bad ID marker', 'Invalid object marker', 'Unsafe URL marker', 'Legacy protected entry') as $hidden) {
	verify(strpos($body, $hidden) === false, 'Unexpected output: ' . $hidden);
}
echo "Public visibility, sections, and Markdown destinations passed.\n";

verify_cached('post password change', static function () use ($post_ids): void {
	wp_update_post(array('ID' => $post_ids['publish'], 'post_password' => 'fixture-password'));
});
verify(strpos(Cache::get(), 'Trail guide excerpt') === false, 'Previously public excerpt remained cached.');
wp_update_post(array('ID' => $post_ids['publish'], 'post_password' => ''));
verify_cached('menu item addition', static function () use ($custom): void {
	$custom('Further reading', home_url('/reading/'));
});
verify(strpos(Cache::get(), 'Further reading') !== false, 'Edited menu remained stale.');
verify_cached('menu reassignment', static function () use ($other, $menu): void {
	set_theme_mod('nav_menu_locations', array('primary' => $other, 'footer' => $menu));
});
verify(strpos(Cache::get(), 'Further reading') === false, 'Old menu remained assigned.');
verify_cached('selected menu deletion', static function () use ($other): void {
	wp_delete_nav_menu($other);
});
set_theme_mod('nav_menu_locations', array('primary' => $menu));
verify_cached('term change', static function () use ($term): void {
	wp_update_term($term['term_id'], 'category', array('description' => 'Public trail notes.'));
});
verify_cached('permalink change', static function (): void {
	update_option('permalink_structure', '/journal/%postname%/');
});
verify_cached('Reading settings change', static function (): void {
	update_option('show_on_front', 'posts');
});
verify_cached('settings update', static function () use ($clean): void {
	update_option(Plugin::OPTION, array_merge($clean, array('include_sitemap' => 0)));
});
verify(strpos(Cache::get(), 'Sitemap index') === false, 'Changed option was not reflected.');
$current_theme = get_stylesheet();
foreach (wp_get_themes() as $stylesheet => $theme) {
	if ($stylesheet !== $current_theme) {
		verify_cached('theme switch', static function () use ($stylesheet): void {
			switch_theme($stylesheet);
		});
		switch_theme($current_theme);
		break;
	}
}
update_option(Plugin::OPTION, $clean);
update_option('show_on_front', 'page');
update_option('permalink_structure', '/%postname%/');
flush_rewrite_rules(false);
deactivate_plugins($plugin);
verify(! isset(get_option('rewrite_rules')[Plugin::rewrite_regex()]), 'Deactivation retained the rewrite rule.');
verify(false === get_transient(Plugin::CACHE_KEY), 'Deactivation retained the cached body.');
echo "Cache invalidation and activation/deactivation passed.\n";
