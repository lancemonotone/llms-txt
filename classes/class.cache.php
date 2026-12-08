<?php

/**
 * Transient cache for the rendered document body.
 *
 * @package Llms_Txt
 */

declare(strict_types=1);

namespace Llms_Txt;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Document body cache and invalidation.
 */
final class Cache {

	public function __construct() {
		add_action('wp_after_insert_post', array($this, 'forget_on_post'), 10, 2);
		add_action('deleted_post', array($this, 'forget_on_post'), 10, 2);
		add_action('wp_update_nav_menu', array($this, 'forget_on_menu'));
		add_action('wp_update_nav_menu_item', array($this, 'forget_on_menu'));
		add_action('wp_delete_nav_menu', array($this, 'forget_on_menu'));
		foreach (array('created_term', 'edited_term', 'delete_term', 'deleted_term_relationships') as $hook) {
			add_action($hook, array($this, 'forget_on_taxonomy'), 10, 3);
		}
		add_action('set_object_terms', array($this, 'forget_on_assignment'), 10, 6);
		add_action('switch_theme', array($this, 'forget'));

		foreach (array('blogdescription', 'blogname', 'home', 'siteurl', 'permalink_structure', 'category_base', 'tag_base', 'show_on_front', 'page_on_front', 'page_for_posts', Plugin::OPTION) as $option) {
			foreach (array('add_option_', 'update_option_', 'delete_option_') as $event) {
				add_action($event . $option, array($this, 'forget'));
			}
		}

		$theme_mods = 'theme_mods_' . get_option('stylesheet');
		add_action('update_option_' . $theme_mods, array($this, 'forget_on_location_change'), 10, 2);
		add_action('add_option_' . $theme_mods, array($this, 'forget'));
		add_action('delete_option_' . $theme_mods, array($this, 'forget'));
		add_action('add_option_' . Plugin::OPTION, array($this, 'settings_saved'), 10, 2);
		add_action('update_option_' . Plugin::OPTION, array($this, 'settings_saved'), 10, 2);
	}

	/**
	 * Cached body, or render and store when missing.
	 *
	 * @return string
	 */
	public static function get(): string {
		$cached = get_transient(Plugin::CACHE_KEY);

		if (is_string($cached) && $cached !== '') {
			return $cached;
		}

		$body = (new Document())->render();
		set_transient(Plugin::CACHE_KEY, $body, DAY_IN_SECONDS);

		return $body;
	}

	public function forget(): void {
		delete_transient(Plugin::CACHE_KEY);
	}

	/** The selected menu can include custom URLs to any post. */
	public function forget_on_post(int $post_id, \WP_Post $post): void {
		if ($post->post_type === 'revision') {
			return;
		}

		$config = new Config();
		if ($config->menu_location() !== ''
			|| $post_id === (int) get_option('page_for_posts')
			|| array_intersect(get_object_taxonomies($post->post_type), $config->taxonomies())) {
			$this->forget();
		}
	}

	public function forget_on_menu(int $menu_id): void {
		$location = (new Config())->menu_location();
		if ($location !== '' && $menu_id === (int) (get_nav_menu_locations()[$location] ?? 0)) {
			$this->forget();
		}
	}

	public function forget_on_location_change($old, $new): void {
		$location = (new Config())->menu_location();
		if ($location !== '' && ($old['nav_menu_locations'][$location] ?? 0) !== ($new['nav_menu_locations'][$location] ?? 0)) {
			$this->forget();
		}
	}

	public function forget_on_taxonomy($object_id, $term_ids, string $taxonomy): void {
		if (in_array($taxonomy, (new Config())->taxonomies(), true)) {
			$this->forget();
		}
	}

	public function forget_on_assignment($object_id, $terms, array $term_ids, string $taxonomy, bool $append, array $old_term_ids): void {
		if ($append || array_diff($term_ids, $old_term_ids) || array_diff($old_term_ids, $term_ids)) {
			$this->forget_on_taxonomy($object_id, $term_ids, $taxonomy);
		}
	}

	public function settings_saved($previous, $settings): void {
		if (is_array($settings)) {
			do_action(Plugin::hook('settings_updated'), $settings);
		}
	}
}

new Cache();
