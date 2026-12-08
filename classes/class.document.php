<?php

/**
 * Builds the document markdown from WordPress content.
 *
 * @package Llms_Txt
 */

declare(strict_types=1);

namespace Llms_Txt;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Assembles the document body.
 */
final class Document {

	private Config $config;

	private Catalog $catalog;

	public function __construct() {
		$this->config  = new Config();
		$this->catalog = new Catalog();
	}

	/**
	 * Full markdown document.
	 *
	 * @return string
	 */
	public function render(): string {
		$sections = array_merge(
			array(
				$this->intro(),
				$this->section('Navigation', $this->navigation()),
				$this->section('Content types', $this->content_types()),
			),
			$this->taxonomy_sections(),
			array(
				$this->section('Optional', $this->optional()),
			)
		);

		/**
		 * Filter document sections before they are joined.
		 *
		 * @param string[] $sections Markdown sections (empty strings are dropped).
		 */
		$sections = apply_filters(Plugin::hook('document_sections'), $sections);

		$sections = array_values(
			array_filter(
				$sections,
				static function ($section): bool {
					return is_string($section) && $section !== '';
				}
			)
		);

		return implode("\n\n", $sections) . "\n";
	}

	/**
	 * Site title and tagline.
	 *
	 * @return string
	 */
	private function intro(): string {
		$title       = $this->escape_md(get_bloginfo('name'));
		$lines       = array('# ' . $title);
		$description = trim(wp_strip_all_tags((string) get_bloginfo('description')));

		if ($description !== '') {
			$lines[] = '';
			$lines[] = '> ' . $this->escape_md($description);
		}

		return implode("\n", $lines);
	}

	/**
	 * Markdown ## section, or empty when there are no lines.
	 *
	 * @param string   $heading Section heading.
	 * @param string[] $lines   Bullet lines.
	 * @return string
	 */
	private function section(string $heading, array $lines): string {
		$lines = array_filter($lines);
		if ($lines === array()) {
			return '';
		}

		return '## ' . $heading . "\n" . implode("\n", $lines);
	}

	/**
	 * One markdown link bullet.
	 *
	 * @return string
	 */
	private function link_line(string $title, string $url, string $description = ''): string {
		if ($this->parse_link($url) === null) {
			return '';
		}
		$destination = strtr($url, array(' ' => '%20', '(' => '%28', ')' => '%29', '<' => '%3C', '>' => '%3E'));
		$line = '- [' . $this->escape_md($title) . '](' . $destination . ')';

		if ($description !== '') {
			$line .= ': ' . $this->escape_md($description);
		}

		return $line;
	}

	/**
	 * Escape text for markdown link labels.
	 *
	 * @return string
	 */
	private function escape_md(string $text): string {
		$text = wp_strip_all_tags($text);
		$text = preg_replace('/\s+/', ' ', $text);
		$text = is_string($text) ? $text : '';

		return trim(str_replace(array('\\', '[', ']'), array('\\\\', '\[', '\]'), $text));
	}

	/**
	 * Navigation bullets from the configured menu.
	 *
	 * @return string[]
	 */
	private function navigation(): array {
		$menu_id = $this->primary_menu_id();

		if ($menu_id <= 0) {
			return array();
		}

		$items = wp_get_nav_menu_items($menu_id);

		if (! is_array($items)) {
			return array();
		}

		$lines = array();
		$seen  = array();

		foreach ($items as $item) {
			$row = $this->menu_item($item);

			if ($row === null || isset($seen[$row['url']])) {
				continue;
			}

			$seen[$row['url']] = true;
			$lines[]           = $this->link_line($row['title'], $row['url'], $row['description']);
		}

		return $lines;
	}

	/**
	 * Menu ID for the configured theme location, or 0 when unset/unassigned.
	 *
	 * @return int
	 */
	private function primary_menu_id(): int {
		$chosen = $this->config->menu_location();

		if ($chosen === '') {
			return 0;
		}

		$locations = get_nav_menu_locations();

		if ($locations === array() || empty($locations[$chosen])) {
			return 0;
		}

		return (int) $locations[$chosen];
	}

	/**
	 * One nav item as a link row, or null when skipped.
	 *
	 * @param object $item Nav menu item.
	 * @return array{title: string, url: string, description: string}|null
	 */
	private function menu_item(object $item): ?array {
		$type  = isset($item->type) ? (string) $item->type : '';
		$title = isset($item->title) ? trim((string) $item->title) : '';
		$url   = isset($item->url) ? (string) $item->url : '';

		if ($type === 'post_type') {
			return $this->menu_post($this->post_id($item->object_id ?? null), $title);
		}

		if ($type === 'post_type_archive') {
			$post_type = isset($item->object) ? (string) $item->object : '';
			$link = $this->catalog->archive_url($post_type);
			if ($post_type === 'post' && get_option('show_on_front') !== 'page') {
				$link = get_post_type_archive_link($post_type);
			}
			if (! is_string($link) || $link === '') {
				return null;
			}

			$object = get_post_type_object($post_type);
			$label  = ($object && isset($object->labels->name)) ? (string) $object->labels->name : $post_type;

			return array(
				'title'       => $title !== '' ? $title : $label,
				'url'         => $link,
				'description' => '',
			);
		}

		if ($type === 'taxonomy') {
			$taxonomy = isset($item->object) ? (string) $item->object : '';
			if (! is_taxonomy_viewable($taxonomy)) {
				return null;
			}
			$term = get_term((int) ($item->object_id ?? 0), $taxonomy);

			if (! $term instanceof \WP_Term) {
				return null;
			}

			$link = get_term_link($term);

			if (is_wp_error($link) || ! is_string($link) || $link === '') {
				return null;
			}

			return array(
				'title'       => $title !== '' ? $title : $term->name,
				'url'         => $link,
				'description' => trim(wp_strip_all_tags($term->description)),
			);
		}

		$parts = $this->parse_link($url);
		if ($parts === null || ! $this->is_same_host($parts)) {
			return null;
		}

		parse_str($parts['query'] ?? '', $query);
		$direct_post = null;
		foreach (array('p', 'page_id', 'attachment_id') as $key) {
			if (array_key_exists($key, $query)) {
				$direct_post = $this->menu_post($this->post_id($query[$key]), $title);
				if ($direct_post === null) {
					return null;
				}
			}
		}

		$named_post = $this->named_post_id($query);
		if ($named_post !== null) {
			$direct_post = $this->menu_post($named_post, $title);
			if ($direct_post === null) {
				return null;
			}
		}

		if ($direct_post === null && $this->is_front_url($parts)) {
			if (get_option('show_on_front') === 'page' && $this->menu_post((int) get_option('page_on_front'), $title) === null) {
				return null;
			}
			return array(
				'title'       => $title !== '' ? $title : get_bloginfo('name'),
				'url'         => $url,
				'description' => '',
			);
		}

		if ($direct_post !== null) {
			$direct_post['url'] = $url;
			return $direct_post;
		}

		$resolved = $this->resolve_post($url);
		if ($resolved > 0) {
			$row = $this->menu_post($resolved, $title);
			if ($row !== null) {
				$row['url'] = $url;
			}
			return $row;
		}

		return array(
			'title'       => $title !== '' ? $title : $url,
			'url'         => $url,
			'description' => '',
		);
	}

	/**
	 * Published public post as a link row.
	 *
	 * @return array{title: string, url: string, description: string}|null
	 */
	private function menu_post(int $post_id, string $menu_title): ?array {
		if ($post_id <= 0) {
			return null;
		}
		$post = get_post($post_id);
		if (! $post instanceof \WP_Post || ! $this->catalog->is_public_post($post)) {
			return null;
		}

		$permalink = get_permalink($post);

		if (! is_string($permalink) || $permalink === '') {
			return null;
		}

		return array(
			'title'       => $menu_title !== '' ? $menu_title : $post->post_title,
			'url'         => $permalink,
			'description' => trim(wp_strip_all_tags($post->post_excerpt)),
		);
	}

	/** url_to_postid() strips query parameters other than numeric post IDs. */
	private function named_post_id(array $query): ?int {
		$keys = array('name' => 'post', 'pagename' => 'page', 'attachment' => 'attachment');
		foreach (get_post_types(array(), 'objects') as $type) {
			if (is_string($type->query_var) && $type->query_var !== '') {
				$keys[$type->query_var] = $type->name;
			}
		}
		foreach ($keys as $key => $type) {
			if (! array_key_exists($key, $query)) {
				continue;
			}
			if ($key === 'name' || $key === 'pagename') {
				$type = $query['post_type'] ?? $type;
			}
			if (! is_string($query[$key]) || ! is_string($type) || ! post_type_exists($type)) {
				return 0;
			}
			$post = get_page_by_path($query[$key], OBJECT, array($type));
			return $post instanceof \WP_Post ? $post->ID : 0;
		}
		return null;
	}

	/** Resolve an unpublished singular target as well, so it cannot become a plain link. */
	private function resolve_post(string $url): int {
		$include_unpublished = static function (\WP_Query $query): void {
			if ($query->is_singular()) {
				$query->set('post_status', array_values(get_post_stati()));
			}
		};
		add_action('pre_get_posts', $include_unpublished);
		try {
			return url_to_postid(explode('#', $url, 2)[0]);
		} finally {
			remove_action('pre_get_posts', $include_unpublished);
		}
	}

	private function post_id($value): int {
		if (! is_int($value) && (! is_string($value) || ! preg_match('/^[0-9]+$/D', $value))) {
			return 0;
		}
		$id = (int) $value;
		return $id > 0 && (string) $id === ltrim((string) $value, '0') ? $id : 0;
	}

	/** Allow web URLs and relative destinations, without credentials or control characters. */
	private function parse_link(string $url): ?array {
		if ($url === '' || trim($url) !== $url || preg_match('/[\x00-\x1f\x7f]/', $url) || strpos($url, '\\') !== false) {
			return null;
		}
		$parts = wp_parse_url($url);
		if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
			return null;
		}
		if (isset($parts['scheme']) && (! in_array(strtolower($parts['scheme']), array('http', 'https'), true) || empty($parts['host']))) {
			return null;
		}
		return $parts;
	}

	/**
	 * Whether the URL is the site front page.
	 *
	 * @return bool
	 */
	private function is_front_url(array $parts): bool {
		$path = $parts['path'] ?? (isset($parts['host']) ? '/' : '');
		$home_path = wp_parse_url(home_url('/'), PHP_URL_PATH);
		return $path !== '' && untrailingslashit($path) === untrailingslashit((string) $home_path);
	}

	/**
	 * Same host as the site, or a relative URL.
	 *
	 * @return bool
	 */
	private function is_same_host(array $parsed): bool {
		if (empty($parsed['host'])) {
			return true;
		}

		$home = wp_parse_url(home_url('/'));

		if (! is_array($home) || empty($home['host'])) {
			return false;
		}

		return strtolower((string) $home['host']) === strtolower((string) $parsed['host']);
	}

	/**
	 * Content-type archive bullets for selected types.
	 *
	 * Eligibility and labels come from Catalog::post_types().
	 *
	 * @return string[]
	 */
	private function content_types(): array {
		$lines   = array();
		$allowed = $this->config->post_types();

		foreach ($this->catalog->post_types() as $slug => $label) {
			if (! in_array($slug, $allowed, true)) {
				continue;
			}

			$url = $this->catalog->archive_url($slug);

			if ($url === '') {
				continue;
			}

			$lines[] = $this->link_line($label, $url);
		}

		return $lines;
	}

	/**
	 * One markdown section per selected taxonomy (term archive links).
	 *
	 * @return string[]
	 */
	private function taxonomy_sections(): array {
		$sections = array();
		$allowed  = $this->config->taxonomies();

		foreach ($this->catalog->taxonomies() as $slug => $label) {
			if (! in_array($slug, $allowed, true)) {
				continue;
			}

			$lines = array();

			foreach ($this->catalog->terms($slug) as $term) {
				$lines[] = $this->link_line($term['title'], $term['url'], $term['description']);
			}

			$section = $this->section($label, $lines);

			if ($section !== '') {
				$sections[] = $section;
			}
		}

		return $sections;
	}

	/**
	 * Optional section lines (sitemap when enabled).
	 *
	 * @return string[]
	 */
	private function optional(): array {
		if (! $this->config->include_sitemap()) {
			return array();
		}

		return array(
			$this->link_line('Sitemap index', home_url('/wp-sitemap.xml')),
		);
	}
}
