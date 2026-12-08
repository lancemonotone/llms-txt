# llms.txt

A WordPress plugin that generates a dynamic [`llms.txt`](https://llmstxt.org/) document from your site's public content.

## Why generate it dynamically?

I like the idea of giving AI agents a concise map of a website, but I don't particularly like the idea of maintaining another static file every time a site's content or navigation changes.

WordPress already knows about its menus, post types, archives, and taxonomies. Rather than duplicate that information, this plugin uses those structures to build the document on demand. The site administrator decides what belongs in it, and a transient keeps WordPress from having to rebuild it on every request.

The goal is a useful, curated starting point for AI agents, not a dump of every post on the site. Whether an agent actually uses the document is up to the agent.

## Configuration

![WordPress llms.txt settings screen showing navigation, content type and taxonomy selections, the sitemap option, and a populated Markdown preview](docs/images/settings.webp)

Under **Settings → llms.txt**, choose what to include:

- **Navigation:** a menu assigned to a theme location, with public post links and excerpts where available.
- **Content types:** selected public-facing post type archives.
- **Taxonomies:** sections containing links to nonempty terms in selected public-facing taxonomies.
- **Optional:** a link to the WordPress sitemap index.

Until the settings are saved, the document contains only the site title and tagline. The preview shows the document generated from the saved settings.

The plugin excludes ineligible posts, including drafts, private posts, and password-protected posts, from resolved post entries. It caches the document for up to a day and invalidates the cache on relevant content, menu, settings, and theme changes.

## Installation

1. Requires WordPress 6.0+ and PHP 7.4+.
2. Place the plugin directory in `wp-content/plugins/` and activate **llms.txt**.
3. Enable pretty permalinks for the public rewrite endpoint.
4. Visit **Settings → llms.txt**, choose the sections, and save.
5. Open `https://yoursite.example/llms.txt`.

Activation registers the rewrite rule; deactivation removes it. If a physical `llms.txt` file already exists in the site root, the web server may serve that file instead of the plugin's dynamic response. The plugin displays an administrative notice in that case.

There are no external runtime dependencies or build steps.

## Structure

```text
llms-txt.php           Bootstrap and shared plugin identifiers
classes/
  class.endpoint.php   Rewrite rule and plain-text HTTP response
  class.document.php   Markdown document assembly
  class.config.php     Stored settings
  class.catalog.php    Menu, archive, and taxonomy discovery
  class.options.php    Settings API registration and sanitization
  class.cache.php      Transient caching and invalidation
  class.admin.php      Settings screen, preview, and notices
```

I kept content discovery separate from document formatting, and caching separate from both. The settings preview can render a fresh document while the public endpoint serves the cached body. Hook names, option names, the public filename, and other shared identifiers are centralized in the `Plugin` class.

The `llms_txt_document_sections` filter lets other plugins or themes extend the Markdown sections before they are joined. The hook name is also available through `Plugin::hook('document_sections')`.

## Regression checks

The regression script exercises the plugin against a real WordPress installation, including settings persistence, public content visibility, Markdown destinations, cache invalidation, activation, and deactivation.

Use a fresh, disposable local WordPress installation with the plugin installed at `wp-content/plugins/llms-txt/` but initially inactive. Set these constants in that installation's `wp-config.php`:

```php
define('WP_ENVIRONMENT_TYPE', 'local');
define('LLMS_TXT_TEST_SITE', true);
```

From the plugin directory, run:

```sh
php tests/reliability.php /path/to/disposable/wordpress
```

The script creates content, menus, and terms, changes settings, and activates and deactivates the plugin. Do not run it on a production site or a local site whose data you want to preserve.

The maintenance regression suite and HTTP endpoint checks were run with PHP 7.4.3.

## License

[GPL-2.0-or-later](LICENSE).
